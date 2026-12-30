<?php

declare(strict_types=1);

namespace Ember\Laravel;

use Closure;
use Ember\Client;
use Ember\Config;
use Illuminate\Database\Connection;
use PDO;
use ReflectionFunction;
use WeakMap;

/**
 * The PDO connections behind Laravel's: the server each one reached, the signal that the request, job or command in
 * progress uses it, so that the database sensor's statements join it, and the watch on what their statements give and change.
 */
final class Connections
{
    private const DRIVERS = ['pgsql', 'mysql', 'mariadb'];
    /** What a statement asks about the one before it, which none of ours may replace. */
    private const LAST = '/\b(?:FOUND_ROWS|ROW_COUNT|LAST_INSERT_ID|DIAGNOSTICS|SHOW)\b|@@/i';

    /** @var WeakMap<PDO,array<string,string|int>> the server attributes of the connections Laravel opened, empty when uncertain */
    private WeakMap $servers;
    /** @var WeakMap<PDO,true> the connections the client in progress is done with */
    private WeakMap $signaled;
    private ?Client $client = null;
    private bool $usable = false;

    public function __construct(private Config $config)
    {
        $this->servers = new WeakMap();
        $this->signaled = new WeakMap();
    }

    /** Signals and watches each connection as Laravel opens it. A reconnect brings new resolvers: call it for every ConnectionEstablished. */
    public function watch(Connection $connection): void
    {
        if (!$this->config->access && !in_array($connection->getDriverName(), self::DRIVERS, true)) {
            return;
        }
        foreach ([$connection->getRawPdo(), $connection->getRawReadPdo(), self::direct($connection)] as $open) {
            if ($open instanceof PDO) {
                $this->observe($open);
            }
        }
        if (($open = $connection->getRawPdo()) instanceof Closure) {
            $connection->setPdo($this->opening($open, $connection, true));
        }
        if (($open = $connection->getRawReadPdo()) instanceof Closure) {
            $connection->setReadPdo($this->opening($open, $connection, false));
        }
        if (($open = self::direct($connection)) instanceof Closure) {
            $connection->setDirectPdo($this->opening($open, $connection, false));
        }
    }

