<?php

declare(strict_types=1);

/*
 * Differential test: random route tables and request paths are run through the
 * generated dispatcher (in memory and from a compiled file) and through a naive
 * reference matcher that applies the precedence rules explicitly. Seeds are
 * fixed, so a failure reproduces exactly.
 */

use PHPUnit\Framework\Assert;
use Sagitta\Router;
use Sagitta\Tests\Support\ReferenceMatcher;

const DIFF_LITERALS = ['a', 'b', 'c', 'docs', '10', '1e1', '010', '7', 'x-y', "it's", '$v', 'b\\s', '?>', '', 'img', 'Z'];
const DIFF_VALUES = ['a', 'b', 'c', 'docs', '10', '1e1', '010', '7', 'x-y', "it's", '$v', 'b\\s', '?>', '', 'img', 'Z',
    'abc', '5', '12', 'a1', 'ab', '1-2', 'img-3.png', 'x.y', 'cat', 'v9', '3-4', 'a-5.txt'];
/** Many siblings behind one shared first byte, so the generator emits a wide node. */
const DIFF_WIDE = ['w0', 'w1', 'w2', 'w3', 'w4', 'w5', 'w6', 'w7', 'w8', 'w9', 'w10', 'w11', 'w12', 'w13', 'w14', 'w15', 'w16', 'w17', 'w18', 'w19', 'w20', 'w21', 'w22', 'w23'];
const DIFF_CONSTRAINTS = ['[^/]+', '[^/]+', '[^/]+', '[0-9]+', '\d+', '[a-z]+', 'a|b', '[0-9]*', '[a-c0-9]{1,3}'];
const DIFF_METHODS = ['GET', 'GET', 'GET', 'POST', 'PUT', 'HEAD', '10'];

function diffPick(array $items): mixed
{
    return $items[mt_rand(0, count($items) - 1)];
}

function diffRenderPart(array $part): string
{
    if ($part[0] === 'lit') {
        return $part[1];
    }

    return $part[2] === '[^/]+' && mt_rand(0, 1) === 0 ? "{{$part[1]}}" : "{{$part[1]}:{$part[2]}}";
}

/** @return array a route spec, see ReferenceMatcher */
function diffRoute(int $index): array
{
    $segs = [];
    $count = mt_rand(0, 4);
    $var = 0;
    $wide = mt_rand(1, 100) <= 30;
    if ($wide) {
        $segs[] = ['lit', diffPick(DIFF_WIDE)];
        $segs[] = ['var', 'p' . $var++, diffPick(DIFF_CONSTRAINTS)];
        $count = mt_rand(0, 2);
    }
    for ($i = 0; $i < $count; $i++) {
        $roll = mt_rand(1, 100);
        if ($roll <= 45) {
            $segs[] = ['lit', diffPick(DIFF_LITERALS)];
        } elseif ($roll <= 85) {
            $segs[] = ['var', 'p' . $var++, diffPick(DIFF_CONSTRAINTS)];
        } else {
            $segs[] = ['mix', match (mt_rand(0, 2)) {
                0 => [['lit', 'img-'], ['var', 'p' . $var++, diffPick(DIFF_CONSTRAINTS)], ['lit', '.png']],
                1 => [['var', 'p' . $var++, diffPick(DIFF_CONSTRAINTS)], ['lit', '-'], ['var', 'p' . $var++, diffPick(DIFF_CONSTRAINTS)]],
                default => [['lit', 'v'], ['var', 'p' . $var++, diffPick(DIFF_CONSTRAINTS)]],
            }];
        }
    }
    $catch = mt_rand(1, 100) <= 15 ? 'rest' : null;
    if ($catch === null && $segs === []) {
        $segs[] = ['lit', diffPick(DIFF_LITERALS)];
    }

    $rendered = [];
    foreach ($segs as $seg) {
        $rendered[] = $seg[0] === 'mix' ? implode('', array_map('diffRenderPart', $seg[1])) : diffRenderPart($seg);
    }
    if ($catch !== null) {
        $rendered[] = '{rest*}';
    }

    $methods = [diffPick(DIFF_METHODS)];
    if (mt_rand(1, 100) <= 15) {
        $methods[] = diffPick(DIFF_METHODS);
        $methods = array_values(array_unique($methods));
    }

    return [
        'methods' => $methods,
        'segs' => $segs,
        'catch' => $catch,
        'handler' => "h{$index}'\"\$\\?>",
        'pattern' => '/' . implode('/', $rendered),
    ];
}

