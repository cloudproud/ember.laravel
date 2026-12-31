<?php

// Which records Laravel's requests read and change, and for whom: on SQLite and the servers EMBER_TEST_PGSQL and
// EMBER_TEST_MYSQL name (README.md, "Development").
declare(strict_types=1);

use Ember\Client;
use Ember\Pure\Wire;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\GenericUser;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Auth\User;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\{Auth, Cache, DB, Gate, Queue, Route, Schema};
use Laravel\Octane\ApplicationGateway;

$tmp = $argv[1];
require $tmp . '/vendor/autoload.php';

function check(bool $ok, string $message): void
{
    if (!$ok) {
        throw new RuntimeException($message);
    }
}

/** @return array<int,list<int|string>> a message's fields by number */
function fields(string $bytes): array
{
    $out = [];
    foreach (Wire::fields($bytes, 100000) as [$tag, , $value]) {
        $out[$tag][] = $value;
    }
    return $out;
}

/** An encoded Access as `who`, `statements` and `claims`, null without one. */
function access(?string $bytes): ?array
{
    if ($bytes === null) {
        return null;
    }
    $cell = static function (string $bytes): mixed {
        $cell = fields($bytes);
        return isset($cell[1]) ? $cell[1][0] === 1 : $cell[3][0] ?? null;
    };
    $rows = static function (string $bytes) use ($cell): array {
        $rows = fields($bytes);
        return array_map(static fn(array $row): array => array_combine($rows[1], $row),
            array_chunk(array_map($cell, $rows[2]), count($rows[1])));
    };
    $access = fields($bytes);
    return ['who' => $rows($access[1][0])[0], 'statements' => array_map(static function (string $bytes) use ($cell, $rows): array {
        $statement = fields($bytes);
        return ['text' => $statement[1][0], 'bound' => array_map($cell, $statement[3] ?? []), 'count' => $statement[5][0] ?? 0,
            'rows' => isset($statement[6]) ? $rows($statement[6][0]) : []];
    }, $access[2] ?? []), 'claims' => array_map(static function (string $bytes): array {
        $claim = fields($bytes);
        return [$claim[1][0], isset($claim[2]), $claim[3][0] ?? ''];
    }, $access[3] ?? [])];
}

final class Doctor extends User
{
    protected $table = 'doctors';
    protected $guarded = [];
    public $timestamps = false;
    protected $casts = ['password' => 'hashed'];
}

final class Letter extends Model
{
    protected $guarded = [];
    public $timestamps = false;
}

final class Archive extends Model
{
    public static int $boots = 0;

    protected static function booting(): void
    {
        ++self::$boots;
    }
}

final class OwnStatement extends PDOStatement
{
}

final class ReadsLetters implements ShouldQueue
{
    public function handle(): void
    {
        check(Client::access() === null, 'A job collects');
        Letter::query()->get();
    }
}

$path = $tmp . '/access.sock';
@unlink($path);
$socket = stream_socket_server('udg://' . $path, $errno, $error, STREAM_SERVER_BIND);
stream_set_blocking($socket, false);
$off = ($argv[2] ?? '') === 'off';
// Neither EMBER_PRINCIPAL nor EMBER_ACCESS is needed to switch it on.
foreach (['EMBER_ENABLED' => 'true', 'EMBER_DRIVER' => 'agent', 'EMBER_SOCKET' => $path, 'APP_KEY' => 'base64:' . base64_encode(random_bytes(32)),
    'LOG_CHANNEL' => 'stderr', 'CACHE_STORE' => 'database', 'SESSION_DRIVER' => 'database', 'QUEUE_CONNECTION' => 'database']
    + ($off ? ['EMBER_PRINCIPAL' => 'false'] : []) as $key => $value) {
    $_ENV[$key] = $value;
}
$app = Application::configure($tmp)->withMiddleware()->withExceptions()->create();
$driver = $off ? 'sqlite' : $argv[2];
$config = ['driver' => 'sqlite', 'database' => ':memory:', 'prefix' => 'app_'];
if ($driver !== 'sqlite') {
    [$variable, $extension] = $driver === 'pgsql' ? ['EMBER_TEST_PGSQL', 'pdo_pgsql'] : ['EMBER_TEST_MYSQL', 'pdo_mysql'];
    if (!getenv($variable) || !extension_loaded($extension)) {
        echo "Skipped access on $driver: set $variable and load its PDO driver\n";
        exit;
    }
    $url = parse_url(getenv($variable));
    $config = ['driver' => $driver, 'host' => $url['host'], 'port' => $url['port'], 'database' => substr($url['path'], 1),
        'username' => $url['user'], 'password' => $url['pass'], 'prefix' => 'app_', 'charset' => $driver === 'pgsql' ? 'utf8' : 'utf8mb4'];
}
// Before Ember reads it.
$app->afterBootstrapping(LoadConfiguration::class, static function () use ($config): void {
    config(['database.connections.access' => $config, 'database.default' => 'access']);
});
$app->make(Kernel::class)->bootstrap();
restore_exception_handler(); // Laravel's renders a failed check and exits 0.

