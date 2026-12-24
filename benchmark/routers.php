<?php

declare(strict_types=1);

/**
 * How each benchmarked router is built from the shared route table, loaded back from
 * its cache file (where it has one), and how its native answer is read.
 */

use Aura\Router\RouterContainer;
use Aura\Router\Rule\Allows;
use Bramus\Router\Router as BramusRouter;
use FastRoute\DataGenerator\MarkBased as MarkBasedData;
use FastRoute\Dispatcher\MarkBased as MarkBasedDispatcher;
use Klein\Klein;
use Klein\Request as KleinRequest;
use Klein\Response as KleinResponse;
use Nyholm\Psr7\ServerRequest;
use Pecee\Http\Url;
use Pecee\SimpleRouter\Exceptions\NotFoundHttpException;
use Pecee\SimpleRouter\Route\RouteUrl;
use Pecee\SimpleRouter\Router as PeceeRouter;
use Sagitta\Router;
use Symfony\Component\Routing\Exception\MethodNotAllowedException;
use Symfony\Component\Routing\Exception\ResourceNotFoundException;
use Symfony\Component\Routing\Matcher\CompiledUrlMatcher;
use Symfony\Component\Routing\Matcher\Dumper\CompiledUrlMatcherDumper;
use Symfony\Component\Routing\RequestContext;
use Symfony\Component\Routing\Route as SymfonyRoute;
use Symfony\Component\Routing\RouteCollection;

use function FastRoute\cachedDispatcher;

/** Rewrites each {name}, {name:constraint} and {name*} in a path with $rewrite(name, constraint|null, isCatchAll). */
function translate(string $path, Closure $rewrite): string
{
    return (string) preg_replace_callback('~\{(\w+)(\*|:[^{}]*)?\}~', static function (array $m) use ($rewrite): string {
        $star = ($m[2] ?? '') === '*';

        return $rewrite($m[1], !$star && ($m[2] ?? '') !== '' ? substr($m[2], 1) : null, $star);
    }, $path);
}

/** Wraps Symfony's matcher so it answers in the [status, handler, params] shape. */
final class SymfonyAdapter
{
    public function __construct(private readonly CompiledUrlMatcher $matcher, private readonly RequestContext $context)
    {
    }

    public function dispatch(string $method, string $path): array
    {
        $this->context->setMethod($method);
        try {
            $match = $this->matcher->match($path);

            return [1, $match['_route'], $match];
        } catch (MethodNotAllowedException $e) {
            return [2, $e->getAllowedMethods()];
        } catch (ResourceNotFoundException) {
            return [0];
        }
    }
}

/** Wraps pecee so it answers in the [status, handler] shape; the request is only rebuilt when it changes. */
final class PeceeAdapter
{
    private PeceeRouter $router;
    private string $method = '';
    private string $path = '';

    public function __construct(array $routes)
    {
        $this->router = new PeceeRouter();
        // pecee skips route loading while the request URL is empty, as it is under the CLI.
        $this->router->getRequest()->setUrl(new Url('/'));
        foreach ($routes as $route) {
            $where = [];
            $path = translate($route['path'], static function (string $name, ?string $constraint, bool $star) use (&$where): string {
                if ($star || $constraint !== null) {
                    $where[$name] = $star ? '.+' : $constraint;
                }

                return '{' . $name . '}';
            });
            $entry = new RouteUrl($path, static fn (): string => $route['name']);
            $entry->setRequestMethods([strtolower($route['method'])]);
            if ($where !== []) {
                $entry->where($where);
            }
            $this->router->addRoute($entry);
        }
        $this->router->loadRoutes();
    }

    public function dispatch(string $method, string $path): array
    {
        $request = $this->router->getRequest();
        if ($method !== $this->method || $path !== $this->path) {
            $request->setUrl(new Url($path));
            $request->setMethod($method);
            $this->method = $method;
            $this->path = $path;
        }
        $request->setLoadedRoutes([]);
        $request->setHasPendingRewrite(false);

        try {
            return [1, $this->router->routeRequest()];
        } catch (NotFoundHttpException $e) {
            // pecee reports a wrong method as 403 and an unknown path as 404.
            return [$e->getCode() === 403 ? 2 : 0];
        }
    }
}

/**
 * AltoRouter: routes are registered once; match() is its own call. It cannot tell a wrong method from
 * an unknown path, so both answer "not found".
 */
final class AltoAdapter
{
    private AltoRouter $router;

    public function __construct(array $routes)
    {
        // Alto names regexes by type; each distinct constraint becomes one custom type.
        $types = ['seg' => '[^/]+', 'rest' => '.+'];
        $entries = [];
        foreach ($routes as $route) {
            $path = translate($route['path'], static function (string $name, ?string $constraint, bool $star) use (&$types): string {
                $type = $star ? 'rest' : ($constraint === null ? 'seg' : 'c' . md5($constraint));
                $types[$type] ??= $constraint;

                return "[{$type}:{$name}]";
            });
            $entries[] = [$route['method'], $path, $route['name']];
        }
        $this->router = new AltoRouter([], '', $types);
        foreach ($entries as $entry) {
            $this->router->map(...$entry);
        }
    }

