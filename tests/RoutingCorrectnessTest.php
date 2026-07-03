<?php

declare(strict_types=1);

use Sagitta\Router;
use Sagitta\Tests\Fixtures\AttributeController;
use Sagitta\Tests\Fixtures\PlainController;

/** Builds a router covering static, dynamic, constrained, catch-all and multi-method routes. */
function buildSampleRouter(): Router
{
    $router = new Router();

    $router->add('GET', '/health', 'health');
    $router->add('GET', '/', 'root');
    $router->add('GET', '/users/{id}', 'users.show');
    $router->add('GET', '/users/me', 'users.me');
    $router->add('GET', '/users/{id}/orders/{oid}', 'users.orders.show');
    $router->add('GET', '/users/{id:[0-9]+}', 'users.showNumeric');
    $router->add('GET', '/img-{id}.png', 'img.show');
    $router->add('GET', '/{a}/{b}', 'catchTwo');
    $router->add('GET', '/files/{path*}', 'files.catchAll');
    $router->add('GET', '/files/{name}', 'files.show');
    $router->add('GET', '/x', 'x.get');
    $router->add('POST', '/x', 'x.post');
    $router->add('GET', '/u/{id}', 'u.get');
    $router->add('POST', '/u/{id}', 'u.post');
    $router->add(['GET', 'HEAD'], '/withhead', 'withhead.get');
    $router->add('GET', '/onlyget', 'onlyget.get');
    $router->add('HEAD', '/onlyget', 'onlyget.head');

    return $router;
}

// Row 1: static hit.
test('static hit returns FOUND with empty params', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('GET', '/health'))->toBe([Router::FOUND, 'health', []]);
});

// Row 2: query string is stripped before matching.
test('query string is stripped before matching', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('GET', '/health?x=1'))->toBe([Router::FOUND, 'health', []]);
});

// Row 3: empty URI defaults to '/'.
test('empty uri defaults to root', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('GET', ''))->toBe([Router::FOUND, 'root', []]);
});

// Row 4: missing leading slash is prepended.
test('missing leading slash is treated as rooted path', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('GET', 'health'))->toBe([Router::FOUND, 'health', []]);
});

// Row 5: trailing slash is not normalized.
test('trailing slash does not match the non-slash route', function (): void {
    $router = new Router();
    $router->add('GET', '/users', 'users.index');

    expect($router->dispatch('GET', '/users/'))->toBe([Router::NOT_FOUND]);
});

// Row 6: single dynamic param.
test('single param is captured', function (): void {
    $router = buildSampleRouter();

    // Both '/users/{id}' and '/users/{id:[0-9]+}' share this bucket; the
    // earlier-registered '/users/{id}' branch wins the alternation first.
    expect($router->dispatch('GET', '/users/42'))->toBe([Router::FOUND, 'users.show', ['id' => '42']]);
});

// Row 7: nested multi-param, in order.
test('nested multi param captures both in order', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('GET', '/users/1/orders/2'))
        ->toBe([Router::FOUND, 'users.orders.show', ['id' => '1', 'oid' => '2']]);
});

// Row 8: constraint pass/fail.
test('constrained param matches digits and falls through on letters', function (): void {
    $router = new Router();
    $router->add('GET', '/users/{id:[0-9]+}', 'users.numeric');

    expect($router->dispatch('GET', '/users/123'))->toBe([Router::FOUND, 'users.numeric', ['id' => '123']]);
    expect($router->dispatch('GET', '/users/abc'))->toBe([Router::NOT_FOUND]);
});

// Row 9: intra-segment placeholder.
test('intra-segment placeholder is captured', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('GET', '/img-7.png'))->toBe([Router::FOUND, 'img.show', ['id' => '7']]);
});

// Row 10: static tier beats dynamic tier.
test('static route beats dynamic route for the same path', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('GET', '/users/me'))->toBe([Router::FOUND, 'users.me', []]);
});

// Row 11: literal-first bucket beats param-first bucket.
test('literal-first bucket wins over param-first bucket', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('GET', '/users/1'))
        ->toBe([Router::FOUND, 'users.show', ['id' => '1']]);
});

// Row 12: param-first bucket is used when no literal-first bucket matches.
test('param-first bucket is used as fallback', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('GET', '/posts/1'))
        ->toBe([Router::FOUND, 'catchTwo', ['a' => 'posts', 'b' => '1']]);
});