/** Serves one request that runs $work, and returns the access and principal of its event. */
$request = static function (callable $work) use ($app, $socket): array {
    while (stream_socket_recvfrom($socket, Client::MAX_SUBMISSION)); // what the service did in between
    Route::middleware('web')->get('work', static function () use ($work): string {
        $work();
        return 'done';
    });
    $gateway = new ApplicationGateway($app, clone $app);
    $response = $gateway->handle($request = Request::create('/work'));
    $gateway->terminate($request, $response);
    check($response->getContent() === 'done', 'The request failed: ' . ($response->exception ?? $response->getContent()));
    $event = null;
    while (($data = stream_socket_recvfrom($socket, Client::MAX_SUBMISSION)) !== false && $data !== '') {
        $event = fields(substr($data, 1))[1][0] ?? $event;
    }
    $event = fields($event);
    return [access($event[23][0] ?? null), $event[11][0] ?? ''];
};

foreach (['doctors', 'letters', 'roles', 'model_has_roles', 'user_sessions', 'sessions', 'cache', 'cache_locks', 'jobs'] as $table) {
    Schema::dropIfExists($table);
}
Schema::create('doctors', static function (Blueprint $table): void {
    $table->id();
    $table->integer('practice_id');
    $table->string('role');
    $table->string('password');
    $table->string('remember_token')->nullable();
});
Schema::create('letters', static function (Blueprint $table): void {
    $table->id();
    $table->integer('doctor_id');
    $table->string('state');
});
Schema::create('user_sessions', static fn(Blueprint $table) => $table->id());
Schema::create('sessions', static function (Blueprint $table): void {
    $table->string('id')->primary();
    $table->foreignId('user_id')->nullable();
    $table->string('ip_address')->nullable();
    $table->text('user_agent')->nullable();
    $table->text('payload');
    $table->integer('last_activity');
});
Schema::create('cache', static function (Blueprint $table): void {
    $table->string('key')->primary();
    $table->text('value');
    $table->bigInteger('expiration');
});
Schema::create('jobs', static function (Blueprint $table): void {
    $table->id();
    $table->string('queue');
    $table->longText('payload');
    $table->unsignedTinyInteger('attempts');
    $table->unsignedInteger('reserved_at')->nullable();
    $table->unsignedInteger('available_at');
    $table->unsignedInteger('created_at');
});
DB::table('doctors')->insert([['practice_id' => 3, 'role' => 'assistant', 'password' => 'hunter2hunter2'],
    ['practice_id' => 4, 'role' => 'doctor', 'password' => 'hunter2hunter2']]);