    public function dispatch(string $method, string $path): array
    {
        $match = $this->router->match($path, $method);

        return $match === false ? [0] : [1, $match['target'], $match['params']];
    }
}

/**
 * Klein only offers dispatch(): it runs every matching route's callback (trivial here) and keeps scanning
 * the remaining routes, as it does for any application that does not call skipRemaining(). The request
 * is built once per distinct URL; the response is new for every call because dispatch() mutates it.
 */
final class KleinAdapter
{
    public ?string $hit = null;
    private Klein $klein;
    private ?KleinRequest $request = null;
    private string $method = '';
    private string $path = '';

    public function __construct(array $routes)
    {
        $this->klein = new Klein();
        $types = ['[0-9]+' => 'i', '\\d+' => 'i', '[a-z]+' => 'a'];
        foreach ($routes as $route) {
            $path = translate($route['path'], static function (string $name, ?string $constraint, bool $star) use ($types): string {
                $type = $star ? '**' : ($constraint === null ? '' : ($types[$constraint] ?? throw new LogicException("No Klein type for {$constraint}")));

                return "[{$type}:{$name}]";
            });
            $name = $route['name'];
            $this->klein->respond($route['method'], $path, function () use ($name): void {
                $this->hit ??= $name;
            });
        }
    }

    public function dispatch(string $method, string $path): array
    {
        if ($this->request === null || $method !== $this->method || $path !== $this->path) {
            $this->request = new KleinRequest([], [], [], ['REQUEST_URI' => $path, 'REQUEST_METHOD' => $method]);
            $this->method = $method;
            $this->path = $path;
        }
        $this->hit = null;
        $response = new KleinResponse();
        $this->klein->dispatch($this->request, $response, false);

        return match (true) {
            $this->hit !== null => [1, $this->hit],
            $response->code() === 405 => [2],
            default => [0],
        };
    }
}

/**
 * bramus/router reads the method and URI from $_SERVER and runs the first matching route's callback
 * (trivial here). Patterns are written as explicit regex groups: its {name} shorthand compiles to a
 * pattern that can cross slashes. It cannot report 405.
 */
final class BramusAdapter
{
    public ?string $hit = null;
    private BramusRouter $router;

    public function __construct(array $routes)
    {
        $_SERVER['SCRIPT_NAME'] = '/index.php';
        $_SERVER['SERVER_PROTOCOL'] = 'HTTP/1.1';
        $this->router = new BramusRouter();
        foreach ($routes as $route) {
            $path = translate($route['path'], static fn (string $name, ?string $constraint, bool $star): string => '(' . ($star ? '.+' : $constraint ?? '[^/]+') . ')');
            $name = $route['name'];
            $this->router->match($route['method'], $path, function () use ($name): void {
                $this->hit = $name;
            });
        }
    }

    public function dispatch(string $method, string $path): array
    {
        $_SERVER['REQUEST_METHOD'] = $method;
        $_SERVER['REQUEST_URI'] = $path;
        $this->hit = null;
        $this->router->run();

        return $this->hit === null ? [0] : [1, $this->hit];
    }
}

/** Aura.Router matches a PSR-7 request; it is built once per distinct URL. */
final class AuraAdapter
{
    private RouterContainer $container;
    private ?ServerRequest $request = null;
    private string $method = '';
    private string $path = '';

    public function __construct(array $routes)
    {
        $this->container = new RouterContainer();
        $map = $this->container->getMap();
        foreach ($routes as $route) {
            $catchAll = null;
            $path = translate($route['path'], static function (string $name, ?string $constraint, bool $star) use (&$catchAll): string {
                if ($star) {
                    $catchAll = $name;

                    return '';
                }

                return $constraint === null ? "{{$name}}" : "{{$name}:{$constraint}}";
            });
            $entry = $map->route($route['name'], $catchAll === null ? $path : rtrim($path, '/'))->allows($route['method'])->handler($route['name']);
            if ($catchAll !== null) {
                $entry->wildcard($catchAll);
            }
        }
        $this->container->getMatcher();
    }

    public function dispatch(string $method, string $path): array
    {
        if ($this->request === null || $method !== $this->method || $path !== $this->path) {
            $this->request = new ServerRequest($method, $path);
            $this->method = $method;
            $this->path = $path;
        }
        $matcher = $this->container->getMatcher();
        $route = $matcher->match($this->request);
        if ($route !== false) {
            return [1, $route->handler, $route->attributes];
        }

        return [$matcher->getFailedRoute()?->failedRule === Allows::class ? 2 : 0];
    }
}