// Row 13: segment count discriminates buckets.
test('segment count mismatch yields not found', function (): void {
    $router = new Router();
    $router->add('GET', '/a/{b}', 'a.show');

    expect($router->dispatch('GET', '/a/b/c'))->toBe([Router::NOT_FOUND]);
});

// Row 14: an empty leading segment is a distinct static path.
test('empty segment path is distinct from its non-empty counterpart', function (): void {
    $router = new Router();
    $router->add('GET', '//users', 'double.slash.users');
    $router->add('GET', '/users', 'users.index');

    expect($router->dispatch('GET', '/users'))->toBe([Router::FOUND, 'users.index', []]);
    expect($router->dispatch('GET', '//users'))->toBe([Router::FOUND, 'double.slash.users', []]);
});

// Row 15: catch-all captures the raw trailing remainder.
test('catch-all captures the trailing remainder', function (): void {
    $router = new Router();
    $router->add('GET', '/files/{path*}', 'files.catchAll');

    expect($router->dispatch('GET', '/files/a/b/c'))
        ->toBe([Router::FOUND, 'files.catchAll', ['path' => 'a/b/c']]);
});

// Row 16: catch-all requires at least one trailing character.
test('catch-all does not match an empty or missing remainder', function (): void {
    $router = new Router();
    $router->add('GET', '/files/{path*}', 'files.catchAll');

    expect($router->dispatch('GET', '/files/'))->toBe([Router::NOT_FOUND]);
    expect($router->dispatch('GET', '/files'))->toBe([Router::NOT_FOUND]);
});

// Row 17: catch-all always loses to a shaped dynamic match.
test('catch-all loses to a shaped dynamic route', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('GET', '/files/x'))
        ->toBe([Router::FOUND, 'files.show', ['name' => 'x']]);
});

// Row 18: HEAD falls back to GET when no HEAD route exists.
test('head falls back to get when unregistered', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('HEAD', '/onlyget'))->toBe([Router::FOUND, 'onlyget.head', []]);

    $router2 = new Router();
    $router2->add('GET', '/x', 'x.get');
    expect($router2->dispatch('HEAD', '/x'))->toBe([Router::FOUND, 'x.get', []]);
});

// Row 19: an explicit HEAD route wins over the GET fallback.
test('explicit head route wins over get fallback', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('HEAD', '/onlyget'))->toBe([Router::FOUND, 'onlyget.head', []]);
});

// Row 20: 405 for a static path registered under another method.
test('method not allowed for static path registered under a different method', function (): void {
    $router = new Router();
    $router->add('POST', '/x', 'x.post');

    expect($router->dispatch('GET', '/x'))->toBe([Router::METHOD_NOT_ALLOWED, ['POST']]);
});

// 405 with more than one allowed method, in registration order.
test('method not allowed lists every allowed method in registration order', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('DELETE', '/x'))->toBe([Router::METHOD_NOT_ALLOWED, ['GET', 'POST']]);
});

// Multi-method 405 in the dynamic tier (both GET and POST registered on /u/{id}, DELETE is refused).
test('method not allowed across the dynamic tier with multiple allowed methods', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('DELETE', '/u/1'))->toBe([Router::METHOD_NOT_ALLOWED, ['GET', 'POST']]);
});

// Row 21: 405 across the dynamic tier with exactly one method registered.
test('method not allowed across the dynamic tier with a single allowed method', function (): void {
    $router = new Router();
    $router->add('POST', '/u/{id}', 'u.post');

    expect($router->dispatch('GET', '/u/1'))->toBe([Router::METHOD_NOT_ALLOWED, ['POST']]);
});

// Row 22: a shape that matches no bucket is a plain 404.
test('shape miss is not found', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('GET', '/nope/x/y/z/q'))->toBe([Router::NOT_FOUND]);
});

// Row 23: duplicate static route throws at compile time, not at add() time.
test('duplicate static route throws at compile time', function (): void {
    $router = new Router();
    $router->add('GET', '/dup', 'first');
    $router->add('GET', '/dup', 'second');

    expect(fn () => $router->dispatch('GET', '/dup'))->toThrow(LogicException::class);
});

// Row 24: duplicate compiled dynamic pattern throws at compile time.
test('duplicate dynamic pattern throws at compile time', function (): void {
    $router = new Router();
    $router->add('GET', '/dup/{id}', 'first');
    $router->add('GET', '/dup/{other}', 'second');

    expect(fn () => $router->dispatch('GET', '/dup/1'))->toThrow(LogicException::class);
});