    /**
     * Before a statement, or before a transaction with $sql null: signals the open connections it can use that this
     * request, job or command did not signal yet. Which of them Laravel picks is not known here.
     */
    public function using(Connection $connection, #[\SensitiveParameter] ?string $sql): void
    {
        if (!$this->usable()) {
            return;
        }
        foreach ([$connection->getRawPdo(), $connection->getRawReadPdo(), self::direct($connection)] as $pdo) {
            if ($pdo instanceof PDO && !isset($this->signaled[$pdo])) {
                // Only a connection opened before Ember, or by the service, has an id still to ask for. The statement
                // that follows then replaces what ours leaves, unless it asks about it.
                $ask = $sql !== null && !$connection->pretending() && !preg_match(self::LAST, $sql);
                $this->signal($pdo, $connection->getDriverName(), $this->server($connection, $pdo), $ask);
            }
        }
    }

    /**
     * The server attributes of a statement's connection: `write`, `read` or `direct`, null when Laravel did not say. Empty
     * when it is not certain.
     *
     * @return array<string,string|int>
     */
    public function attributes(Connection $connection, ?string $type): array
    {
        $write = $connection->getRawPdo();
        $read = $connection->getRawReadPdo();
        $direct = self::direct($connection);
        $pdo = match ($type) {
            'write' => $write,
            'read' => $read ?? $write,
            'direct' => $direct ?? $write,
            default => $read === null && $direct === null ? $write : false,
        };
        return $pdo === false ? [] : $this->server($connection, $pdo);
    }

    private function opening(Closure $open, Connection $connection, bool $write): Closure
    {
        $driver = $connection->getDriverName();
        // The configuration Laravel connects with, which names the replica it picked. The connection's own only names the
        // write server, and after a reconnect maybe another one.
        $config = (new ReflectionFunction($open))->getStaticVariables()['config'] ?? null;
        $new = is_array($config);
        $server = self::parse($new ? $config : ($write ? $connection->getConfig() : []), $driver);
        return function () use ($open, $driver, $server, $new): mixed {
            $pdo = $open();
            try {
                if ($pdo instanceof PDO) {
                    $this->servers[$pdo] = $server;
                    $this->opened($pdo, $driver, $server, $new);
                    $this->observe($pdo);
                }
            } catch (\Throwable) {
                // The service gets its connection regardless.
            }
            return $pdo;
        };
    }

    /** What its statements give and change is of interest in every later request too. */
    private function observe(PDO $pdo): void
    {
        if ($this->config->access) {
            (Client::current() ?? new Client($this->config))->watch($pdo);
        }
    }

    /** No statement ran yet, so this is the time to ask a new connection's id, also for the jobs that use it later. */
    private function opened(PDO $pdo, string $driver, array $server, bool $new): void
    {
        if (!in_array($driver, self::DRIVERS, true)) {
            return;
        }
        if ($this->usable()) {
            $this->signal($pdo, $driver, $server, $new);
        } elseif ($server !== [] && $this->client === null) {
            // Not started: no request uses it yet. A queue worker looks for its first job on it.
            (new Client($this->config))->pdoConnection($pdo, self::address($server, $driver), $new);
        }
    }

    private function signal(PDO $pdo, string $driver, array $server, bool $ask): void
    {
        // One without an id yet is signaled at a later statement.
        if ($server === [] || $this->client->pdoConnection($pdo, self::address($server, $driver), $ask) || $ask) {
            $this->signaled[$pdo] = true;
        }
    }

    /** Whether the request, job or command in progress can signal. Each has a client of its own. */
    private function usable(): bool
    {
        $client = Client::current();
        if ($client !== $this->client) {
            $this->client = $client;
            $this->usable = $client !== null && in_array($client->backend(), ['agent', 'native'], true);
            $this->signaled = new WeakMap();
        }
        return $this->usable;
    }

    /** Laravel 13 can have a third connection, past a PostgreSQL pooler. */
    private static function direct(Connection $connection): PDO|Closure|null
    {
        return method_exists($connection, 'getRawDirectPdo') ? $connection->getRawDirectPdo() : null;
    }

    /** @return array<string,string|int> */
    private function server(Connection $connection, PDO|Closure|null $pdo): array
    {
        if ($pdo instanceof PDO && isset($this->servers[$pdo])) {
            return $this->servers[$pdo];
        }
        // Opened before Ember, by the service or not at all. The connection's configuration names the write server, and
        // `name::read` has its read connection in every place.
        if ($pdo !== $connection->getRawPdo() || ($pdo !== null && !str_ends_with((string) $connection->getNameWithReadWriteType(), '::write')
            && in_array($pdo, [$connection->getRawReadPdo(), self::direct($connection)], true))) {
            return [];
        }
        return self::parse($connection->getConfig(), $connection->getDriverName());
    }

    /** @return array<string,string|int> */
    private static function parse(#[\SensitiveParameter] array $config, string $driver): array
    {
        // Which host of a list Laravel reached is not exposed.
        $host = (array) ($config['host'] ?? []);
        if (count($host) !== 1) {
            return [];
        }
        $host = (string) reset($host);
        $mysql = $driver === 'mysql' || $driver === 'mariadb';
        $socket = $mysql ? (string) ($config['unix_socket'] ?? '') : '';
        if ($mysql && $socket === '' && strcasecmp($host, 'localhost') === 0) {
            // PDO never uses TCP for this name.
            $socket = ini_get('pdo_mysql.default_socket') ?: '/tmp/mysql.sock';
        }
        if ($socket !== '') {
            return ['server.address' => $socket];
        }
        if ($host === '') {
            return [];
        }
        $port = (int) ($config['connect_via_port'] ?? $config['port'] ?? 0);
        return ['server.address' => trim($host, '[]')] + ($port > 0 ? ['server.port' => $port] : []);
    }

    /** As a signal names it (the Ember contract, "Server addresses"). */
    private static function address(array $server, string $driver): string
    {
        $host = $server['server.address'];
        $port = $server['server.port'] ?? ($driver === 'pgsql' ? 5432 : 3306);
        if ($host[0] === '/') {
            return 'unix:' . ($driver === 'pgsql' ? rtrim($host, '/') . "/.s.PGSQL.$port" : $host);
        }
        return (str_contains($host, ':') ? "[$host]" : $host) . ":$port";
    }
}
