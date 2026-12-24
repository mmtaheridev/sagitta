<h1 align="center">
  <picture>
    <source media="(prefers-color-scheme: dark)" srcset="art/logo-dark.svg">
    <img src="art/logo-light.svg" alt="Sagitta" width="240">
  </picture>
</h1>

<p align="center">
  <a href="https://github.com/mmtaheridev/sagitta/actions/workflows/tests.yml"><img src="https://github.com/mmtaheridev/sagitta/actions/workflows/tests.yml/badge.svg" alt="Tests"></a>
  <a href="https://packagist.org/packages/sagitta/router"><img src="https://img.shields.io/packagist/v/sagitta/router" alt="Latest version"></a>
  <a href="LICENSE"><img src="https://img.shields.io/badge/license-MIT-blue.svg" alt="MIT license"></a>
</p>

A fast HTTP router for PHP 8.5+ with no Composer dependencies. It turns your routes into plain PHP code, so matching a request runs a few string comparisons instead of a list of regular expressions.

```php
use Sagitta\Router;

$router = new Router();
$router->add('GET', '/', 'home');
$router->add('GET', '/users/{id:[0-9]+}', [UserController::class, 'show']);
$router->add(['GET', 'POST'], '/reports/report-{id}.pdf', 'reports.download');
$router->add('GET', '/files/{path*}', 'files.show');

$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?: '/';
$result = $router->dispatch($_SERVER['REQUEST_METHOD'], $path);

switch ($result[0]) {
    case Router::FOUND:
        [, $handler, $params] = $result;
        // call $handler with $params
        break;
    case Router::METHOD_NOT_ALLOWED:
        header('Allow: ' . implode(', ', $result[1]));
        http_response_code(405);
        break;
    case Router::NOT_FOUND:
        http_response_code(404);
        break;
}
```

Sagitta matches a request to a handler and stops there. It has no middleware, container or controller resolution.

## Installation

```bash
composer require sagitta/router
```

Requires PHP 8.5 and the `ctype` extension, which PHP enables by default.

## Benchmarks

Nanoseconds per lookup on mixed traffic: every route requested with random values, in shuffled order. Lower is better. PHP 8.5.13, opcache on, JIT off, AMD Ryzen 5 5500U.

| Router | 24 routes | 235 routes | 1,000 routes |
|---|---:|---:|---:|
| **Sagitta (compiled file)** | **337** | **276** | **468** |
| Sagitta (in memory) | 388 | 325 | 502 |
| FastRoute, default | 471 | 528 | 2,370 |
| FastRoute, mark-based | 502 | 476 | 1,295 |
| Symfony, compiled matcher | 1,372 | 1,524 | 2,056 |
| bramus/router | 4,514 | 12,806 | 81,379 |
| AltoRouter | 7,421 | 29,363 | 283,612 |
| pecee/simple-router | 29,731 | 188,599 | – |
| Aura.Router | 48,306 | 392,373 | – |
| Klein | 78,532 | 602,662 | – |

A dash means the router was too slow to time, or sent a request to the wrong route. [The full results](benchmark/results/latest.md) give the reason for each, along with single-URL timings, 404s, 405s, JIT, opcache off and setup time.

What to keep in mind when reading these numbers:

- Compiled Sagitta was faster than every other router here in every scenario and configuration. This is a comparison with popular routers, not a claim about every PHP router in existence.
- The routers do different amounts of work. Klein and bramus/router run callbacks, and Klein, Aura.Router and pecee work with request objects.
- Building the routes is slower than in FastRoute: about 6 ms against 1 ms for 235 routes. Compile once when you deploy. Loading the compiled file takes under 1 µs with opcache. Without opcache it takes about 1.4 ms, against 0.2 ms for FastRoute.
- A lookup takes less than a microsecond in the fast routers. If your request spends 20 ms in the database, changing the router won't make a visible difference.

Run it yourself:

```bash
composer install --working-dir=benchmark
composer bench
```

## Routes

| Pattern | Matches |
|---|---|
| `/about` | exactly `/about` |
| `/users/{id}` | one non-empty segment |
| `/users/{id:[0-9]+}` | one segment matching the regex |
| `/report-{id}.pdf` | a placeholder mixed with text |
| `/files/{path*}` | the rest of the path, at least one character |

Constraints apply to one segment and cannot contain capturing groups or `~`.

When several routes match the same path:

1. A static route wins.
2. Otherwise, segments are compared left to right, and fixed text beats a placeholder. `/users/new/{tab}` beats `/users/{id}/edit` for `/users/new/edit`.
3. Placeholders with different constraints in the same position are tried in the order they first appear.
4. Catch-alls come last, the most specific prefix first.

Registering the same route twice throws an exception. `HEAD` requests use the `GET` route when there is no `HEAD` route.

`dispatch()` expects a path without a query string and uses it as given. It doesn't decode `%20`, and `/users` and `/users/` are different routes.

### Attributes

```php
use Sagitta\RouteAttribute as Route;

final class UserController
{
    #[Route('GET', '/users/{id:[0-9]+}')]
    public function show(string $id): string { /* ... */ }
}

$router->attach(UserController::class);
```

The handler is `[UserController::class, 'show']`.

## Production

Compile the routes when you deploy:

```php
$router->compileToFile(__DIR__ . '/cache/routes.php');
```

Then load the file on each request:

```php
$dispatcher = Router::fromCompiledFile(__DIR__ . '/cache/routes.php');
$result = $dispatcher->dispatch($method, $path);
```

The file is ordinary PHP, so opcache and the JIT can optimise it. Handlers in a compiled file must be strings, numbers or arrays of those. Closures and objects work only in memory.

Without a compiled file, Sagitta generates the same code and loads it with `eval()`. Your patterns are always escaped as PHP strings, but if your environment disallows `eval()`, use compiled files.

Treat the compiled file as code: keep it somewhere only your deploy process can write.

## How it works

Routes for each HTTP method form a tree, one level per path segment. Sagitta writes that tree out as nested PHP. For `/users/{id:[0-9]+}` the result looks like this:

```php
if (\substr_compare($path, 'users/', 1, 6) === 0) {
    $end1 = \strpos($path, '/', 7);
    if ($end1 === false) {
        $segment1 = \substr($path, 7);
        if (\ctype_digit($segment1)) {
            return [1, 'users.show', ['id' => $segment1]];
        }
    }
}
```

Static routes skip the tree: they are a single array lookup that returns a ready-made result.

## Testing

```bash
composer test
```

The suite includes a randomised test that compares Sagitta with a simple reference matcher over thousands of generated requests.

## License

[MIT](LICENSE)
