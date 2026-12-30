<?php

declare(strict_types=1);

namespace Ember\Laravel;

use Illuminate\Contracts\Config\Repository;
use Illuminate\Database\Eloquent\Attributes\Table;
use Illuminate\Database\Eloquent\Model;
use ReflectionClass;

/** The tables behind Laravel's names for them, as statements name them: with the connection's prefix. */
final class Tables
{
    /** @var array<class-string,string> */
    private static array $models = [];

    /**
     * Those Laravel keeps for itself: what they hold is nobody's record.
     *
     * @return list<string>
     */
    public static function framework(Repository $config): array
    {
        $tables = [];
        $add = static function (mixed $table, mixed $connection) use ($config, &$tables): void {
            if (is_string($table) && $table !== '') {
                $tables[] = self::prefix($config, $connection) . $table;
            }
        };
        if ($config->get('session.driver') === 'database') {
            $add($config->get('session.table'), $config->get('session.connection'));
        }
        foreach ((array) $config->get('cache.stores') as $store) {
            if (($store['driver'] ?? '') === 'database') {
                $add($store['table'] ?? 'cache', $store['connection'] ?? null);
                $add($store['lock_table'] ?? 'cache_locks', $store['lock_connection'] ?? $store['connection'] ?? null);
            }
        }
        foreach ((array) $config->get('queue.connections') as $queue) {
            if (($queue['driver'] ?? '') === 'database') {
                $add($queue['table'] ?? 'jobs', $queue['connection'] ?? null);
            }
        }
        if (in_array($config->get('queue.failed.driver'), ['database', 'database-uuids'], true)) {
            $add($config->get('queue.failed.table'), $config->get('queue.failed.database'));
        }
        $add($config->get('queue.batching.table'), $config->get('queue.batching.database'));
        $migrations = $config->get('database.migrations');
        $add(is_array($migrations) ? $migrations['table'] ?? null : $migrations, null);
        return array_values(array_unique($tables));
    }

    /** Of a gate's first argument, a model or the class of one; '' for anything else. */
    public static function of(mixed $record): string
    {
        if ($record instanceof Model) {
            return self::prefix(config(), $record->getConnectionName()) . $record->getTable();
        }
        if (!is_string($record) || !is_subclass_of($record, Model::class)) {
            return '';
        }
        return self::$models[$record] ??= self::ofClass($record);
    }

    /** @param class-string<Model> $class */
    private static function ofClass(string $class): string
    {
        $reflection = new ReflectionClass($class);
        // Without its constructor, which would boot the model before the service does.
        $model = $reflection->newInstanceWithoutConstructor();
        $table = null;
        if ($reflection->getProperty('table')->getValue($model) === null) {
            // From Laravel 13 an attribute can name it, also a parent's.
            for ($of = $reflection; $of && $table === null; $of = $of->getParentClass()) {
                $table = ($of->getAttributes(Table::class)[0] ?? null)?->newInstance()->name;
            }
        }
        return self::prefix(config(), $model->getConnectionName()) . ($table ?? $model->getTable());
    }

    private static function prefix(Repository $config, mixed $connection): string
    {
        $connection = $connection instanceof \UnitEnum ? ($connection->value ?? $connection->name) : $connection;
        $connection = is_string($connection) && $connection !== '' ? $connection : $config->get('database.default');
        return (string) $config->get("database.connections.$connection.prefix");
    }
}
