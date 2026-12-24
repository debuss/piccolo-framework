<?php declare(strict_types=1);

use Piccolo\Application;
use Piccolo\Container\{ContainerBuilder, ScopeInterface};
use Nyholm\Psr7\ServerRequest;
use Psr\Log\{LoggerInterface, NullLogger};
use Laminas\Stratigility\Middleware\{CallableMiddlewareDecorator, RequestHandlerMiddleware};
use Laminas\Stratigility\MiddlewarePipe;
use Piccolo\Middleware\LazyLoadingMiddleware;
use Mezzio\Router\{Route, RouteCollector};
use Tests\Fixtures\{CountingHandler,
    FakeContainer,
    FakeRequestHandlerRunner,
    FakeRouter,
    JsonResponse,
    NoopMiddleware,
    NoopRequestHandler,
    RecordingMiddleware,
    RequestCounter,
    TerminalMiddleware};

/**
 * Builds a fresh Application with real MiddlewarePipe/RouteCollector but fake container/router/runner, so tests
 * can inspect exactly what pipe()/route() do without building the real container.
 *
 * @return array{app: Application, pipeline: MiddlewarePipe, router: FakeRouter, container: FakeContainer, runner: FakeRequestHandlerRunner}
 */
function makeApplication(): array
{
    $pipeline = new MiddlewarePipe();
    $router = new FakeRouter();
    $container = new FakeContainer();
    $runner = new FakeRequestHandlerRunner();

    $app = new Application(
        $pipeline,
        $runner,
        new RouteCollector($router),
        $container
    );

    return compact('app', 'pipeline', 'router', 'container', 'runner');
}

// --- pipe(): normalizing the different middleware shapes ------------------------------------------------------

test('pipe() wraps a class-string middleware for lazy resolution from the container', function () {
    ['app' => $app, 'pipeline' => $pipeline] = makeApplication();

    $app->pipe(NoopMiddleware::class);

    $entries = iterator_to_array($pipeline);
    expect($entries)->toHaveCount(1)
        ->and($entries[0])->toBeInstanceOf(LazyLoadingMiddleware::class)
        ->and($entries[0]->getMiddleware())->toBe(NoopMiddleware::class);
});

test('pipe() wraps a callable middleware', function () {
    ['app' => $app, 'pipeline' => $pipeline] = makeApplication();

    $app->pipe(fn($request, $handler) => $handler->handle($request));

    $entries = iterator_to_array($pipeline);
    expect($entries)->toHaveCount(1)
        ->and($entries[0])->toBeInstanceOf(CallableMiddlewareDecorator::class);
});

test('pipe() wraps a request handler instance', function () {
    ['app' => $app, 'pipeline' => $pipeline] = makeApplication();

    $app->pipe(new NoopRequestHandler());

    $entries = iterator_to_array($pipeline);
    expect($entries)->toHaveCount(1)
        ->and($entries[0])->toBeInstanceOf(RequestHandlerMiddleware::class);
});

test('pipe() throws for a middleware string that is not a real class', function () {
    ['app' => $app] = makeApplication();

    expect(fn() => $app->pipe('Totally\\Not\\A\\Real\\Class'))
        ->toThrow(InvalidArgumentException::class);
});

test('pipe() throws for a path that is not a string', function () {
    ['app' => $app] = makeApplication();

    expect(fn () => $app->pipe([NoopMiddleware::class], NoopMiddleware::class))
        ->toThrow(InvalidArgumentException::class, 'The path to pipe a middleware on must be a string, array given');
});

// --- pipe(): array handling -------------------------------------------------------------------------------------

test('pipe() with an array and no path pipes each middleware individually', function () {
    ['app' => $app, 'pipeline' => $pipeline] = makeApplication();

    // Regression test: this used to throw a TypeError because the recursive call passed the array itself
    // (rather than the resolved path) back into pipe().
    $app->pipe([new NoopMiddleware(), new NoopMiddleware(), new NoopMiddleware()]);

    expect(iterator_to_array($pipeline))->toHaveCount(3);
});

test('pipe() with a path and an array groups the middleware into a single path-scoped entry', function () {
    ['app' => $app, 'pipeline' => $pipeline] = makeApplication();

    $app->pipe('/api', [new NoopMiddleware(), new NoopMiddleware(), new NoopMiddleware()]);

    // All three middleware must be matched by a single path check, not three.
    expect(iterator_to_array($pipeline))->toHaveCount(1);
});

// --- pipe(): actual request dispatch, proving order + path-scoping behave correctly ------------------------------