DB::table('letters')->insert(array_map(static fn(int $i): array => ['doctor_id' => 1 + $i % 2, 'state' => 'draft'], range(1, 20)));
// As a worker that boots with these settings has it.
if ($off) {
    [$access, $principal] = $request(static function (): void {
        Auth::setUser(Doctor::find(1));
        check(DB::getPdo()->getAttribute(PDO::ATTR_STATEMENT_CLASS)[0] === PDOStatement::class, 'Watched when off: ' . DB::getPdo()->getAttribute(PDO::ATTR_STATEMENT_CLASS)[0]);
    });
    check($access === null && $principal === '', 'Access when off');
    exit("Laravel: access switched off\n");
}

// Eloquent, a cursor, a change after a read, an insert and a transaction.
[$access, $principal] = $request(static function (): void {
    check(DB::getPdo()->getAttribute(PDO::ATTR_STATEMENT_CLASS)[0] === \Ember\PdoStatement::class, 'Not watched');
    Auth::login(Doctor::find(1));
    check(count(Letter::query()->where('doctor_id', 1)->get()) === 10, 'get()');
    foreach (Letter::query()->orderBy('id')->cursor() as $letter) {
        if ($letter->id === 2) {
            break;
        }
    }
    $letter = Letter::find(4);
    DB::transaction(static fn() => $letter->update(['state' => 'signed']));
    check(DB::table('letters')->insertGetId(['doctor_id' => 1, 'state' => 'new']) === 21, 'insertGetId()');
    check(DB::table('letters')->where('id', 21)->delete() === 1, 'delete()');
    check(DB::table('letters')->pluck('state', 'id')->count() === 20, 'pluck()');
    // A role changed in the request: the person keeps the one they came with.
    Auth::user()->update(['role' => 'admin']);
    Auth::setUser(Doctor::find(1));
    // Nothing of Laravel's own tables.
    Cache::put('note', 'secret-note', 60);
    check(Cache::get('note') === 'secret-note', 'cache');
    session(['visits' => 1]);
    dispatch(new ReadsLetters());
    DB::table('user_sessions')->get();
});
check($principal === '1' && $access['who'] === ['id' => '1', 'practice_id' => '3', 'role' => 'assistant'],
    "$driver: who " . json_encode([$principal, $access['who'] ?? null]));
$statements = array_map(static fn(array $s): array => [preg_replace('/^(\w+).*?(app_\w+).*/s', '$1 $2', $s['text']), $s['count'], count($s['rows'])],
    $access['statements']);
$returning = $driver === 'pgsql' ? 1 : 0;
$lazy = $driver === 'sqlite' ? 2 : 20; // counted as they are fetched
$expected = [['select app_doctors', 1, 1], ['select app_letters', 10, 10], ['select app_letters', $lazy, 2], ['select app_letters', 1, 1],
    ['update app_letters', 1, 0], ['insert app_letters', 1, $returning], ['delete app_letters', 1, 0], ['select app_letters', 20, 12],
    ['update app_doctors', 1, 0], ['select app_doctors', 1, 1], ['select app_user_sessions', 0, 0]];
// Auth::login() may write a remember token or rehash the password first.
check($statements === $expected, "$driver: " . json_encode($statements));
check($access['statements'][0]['rows'][0]['password'] === '…' && $access['statements'][3]['rows'] === [['id' => '4', 'doctor_id' => '1', 'state' => 'draft']]
    && in_array('signed', $access['statements'][4]['bound'], true), "$driver: rows " . json_encode($access['statements']));
check($access['claims'] === [], 'Claims');
DB::table('doctors')->where('id', 1)->update(['role' => 'assistant']);

