<?php

// Which database connections Laravel's requests and jobs signal, against the servers EMBER_TEST_PGSQL and
// EMBER_TEST_MYSQL name (README.md, "Development"). The ids are those the servers report themselves.
declare(strict_types=1);

use Ember\Client;
use Ember\V1\Submission;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Http\Kernel as HttpKernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{DB, Queue, Route, Schema};
use Laravel\Octane\ApplicationGateway;
use Opentelemetry\Proto\Collector\Trace\V1\ExportTraceServiceRequest;

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

/** The id the server itself gives the connection. */
function serverId(string $connection, bool $write = false): int
{
    $sql = DB::connection($connection)->getDriverName() === 'pgsql' ? 'select pg_backend_pid() as id' : 'select connection_id() as id';
    return (int) DB::connection($connection)->select($sql, [], !$write)[0]->id;
}

/** Reads the database before any route is known, as sessions and authentication do. */
final class ReadsEarly
{
    public static ?string $connection = null;
    public static int $id = 0;

    public function handle(Request $request, Closure $next)
    {
        if (self::$connection !== null) {
            self::$id = serverId(self::$connection);
        }
        return $next($request);
    }
}

$tmp = $argv[1];
$traces = ($argv[2] ?? '') !== 'no-traces';
$loader = require $tmp . '/vendor/autoload.php';
$loader->addPsr4('', $tmp . '/proto');
$loader->addPsr4('Ember\\V1\\', $tmp . '/proto/Ember/V1');

final class RecordsItsConnection implements ShouldQueue
{
    /** @var list<int> */
    public static array $ids = [];

    public function __construct(private string $connectionName)
    {
    }

    public function handle(): void
    {
        self::$ids[] = serverId($this->connectionName);
    }
}