test('piped middleware execute in registration order, and a path-scoped group only runs for matching requests', function () {
    ['app' => $app, 'pipeline' => $pipeline] = makeApplication();

    $app->pipe(new RecordingMiddleware('outer'));
    $app->pipe('/api', [new RecordingMiddleware('api-1'), new TerminalMiddleware('api')]);
    $app->pipe(new TerminalMiddleware('fallback'));

    $matching = json_decode(
        (string) $pipeline->handle(new ServerRequest('GET', '/api/posts'))->getBody(),
        true
    );

    expect($matching)->toBe(['trail' => ['outer', 'api-1'], 'source' => 'api']);

    $nonMatching = json_decode(
        (string) $pipeline->handle(new ServerRequest('GET', '/other'))->getBody(),
        true
    );

    expect($nonMatching)->toBe(['trail' => ['outer'], 'source' => 'fallback']);
});

test('a class-string middleware is lazily resolved from the container only when a request is actually processed', function () {
    ['app' => $app, 'pipeline' => $pipeline, 'container' => $container] = makeApplication();

    $container->set(RecordingMiddleware::class, new RecordingMiddleware('lazy'));

    $app->pipe(RecordingMiddleware::class);
    $app->pipe(new TerminalMiddleware('end'));

    $response = json_decode(
        (string) $pipeline->handle(new ServerRequest('GET', '/'))->getBody(),
        true
    );

    expect($response)->toBe(['trail' => ['lazy'], 'source' => 'end']);
});

// --- route()/get()/post()/put()/patch()/delete()/any() ------------------------------------------------------------

test('get(), post(), put(), patch(), delete() register a route with the matching single HTTP method', function (string $helper, string $expectedMethod) {
    ['app' => $app] = makeApplication();

    $app->{$helper}('/posts', new NoopMiddleware(), 'posts.' . $helper);

    $routes = $app->getRoutes();
    expect($routes)->toHaveCount(1);

    /** @var Route $route */
    $route = $routes[0];
    expect($route->getPath())->toBe('/posts')
        ->and($route->getAllowedMethods())->toBe([$expectedMethod])
        ->and($route->getName())->toBe('posts.' . $helper);
})->with([
    ['get', 'GET'],
    ['post', 'POST'],
    ['put', 'PUT'],
    ['patch', 'PATCH'],
    ['delete', 'DELETE'],
]);

test('any() registers a route with no method restriction', function () {
    ['app' => $app] = makeApplication();

    $app->any('/posts', new NoopMiddleware(), 'posts.any');

    $route = $app->getRoutes()[0];
    expect($route->getAllowedMethods())->toBeNull();
});

test('route() registers a route with multiple explicit HTTP methods', function () {
    ['app' => $app] = makeApplication();

    $app->route('/posts', new NoopMiddleware(), ['GET', 'POST'], 'posts.mixed');

    $route = $app->getRoutes()[0];
    expect($route->getAllowedMethods())->toBe(['GET', 'POST']);
});

test('route() with an array groups the route middlewares and the handler into a single pipe, run in order', function () {
    ['app' => $app] = makeApplication();

    $app->route(
        '/posts',
        [new RecordingMiddleware('route-1'), new RecordingMiddleware('route-2'), new TerminalMiddleware('handler')],
        ['GET'],
        'posts.index'
    );

    $routes = $app->getRoutes();
    expect($routes)->toHaveCount(1)
        ->and($routes[0]->getMiddleware())->toBeInstanceOf(MiddlewarePipe::class);

    $response = json_decode(
        (string) $routes[0]->getMiddleware()->process(new ServerRequest('GET', '/posts'), new NoopRequestHandler())->getBody(),
        true
    );

    expect($response)->toBe(['trail' => ['route-1', 'route-2'], 'source' => 'handler']);
});

test('route() throws for an empty array of middlewares', function () {
    ['app' => $app] = makeApplication();

    expect(fn() => $app->route('/posts', [], ['GET'], 'posts.index'))
        ->toThrow(InvalidArgumentException::class);
});

test('getRoutes() reflects every route registered so far', function () {
    ['app' => $app] = makeApplication();

    $app->get('/posts', new NoopMiddleware(), 'posts.index');
    $app->post('/posts', new NoopMiddleware(), 'posts.create');

    expect($app->getRoutes())->toHaveCount(2);
});

// --- run() ---------------------------------------------------------------------------------------------------

test('run() delegates to the composed runner, with the application as request handler', function () {
    ['app' => $app, 'runner' => $runner] = makeApplication();

    expect($runner->wasRun)->toBeFalse();

    $app->run();

    expect($runner->wasRun)->toBeTrue()
        ->and($runner->handler)->toBe($app);
});

// --- Scopes ----------------------------------------------------------------------------------------------------

/**
 * An Application on a real container, with the scoped RequestCounter and a pipeline ending on the CountingHandler.
 */
function makeScopedApplication(): Application
{
    $container = new ContainerBuilder()
        ->scoped(RequestCounter::class)
        ->singleton(LoggerInterface::class, fn () => new NullLogger())
        ->build();

    $app = new Application(new MiddlewarePipe(), new FakeRequestHandlerRunner(), new RouteCollector(new FakeRouter()), $container);
    $app->pipe(CountingHandler::class);

    return $app;
}