// A role in a table of its own, as spatie/laravel-permission asks for it: of who has one and of who has none.
Schema::create('roles', static function (Blueprint $table): void {
    $table->id();
    $table->string('name');
});
Schema::create('model_has_roles', static function (Blueprint $table): void {
    $table->integer('role_id');
    $table->string('model_type');
    $table->integer('model_id');
});
DB::table('roles')->insert(['name' => 'manager']);
DB::table('model_has_roles')->insert(['role_id' => 1, 'model_type' => 'App\\Models\\Doctor', 'model_id' => 1]);
foreach ([1 => [['id' => '1', 'name' => 'manager', 'pivot_model_id' => '1']], 2 => []] as $id => $roles) {
    [$access] = $request(static function () use ($id): void {
        Auth::setUser(Doctor::find($id));
        DB::table('roles')->join('model_has_roles', 'roles.id', '=', 'model_has_roles.role_id')->where('model_has_roles.model_id', $id)
            ->where('model_has_roles.model_type', 'App\\Models\\Doctor')->get(['roles.*', 'model_has_roles.model_id as pivot_model_id']);
    });
    $asked = array_values(array_filter($access['statements'], static fn(array $s): bool => str_contains($s['text'], 'app_model_has_roles')));
    check(count($asked) === 1 && $asked[0]['bound'] === [(string) $id, 'App\\Models\\Doctor'] && $asked[0]['count'] === count($roles)
        && $asked[0]['rows'] === $roles, "$driver: roles of $id: " . json_encode($asked));
}
Schema::drop('roles');
Schema::drop('model_has_roles');

// Nobody: nothing, and nothing of the one before.
check($request(static fn() => Letter::find(1)) === [null, ''], "$driver: somebody was left");

// A guard without an event, as Sanctum's: found before the statement that changes its record.
Auth::viaRequest('token', static fn(): Doctor => Doctor::find(2));
config(['auth.guards.api' => ['driver' => 'token', 'provider' => 'users']]);
[$access, $principal] = $request(static function (): void {
    Auth::guard('api')->user()->fill(['role' => 'admin'])->save();
    Letter::find(1);
});
Auth::forgetGuards();
check($principal === '2' && $access['who'] === ['id' => '2', 'practice_id' => '4', 'role' => 'doctor'], "$driver: guard " . json_encode($access));

// Somebody else during the request, and a user who is no model.
[$access, $principal] = $request(static function (): void {
    Auth::setUser(Doctor::find(1));
    Auth::setUser(new GenericUser(['id' => 9, 'name' => 'service']));
});
check($principal === '9' && $access['who'] === ['id' => '9'], "$driver: the last user " . json_encode($access));

// What the gate said. The model's class is not booted for it.
Gate::define('sign', static fn(Doctor $doctor, Letter $letter): bool => $letter->doctor_id === $doctor->id);
Gate::define('archive', static fn(Doctor $doctor, string $class): Response => Response::allow('fine'));
Gate::define('leave', static fn(Doctor $doctor): Response => Response::deny('no'));
[$access] = $request(static function (): void {
    Auth::setUser(Doctor::find(1));
    check(Gate::denies('sign', Letter::find(1)) && Gate::allows('archive', Archive::class) && Gate::denies('leave'), 'The gate changed');
});
check($access['claims'] === [['sign', false, 'app_letters'], ['archive', true, 'app_archives'], ['leave', false, '']],
    "$driver: claims " . json_encode($access['claims']));
check(Archive::$boots === 0, 'A model booted for Ember');

// A job has no http event, so nothing is collected for it; and it runs on the connection of the requests.
$app->make(Kernel::class)->call('queue:work', ['--once' => true, '--tries' => 1]);
check(Queue::size() === 0 && DB::table('letters')->count() === 20, "$driver: the job");

// A lost connection: Laravel opens another, which is watched too.
if ($driver !== 'sqlite') {
    [$access] = $request(static function (): void {
        DB::reconnect();
        Auth::setUser(Doctor::find(1));
    });
    check(count($access['statements']) === 1, "$driver: after a reconnect");
}
// The service's own statement class stays.
$class = OwnStatement::class;
config(['database.connections.access.options' => [PDO::ATTR_STATEMENT_CLASS => [$class]], 'session.driver' => 'array', 'cache.default' => 'array']);
DB::purge('access');
if ($driver !== 'sqlite') {
    [$access] = $request(static fn() => Auth::setUser(Doctor::find(1)));
    check($access['statements'] === [] && DB::getPdo()->getAttribute(PDO::ATTR_STATEMENT_CLASS)[0] === $class, "$driver: another statement class");
}
printf("Laravel %s: people, records and gates passed on %s\n", $app->version(), $driver);