// Row 25: identical patterns under different methods are independent.
test('identical pattern under different methods is independent', function (): void {
    $router = new Router();
    $router->add('GET', '/shared/{id}', 'get.shared');
    $router->add('POST', '/shared/{id}', 'post.shared');

    expect($router->dispatch('GET', '/shared/1'))->toBe([Router::FOUND, 'get.shared', ['id' => '1']]);
    expect($router->dispatch('POST', '/shared/1'))->toBe([Router::FOUND, 'post.shared', ['id' => '1']]);
});

// Row 26: a null handler throws immediately at add() time.
test('null handler throws at add time', function (): void {
    $router = new Router();

    expect(fn () => $router->add('GET', '/x', null))->toThrow(InvalidArgumentException::class);
});

// Row 27: duplicate placeholder names within one pattern throw at compile time.
test('duplicate placeholder name throws at compile time', function (): void {
    $router = new Router();
    $router->add('GET', '/x/{a}/{a}', 'handler');

    expect(fn () => $router->dispatch('GET', '/x/1/2'))->toThrow(InvalidArgumentException::class);
});

// A catch-all placeholder sharing its name with a preceding placeholder throws at compile time,
// instead of silently overwriting the earlier capture.
test('wildcard name colliding with a preceding placeholder throws at compile time', function (): void {
    $router = new Router();
    $router->add('GET', '/x/{id}/{id*}', 'handler');

    expect(fn () => $router->dispatch('GET', '/x/5/a/b/c'))->toThrow(InvalidArgumentException::class);
});

// Row 28: a capturing group inside a constraint throws at compile time.
test('capturing group in constraint throws at compile time', function (): void {
    $router = new Router();
    $router->add('GET', '/x/{id:(\d+)}', 'handler');

    expect(fn () => $router->dispatch('GET', '/x/1'))->toThrow(InvalidArgumentException::class);
});

// Row 29: a constraint that can match across a segment boundary throws at compile time.
test('slash matching constraint throws at compile time', function (): void {
    $router = new Router();
    $router->add('GET', '/x/{p:.+}', 'handler');

    expect(fn () => $router->dispatch('GET', '/x/1'))->toThrow(InvalidArgumentException::class);
});

// Row 30: catch-all placeholder must be the final segment.
test('catch-all not in final position throws at compile time', function (): void {
    $router = new Router();
    $router->add('GET', '/x/{p*}/y', 'handler');

    expect(fn () => $router->dispatch('GET', '/x/1/y'))->toThrow(InvalidArgumentException::class);
});

// A constraint ending in a literal "*" quantifier immediately before its closing brace is
// ordinary, valid PCRE and must be accepted — not confused with a misplaced catch-all.
test('constraint ending in a star quantifier is accepted', function (): void {
    $router = new Router();
    $router->add('GET', '/x/{id:[0-9]*}', 'handler');

    expect($router->dispatch('GET', '/x/42'))->toBe([Router::FOUND, 'handler', ['id' => '42']]);
});

// A constraint containing a literal "~" collides with the regex delimiter and throws a message
// naming the actual cause, rather than a generic "not a valid regular expression" error.
test('constraint containing a literal tilde throws a delimiter-specific message', function (): void {
    $router = new Router();
    $router->add('GET', '/x/{tag:a~b}', 'handler');

    expect(fn () => $router->dispatch('GET', '/x/ab'))
        ->toThrow(InvalidArgumentException::class, 'must not contain a literal "~"');
});

// Row 31: stray braces outside a valid placeholder throw at compile time.
test('stray brace throws at compile time', function (): void {
    $routerOpen = new Router();
    $routerOpen->add('GET', '/x/{', 'handler');
    expect(fn () => $routerOpen->dispatch('GET', '/x/1'))->toThrow(InvalidArgumentException::class);

    $routerClose = new Router();
    $routerClose->add('GET', '/x/}y', 'handler');
    expect(fn () => $routerClose->dispatch('GET', '/x/y'))->toThrow(InvalidArgumentException::class);
});

// Row 32: methods are uppercased at add() time.
test('method casing is normalized at add time', function (): void {
    $router = new Router();
    $router->add('get', '/x', 'handler');

    expect($router->dispatch('GET', '/x'))->toBe([Router::FOUND, 'handler', []]);
});

