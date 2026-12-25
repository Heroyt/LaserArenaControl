---
name: lsr-roadrunner-runtime
description: Use for LSR RoadRunner installation, DI and .rr.yaml coordination, worker entrypoints, HTTP/jobs modes, RPC/queue configuration, long-running state isolation, supervision including optional Inertia SSR Node processes, and runtime verification.
---

# LSR RoadRunner Runtime

Use `lsr-async-jobs` for task payload/dispatcher implementation.

## Read Both Configuration Layers

RoadRunner behavior is split across:

- application DI: `vendor/lsr/roadrunner/src/DI/RoadrunnerExtension.php` plus app NEON;
- runtime config: `.rr.yaml`;
- PHP worker entrypoint passed to `server.command`;
- installed RoadRunner binary/plugin versions.

Read all four. A queue/RPC/worker name must agree across layers.

## DI Configuration

Current extension options include:

```neon
extensions:
	roadrunner: Lsr\Roadrunner\DI\RoadrunnerExtension

roadrunner:
	rpc:
		host: tcp://localhost
		port: 6001
	jobs:
		queue: tasks
		serializer: @roadrunner.tasks.serializer
	workers:
		http: @roadrunner.worker.http
		jobs: @roadrunner.worker.jobs
	memoryGuard: 0.8   # fraction of memory_limit; null/false disables
	reset:
		builtin: true
		stopOnFailure: true
```

Read the installed schema and generated service names before copying this shape. The default worker map keys follow RoadRunner environment modes.

### Worker Loggers

Compatible worker logger configuration is available since **`lsr/roadrunner` 0.1.16**. Check the installed version, `RoadrunnerExtension` and worker classes; older published workers construct private loggers and cannot consume these settings.

```neon
# Add to existing RoadRunner configuration.
roadrunner:
    logger: @logging.loggers.app
    loggers:
        http: @logging.loggers.app
        jobs: @logging.loggers.imports
```

Each purpose-specific reference overrides the common logger; absent overrides retain `LOG_DIR` destinations `worker` and `worker-jobs`. Services `<extension>.logger.http` and `<extension>.logger.jobs` are non-autowired globally; there is no common `<extension>.logger` service. Select an LSR named logger from [lsr-logging](../lsr-logging/SKILL.md) or any `Psr\Log\LoggerInterface` implementation. The built-in error paths use standard error/debug calls, not an implementation-specific `exception()` method, while preserving existing record order/content.

Both built-in workers expose `setLogger(Psr\Log\LoggerInterface): static`; constructor signatures remain unchanged. The extension applies the setter after worker service overrides to built-ins and their subclasses, including separately named selected workers. Unrelated custom `Worker` implementations do not receive this setter. For standalone workers, call `setLogger()` explicitly. Preserve existing Tracy/stderr reporting and error/nack semantics. A selected logger does not automatically replace those separate reporting paths, and logging exceptions must not be silently swallowed by a new wrapper. Native lazy defaults require Nette DI `^3.2.4`.

## Worker Entrypoint

The application owns a small entrypoint:

```php
require __DIR__ . '/include/load.php';

$app = App::getInstance();
$server = $app::getService('roadrunner.server');
assert($server instanceof Lsr\Roadrunner\Server);
$server->run();
```

`Server::run()` reads RoadRunner environment globals, selects the configured worker by mode, and fails when the mode is unmapped. Keep bootstrap identical to the application's other entrypoints through container/DB initialization; do not maintain a second partial bootstrap for RoadRunner.

## `.rr.yaml`

At minimum coordinate:

- `server.command` with the PHP worker entrypoint;
- `rpc.listen` with the DI RPC host/port;
- `http` address/pool/headers/timeouts with application behavior;
- `jobs.consume` and pipeline names with the DI job queue;
- worker counts, max jobs, memory, execution TTL, and graceful shutdown with deployment capacity;
- logging/metrics with operational requirements.

Use syntax supported by the installed RoadRunner version. Do not copy an old `.rr.yaml` wholesale.

A memory queue is process-local and loses queued work on restart. Choose a durable driver when job durability is a requirement.

## HTTP Worker Lifecycle

Current `HttpWorker`:

1. waits for a PSR-7 request;
2. converts it through the configured `RequestFactoryInterface`;
3. clears `ModelRepository` instances;
4. installs the request on `App`;
5. initializes/uses the session;
6. runs the application and emits response/session cookies;
7. closes the session and updates translations in `finally`.

Application services remain alive between requests. Therefore:

