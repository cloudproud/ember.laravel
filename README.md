# Ember for Laravel

Laravel 12 and 13 on PHP 8.2+ (subject to Laravel's own minimum). The provider adds route templates, optional
principal IDs and spans to the Ember PHP SDK. It does not replace the PHP extension or database sensors.

## Install

From your Laravel project, register both public Git repositories. Composer only reads repository settings
from the root project. You need Git and Composer, but no GitHub account or SSH key.

```sh
composer config repositories.ember git https://github.com/cloudproud/ember.php.git
composer config repositories.ember.laravel git https://github.com/cloudproud/ember.laravel.git
composer require cloudproud/ember.laravel:0.11.0
```

Composer installs the [Ember PHP SDK](https://github.com/cloudproud/ember.php) as a dependency.
Laravel discovers `Ember\Laravel\EmberServiceProvider`
automatically. Register it manually in `bootstrap/providers.php` only if you disabled discovery. Optionally
publish `config/ember.php` with `php artisan vendor:publish --tag=ember-config`. Rebuild cached configuration
after changes and restart long-lived workers. Capture is off until `EMBER_ENABLED=true`.

## Pure PHP

For low traffic, use 64-bit PHP with sodium and a private local queue. The worker also needs curl, OpenSSL,
ctype and mbstring; on PHP 8.2–8.4 run `composer require 'phpseclib/phpseclib:^3.0.49'`. In `.env`:

```dotenv
EMBER_ENABLED=true
EMBER_DRIVER=php
EMBER_QUEUE_PATH=/var/lib/ember/shop
EMBER_NODE=shop
```

Use a new empty directory owned by the account running PHP and the scheduler, outside the web root and backups.
Place a service-scoped enrollment connection key outside the web root, accessible to the worker. Set its path
only in the worker environment, never in Laravel's `.env`, a command argument or cached configuration:

```sh
mkdir -m 700 /var/lib/ember/shop
export EMBER_WORKER_KEY_FILE=/etc/ember/shop.key
php artisan ember:install
php artisan ember:status
php artisan ember:drain
```

`ember:install` prepares the local queue offline; it does not overwrite another identity. Run `ember:drain` every
minute with that worker environment, **or** set `EMBER_SCHEDULE_DRAIN=true` and pass the environment to Laravel's
existing scheduler. Use a dedicated scheduler account/environment if other scheduled commands are not trusted.
One invocation attempts one batch. `ember:status` reports the CLI configuration and last known acknowledgement,
not web-process health. Send a request to a matched route, drain, then check receipt on the service node.
The PHP SDK's queue limits apply: 256 submissions, 15-minute expiry on drain, no retry of consumed losses.

To send to a different edge API than the one in the connection key, set `EMBER_API_URL` (config key `api_url`),
e.g. `EMBER_API_URL=https://edge.example.com`, for the PHP worker and the native sender. It follows the key URL's
rules (http or https, loopback-only plain HTTP); an invalid value stops the worker or sender from starting. Empty
uses the key's URL. With `EMBER_DRIVER=ini` a non-empty `api_url` replaces the `ember.api_url` ini setting.

## Redact values

Values you name are replaced by `[redacted]` before anything is hashed, sealed or sent. Names, counts and sizes stay.

| | `.env` | `config/ember.php` |
|---|---|---|
| rules | `EMBER_REDACT` | `redact` |
| identity key | `EMBER_IDENTITY_KEY_FILE` | `identity_key_file` |

```dotenv
EMBER_REDACT="query.*, !query.limit, header.referer, body.**.email"
EMBER_IDENTITY_KEY_FILE=/etc/ember/identity.key
```

Rules name values by path. `!` keeps what a rule matches and the last matching rule wins.

**Without any rule**, values under secret names such as `password`, `_token`, `credential`, `api_key` or `signature`
stay out of the sealed evidence, and so does everything in a field of that name. So do secrets the SDK recognizes
inside other values: passwords in URLs and connection strings, `token=…` in a URL or query, and secret fields of JSON
in a string. Add rules for what has no telling name:

| Secret | Rule |
|---|---|
| a token in the path, as in `/reset-password/{token}` | `path.uri` |
| a field with a general name, only where it is secret | `body.payment.value`, `body.**.pin.value` |
| free text that can quote a secret | `body.message` |

A field called `value` is ordinary data, so Ember keeps it unless a rule or a secret name around it says otherwise:
`{"token": {"value": "…"}}` needs no rule. Rules apply before Ember learns, so it no longer sees changes in what they
hide. `path.uri` hides every requested path; the route template stays.

The identity key is a file with 32 to 1,024 bytes of secret text; principals, client addresses and actors then leave
as keyed hashes only you can recompute, and so do the hashes of [who may do what](#who-may-do-what). The [PHP SDK](https://github.com/cloudproud/ember.php#redact-values)
describes the rules and the hashes in full.

They apply to `EMBER_DRIVER=php`, where `ember:drain` needs them in its environment and access to the key file,
and to `EMBER_DRIVER=native`, which needs the native library of SDK 0.10.0 or later. With `EMBER_DRIVER=ini` they
replace the ini settings `ember.redact` and `ember.identity_key_file`. The host agent and `ember.so` ignore
them: set the rules in the agent. `ember:status` shows which settings are present and warns when they are ignored.
Invalid settings stop delivery, not your application: `ember:drain` reports the `reason` `redaction`.

## Existing installations and other drivers

- `EMBER_DRIVER=ini` (default): use the PHP SDK's `php.ini` settings. An existing auto-prepended SDK client is
  reused. With `ember.so`, the extension owns HTTP capture and delivery; use the matching extension build for
  route-aware HTTP operations. The provider cannot disable native capture. Keep operator-managed early capture
  for requests that never bootstrap Laravel.
- `EMBER_DRIVER=agent`: point `EMBER_SOCKET` at the local datagram socket (default `/run/ember/ember.sock`).
- `EMBER_DRIVER=native`: set `EMBER_KEY_FILE`, `EMBER_NODE` and optionally `EMBER_NATIVE_LIBRARY`. Requires the
  matching standalone library and FFI. Unlike the PHP worker, the native sender needs access to its key in the
  service process. Incomplete explicit driver settings disable capture rather than selecting another transport.

## What gets captured

The HTTP operation uses the wire method and declared route, e.g. `POST /orders/{order}/refund`. Optional parameters
use `{name}` and other characters outside `A-Za-z0-9_./{}:*$[]-` become `_`. The requested path remains a field. Router misses with a 404 or 405 are not learned and go by the path the client asked for, so a scan shows as the paths it
tries. A 404 from `Route::fallback()` is such a miss too. Any other matched
route returning 404 is ordinary traffic. This follows Ember's operation standard 1.0 with full capture. Invalid templates and requests outside routing retain PHP script mapping.
Each request names its signed-in user: the last authenticated identifier from Laravel's login and authentication events,
or the user a token or custom guard already resolved. This never overrides the operator's actor strategy, and no guard is
resolved on behalf of Ember. Set `EMBER_PRINCIPAL=false` to leave it out. If you published `config/ember.php` before 0.10.0,
it is off until you change the default of `principal` there.

Each request also says what the client's software shows of itself, so Ember finds a scanner that changes its address:
its user agent, the order of its header names where the web server tells it, and pairs of your own, such as
`ember_set_fingerprint('app.version', '1.2')`. If a proxy in front of Laravel passes the JA4 digest of the client's TLS
handshake, name the header in `EMBER_JA4_HEADER` and the proxy in `EMBER_TRUSTED_PROXIES`; with `EMBER_DRIVER=ini`, set
`ember.ja4_header` and `ember.trusted_proxies`. The rules `fingerprint` and `header.user-agent` in `EMBER_REDACT` send none
of it. The [PHP SDK](https://github.com/cloudproud/ember.php#client-fingerprint) describes the pairs. Octane does not tell
the order of headers, so it is left out there. An event also holds how long the request took.

**When you update from a version before 0.7.0**, router misses appear under their path instead of `/index.php`. Update
the web processes and the environment that runs `ember:drain` together: an older `ember:drain` drops the new requests.

By default a matched route produces a server span with route-action, query, queue-publish and Laravel HTTP client
spans, including failed ones and those of a streamed response or work after the response. Query spans carry the
driver, recognized verb, server address and database name. For PostgreSQL, MySQL, MariaDB and simple SQLite queries
up to 8 KiB, look for `db.query.template` in an investigation. It keeps identifiers but replaces literals with `?`.
Bindings never enter the span. Add `span.db.query.template` to your redaction rules to hide names too.
Laravel's query event doesn't report row counts. A statement sent to one of several hosts has no address. Outgoing requests carry method, scheme, host and port, not path, query or
body. A request, job or command records at most 512 spans, 64 of them kept free of queries. Use
`EMBER_TRACES=false` when another integration already produces spans. Supply the active Ember client to the PHP
SDK's OpenTelemetry exporter and flush before the scope ends.

Sequential Octane requests, queue jobs (including Horizon) and Artisan commands use the Composer SDK **without
`ember.so` in the worker process**. PHP extension requests cannot be subdivided. Use one operation at a time
per process; concurrent coroutines are not supported. Octane uses buffered response size, or Content-Length
when available for streams. Nested synchronous work stays in its caller's scope. Worker loops, the scheduler and
Ember commands are not command spans. Ember learns each job and command as an activity of its own, with its queries,
HTTP calls and dispatches: `App.Jobs.SendInvoice` for a job class, `artisan:migrate` for a command. A queued
listener, mailable, notification or broadcast goes by its own class; queued closures share
`Illuminate.Queue.CallQueuedClosure`. A job run synchronously in a request belongs to the request. Closures the
scheduler calls in its own process are not recorded. Job payloads, exception messages and command arguments are not span attributes.

## Database connections

With Ember's sensor in PostgreSQL, MySQL or MariaDB, each statement joins the request, job or command that ran it. You do not
have to do anything: when Laravel opens a connection, and at the first statement of each later request or job that uses it, the
SDK tells Ember the number the server gave the connection. This covers separate read and write connections, reconnects,
persistent connections, Octane and queue workers. It needs `EMBER_DRIVER=agent` or `native`, or `ini` with one of those; the
PHP queue and `ember.so` do not signal PDO connections. The address in Laravel's configuration must be one your database
sensor answers on.

- **MariaDB and MySQL run one more statement per connection**, `SELECT CONNECTION_ID()`, right after Laravel connects. PHP
  has no other way to learn the number. PostgreSQL needs none. A connection you opened yourself is asked before a statement
  that Laravel runs, never before one that asks about the previous statement, such as `SELECT FOUND_ROWS()`.
- **Not signaled**: a `host` list, because Laravel does not tell which one it reached, `DB::connection('name::read')`, and
  statements you run on `DB::getPdo()` in a later request before Laravel runs one of its own. A pooler such as PgBouncer has
  numbers of its own, so statements behind it do not join.
- **With `EMBER_TRACES=false`** requests are still signaled. Jobs and commands are not: Ember then records nothing else of
  them, and shows their statements as the service's, without a job.

**Several requests or jobs on one connection.** A queue worker, Octane and persistent connections use one connection again
and again. Ember gives a statement to the last request or job that signaled the connection before the statement ran. When one
ends, the SDK signals that its open connections belong to none, so what a worker asks between two jobs has no job. With
persistent connections, what Laravel sets as it connects (`search_path`, `names`) runs before the request can signal, and
has no request either.

Keep the clocks of the service and the database in sync. When they differ, statements of requests or jobs that follow each
other directly can appear with the wrong one. A statement more than 15 minutes after a job's first one may not join. This
needs an Ember runtime later than v0.8.0 in the native library or host agent. With an older one, the statements of quick
successive jobs appear with a later job.

## Who may do what

Ember finds requests in which somebody reads or changes a record that is not theirs to touch. For that the SDK compares which
records your application looked for, got or changed in a request with who asked. You do not have to do anything: it is on when Ember is.

A role, a team or a company may be in the user's own row or in tables of their own, as `spatie/laravel-permission` and a
`belongsToMany` keep them. What your application looks up there by the user's `id`, Ember learns as something of that user, and it
counts in their later requests too. So a page that forgot its check, and therefore never asks for the role, is compared as well.

**What the SDK reads** in each HTTP request with a signed-in user:

- the user's row as it was when they were authenticated, also when the request changes it later;
- each SQL statement with its bindings, how many rows it gave or changed, and the first 12 rows as Laravel fetches them. The
  SDK runs no query and fetches no row of its own. At most 64 statements and 64 KiB count per request, and at most 48 of the
  statements are reads, so that later changes still fit;
- each answer of `Gate`, policies included: the ability, whether it was allowed, and the table of the model it was about.

Statements about Laravel's own tables are skipped: sessions, cache and its locks, jobs, batches, failed jobs and migrations, as
your configuration names them. Requests without a user, jobs and commands send none of this.

**What stays on the host**: every value. The SDK passes them to the local agent, native library or, encrypted, PHP queue, where
they are read and thrown away. The sealed event does not have them either. Values of columns with a
[secret name](#redact-values), long texts and amounts never leave your PHP process. A secret in a binding has no column name
there, and does go to the agent on this host.

**What leaves the host**: names of tables, columns and abilities, how many records, what a lookup by the user's `id` asked for that
found nothing, the form of a value (such as a number, a word or a UUID), which columns match which columns of the user, and keyed hashes:

- the same for everybody: of record IDs, of single words such as `draft` or the class of a model, of the numbers -9 to 9 and of the
  user's own words, numbers and keys;
- of every number above 0 and every key together with the user's `id`. By it Ember sees that this user meets the same thing again,
  such as the company they work for. For another user that thing has another hash.

You decide what is left out:

- **Leave out a column**: `EMBER_REDACT=access.patients.diagnosis`, or `access.who.email` for a column of the user. Use the
  table's full name, with its prefix. Of a record Ember then only sees whether there is a value, of the user nothing, and of a
  lookup only that it asked for one. With the host agent, set the rule there.
- **Switch it off**: `EMBER_ACCESS=false`. It is off too with `EMBER_PRINCIPAL=false`, or when the `config/ember.php` you
  published has `principal` off.
- **Not observed**: persistent connections (`PDO::ATTR_PERSISTENT`), because PHP allows no statement class on them;
  connections with a `PDO::ATTR_STATEMENT_CLASS` of your own; `DB::unprepared()`; rows with two columns of the same name, as a
  join with `select *` gives; and any service with `ember.so`. Statements that failed do not count.

For a user object that is no Eloquent model, Ember knows the identifier only. Call `ember_set_person($row)` with the row to say
more. This needs an Ember runtime with access support in the agent, library or `ember:drain`; an older one ignores it. Roles, teams
and companies in tables of their own need v0.11.0. With `ember:drain`, update the SDK after the platform: one with a runtime before
v0.11.0 refuses what this version sends.

## Development

Use GNU Make, Composer, Git, curl, jq, protoc, and PHP CLI and CGI of the same version with curl, mbstring, XML,
sodium and PDO SQLite:

```sh
make lint test                             # the newest Laravel this PHP supports
make test-all                              # Laravel 12 and, on PHP 8.3 or later, 13
make test PHP_SDK_DIR=/path/to/ember.php   # with an unpublished PHP SDK
```

The database connections and access are tested against servers you name, and skipped without. They need PDO for PostgreSQL and MySQL:

```sh
export EMBER_TEST_PGSQL=pgsql://postgres:secret@localhost:5432/postgres
export EMBER_TEST_MYSQL=mysql://root:secret@127.0.0.1:3306/test
```

The tests install the package in a fresh application. They decode its spans with the
[Ember runtime](https://github.com/cloudproud/ember.runtime/releases) protos pinned by `runtime.version` and
`runtime.sha256`; update them with `make runtime-update VERSION=vX.Y.Z`, which needs Cosign.

Pull requests test the newest Laravel. Pushes to `main` and version tags test both. Pushing a `vX.Y.Z` tag creates
the GitHub release once the tests pass.