// Row 33: a 31st route in one bucket lands in the second chunk.
test('the 31st route in one bucket is reached via the second chunk', function (): void {
    $router = new Router();
    for ($i = 0; $i < 31; $i++) {
        $router->add('GET', "/api/{x:val{$i}}", "handler{$i}");
    }

    expect($router->dispatch('GET', '/api/val30'))->toBe([Router::FOUND, 'handler30', ['x' => 'val30']]);
    expect($router->dispatch('GET', '/api/val0'))->toBe([Router::FOUND, 'handler0', ['x' => 'val0']]);
});

// Row 34: percent-encoded characters are left untouched (no decoding).
test('percent encoding is left untouched', function (): void {
    $router = buildSampleRouter();

    expect($router->dispatch('GET', '/users/a%2Fb'))
        ->toBe([Router::FOUND, 'users.show', ['id' => 'a%2Fb']]);
});

// Row 35: compileToFile()/fromCompiledFile() round-trips to identical dispatch results.
test('cache round trip produces identical dispatch results', function (): void {
    $router = buildSampleRouter();
    $path = tempnam(sys_get_temp_dir(), 'sagitta_cache_') . '.php';

    $router->compileToFile($path);
    $cached = Router::fromCompiledFile($path);

    $cases = [
        ['GET', '/health'],
        ['GET', '/health?x=1'],
        ['GET', ''],
        ['GET', 'health'],
        ['GET', '/users/42'],
        ['GET', '/users/1/orders/2'],
        ['GET', '/users/abc'],
        ['GET', '/img-7.png'],
        ['GET', '/users/me'],
        ['GET', '/users/1'],
        ['GET', '/posts/1'],
        ['GET', '/files/a/b/c'],
        ['GET', '/files/'],
        ['GET', '/files/x'],
        ['HEAD', '/onlyget'],
        ['GET', '/x'],
        ['DELETE', '/x'],
        ['DELETE', '/u/1'],
        ['GET', '/nope/x/y/z/q'],
    ];

    foreach ($cases as [$method, $uri]) {
        expect($cached->dispatch($method, $uri))->toBe($router->dispatch($method, $uri));
    }

    unlink($path);
});

// Row 36: a closure handler cannot be cached to file.
test('closure handler throws at compileToFile time', function (): void {
    $router = new Router();
    $router->add('GET', '/x', static fn () => 'handler');
    $path = tempnam(sys_get_temp_dir(), 'sagitta_cache_') . '.php';

    expect(fn () => $router->compileToFile($path))->toThrow(LogicException::class);

    if (is_file($path)) {
        unlink($path);
    }
});

// Row 37: add() after dispatch() invalidates the compiled matcher.
test('add after dispatch is visible on the next dispatch', function (): void {
    $router = new Router();
    $router->add('GET', '/first', 'first');

    expect($router->dispatch('GET', '/first'))->toBe([Router::FOUND, 'first', []]);

    $router->add('GET', '/second', 'second');

    expect($router->dispatch('GET', '/second'))->toBe([Router::FOUND, 'second', []]);
});

// Row 38: attribute-based registration behaves the same as add().
test('attach registers routes from attributes', function (): void {
    $router = new Router();
    $router->attach(AttributeController::class);

    expect($router->dispatch('GET', '/attr/42'))
        ->toBe([Router::FOUND, [AttributeController::class, 'show'], ['id' => '42']]);
    expect($router->dispatch('GET', '/attr/create'))
        ->toBe([Router::FOUND, [AttributeController::class, 'create'], []]);
    expect($router->dispatch('POST', '/attr/create'))
        ->toBe([Router::FOUND, [AttributeController::class, 'create'], []]);
});

// attach() on a cache-loaded router is rejected, mirroring add()'s rule.
test('attach on a cache-loaded router throws', function (): void {
    $router = buildSampleRouter();
    $path = tempnam(sys_get_temp_dir(), 'sagitta_cache_') . '.php';
    $router->compileToFile($path);
    $cached = Router::fromCompiledFile($path);

    expect(fn () => $cached->attach(AttributeController::class))->toThrow(LogicException::class);

    unlink($path);
});

// attach() on a cache-loaded router must throw even when the scanned class has zero attributed
// public methods, so the reflection scan never runs to a silent no-op.
test('attach on a cache-loaded router throws even with no attributed methods', function (): void {
    $router = buildSampleRouter();
    $path = tempnam(sys_get_temp_dir(), 'sagitta_cache_') . '.php';
    $router->compileToFile($path);
    $cached = Router::fromCompiledFile($path);

    expect(fn () => $cached->attach(PlainController::class))->toThrow(LogicException::class);

    unlink($path);
});