$path = $tmp . '/connections.sock';
@unlink($path);
$socket = stream_socket_server('udg://' . $path, $errno, $error, STREAM_SERVER_BIND);
stream_set_blocking($socket, false);
foreach (['EMBER_ENABLED' => 'true', 'EMBER_DRIVER' => 'agent', 'EMBER_SOCKET' => $path, 'EMBER_TRACES' => $traces ? 'true' : 'false',
    'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)), 'LOG_CHANNEL' => 'stderr', 'CACHE_STORE' => 'array'] as $key => $value) {
    $_ENV[$key] = $value;
}
$app = Application::configure($tmp)->withMiddleware()->withExceptions()->create();
$app->make(Kernel::class)->bootstrap();
restore_exception_handler(); // Laravel's renders a failed check and exits 0.
$app->make(HttpKernel::class)->pushMiddleware(ReadsEarly::class);

/** The units since the last call: each its connections as `[id, server]`, in order, and the servers of its statements. */
$idle = []; // connections that belonged to no request from then on, in order
$units = static function () use ($socket, &$idle): array {
    $units = $idle = [];
    while (($data = stream_socket_recvfrom($socket, Client::MAX_SUBMISSION)) !== false && $data !== '') {
        check(!str_contains($data, 'secret'), 'A password left the process');
        $message = new Submission();
        $message->mergeFromString(substr($data, 1));
        if ($signal = $message->getSignal()) {
            if ($signal->getRequest() === '') {
                $idle[] = (int) $signal->getConnection();
                continue;
            }
            $units[$signal->getRequest()] ??= ['signals' => [], 'servers' => []];
            if ($signal->getSignal() === 3) {
                $units[$signal->getRequest()]['signals'][] = [(int) $signal->getConnection(), $signal->getServer()];
            }
        } elseif ($message->getTraces() !== '') {
            $export = new ExportTraceServiceRequest();
            $export->mergeFromString($message->getTraces());
            foreach ($export->getResourceSpans()[0]->getScopeSpans()[0]->getSpans() as $span) {
                if ($span->getName() === 'db.query') {
                    $address = null;
                    foreach ($span->getAttributes() as $attribute) {
                        if ($attribute->getKey() === 'server.address') {
                            $address = $attribute->getValue()->getStringValue();
                        }
                    }
                    $units[bin2hex($span->getTraceId())]['servers'][] = $address;
                }
            }
        }
    }
    return array_values($units);
};
/** Serves one request that runs $work, and returns its unit. */
$request = static function (callable $work) use ($app, $units, &$idle): array {
    $units(); // what the service did in between
    Route::get('work', static function () use ($work): string {
        $work();
        return 'done';
    });
    $gateway = new ApplicationGateway($app, clone $app);
    $response = $gateway->handle($request = Request::create('/work'));
    $gateway->terminate($request, $response);
    check($response->getContent() === 'done', 'The request failed: ' . ($response->exception ?? $response->getContent()));
    $found = $units();
    check(count($found) === 1, count($found) . ' units for one request');
    // Octane goes on: what it holds open is nobody's until the next request.
    check($idle === array_column($found[0]['signals'], 0), 'Connections after the request: ' . json_encode([$idle, $found]));
    return $found[0];
};

foreach (['EMBER_TEST_PGSQL' => 'pgsql', 'EMBER_TEST_MYSQL' => 'mariadb'] as $variable => $driver) {
    $mysql = $driver === 'mariadb';
    if (!getenv($variable) || !extension_loaded($mysql ? 'pdo_mysql' : 'pdo_pgsql')) {
        echo "Skipped $driver connections: set $variable and load its PDO driver\n";
        continue;
    }
    $url = parse_url(getenv($variable));
    $config = ['driver' => $driver, 'host' => $url['host'], 'port' => $url['port'], 'database' => substr($url['path'], 1),
        'username' => $url['user'], 'password' => $url['pass'], 'prefix' => '', 'charset' => $mysql ? 'utf8mb4' : 'utf8'];
    $server = "{$url['host']}:{$url['port']}";
    $replica = gethostbyname($url['host']);
    config(['database.default' => 'main', 'database.connections' => [
        'main' => $config,
        'other' => $config,
        'split' => array_replace($config, ['read' => ['host' => [$replica]], 'write' => ['host' => $url['host']]]),
        'several' => array_replace($config, ['host' => [$url['host'], $replica]]),
        'kept' => $config + ['options' => [PDO::ATTR_PERSISTENT => true]],
        'gone' => array_replace($config, ['host' => '127.0.0.1', 'port' => 1]),
    ], 'queue.default' => $driver, "queue.connections.$driver" => ['driver' => 'database', 'table' => 'ember_jobs', 'queue' => 'default',
        'retry_after' => 90], 'queue.failed.driver' => 'null']);

    array_map(DB::purge(...), array_keys(DB::getConnections()));

    // The first statement runs before the route is known. Two more on the same connection add no signal.
    ReadsEarly::$connection = 'main';
    $unit = $request(static fn() => serverId('main') && serverId('main'));
    ReadsEarly::$connection = null;
    check($unit['signals'] === [[ReadsEarly::$id, $server]], "$driver: first connection: " . json_encode($unit));

    // The same connection in the next request, also when that starts with a transaction, and a second connection.
    $id = ReadsEarly::$id;
    $unit = $request(static function () use (&$other): void {
        DB::transaction(static fn() => 1);
        $other = serverId('other');
    });
    check($unit['signals'] === [[$id, $server], [$other, $server]] && serverId('main') === $id, "$driver: later request: " . json_encode($unit));

    // Laravel reads and writes over two connections. Both are named, and so are their statements.
    foreach ([1, 2] as $_) {
        $unit = $request(static function () use (&$ids): void {
            $ids = [serverId('split'), serverId('split', true)];
        });
        sort($unit['signals']);
        $expected = [[$ids[0], "$replica:{$url['port']}"], [$ids[1], $server]];
        sort($expected);
        check($unit['signals'] === $expected && $ids[0] !== $ids[1], "$driver: read and write: " . json_encode([$unit, $expected]));
        check(!$traces || $unit['servers'] === [$replica, $url['host']], "$driver: servers of statements: " . json_encode($unit));
    }
    $unit = $request(static fn() => serverId('split::read'));
    check($unit['signals'] === [] && (!$traces || $unit['servers'] === [null]), "$driver: an address that is not certain");

    // A connection that is lost, and one the service replaces.
    $unit = $request(static function () use (&$ids, $mysql): void {
        $ids = [serverId('main')];
        DB::connection('other')->statement($mysql ? "kill $ids[0]" : "select pg_terminate_backend($ids[0])");
        usleep(100_000);
        $ids[] = serverId('main');
        DB::reconnect('main');
        $ids[] = serverId('main');
    });
    $found = array_values(array_filter($unit['signals'], static fn($signal) => in_array($signal[0], $ids, true)));
    check($found === array_map(static fn($id) => [$id, $server], $ids) && count(array_unique($ids)) === 3, "$driver: reconnect: " . json_encode($unit));

    // PDO keeps the connection for the next request, in another PDO object.
    $last = null;
    foreach ([1, 2] as $_) {
        $unit = $request(static function () use (&$id): void {
            $id = serverId('kept');
        });
        check($unit['signals'] === [[$id, $server]] && $id === ($last ?? $id), "$driver: persistent connection");
        $last = $id;
        DB::purge('kept');
    }

    // Which host of a list Laravel chose is not known, and a failed connection stays the service's failure.
    check($request(static fn() => serverId('several'))['signals'] === [], "$driver: a list of hosts");
    $unit = $request(static function (): void {
        try {
            serverId('gone');
            check(false, 'Expected a failure');
        } catch (Illuminate\Database\QueryException) {
        }
    });
    check($unit['signals'] === [], "$driver: a failed connection");

    // Laravel 13 can have a PostgreSQL connection past a pooler.
    if (!$mysql && method_exists(Illuminate\Database\Connection::class, 'getDirectPdo')) {
        config(['database.connections.pooled' => array_replace($config, ['direct' => ['host' => $replica]])]);
        $unit = $request(static function () use (&$id): void {
            $id = (int) DB::connection('pooled')->getDirectPdo()->query('select pg_backend_pid()')->fetchColumn();
        });
        check($unit['signals'] === [[$id, "$replica:{$url['port']}"]], "$driver: direct connection: " . json_encode($unit));
    }

    // The worker takes jobs from the same connection, which it opens before the first one.
    Schema::dropIfExists('ember_jobs');
    Schema::create('ember_jobs', static function (Blueprint $table): void {
        $table->bigIncrements('id');
        $table->string('queue')->index();
        $table->longText('payload');
        $table->unsignedTinyInteger('attempts');
        $table->unsignedInteger('reserved_at')->nullable();
        $table->unsignedInteger('available_at');
        $table->unsignedInteger('created_at');
    });
    foreach ([1, 2] as $_) {
        Queue::push(new RecordsItsConnection('main'));
    }
    DB::disconnect('main');
    $units();
    RecordsItsConnection::$ids = [];
    $app->make(Kernel::class)->call('queue:work', ['--stop-when-empty' => true, '--sleep' => 0]);
    [$id, $again] = RecordsItsConnection::$ids;
    $jobs = array_column($units(), 'signals');
    // The worker opens it to look for a job, and holds it after each.
    check($idle === ($traces ? [$id, $id, $id] : [$id]), "$driver: connections between jobs: " . json_encode($idle));
    check($id === $again && $jobs === ($traces ? [[[$id, $server]], [[$id, $server]]] : []), "$driver: jobs: " . json_encode($jobs));
    Schema::drop('ember_jobs');

    // Nothing of ours shows in what the service asks its connection.
    if ($mysql) {
        $pdo = new PDO("mysql:host={$url['host']};port={$url['port']};dbname={$config['database']}", $url['user'], $url['pass'],
            [1000 => false, PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); // MYSQL_ATTR_USE_BUFFERED_QUERY
        DB::statement('create table if not exists ember_notes (id int primary key auto_increment, note varchar(9))');
        $unit = $request(static function () use ($pdo, &$id): void {
            // A connection the service opened and used itself: Ember asks for its id, but not between these.
            DB::connection('other')->setPdo($pdo);
            $pdo->exec("insert into ember_notes (note) values ('a'), ('b')");
            check($pdo->query('select sql_calc_found_rows id from ember_notes limit 1')->fetchAll() !== [], 'Notes');
            check((int) DB::connection('other')->select('select found_rows() as n')[0]->n === 2, 'FOUND_ROWS() changed');
            $first = DB::connection('other')->table('ember_notes')->insertGetId(['note' => 'c']);
            check((int) $pdo->lastInsertId() === $first && $first > 2, 'lastInsertId() changed');
            $rows = DB::connection('other')->cursor('select id from ember_notes');
            check(iterator_count($rows) === 3, 'Open result changed');
            $id = serverId('other');
        });
        check($unit['signals'] === [[$id, $server]], 'A connection of the service: ' . json_encode($unit));
        $unit = $request(static function () use (&$n): void {
            foreach (DB::connection('other')->cursor('select id from ember_notes') as $row) {
                $n++;
            }
        });
        check($n === 3 && $unit['signals'] === [[$id, $server]], 'An open result in the next request');
        DB::statement('drop table ember_notes');
        // One statement per connection, not per request.
        config(['database.connections.fresh' => $config]);
        foreach ([3, 4] as $selects) {
            $request(static function () use (&$count, $selects): void {
                foreach ($selects === 3 ? [1, 2] : [1] as $_) {
                    serverId('fresh');
                }
                $count = (int) DB::connection('fresh')->select("show session status like 'Com_select'")[0]->Value;
            });
            check($count === $selects, "$count SELECT statements on one connection, expected $selects");
        }
    } else {
        $unit = $request(static function () use (&$level): void {
            DB::beginTransaction();
            try {
                DB::select('select 1/0');
            } catch (Illuminate\Database\QueryException) {
            }
            DB::reconnect('other');
            serverId('other');
            $level = DB::transactionLevel();
            DB::rollBack();
        });
        check($level === 1 && count($unit['signals']) === 2 && serverId('main') > 0, 'Failed transaction');
    }
}
printf("Laravel %s: database connections passed%s\n", $app->version(), $traces ? '' : ' without traces');