/** The `{name*}` catch-all spelling most rivals take as `{name:.+}`. */
function catchAllAsRegex(string $path): string
{
    return (string) preg_replace('~/\{(\w+)\*\}$~', '/{$1:.+}', $path);
}

function sagittaRouter(array $routes): Router
{
    $router = new Router();
    foreach ($routes as $route) {
        $router->add($route['method'], $route['path'], $route['name']);
    }

    return $router;
}

function fastRoute(array $routes, array $options): object
{
    return cachedDispatcher(static function ($collector) use ($routes): void {
        foreach ($routes as $route) {
            $collector->addRoute($route['method'], catchAllAsRegex($route['path']), $route['name']);
        }
    }, $options);
}

/**
 * label, cold() builds from the route table (and persists a cache file if the router has one),
 * warm() loads that file; the dispatch calls are timed on warm() when it exists.
 * norm() maps a native result to [status 0|1|2, handler, params|null].
 *
 * @return array<string, array{0:string,1:Closure,2:?Closure,3:Closure}>
 */
function routers(array $routes, string $dir): array
{
    $plain = static fn (array $r): array => [$r[0], $r[1] ?? null, $r[2] ?? null];
    $fastRoute = static fn (string $generator, string $dispatcher) => [
        'dataGenerator' => $generator, 'dispatcher' => $dispatcher, 'cacheFile' => "{$dir}/fastroute-" . md5($generator) . '.php',
    ];
    $cached = static function (array $options) use ($routes): Closure {
        return static function () use ($routes, $options): object {
            @unlink($options['cacheFile']);

            return fastRoute($routes, $options);
        };
    };
    $groupCount = $fastRoute('FastRoute\\DataGenerator\\GroupCountBased', 'FastRoute\\Dispatcher\\GroupCountBased');
    $markBased = $fastRoute(MarkBasedData::class, MarkBasedDispatcher::class);

    return [
        'sagitta-compiled' => ['Sagitta (compiled file)', static function () use ($routes, $dir): object {
            sagittaRouter($routes)->compileToFile("{$dir}/sagitta.php");

            return Router::fromCompiledFile("{$dir}/sagitta.php");
        }, static fn (): object => Router::fromCompiledFile("{$dir}/sagitta.php"), $plain],
        'sagitta-memory' => ['Sagitta (in memory)', static fn (): object => sagittaRouter($routes)->compile(), null, $plain],
        'fastroute' => ['FastRoute (GroupCount)', $cached($groupCount), static fn (): object => fastRoute($routes, $groupCount), $plain],
        'fastroute-mark' => ['FastRoute (MarkBased)', $cached($markBased), static fn (): object => fastRoute($routes, $markBased), $plain],
        'symfony' => ['Symfony (compiled matcher)', static function () use ($routes, $dir): object {
            $collection = new RouteCollection();
            foreach ($routes as $route) {
                $requirements = [];
                $path = translate($route['path'], static function (string $name, ?string $constraint, bool $star) use (&$requirements): string {
                    if ($star || $constraint !== null) {
                        $requirements[$name] = $star ? '.+' : $constraint;
                    }

                    return '{' . $name . '}';
                });
                $collection->add($route['name'], new SymfonyRoute($path, [], $requirements, [], '', [], [$route['method']]));
            }
            $compiled = (new CompiledUrlMatcherDumper($collection))->getCompiledRoutes();
            file_put_contents("{$dir}/symfony.php", '<?php return ' . var_export($compiled, true) . ';');

            return new SymfonyAdapter(new CompiledUrlMatcher($compiled, $context = new RequestContext()), $context);
        }, static function () use ($dir): object {
            return new SymfonyAdapter(new CompiledUrlMatcher(require "{$dir}/symfony.php", $context = new RequestContext()), $context);
        }, static fn (array $r): array => [$r[0], $r[1] ?? null, isset($r[2]) ? array_diff_key($r[2], ['_route' => 1]) : null]],
        'altorouter' => ['AltoRouter', static fn (): object => new AltoAdapter($routes), null, $plain],
        'aura' => ['Aura.Router', static fn (): object => new AuraAdapter($routes), null,
            static fn (array $r): array => [$r[0], $r[1] ?? null, null]],
        'klein' => ['Klein', static fn (): object => new KleinAdapter($routes), null, static fn (array $r): array => [$r[0], $r[1] ?? null, null]],
        'bramus' => ['bramus/router', static fn (): object => new BramusAdapter($routes), null, static fn (array $r): array => [$r[0], $r[1] ?? null, null]],
                'pecee' => ['pecee/simple-router', static fn (): object => new PeceeAdapter($routes), null,
            static fn (array $r): array => [$r[0], $r[1] ?? null, null]],
    ];
}