test('handles each request in its own scope, disposed once the response is created', function () {
    RequestCounter::$disposed = [];
    $app = makeScopedApplication();

    $first = json_decode((string)$app->handle(new ServerRequest('GET', '/'))->getBody(), true);
    $second = json_decode((string)$app->handle(new ServerRequest('GET', '/'))->getBody(), true);

    // The handler gets the same counter twice during a request, but a new one for the next request
    expect($first['count'])->toBe(2)
        ->and($second['count'])->toBe(2)
        ->and(RequestCounter::$disposed)->toHaveCount(2);
});

test('disposes the scope when the request fails', function () {
    RequestCounter::$disposed = [];
    $container = new ContainerBuilder()->scoped(RequestCounter::class)->build();
    $app = new Application(new MiddlewarePipe(), new FakeRequestHandlerRunner(), new RouteCollector(new FakeRouter()), $container);
    $app->pipe(function ($request) {
        $request->getAttribute(ScopeInterface::class)->get(RequestCounter::class);

        throw new RuntimeException('Failure');
    });

    expect(fn () => $app->handle(new ServerRequest('GET', '/')))->toThrow(RuntimeException::class)
        ->and(RequestCounter::$disposed)->toHaveCount(1);
});

test('keeps the scope of a request that already has one', function () {
    $container = new ContainerBuilder()->build();
    $scope = $container->createScope();
    $app = new Application(new MiddlewarePipe(), new FakeRequestHandlerRunner(), new RouteCollector(new FakeRouter()), $container);
    $app->pipe(fn ($request) => JsonResponse::of(['same' => $request->getAttribute(ScopeInterface::class) === $scope]));

    $response = $app->handle(new ServerRequest('GET', '/')->withAttribute(ScopeInterface::class, $scope));

    expect(json_decode((string)$response->getBody(), true))->toBe(['same' => true]);
});

test('handles the requests without scope when the container cannot create scopes', function () {
    ['app' => $app] = makeApplication();
    $app->pipe(fn ($request) => JsonResponse::of(['scope' => $request->getAttribute(ScopeInterface::class)]));

    expect(json_decode((string)$app->handle(new ServerRequest('GET', '/'))->getBody(), true))->toBe(['scope' => null]);
});

// --- loadRoutes(): the routes of a loader -----------------------------------------------------------------------

/**
 * A route loader giving the route definitions.
 */
function routeLoader(Routing\RouteDefinition ...$definitions): Routing\RouteLoaderInterface
{
    return new readonly class ($definitions) implements Routing\RouteLoaderInterface {
        /** @param Routing\RouteDefinition[] $definitions */
        public function __construct(private array $definitions) {}

        public function getRouteDefinitions(): array
        {
            return $this->definitions;
        }
    };
}

test('loadRoutes() registers the routes of a loader, with their middlewares before their handler', function () {
    ['app' => $app] = makeApplication();

    $app->loadRoutes(routeLoader(
        new Routing\RouteDefinition(['GET'], '/posts/{id}', [NoopRequestHandler::class, 'handle'], 'post', middlewares: ['b' => NoopMiddleware::class]),
        new Routing\RouteDefinition(['POST', 'PUT'], '/posts', NoopRequestHandler::class),
    ));

    [$post, $posts] = $app->getRoutes();

    expect($post->getPath())->toBe('/posts/{id}')
        ->and($post->getAllowedMethods())->toBe(['GET'])
        ->and($post->getName())->toBe('post')
        ->and(Piccolo\Console\MiddlewareInspector::describe($post->getMiddleware()))
        ->toBe(NoopMiddleware::class . ' → ' . NoopRequestHandler::class)
        // The name generated by the definition
        ->and($posts->getName())->toBe('/posts^POST:PUT')
        ->and($posts->getAllowedMethods())->toBe(['POST', 'PUT']);
});

test('loadRoutes() fails clearly for a route without handler class, on another method than handle() or without path', function (Routing\RouteDefinition $definition, string $message) {
    ['app' => $app] = makeApplication();

    expect(fn () => $app->loadRoutes(routeLoader($definition)))->toThrow(InvalidArgumentException::class, $message);
})->with([
    'a closure' => [new Routing\RouteDefinition(['GET'], '/a', fn () => null, 'a'), 'The handler of the route "a" must be a class name, or a [class name, method] array, Closure given'],
    'an empty array' => [new Routing\RouteDefinition(['GET'], '/b', [], 'b'), 'The handler of the route "b" must be a class name, or a [class name, method] array, array given'],
    'another method' => [new Routing\RouteDefinition(['GET'], '/d', [NoopRequestHandler::class, 'show'], 'd'), 'The route "d" is defined on ' . NoopRequestHandler::class . '::show(), but only the handle() method of a handler can have routes'],
    'no path' => [new Routing\RouteDefinition(['GET'], '', NoopRequestHandler::class, 'c'), 'The route "c" has no path'],
]);
