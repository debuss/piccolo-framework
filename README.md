# Piccolo Framework

The framework of the [Piccolo skeleton](https://github.com/debuss/piccolo): a PSR-15 application built on Laminas
Stratigility and Mezzio components (without `mezzio/mezzio`), with
[a scoped container](https://github.com/debuss/piccolo-container), attribute-based routing, and support for the
FrankenPHP worker mode.

```bash
composer create-project debuss-a/piccolo my-app   # the skeleton, which requires this package
```

## What it provides

| Namespace | Content |
|---|---|
| `Piccolo\Kernel` | Boots the application: paths, configuration, environment, PHP settings, container |
| `Piccolo\Application` | The PSR-15 application: middleware pipeline, routes (`loadRoutes()` for the routes of the handler attributes), one container scope per request |
| `Piccolo\Runtime` | `SapiRunner` (PHP-FPM, built-in server, ...) and `FrankenPhpWorkerRunner`, chosen automatically |
| `Piccolo\ServiceProvider` | HTTP factories (Nyholm PSR-7), logger (Monolog), router (FastRoute), error handler, Problem Details, CORS, templates (Plates) |
| `Piccolo\Middleware` | `RequestIdMiddleware`, `SecurityHeadersMiddleware`, `HttpCacheMiddleware`, `ApiAcceptHeaderMiddleware`, `LazyLoadingMiddleware` |
| `Piccolo\Http` | `Handler` (base class of the request handlers: `html()`, `text()`, `xml()` (a string, `DOMDocument`, `Dom\XMLDocument` or `SimpleXMLElement`), `json()`, `redirect()`, `empty()`, and `responseFactory()`, `streamFactory()` for the other responses), HTTP exceptions (`NotFoundException`, `UnprocessableEntityException`, ...) answered as Problem Details, error logging, request identifier |
| `Piccolo\Console` | `about`, `cache:clear`, `cache:warmup`, `container:check`, `container:list`, `routes:list`, `routes:match` |
| `Piccolo\Testing` | `TestClient` and `TestResponse`, for the end-to-end tests of the application |
| `Piccolo\Paths` | The directories of the application, and the helpers `app_path()`, `config_path()`, `storage_path()`, ... |

## Application layout

The kernel expects this layout, from the root directory given to `Kernel::boot()`:

```text
config/
  configuration.php   optional: returns a Borsch\Config\Config (default: .env, then the environment variables)
  container.php       optional: static function (ContainerBuilder $builder, Config $config, Environment $environment): void
  pipeline.php        static function (Application $app, ContainerInterface $container): void
  routes.php          static function (Application $app, ContainerInterface $container): void
  commands.php        optional: returns ['name' => CommandClass::class, ...]
storage/
  cache/  logs/  templates/
```

```php
// public/index.php
Kernel::boot(dirname(__DIR__))->http()->run();

// bin/console
exit(Kernel::boot(dirname(__DIR__))->console()->run());
```

The definitions of `config/container.php` are registered after the providers of the framework, so they can replace
them (another logger, another PSR-7 implementation with `new HttpFactoryServiceProvider(...)`, ...).

## Production caches

With `APP_ENV=production`, the routes are cached in `storage/cache`. `bin/console cache:warmup` regenerates these caches, to
run on each deployment: the directory can then be read-only.

When [Postino](https://github.com/debuss/postino) is installed, it also generates the HTTP clients of the interfaces found
in `src/`, in `storage/cache/postino`: create the `ClientFactory` with `new FileCacheLoader(cache_path('postino'))`.

## Handlers and routes

The handlers are PSR-15 request handlers, one class per action: the route attributes (`#[Get]`, `#[Post]`, ...) go on their
`handle()` method, which can have several of them. A route attribute on another method is rejected when the routes are
loaded.

## Lifetimes and worker mode

| Lifetime | Framework services |
|---|---|
| Singleton | configuration, environment, paths, PSR-17 factories, logger, router and routing middlewares, pipeline, application, error handler, Problem Details, CORS |
| Scoped | template renderer (its default parameters are the ones of a request); also for the services of the application with a per-request state (unit of work, current user, ...) |
| Transient | the classes that are not registered: request handlers, middlewares, ... |

Each request is handled in its own scope: the middlewares and handlers piped or routed as class names are resolved from
it, and the scope is disposed once the response is created.

When the script is run by a FrankenPHP worker (`frankenphp_handle_request()` exists and `$_SERVER['FRANKENPHP_WORKER']`
is set), the kernel is booted once, and the requests are handled in a loop. After each request, the singletons holding a
state are reset (Monolog buffers and processors, the request identifier, ...) and the garbage collector runs. The worker
stops after `MAX_REQUESTS` requests (unlimited by default) so that FrankenPHP restarts it.

Rule of thumb in a worker: **never keep a request state in a singleton**: make the service scoped, or reset it (implement
`Piccolo\Container\Resettable`, or register a hook with `$builder->onReset()`).

## Testing an application

`Piccolo\Testing\TestClient` sends requests to the application as its HTTP server would: it is booted once per
client, then each request is handled in its own scope (as in a FrankenPHP worker). The requests are created with the
PSR-17 factories of the container, so the tests do not depend on the PSR-7 implementation.

```php
use Piccolo\Testing\TestClient;

test('creates a post', function () {
    $client = new TestClient(dirname(__DIR__, 2));

    $client->get('/api/ping')->assertOk()->assertHeader('X-Request-Id');
    $client->post('/api/v1/posts', ['title' => 'Hello'])->assertStatus(201)->assertJson(['title' => 'Hello']);
    $client->form('POST', '/login', ['email' => 'alice@example.com'])->assertStatus(302);

    expect($client->get('/api/v1/posts/1')->json())->toHaveKey('id');
});
```

The services of the application can be replaced, e.g. the client of an external API by a fake one:

```php
$client = new TestClient(dirname(__DIR__, 2), static fn (ContainerBuilder $builder) =>
    $builder->instance(PostClientInterface::class, new FakePostClient())
);
```

`get()`, `head()`, `options()`, `delete()`, `post()`, `put()`, `patch()` (JSON body), `json()`, `form()`, `request()`,
and `createRequest()` + `handle()` for a request to complete (cookies, attributes, uploaded files). The assertions of
`TestResponse` (`assertStatus()`, `assertOk()`, `assertHeader()`, `assertHeaderMissing()`, `assertJson()`,
`assertBodyContains()`) need PHPUnit or Pest; `status()`, `header()`, `body()` and `json()` work with any test tool.

## Tests

```bash
composer test     # Pest
composer analyse  # PHPStan, level max
```

`stubs/ContainerInterface.stub` types PSR-11 for PHPStan as the container of Piccolo (`get(Foo::class)` is a `Foo`): an
application analysed with PHPStan can add it to the `stubFiles` of its configuration.
