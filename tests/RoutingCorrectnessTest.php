<?php

declare(strict_types=1);

/*
 * Correctness suite for the add()/attach() -> dispatch() pipeline. Every case
 * runs against both the in-memory dispatcher and one loaded from a compiled
 * file. Routing must be proven correct here before any benchmark number is
 * trusted.
 */

use Sagitta\Dispatcher;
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

/** @param list<array{0:string,1:string,2:string}> $routes [method, pattern, handler] */
function routerWith(array $routes): Router
{
    $router = new Router();
    foreach ($routes as [$method, $pattern, $handler]) {
        $router->add($method, $pattern, $handler);
    }

    return $router;
}

test('static hit returns FOUND with empty params', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    expect($d->dispatch('GET', '/health'))->toBe([Dispatcher::FOUND, 'health', []]);
    expect($d->dispatch('GET', '/'))->toBe([Dispatcher::FOUND, 'root', []]);
})->with('modes');

test('the path is used as given: a query string is part of the last segment', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    expect($d->dispatch('GET', '/health?x=1'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/users/5?x=1'))->toBe([Dispatcher::FOUND, 'users.show', ['id' => '5?x=1']]);
})->with('modes');

test('an empty path or one without a leading slash never matches', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    expect($d->dispatch('GET', ''))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', 'health'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', 'users/5'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('DELETE', ''))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('trailing slash does not match the non-slash route', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/users', 'users.index']]), $mode);

    expect($d->dispatch('GET', '/users/'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('single param is captured', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    // Same position, two constraints: the one registered first is tried first.
    expect($d->dispatch('GET', '/users/42'))->toBe([Dispatcher::FOUND, 'users.show', ['id' => '42']]);
})->with('modes');

test('nested multi param captures both in order', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    expect($d->dispatch('GET', '/users/1/orders/2'))
        ->toBe([Dispatcher::FOUND, 'users.orders.show', ['id' => '1', 'oid' => '2']]);
})->with('modes');

test('constrained param matches digits and falls through on letters', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/users/{id:[0-9]+}', 'users.numeric']]), $mode);

    expect($d->dispatch('GET', '/users/123'))->toBe([Dispatcher::FOUND, 'users.numeric', ['id' => '123']]);
    expect($d->dispatch('GET', '/users/abc'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/users/'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/users/12a'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('both digit spellings are the same constraint', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/a/{n:\d+}', 'a'], ['GET', '/b/{n:[0-9]+}', 'b']]), $mode);

    expect($d->dispatch('GET', '/a/7'))->toBe([Dispatcher::FOUND, 'a', ['n' => '7']]);
    expect($d->dispatch('GET', '/b/7'))->toBe([Dispatcher::FOUND, 'b', ['n' => '7']]);
    expect($d->dispatch('GET', '/a/x'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('constraint with alternation stays grouped', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/t/{kind:cat|dog}', 't'], ['GET', '/t/{kind:cat|dog}/x', 'tx']]), $mode);

    expect($d->dispatch('GET', '/t/dog'))->toBe([Dispatcher::FOUND, 't', ['kind' => 'dog']]);
    expect($d->dispatch('GET', '/t/cat/x'))->toBe([Dispatcher::FOUND, 'tx', ['kind' => 'cat']]);
    expect($d->dispatch('GET', '/t/catdog'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/t/dogs'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('intra-segment placeholder is captured', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    expect($d->dispatch('GET', '/img-7.png'))->toBe([Dispatcher::FOUND, 'img.show', ['id' => '7']]);
    expect($d->dispatch('GET', '/img-.png'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('two placeholders in one segment are captured in order', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/r/{from}-{to:[0-9]+}.txt', 'range']]), $mode);

    expect($d->dispatch('GET', '/r/a-12.txt'))->toBe([Dispatcher::FOUND, 'range', ['from' => 'a', 'to' => '12']]);
    expect($d->dispatch('GET', '/r/a-b.txt'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('static route beats dynamic route for the same path', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    expect($d->dispatch('GET', '/users/me'))->toBe([Dispatcher::FOUND, 'users.me', []]);
})->with('modes');

test('a literal beats a placeholder at the same position', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    expect($d->dispatch('GET', '/users/1'))->toBe([Dispatcher::FOUND, 'users.show', ['id' => '1']]);
    expect($d->dispatch('GET', '/files/x'))->toBe([Dispatcher::FOUND, 'files.show', ['name' => 'x']]);
})->with('modes');

test('a placeholder is used when no literal fits', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    expect($d->dispatch('GET', '/posts/1'))
        ->toBe([Dispatcher::FOUND, 'catchTwo', ['a' => 'posts', 'b' => '1']]);
})->with('modes');

test('literal versus placeholder resolves the same in either registration order', function (string $mode): void {
    $literalFirst = dispatcherFor(routerWith([['GET', '/p/lit/{x}', 'lit'], ['GET', '/p/{y}/{x}', 'ph']]), $mode);
    $literalLast = dispatcherFor(routerWith([['GET', '/p/{y}/{x}', 'ph'], ['GET', '/p/lit/{x}', 'lit']]), $mode);

    foreach ([$literalFirst, $literalLast] as $d) {
        expect($d->dispatch('GET', '/p/lit/1'))->toBe([Dispatcher::FOUND, 'lit', ['x' => '1']]);
        expect($d->dispatch('GET', '/p/other/1'))->toBe([Dispatcher::FOUND, 'ph', ['y' => 'other', 'x' => '1']]);
    }
})->with('modes');

test('matching backtracks from a literal branch that dead-ends', function (string $mode): void {
    $d = dispatcherFor(routerWith([
        ['GET', '/a/b/c/d', 'static'],
        ['GET', '/a/b/{y}/z', 'deep'],
        ['GET', '/a/{x}/c/e', 'alt'],
        ['GET', '/{w}/b/c/f', 'root'],
    ]), $mode);

    expect($d->dispatch('GET', '/a/b/c/d'))->toBe([Dispatcher::FOUND, 'static', []]);
    expect($d->dispatch('GET', '/a/b/c/e'))->toBe([Dispatcher::FOUND, 'alt', ['x' => 'b']]);
    expect($d->dispatch('GET', '/a/b/c/f'))->toBe([Dispatcher::FOUND, 'root', ['w' => 'a']]);
    expect($d->dispatch('GET', '/a/b/q/z'))->toBe([Dispatcher::FOUND, 'deep', ['y' => 'q']]);
    expect($d->dispatch('GET', '/a/b/c/g'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('placeholders with different constraints at one position are tried in registration order', function (string $mode): void {
    $digitsFirst = dispatcherFor(routerWith([['GET', '/v/{n:[0-9]+}', 'digits'], ['GET', '/v/{s}', 'any']]), $mode);
    $anyFirst = dispatcherFor(routerWith([['GET', '/v/{s}', 'any'], ['GET', '/v/{n:[0-9]+}', 'digits']]), $mode);

    expect($digitsFirst->dispatch('GET', '/v/12'))->toBe([Dispatcher::FOUND, 'digits', ['n' => '12']]);
    expect($digitsFirst->dispatch('GET', '/v/ab'))->toBe([Dispatcher::FOUND, 'any', ['s' => 'ab']]);
    expect($anyFirst->dispatch('GET', '/v/12'))->toBe([Dispatcher::FOUND, 'any', ['s' => '12']]);
})->with('modes');

test('registration order of a constraint is its first appearance at that tree node', function (string $mode): void {
    // [0-9]+ first appears under /m/a/, but under /m/b/ the catch-anything shape appears first.
    $d = dispatcherFor(routerWith([
        ['GET', '/m/a/{n:[0-9]+}/x', 'a.digits'],
        ['GET', '/m/a/{s}/y', 'a.any'],
        ['GET', '/m/b/{s}/y', 'b.any'],
        ['GET', '/m/b/{n:[0-9]+}/x', 'b.digits'],
        ['GET', '/m/{k}/{n:[0-9]+}/{z}', 'k.digits'],
        ['GET', '/m/{k}/{s}/{z}', 'k.any'],
    ]), $mode);

    expect($d->dispatch('GET', '/m/a/5/x'))->toBe([Dispatcher::FOUND, 'a.digits', ['n' => '5']]);
    expect($d->dispatch('GET', '/m/a/5/y'))->toBe([Dispatcher::FOUND, 'a.any', ['s' => '5']]);
    expect($d->dispatch('GET', '/m/b/5/x'))->toBe([Dispatcher::FOUND, 'b.digits', ['n' => '5']]);
    expect($d->dispatch('GET', '/m/c/5/q'))->toBe([Dispatcher::FOUND, 'k.digits', ['k' => 'c', 'n' => '5', 'z' => 'q']]);
    expect($d->dispatch('GET', '/m/c/e/q'))->toBe([Dispatcher::FOUND, 'k.any', ['k' => 'c', 's' => 'e', 'z' => 'q']]);
})->with('modes');

test('a wide node backtracks into a placeholder branch after its literal branches fail', function (string $mode): void {
    $routes = [];
    for ($i = 0; $i < 24; $i++) {
        $routes[] = ['GET', "/h/lit{$i}/{x}/end{$i}", "lit{$i}"];
    }
    $routes[] = ['GET', '/h/{k}/{x:[0-9]+}/tail', 'placeholder.digits'];
    $routes[] = ['GET', '/h/{k}/{x}', 'placeholder.last'];
    $d = dispatcherFor(routerWith($routes), $mode);

    expect($d->dispatch('GET', '/h/lit3/5/end3'))->toBe([Dispatcher::FOUND, 'lit3', ['x' => '5']]);
    // The literal branch matches lit3 and x, then fails on the tail; the placeholder branch must still answer.
    expect($d->dispatch('GET', '/h/lit3/5/tail'))->toBe([Dispatcher::FOUND, 'placeholder.digits', ['k' => 'lit3', 'x' => '5']]);
    expect($d->dispatch('GET', '/h/lit3/5/end4'))->toBe([Dispatcher::NOT_FOUND]);
    // Same through the last-segment branch of the located segment.
    expect($d->dispatch('GET', '/h/lit3/five'))->toBe([Dispatcher::FOUND, 'placeholder.last', ['k' => 'lit3', 'x' => 'five']]);
    expect($d->dispatch('GET', '/h/other/7/tail'))->toBe([Dispatcher::FOUND, 'placeholder.digits', ['k' => 'other', 'x' => '7']]);
    expect($d->dispatch('GET', '/h/lit3'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/h/lit3/5/end3/more'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('numeric-looking literal segments are compared as strings', function (string $mode): void {
    $d = dispatcherFor(routerWith([
        ['GET', '/v/10/{x}', 'ten'],
        ['GET', '/v/b/{x}', 'b'],
        ['GET', '/w/010/{x}', 'zero-ten'],
        ['GET', '/w/10/{x}', 'ten-w'],
        ['GET', '/n/1e1', 'sci'],
    ]), $mode);

    expect($d->dispatch('GET', '/v/10/z'))->toBe([Dispatcher::FOUND, 'ten', ['x' => 'z']]);
    expect($d->dispatch('GET', '/v/1e1/z'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/v/10.0/z'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/w/10/z'))->toBe([Dispatcher::FOUND, 'ten-w', ['x' => 'z']]);
    expect($d->dispatch('GET', '/w/010/z'))->toBe([Dispatcher::FOUND, 'zero-ten', ['x' => 'z']]);
    expect($d->dispatch('GET', '/w/0xA/z'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/w/ 10/z'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/n/10'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('numeric-looking literal segments after a placeholder are compared as strings', function (string $mode): void {
    $d = dispatcherFor(routerWith([
        ['GET', '/{a}/10', 'ten'],
        ['GET', '/{a}/010', 'zero-ten'],
        ['GET', '/{a}/b/c', 'deep'],
        ['GET', '/{a}/1/c', 'one'],
        ['GET', '/{a}/2/c', 'two'],
    ]), $mode);

    expect($d->dispatch('GET', '/q/10'))->toBe([Dispatcher::FOUND, 'ten', ['a' => 'q']]);
    expect($d->dispatch('GET', '/q/1e1'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/q/010'))->toBe([Dispatcher::FOUND, 'zero-ten', ['a' => 'q']]);
    expect($d->dispatch('GET', '/q/1/c'))->toBe([Dispatcher::FOUND, 'one', ['a' => 'q']]);
    expect($d->dispatch('GET', '/q/01/c'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('numeric-looking method names are compared as strings', function (string $mode): void {
    $d = dispatcherFor(routerWith([['10', '/a/{x}', 'ten'], ['GET', '/a/{x}', 'get']]), $mode);

    expect($d->dispatch('10', '/a/1'))->toBe([Dispatcher::FOUND, 'ten', ['x' => '1']]);
    expect($d->dispatch('1E1', '/a/1'))->toBe([Dispatcher::METHOD_NOT_ALLOWED, ['10', 'GET']]);
})->with('modes');

test('empty segments are ordinary literals', function (string $mode): void {
    $d = dispatcherFor(routerWith([
        ['GET', '//x/{id}', 'double'],
        ['GET', '/x/{id}', 'single'],
        ['GET', '/y//{id}', 'inner'],
        ['GET', '/z/{id}/', 'trailing'],
    ]), $mode);

    expect($d->dispatch('GET', '//x/5'))->toBe([Dispatcher::FOUND, 'double', ['id' => '5']]);
    expect($d->dispatch('GET', '/x/5'))->toBe([Dispatcher::FOUND, 'single', ['id' => '5']]);
    expect($d->dispatch('GET', '/y//5'))->toBe([Dispatcher::FOUND, 'inner', ['id' => '5']]);
    expect($d->dispatch('GET', '/y/5'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/z/5/'))->toBe([Dispatcher::FOUND, 'trailing', ['id' => '5']]);
    expect($d->dispatch('GET', '/z/5'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/x//'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '///x/5'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('an empty segment is not a valid default placeholder value', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/x/{id}', 'any'], ['GET', '/y/{id:[0-9]*}', 'maybe']]), $mode);

    expect($d->dispatch('GET', '/x/'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/y/'))->toBe([Dispatcher::FOUND, 'maybe', ['id' => '']]);
})->with('modes');

test('segment count mismatch yields not found', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/a/{b}', 'a.show']]), $mode);

    expect($d->dispatch('GET', '/a/b/c'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/a'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('empty segment path is distinct from its non-empty counterpart', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '//users', 'double.slash.users'], ['GET', '/users', 'users.index']]), $mode);

    expect($d->dispatch('GET', '/users'))->toBe([Dispatcher::FOUND, 'users.index', []]);
    expect($d->dispatch('GET', '//users'))->toBe([Dispatcher::FOUND, 'double.slash.users', []]);
})->with('modes');

test('catch-all captures the trailing remainder', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/files/{path*}', 'files.catchAll']]), $mode);

    expect($d->dispatch('GET', '/files/a/b/c'))->toBe([Dispatcher::FOUND, 'files.catchAll', ['path' => 'a/b/c']]);
    expect($d->dispatch('GET', '/files/a/'))->toBe([Dispatcher::FOUND, 'files.catchAll', ['path' => 'a/']]);
    expect($d->dispatch('GET', '/files//a'))->toBe([Dispatcher::FOUND, 'files.catchAll', ['path' => '/a']]);
})->with('modes');

test('catch-all does not match an empty or missing remainder', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/files/{path*}', 'files.catchAll']]), $mode);

    expect($d->dispatch('GET', '/files/'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', '/files'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('a root catch-all matches every non-empty path', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/{rest*}', 'any'], ['GET', '/home', 'home']]), $mode);

    expect($d->dispatch('GET', '/home'))->toBe([Dispatcher::FOUND, 'home', []]);
    expect($d->dispatch('GET', '/a/b'))->toBe([Dispatcher::FOUND, 'any', ['rest' => 'a/b']]);
    expect($d->dispatch('GET', '/'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('catch-all loses to a shaped dynamic route', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    expect($d->dispatch('GET', '/files/x'))->toBe([Dispatcher::FOUND, 'files.show', ['name' => 'x']]);
    expect($d->dispatch('GET', '/files/a/b/c'))->toBe([Dispatcher::FOUND, 'files.catchAll', ['path' => 'a/b/c']]);
})->with('modes');

test('catch-alls are tried most specific prefix first', function (string $mode): void {
    $d = dispatcherFor(routerWith([
        ['GET', '/f/{all*}', 'f'],
        ['GET', '/f/img/{rest*}', 'img'],
        ['GET', '/f/{kind}/raw/{rest*}', 'raw'],
        ['GET', '/{any*}', 'root'],
    ]), $mode);

    expect($d->dispatch('GET', '/f/img/a/b'))->toBe([Dispatcher::FOUND, 'img', ['rest' => 'a/b']]);
    expect($d->dispatch('GET', '/f/doc/raw/z'))->toBe([Dispatcher::FOUND, 'raw', ['kind' => 'doc', 'rest' => 'z']]);
    expect($d->dispatch('GET', '/f/doc/other'))->toBe([Dispatcher::FOUND, 'f', ['all' => 'doc/other']]);
    expect($d->dispatch('GET', '/g/h'))->toBe([Dispatcher::FOUND, 'root', ['any' => 'g/h']]);
    // /f/img/ has an empty remainder for the img catch-all, so the next most specific one answers.
    expect($d->dispatch('GET', '/f/img/'))->toBe([Dispatcher::FOUND, 'f', ['all' => 'img/']]);
})->with('modes');

test('head falls back to get when unregistered', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/x', 'x.get'], ['GET', '/y/{id}', 'y.get']]), $mode);

    expect($d->dispatch('HEAD', '/x'))->toBe([Dispatcher::FOUND, 'x.get', []]);
    expect($d->dispatch('HEAD', '/y/3'))->toBe([Dispatcher::FOUND, 'y.get', ['id' => '3']]);
})->with('modes');

test('explicit head route wins over get fallback', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    expect($d->dispatch('HEAD', '/onlyget'))->toBe([Dispatcher::FOUND, 'onlyget.head', []]);
    expect($d->dispatch('HEAD', '/withhead'))->toBe([Dispatcher::FOUND, 'withhead.get', []]);
})->with('modes');

test('method not allowed for static path registered under a different method', function (string $mode): void {
    $d = dispatcherFor(routerWith([['POST', '/x', 'x.post']]), $mode);

    expect($d->dispatch('GET', '/x'))->toBe([Dispatcher::METHOD_NOT_ALLOWED, ['POST']]);
})->with('modes');

test('method not allowed lists every allowed method in registration order', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    expect($d->dispatch('DELETE', '/x'))->toBe([Dispatcher::METHOD_NOT_ALLOWED, ['GET', 'POST']]);
})->with('modes');

test('method not allowed across the dynamic tier with multiple allowed methods', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    expect($d->dispatch('DELETE', '/u/1'))->toBe([Dispatcher::METHOD_NOT_ALLOWED, ['GET', 'POST']]);
})->with('modes');

test('method not allowed across the dynamic tier with a single allowed method', function (string $mode): void {
    $d = dispatcherFor(routerWith([['POST', '/u/{id}', 'u.post']]), $mode);

    expect($d->dispatch('GET', '/u/1'))->toBe([Dispatcher::METHOD_NOT_ALLOWED, ['POST']]);
})->with('modes');

test('method not allowed also covers catch-all routes', function (string $mode): void {
    $d = dispatcherFor(routerWith([['PUT', '/up/{path*}', 'put']]), $mode);

    expect($d->dispatch('GET', '/up/a/b'))->toBe([Dispatcher::METHOD_NOT_ALLOWED, ['PUT']]);
    expect($d->dispatch('GET', '/up/'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('a shape that matches no route is a plain 404', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    expect($d->dispatch('GET', '/nope/x/y/z/q'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('a router with no dynamic routes still answers 404 and 405', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/only', 'only']]), $mode);

    expect($d->dispatch('GET', '/other'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('POST', '/only'))->toBe([Dispatcher::METHOD_NOT_ALLOWED, ['GET']]);
})->with('modes');

test('an empty router answers 404', function (string $mode): void {
    $d = dispatcherFor(new Router(), $mode);

    expect($d->dispatch('GET', '/anything'))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('GET', ''))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('identical pattern under different methods is independent', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/shared/{id}', 'get.shared'], ['POST', '/shared/{id}', 'post.shared']]), $mode);

    expect($d->dispatch('GET', '/shared/1'))->toBe([Dispatcher::FOUND, 'get.shared', ['id' => '1']]);
    expect($d->dispatch('POST', '/shared/1'))->toBe([Dispatcher::FOUND, 'post.shared', ['id' => '1']]);
})->with('modes');

test('the 31st route at one position is still reachable', function (string $mode): void {
    $router = new Router();
    for ($i = 0; $i < 31; $i++) {
        $router->add('GET', "/api/{x:val{$i}}", "handler{$i}");
    }
    $d = dispatcherFor($router, $mode);

    expect($d->dispatch('GET', '/api/val30'))->toBe([Dispatcher::FOUND, 'handler30', ['x' => 'val30']]);
    expect($d->dispatch('GET', '/api/val0'))->toBe([Dispatcher::FOUND, 'handler0', ['x' => 'val0']]);
    expect($d->dispatch('GET', '/api/val31'))->toBe([Dispatcher::NOT_FOUND]);
})->with('modes');

test('percent encoding is left untouched', function (string $mode): void {
    $d = dispatcherFor(buildSampleRouter(), $mode);

    expect($d->dispatch('GET', '/users/a%2Fb'))->toBe([Dispatcher::FOUND, 'users.show', ['id' => 'a%2Fb']]);
})->with('modes');

test('method casing is normalized at add time', function (string $mode): void {
    $d = dispatcherFor(routerWith([['get', '/x', 'handler']]), $mode);

    expect($d->dispatch('GET', '/x'))->toBe([Dispatcher::FOUND, 'handler', []]);
    expect($d->dispatch('get', '/x'))->toBe([Dispatcher::METHOD_NOT_ALLOWED, ['GET']]);
})->with('modes');

test('nasty strings survive in handlers and literals', function (string $mode): void {
    $nasty = "it's \"q\" \$x \\ \\' ?> <?php {\$y} \n end";
    $d = dispatcherFor(routerWith([
        ['GET', "/lit's/\$dollar/back\\slash/?>/{id}", $nasty],
        ['GET', "/mix-'\"\$-{id}-\\.x", 'mix'],
        ['GET', "/static'\$\\?>", $nasty . '2'],
        ['GET', "/k/{v:[a-z']+}", 'quote-constraint'],
    ]), $mode);

    expect($d->dispatch('GET', "/lit's/\$dollar/back\\slash/?>/7"))->toBe([Dispatcher::FOUND, $nasty, ['id' => '7']]);
    expect($d->dispatch('GET', "/mix-'\"\$-5-\\.x"))->toBe([Dispatcher::FOUND, 'mix', ['id' => '5']]);
    expect($d->dispatch('GET', "/static'\$\\?>"))->toBe([Dispatcher::FOUND, $nasty . '2', []]);
    expect($d->dispatch('GET', "/k/ab'c"))->toBe([Dispatcher::FOUND, 'quote-constraint', ['v' => "ab'c"]]);
    expect($d->dispatch('GET', "/k/ab'1"))->toBe([Dispatcher::NOT_FOUND]);
    expect($d->dispatch('POST', "/static'\$\\?>"))->toBe([Dispatcher::METHOD_NOT_ALLOWED, ['GET']]);
})->with('modes');

test('non-string handlers survive both modes', function (string $mode): void {
    $router = new Router();
    $router->add('GET', '/a/{x}', ['Ctl', 'show']);
    $router->add('GET', '/b/{x}', 7);
    $router->add('GET', '/c', [1.5, true, false, ['n' => null]]);
    $d = dispatcherFor($router, $mode);

    expect($d->dispatch('GET', '/a/1'))->toBe([Dispatcher::FOUND, ['Ctl', 'show'], ['x' => '1']]);
    expect($d->dispatch('GET', '/b/1'))->toBe([Dispatcher::FOUND, 7, ['x' => '1']]);
    expect($d->dispatch('GET', '/c'))->toBe([Dispatcher::FOUND, [1.5, true, false, ['n' => null]], []]);
})->with('modes');

// Registration-time and compile-time validation.

test('null handler throws at add time', function (): void {
    expect(fn () => (new Router())->add('GET', '/x', null))->toThrow(InvalidArgumentException::class);
});

test('invalid add arguments throw at add time', function (): void {
    $router = new Router();

    expect(fn () => $router->add([], '/x', 'h'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $router->add('', '/x', 'h'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $router->add('GET', 'x', 'h'))->toThrow(InvalidArgumentException::class);
    expect(fn () => $router->add('GET', '', 'h'))->toThrow(InvalidArgumentException::class);
});

test('duplicate static route throws at compile time', function (string $mode): void {
    $router = routerWith([['GET', '/dup', 'first'], ['GET', '/dup', 'second']]);

    expect(fn () => dispatcherFor($router, $mode))->toThrow(LogicException::class);
})->with('modes');

test('duplicate dynamic pattern throws at compile time', function (string $mode): void {
    $router = routerWith([['GET', '/dup/{id}', 'first'], ['GET', '/dup/{other}', 'second']]);

    expect(fn () => dispatcherFor($router, $mode))->toThrow(LogicException::class);
})->with('modes');

test('equivalent digit constraints count as the same shape', function (string $mode): void {
    $router = routerWith([['GET', '/d/{n:[0-9]+}', 'first'], ['GET', '/d/{m:\d+}', 'second']]);

    expect(fn () => dispatcherFor($router, $mode))->toThrow(LogicException::class);
})->with('modes');

test('duplicate catch-all throws at compile time', function (string $mode): void {
    $router = routerWith([['GET', '/dup/{a*}', 'first'], ['GET', '/dup/{b*}', 'second']]);

    expect(fn () => dispatcherFor($router, $mode))->toThrow(LogicException::class);
})->with('modes');

test('a shape repeated for one method of a multi-method route throws', function (string $mode): void {
    $router = routerWith([['GET', '/dup/{a}', 'first']]);
    $router->add(['POST', 'GET'], '/dup/{b}', 'second');

    expect(fn () => dispatcherFor($router, $mode))->toThrow(LogicException::class);
})->with('modes');

test('duplicate placeholder name throws at compile time', function (string $mode): void {
    $router = routerWith([['GET', '/x/{a}/{a}', 'handler']]);

    expect(fn () => dispatcherFor($router, $mode))->toThrow(InvalidArgumentException::class);
})->with('modes');

test('wildcard name colliding with a preceding placeholder throws at compile time', function (string $mode): void {
    $router = routerWith([['GET', '/x/{id}/{id*}', 'handler']]);

    expect(fn () => dispatcherFor($router, $mode))->toThrow(InvalidArgumentException::class);
})->with('modes');

test('capturing group in constraint throws at compile time', function (string $mode): void {
    $router = routerWith([['GET', '/x/{id:(\d+)}', 'handler']]);

    expect(fn () => dispatcherFor($router, $mode))->toThrow(InvalidArgumentException::class);
})->with('modes');

test('a non-capturing group in a constraint is accepted', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/x/{id:(?:ab)+}', 'handler']]), $mode);

    expect($d->dispatch('GET', '/x/abab'))->toBe([Dispatcher::FOUND, 'handler', ['id' => 'abab']]);
})->with('modes');

test('slash matching constraint throws at compile time', function (string $mode): void {
    $router = routerWith([['GET', '/x/{p:.+}', 'handler']]);

    expect(fn () => dispatcherFor($router, $mode))->toThrow(InvalidArgumentException::class);
})->with('modes');

test('an invalid regular expression in a constraint throws at compile time', function (string $mode): void {
    $router = routerWith([['GET', '/x/{p:[a-}', 'handler']]);

    expect(fn () => dispatcherFor($router, $mode))->toThrow(InvalidArgumentException::class, 'not a valid regular expression');
})->with('modes');

test('catch-all not in final position throws at compile time', function (string $mode): void {
    $router = routerWith([['GET', '/x/{p*}/y', 'handler']]);

    expect(fn () => dispatcherFor($router, $mode))->toThrow(InvalidArgumentException::class);
})->with('modes');

test('constraint ending in a star quantifier is accepted', function (string $mode): void {
    $d = dispatcherFor(routerWith([['GET', '/x/{id:[0-9]*}', 'handler']]), $mode);

    expect($d->dispatch('GET', '/x/42'))->toBe([Dispatcher::FOUND, 'handler', ['id' => '42']]);
})->with('modes');

test('constraint containing a literal tilde throws a delimiter-specific message', function (string $mode): void {
    $router = routerWith([['GET', '/x/{tag:a~b}', 'handler']]);

    expect(fn () => dispatcherFor($router, $mode))
        ->toThrow(InvalidArgumentException::class, 'must not contain a literal "~"');
})->with('modes');

test('stray brace throws at compile time', function (string $mode): void {
    expect(fn () => dispatcherFor(routerWith([['GET', '/x/{', 'handler']]), $mode))
        ->toThrow(InvalidArgumentException::class);
    expect(fn () => dispatcherFor(routerWith([['GET', '/x/}y', 'handler']]), $mode))
        ->toThrow(InvalidArgumentException::class);
})->with('modes');

test('a pattern error surfaces from dispatch() on the first call', function (): void {
    $router = routerWith([['GET', '/x/{a}/{a}', 'handler']]);

    expect(fn () => $router->dispatch('GET', '/x/1/2'))->toThrow(InvalidArgumentException::class);
});

// Router behaviour.

test('add after dispatch is visible on the next dispatch', function (): void {
    $router = new Router();
    $router->add('GET', '/first', 'first');

    expect($router->dispatch('GET', '/first'))->toBe([Dispatcher::FOUND, 'first', []]);

    $router->add('GET', '/second/{id}', 'second');

    expect($router->dispatch('GET', '/second/1'))->toBe([Dispatcher::FOUND, 'second', ['id' => '1']]);
    expect($router->dispatch('GET', '/first'))->toBe([Dispatcher::FOUND, 'first', []]);
});

test('the router exposes the same result constants as the dispatcher', function (): void {
    expect(Router::NOT_FOUND)->toBe(0);
    expect(Router::FOUND)->toBe(1);
    expect(Router::METHOD_NOT_ALLOWED)->toBe(2);
});

test('closure and object handlers work in memory', function (): void {
    $closure = static fn (string $id): string => "closure {$id}";
    $object = new ArrayObject([1]);

    $router = new Router();
    $router->add('GET', '/c/{id}', $closure);
    $router->add('GET', '/o', $object);
    $router->add('GET', '/oo/{id}', $object);

    $result = $router->dispatch('GET', '/c/9');
    expect($result[0])->toBe(Dispatcher::FOUND);
    expect($result[1])->toBe($closure);
    expect($result[2])->toBe(['id' => '9']);
    expect($router->dispatch('GET', '/o')[1])->toBe($object);
    expect($router->dispatch('GET', '/oo/1')[1])->toBe($object);
});

test('attach registers routes from attributes', function (string $mode): void {
    $router = new Router();
    $router->attach(AttributeController::class);
    $d = dispatcherFor($router, $mode);

    expect($d->dispatch('GET', '/attr/42'))
        ->toBe([Dispatcher::FOUND, [AttributeController::class, 'show'], ['id' => '42']]);
    expect($d->dispatch('GET', '/attr/create'))
        ->toBe([Dispatcher::FOUND, [AttributeController::class, 'create'], []]);
    expect($d->dispatch('POST', '/attr/create'))
        ->toBe([Dispatcher::FOUND, [AttributeController::class, 'create'], []]);
})->with('modes');

test('attach on a class without attributes registers nothing', function (): void {
    $router = new Router();
    $router->attach(PlainController::class);

    expect($router->dispatch('GET', '/'))->toBe([Dispatcher::NOT_FOUND]);
});

// Compiled files.

test('a compiled file dispatches exactly like the in-memory router', function (): void {
    $router = buildSampleRouter();
    $path = tempFile();
    $router->compileToFile($path);
    $compiled = Router::fromCompiledFile($path);
    unlink($path);

    $cases = [
        ['GET', '/health'], ['GET', '/health?x=1'], ['GET', ''], ['GET', 'health'], ['GET', '/'],
        ['GET', '/users/42'], ['GET', '/users/1/orders/2'], ['GET', '/users/abc'], ['GET', '/img-7.png'],
        ['GET', '/users/me'], ['GET', '/posts/1'], ['GET', '/files/a/b/c'], ['GET', '/files/'],
        ['GET', '/files/x'], ['HEAD', '/onlyget'], ['HEAD', '/withhead'], ['GET', '/x'], ['DELETE', '/x'],
        ['DELETE', '/u/1'], ['GET', '/nope/x/y/z/q'],
    ];
    foreach ($cases as [$method, $path]) {
        expect($compiled->dispatch($method, $path))->toBe($router->dispatch($method, $path));
    }
});

test('fromCompiledFile returns the generated dispatcher itself', function (): void {
    $path = tempFile();
    buildSampleRouter()->compileToFile($path);
    $compiled = Router::fromCompiledFile($path);
    unlink($path);

    expect($compiled)->toBeInstanceOf(Dispatcher::class);
    expect($compiled)->not->toBeInstanceOf(Router::class);
    expect(method_exists($compiled, 'add'))->toBeFalse();
    expect(method_exists($compiled, 'attach'))->toBeFalse();
});

test('a compiled file can be required twice in one process', function (): void {
    $path = tempFile();
    buildSampleRouter()->compileToFile($path);

    $first = Router::fromCompiledFile($path);
    $second = Router::fromCompiledFile($path);
    unlink($path);

    expect($first->dispatch('GET', '/users/9'))->toBe([Dispatcher::FOUND, 'users.show', ['id' => '9']]);
    expect($second->dispatch('GET', '/users/9'))->toBe([Dispatcher::FOUND, 'users.show', ['id' => '9']]);
});

test('compileToFile overwrites an existing file and leaves no temporary files', function (): void {
    $dir = sys_get_temp_dir() . '/sagitta_dir_' . bin2hex(random_bytes(4));
    mkdir($dir);
    $path = $dir . '/routes.php';

    routerWith([['GET', '/one', 'one']])->compileToFile($path);
    routerWith([['GET', '/two', 'two']])->compileToFile($path);
    $compiled = Router::fromCompiledFile($path);

    expect($compiled->dispatch('GET', '/two'))->toBe([Dispatcher::FOUND, 'two', []]);
    expect($compiled->dispatch('GET', '/one'))->toBe([Dispatcher::NOT_FOUND]);
    expect(scandir($dir))->toBe(['.', '..', 'routes.php']);

    unlink($path);
    rmdir($dir);
});

test('closure handler throws at compileToFile time', function (): void {
    $router = new Router();
    $router->add('GET', '/x', static fn () => 'handler');
    $path = tempFile();

    expect(fn () => $router->compileToFile($path))->toThrow(LogicException::class, 'Closure handlers cannot be cached');
    expect(is_file($path))->toBeFalse();
});

test('object handler nested in an array throws at compileToFile time', function (): void {
    $router = new Router();
    $router->add('GET', '/x/{id}', [new stdClass(), 'run']);

    expect(fn () => $router->compileToFile(tempFile()))
        ->toThrow(LogicException::class, 'Object handlers cannot be cached');
});

test('an unwritable path throws a RuntimeException', function (): void {
    $router = buildSampleRouter();

    expect(fn () => $router->compileToFile('/nonexistent-sagitta-dir/routes.php'))
        ->toThrow(RuntimeException::class);
});

test('loading a missing or foreign file throws a RuntimeException', function (): void {
    expect(fn () => Router::fromCompiledFile('/nonexistent-sagitta-dir/routes.php'))->toThrow(RuntimeException::class);

    $path = tempFile();
    file_put_contents($path, "<?php\nreturn 5;\n");

    expect(fn () => Router::fromCompiledFile($path))->toThrow(RuntimeException::class);

    unlink($path);
});