/** @return list<array> a table without duplicate shapes (those are a compile error by design) */
function diffTable(): array
{
    $routes = [];
    $taken = [];
    $target = mt_rand(3, 30) + (mt_rand(0, 3) === 0 ? 80 : 0);
    for ($attempt = 0; count($routes) < $target && $attempt < $target * 4; $attempt++) {
        $route = diffRoute(count($routes));
        $signature = ReferenceMatcher::tier($route) . '|' . implode("\x1f", array_map([ReferenceMatcher::class, 'shape'], $route['segs']));
        $clash = false;
        foreach ($route['methods'] as $method) {
            $clash = $clash || isset($taken[$method][$signature]);
        }
        if ($clash) {
            continue;
        }
        foreach ($route['methods'] as $method) {
            $taken[$method][$signature] = true;
        }
        $routes[] = $route;
    }

    return $routes;
}

/** @return list<string> */
function diffPaths(array $routes): array
{
    $paths = ['', '/', '//', 'a', '/a/', '/a//b', '/10', '/1e1', '/a/b/c/d/e'];
    for ($i = 0; $i < 260; $i++) {
        $route = diffPick($routes);
        $parts = [];
        foreach ($route['segs'] as $seg) {
            $parts[] = match ($seg[0]) {
                'lit' => $seg[1],
                'var' => diffPick(DIFF_VALUES),
                default => implode('', array_map(
                    static fn (array $p): string => $p[0] === 'lit' ? $p[1] : diffPick(['1', 'abc', '5', 'a', 'b', '']),
                    $seg[1],
                )),
            };
        }
        if ($route['catch'] !== null) {
            $parts[] = implode('/', array_map(static fn (): string => diffPick(DIFF_VALUES), range(0, mt_rand(0, 2))));
        }
        $path = '/' . implode('/', $parts);
        $path = match (mt_rand(0, 9)) {
            0 => $path . '/',
            1 => $path . '/' . diffPick(DIFF_VALUES),
            2 => substr($path, 0, (int) strrpos($path, '/')),
            3 => substr($path, 1),
            4 => '/' . $path,
            5 => preg_replace('~/[^/]*$~', '/' . diffPick(DIFF_VALUES), $path),
            default => $path,
        };
        $paths[] = $path;
    }

    return $paths;
}

/** Runs one seeded workload; returns [found, notFound, methodNotAllowed] counts. */
function runDifferential(int $seed, string $mode): array
{
    mt_srand($seed);
    $routes = diffTable();
    $paths = diffPaths($routes);

    $router = new Router();
    foreach ($routes as $route) {
        $router->add($route['methods'], $route['pattern'], $route['handler']);
    }
    $dispatcher = dispatcherFor($router, $mode);
    $reference = new ReferenceMatcher($routes);

    $counts = [0, 0, 0];
    foreach ($paths as $path) {
        foreach ([diffPick(DIFF_METHODS), diffPick(['GET', 'HEAD', 'POST', 'DELETE'])] as $method) {
            $expected = $reference->dispatch($method, $path);
            $counts[$expected[0] === 1 ? 0 : ($expected[0] === 0 ? 1 : 2)]++;
            Assert::assertSame(
                $expected,
                $dispatcher->dispatch($method, $path),
                "seed {$seed} ({$mode}): {$method} " . json_encode($path) . " with routes:\n"
                . implode("\n", array_map(static fn (array $r): string => implode(',', $r['methods']) . ' ' . $r['pattern'], $routes)),
            );
        }
    }

    return $counts;
}

dataset('seeds', range(1, 60));

test('the generated dispatcher agrees with the reference matcher', function (int $seed, string $mode): void {
    runDifferential($seed, $mode);
})->with('seeds')->with('modes');

test('the random workload exercises every outcome', function (): void {
    $totals = [0, 0, 0];
    foreach (range(1, 60) as $seed) {
        foreach (runDifferential($seed, 'memory') as $i => $n) {
            $totals[$i] += $n;
        }
    }

    expect($totals[0])->toBeGreaterThan(2000);
    expect($totals[1])->toBeGreaterThan(2000);
    expect($totals[2])->toBeGreaterThan(300);
    fwrite(STDERR, '');
});
