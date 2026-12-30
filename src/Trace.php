<?php

declare(strict_types=1);

namespace Ember\Laravel;

use Ember\Span;
use Ember\Sql;
use Ember\Tracer;
use Illuminate\Database\Connection;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Http\Client\Request;
use Psr\Http\Message\RequestInterface;
use WeakMap;

/**
 * One invocation. Retain SQL templates, never the source SQL, bindings, HTTP bodies, URLs or job arguments.
 */
final class Trace
{
    private int $remaining = 511; // 512 with the root: a loop must not flood the sender.
    private ?Span $handler = null;
    /** @var WeakMap<RequestInterface,Span> */
    private WeakMap $pending;
    /** @var list<?Span> */
    private array $publishing = [];
    /** @var array{array<string,string>,array<string,string|int>,int}|null a statement still awaiting its outcome */
    private ?array $query = null;

    public function __construct(private Tracer $tracer, private Span $root, private Connections $connections)
    {
        $this->pending = new WeakMap();
    }

    public function route(string $action): void
    {
        $this->handler = $this->child($action, Span::KIND_INTERNAL);
    }

    public function endHandler(bool $error): void
    {
        $this->failQuery();
        self::finish($this->handler, $error);
        $this->handler = null;
    }

    /** Laravel has no event for a failed statement: one that starts and never executes failed. */
    public function querying(string $sql, Connection $connection): void
    {
        $this->failQuery();
        if ($this->remaining > 64) {
            $this->query = [self::statement($sql, $connection->getDriverName()), $this->database($connection, null), Tracer::now()];
        }
    }

    public function query(QueryExecuted $event): void
    {
        $pending = $this->query;
        $this->query = null;
        if ($this->remaining <= 64) {
            return;
        }
        $end = Tracer::now();
        $start = $end - (int) (max(0, $event->time ?? 0) * 1_000_000);
        // Only the completion event can tell us which of its connections Laravel used.
        $attributes = $pending[0] ?? self::statement($event->sql, $event->connection->getDriverName());
        $this->child('db.query', Span::KIND_CLIENT,
            $attributes + $this->database($event->connection, $event->readWriteType ?? null), $start)?->end($end);
    }

    public function sending(Request $request): void
    {
        $method = strtoupper($request->method());
        if (!in_array($method, ['GET', 'HEAD', 'POST', 'PUT', 'DELETE', 'PATCH', 'OPTIONS', 'TRACE', 'CONNECT'], true)) {
            $method = '_OTHER';
        }
        $uri = $request->toPsrRequest()->getUri();
        $attributes = ['http.request.method' => $method, 'url.scheme' => $uri->getScheme(),
            'server.address' => trim($uri->getHost(), '[]')];
        if ($uri->getPort() !== null) {
            $attributes['server.port'] = $uri->getPort();
        }
        if ($span = $this->child('http.client', Span::KIND_CLIENT, $attributes)) {
            $this->pending[$request->toPsrRequest()] = $span;
        }
    }

    public function received(Request $request, bool $error): void
    {
        // Laravel wraps the PSR request again when a connection fails.
        $key = $request->toPsrRequest();
        if (isset($this->pending[$key])) {
            $span = $this->pending[$key];
            unset($this->pending[$key]);
            self::finish($span, $error);
        }
    }

    public function queueing(): void
    {
        $this->publishing[] = $this->child('queue.publish', Span::KIND_PRODUCER);
    }

    public function queued(): void
    {
        self::finish(array_pop($this->publishing), false);
    }

    /** The response is ready. Spans of a streamed body or of work after the response can still follow. */
    public function end(bool $error): void
    {
        $this->endHandler($error);
        self::finish($this->root, $error);
    }

    public function close(bool $error): void
    {
        $this->end($error);
        foreach ($this->pending as $span) {
            self::finish($span, $error);
        }
        foreach ($this->publishing as $span) {
            self::finish($span, true);
        }
    }

    private static function finish(?Span $span, bool $error): void
    {
        if ($error) {
            $span?->setStatus(Span::STATUS_ERROR);
        }
        $span?->end();
    }

    /** @param array<string,string|int> $attributes */
    private function child(string $name, int $kind, array $attributes = [], ?int $start = null): ?Span
    {
        // A query loop must not hide the HTTP calls and dispatches that follow it.
        if ($this->remaining <= ($name === 'db.query' ? 64 : 0)) {
            return null;
        }
        $this->remaining--;
        return $this->tracer->startSpan($name, $kind, $attributes, $this->handler ?? $this->root, $start);
    }

    private function failQuery(): void
    {
        if ($this->query !== null) {
            [$statement, $server, $start] = $this->query;
            $this->query = null;
            // When it failed is unknown: claim no duration.
            $this->child('db.query', Span::KIND_CLIENT, $statement + $server, $start)?->setStatus(Span::STATUS_ERROR)->end($start);
        }
    }

    /** @return array<string,string|int> */
    private static function statement(#[\SensitiveParameter] string $sql, string $driver): array
    {
        if ($driver === 'mysql' || $driver === 'mariadb') {
            return Sql::attributes($sql, $driver);
        }
        // SQLite also accepts double-quoted strings. Don't interpret those as PostgreSQL identifiers.
        if ($driver === 'pgsql' || ($driver === 'sqlite' && strlen($sql) <= 8192 && !strpbrk($sql, '"`['))) {
            return Sql::attributes($sql, 'postgresql');
        }
        return preg_match('/^[\s(]*(SELECT|INSERT|UPDATE|DELETE|REPLACE|MERGE|CREATE|ALTER|DROP|WITH|TRUNCATE)\b/i',
            substr($sql, 0, 64), $m) ? ['db.operation.name' => strtoupper($m[1])] : [];
    }

    /** @return array<string,string|int> */
    private function database(Connection $connection, ?string $type): array
    {
        $config = $connection->getConfig();
        $driver = $connection->getDriverName();
        $attributes = ['db.system.name' => match ($driver) {
            'pgsql' => 'postgresql',
            'sqlsrv' => 'microsoft.sql_server',
            default => $driver,
        }];
        if ($driver === 'sqlite') {
            return $attributes;
        }
        $database = (string) ($config['connect_via_database'] ?? $config['database'] ?? '');
        if ($database !== '') {
            $attributes['db.namespace'] = $database;
        }
        return $attributes + $this->connections->attributes($connection, $type);
    }
}