- no mutable request/auth/tenant/locale state in singleton/static application modules;
- close files, DB cursors, sessions, and temporary resources deterministically;
- avoid unbounded in-memory caches;
- reset custom request-scoped registries explicitly: implement `Lsr\Roadrunner\Lifecycle\ResettableInterface` or tag the service `roadrunner.reset` (tag value = method name, default `reset`); see [Per-Iteration Reset and Memory Guard](#per-iteration-reset-and-memory-guard);
- test sequential requests with different identities and locales.

Database connections can outlive the server's idle timeout even when `isConnected()` is true. For `lsr/db` 0.3.15+, see [the database skill's reconnect contract](../lsr-db/SKILL.md#idle-mysql-connections-in-long-running-processes): `autoReconnect` is an explicit per-connection opt-in, not a RoadRunner setting or lifecycle hook. It checks before package-managed SQL, never replays failed statements, and cannot resume a lost transaction or restore session state. Apply the same policy to jobs workers; queue retries remain a separate idempotency decision.

For optional `lsr/text-catalog` consumers, use [lsr-text-catalog](../lsr-text-catalog/SKILL.md) for catalog and adapter lifetimes. Compile before deployment and reset/restart services when replacing the memoized source definition; request lookup must not rebuild artifacts. `TextTranslator` does not isolate native gettext's process-global locale/domain state: coordinate application locale reset and sanitizer lifetimes for each request/job, and isolate workers if that state cannot be reset safely. The worker's translation-finalization hook is not a text-catalog compiler.

## Per-Iteration Reset and Memory Guard

Both workers (`roadrunner >=0.1.20`) run `WorkerLifecycleHookInterface::afterIteration()` first and then an `IterationGuard`, after the response was sent / the task acknowledged:

- services implementing `Lsr\Roadrunner\Lifecycle\ResettableInterface` (found by type at compile time) and services tagged `roadrunner.reset` (value = method, `true` = `reset`; a tag method beats the interface; an unknown method fails compilation) are reset — only if the container already created them, so unused services are not instantiated;
- built-in resets (`reset.builtin`, default `true`): `Lsr\Caching\Cache` debug statistics and the ORM identity map. Caches, routes and model configuration persist; `lsr/db` has no reset (use `autoReconnect`);
- a throwing reset is logged (`error`), the other resets still run and the sent response is unaffected, then the worker exits its loop (`warning`) so RoadRunner replaces it; `reset.stopOnFailure: false` only logs;
- memory guard: `memoryGuard` (default `0.8`, `null`/`false` disables, off when `memory_limit` is `-1`) stops the worker with a `warning` once `memory_get_usage(true)` exceeds that fraction of `memory_limit`.

Neither replaces `pool.max_jobs`, `pool.supervisor.max_worker_memory` (MB, RSS), `exec_ttl` and `ttl` in `.rr.yaml`; set them as second safety nets and keep the guard below them. Hand-built workers call `setIterationGuard(new IterationGuard(new ServiceResetter($container, [$name => 'reset']), new MemoryGuard(0.8)))`.

## Jobs Worker Lifecycle

Current `JobsWorker` clears ORM instances, resolves a DI dispatcher by task name, deserializes payload, invokes it, and acknowledges unless already completed. Exceptions are nacked/logged. Queue acceptance is not processing success.

Keep HTTP and jobs worker services safe for their respective modes. Do not inject request-bound state into job dispatchers.

## Error Handling and Supervision

- Map HTTP 403/404/405/500 handlers through DI according to the installed extension.
- Keep production error responses free of traces/secrets.
- Send unexpected failures to observable logs/metrics and preserve worker failure semantics.
- Bound worker lifetime/memory as a safety net, not a substitute for leak-free code.
- Configure scheduler or other long-lived services under supervision separately; do not run one scheduler per HTTP worker.

## Optional Inertia SSR Node Process

Use `lsr-inertia-backend` for PHP configuration/fallback and `lsr-vue-inertia` for the renderer bundle and hydration. SSR is opt-in; `lsr/inertia` does not manage Node, and a Node renderer is not a RoadRunner PHP worker mode.

Support either application-owned private topology:

- **Same container:** supervise one app-specific Node renderer alongside RoadRunner, using the installed RoadRunner Service plugin or the application's existing supervisor. Confirm the binary includes the plugin and read its version's config schema before adding a `service` block. Bind Node to loopback and set PHP's endpoint to `http://127.0.0.1:13714/render`. Do not spawn one renderer per PHP worker or per request.
- **Separate container:** run the matching app SSR bundle in a dedicated Node container, reachable from PHP by private service DNS (for example `http://ssr:13714/render`). Bind to the container network as needed, but publish no host port or public reverse-proxy route. Do not share one app's bundle as a generic renderer for other independently deployed applications.

Both topologies require:

- client/server bundles from the same app revision and root/page/layout contracts;
- explicit start/restart policy, finite shutdown grace, logs, memory/CPU limits, and ownership of child termination;
- finite PHP connect/total deadlines on a dedicated PSR-18 client;
- readiness that distinguishes a live Node process from a renderer capable of rendering a real page;
- default PHP CSR fallback on renderer outage; use strict mode when verifying that SSR actually works;
- isolation of request/auth/locale/store data in both long-lived PHP and Node processes.

When the renderer uses `lsr-text-catalog`, create/install a catalog for each Vue app/SSR request, not a shared gettext singleton. Pass the backend-selected locale, match the sanitizer's output policy between SSR and hydration, and release request-owned sanitizer/DOM resources after rendering. See [lsr-text-catalog](../lsr-text-catalog/SKILL.md) for the instance lifecycle; package installation does not supply locale selection or process isolation.

Inspect the installed renderer's endpoints: management routes such as `/shutdown` must never be exposed publicly. Treat rendered head/body as trusted application HTML, not sanitized output from an arbitrary HTTP service. Keep browser session credentials out of renderer transport.

Deploy each consuming application independently. Package publication does not build its SSR bundle, migrate its template or update its `.rr.yaml`/Docker services.

## Verification

1. Validate `.rr.yaml` with the installed RoadRunner binary.
2. Start the actual worker and issue HTTP requests through RoadRunner.
3. Test 2xx, 403, 404, 405, and 500 behavior.
4. Send sequential requests with different session/auth/locale and inspect isolation.
5. Push and process a real job through the configured pipeline.
6. Restart workers and verify durability expectations.
7. Observe logs, metrics, timeouts, memory limits, and graceful shutdown.
8. Run application static analysis/tests for touched runtime modules.
9. If DB reconnect is enabled, expire or kill an idle connection between work items in a disposable environment, then verify recovery on the next package query. Also verify that connection loss during SQL or a transaction fails without automatic replay.
10. For Inertia SSR, exercise a real rendered page, Node stop/restart, deadline/fallback behavior and sequential identity/locale isolation. Verify browser hydration and fallback mounting; a healthy PHP worker is not proof of healthy SSR.
