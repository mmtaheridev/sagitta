<?php

declare(strict_types=1);

/**
 * Router benchmark: Sagitta against widely used PHP routers (FastRoute, Symfony, pecee, AltoRouter,
 * Aura.Router, Klein, bramus/router).
 *
 *   php benchmark/run.php [--repeats=5] [--cpu=2]
 *
 * Every measurement runs in its own PHP process (one router per process, so no
 * router warms or pollutes another), under three engine configurations: opcache
 * off, opcache on, opcache with the tracing JIT. Each process first checks that
 * every route in the table resolves to the right handler and parameters, then
 * times a batch of dispatches per scenario and reports the median batch. The
 * parent repeats each process and reports the median of the repeats.
 *
 * A second measurement, mixed traffic, requests every route of a table with three
 * random-valued URLs in shuffled order, so the branch predictor cannot learn one URL.
 * A router is dropped from a mixed table when it is too slow to finish or resolves a request to the wrong route.
 *
 * Writes benchmark/results/latest.md and latest.json.
 */

// Some routers raise PHP 8 deprecations from their own code; they would corrupt the JSON a worker prints.
if (in_array('--worker', array_map(static fn (string $a): string => explode('=', $a)[0], $argv ?? []), true)) {
    ini_set('display_errors', '0');
    error_reporting(E_ALL & ~E_DEPRECATED & ~E_USER_DEPRECATED);
}

require __DIR__ . '/vendor/autoload.php';
require __DIR__ . '/routers.php';
require __DIR__ . '/tables.php';

/** Routers that cannot tell a wrong method from an unknown path; their 405 scenario is not timed. */
const WITHOUT_405 = ['altorouter', 'bramus'];
const SLOW_PASS_NS = 2_000_000_000;

const BATCH = 200;
const BATCHES = 150;
const WARMUP_BATCHES = 50;

// file_update_protection=0 lets opcache cache the compiled-route files these runs write a moment before loading them.
const CONFIGS = [
    'opcache off' => ['-d', 'opcache.enable_cli=0'],
    'opcache on' => ['-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0', '-d', 'opcache.jit=disable'],
    'opcache + JIT' => ['-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0', '-d', 'opcache.jit=tracing', '-d', 'opcache.jit_buffer_size=64M'],
];

/** name => [method, path, expected handler | null for 404 | 'M' for 405] */
const SCENARIOS = [
    'static, first route' => ['GET', '/health', 'probe.static.first'],
    'static, last route' => ['GET', '/api/v1/audits/export', 'probe.static.last'],
    'dynamic, first route' => ['GET', '/api/v1/users/1', 'probe.dynamic.first'],
    'dynamic, own first segment' => ['GET', '/widgets/1', 'probe.dynamic.distinct'],
    'dynamic, middle' => ['GET', '/api/v1/orders/1/status', 'probe.dynamic.middle'],
    'dynamic, three params' => ['GET', '/api/v1/users/1/orders/2/comments/3', 'probe.multi.deep'],
    'dynamic, last route' => ['GET', '/api/v1/audits/1/detail', 'probe.dynamic.last'],
    'catch-all' => ['GET', '/api/v1/files/a/b/c', 'files.catchAll'],
    '404' => ['GET', '/api/v1/does-not-exist/totally/unknown/path/shape', null],
    '405' => ['DELETE', '/health', 'M'],
];

/** Fills placeholders with 1, 2, 3 ... and returns [url, expected params]. */
function instantiate(string $path): array
{
    $n = 0;
    $params = [];
    $url = preg_replace_callback('~\{(\w+)(\*|:[^{}]*)?\}~', static function (array $m) use (&$n, &$params): string {
        $value = ($m[2] ?? '') === '*' ? 'a/b/c' : (string) ++$n;
        $params[$m[1]] = $value;

        return $value;
    }, $path);

    return [$url, $params];
}

function sorted(array $values): array
{
    ksort($values);

    return $values;
}

/** Refuses to time a router that gives a wrong answer for any route or scenario. */
function verify(string $label, object $router, Closure $norm, array $routes, bool $reports405): void
{
    foreach ($routes as $route) {
        [$url, $params] = instantiate($route['path']);
        [$status, $handler, $got] = $norm($router->dispatch($route['method'], $url));
        if ($status !== 1 || $handler !== $route['name'] || ($got !== null && sorted($got) !== sorted($params))) {
            fwrite(STDERR, "{$label}: {$route['method']} {$url} resolved wrongly: " . json_encode([$status, $handler, $got]) . "\n");
            exit(2);
        }
    }
    foreach (SCENARIOS as $name => [$method, $url, $expected]) {
        [$status, $handler] = $norm($router->dispatch($method, $url));
        $ok = match ($expected) {
            null => $status === 0,
            'M' => $status === ($reports405 ? 2 : 0),
            default => $status === 1 && $handler === $expected,
        };
        if (!$ok) {
            fwrite(STDERR, "{$label}: scenario '{$name}' answered " . json_encode([$status, $handler]) . "\n");
            exit(2);
        }
    }
}

/** Median nanoseconds per call over batched runs. */
function timeDispatch(object $router, string $method, string $path): float
{
    // Slow routers get smaller batches so one scenario never takes more than a few seconds.
    $start = hrtime(true);
    for ($i = 0; $i < 20; $i++) {
        $router->dispatch($method, $path);
    }
    $batch = max(5, min(BATCH, intdiv(1_000_000 * 20, max(1, hrtime(true) - $start))));

    $samples = [];
    for ($b = 0; $b < BATCHES; $b++) {
        $start = hrtime(true);
        for ($i = 0; $i < $batch; $i++) {
            $router->dispatch($method, $path);
        }
        $samples[] = (hrtime(true) - $start) / $batch;
    }
    $samples = array_slice($samples, WARMUP_BATCHES);
    sort($samples);

    return $samples[intdiv(count($samples), 2)];
}

function median(array $values): float
{
    sort($values);

    return (float) $values[intdiv(count($values), 2)];
}

/** Median milliseconds of five runs of $step, after one discarded warm-up run. */
function timeStep(Closure $step): float
{
    $step();
    $times = [];
    for ($i = 0; $i < 5; $i++) {
        $start = hrtime(true);
        $step();
        $times[] = (hrtime(true) - $start) / 1e6;
    }

    return median($times);
}

/** Child process: one router, one configuration; prints a JSON result. */
function worker(string $key): void
{
    $routes = require __DIR__ . '/routes.php';
    $dir = sys_get_temp_dir() . '/sagitta-bench-' . getmypid();
    mkdir($dir);
    [$label, $cold, $warm, $norm] = routers($routes, $dir)[$key];

    $router = $cold();
    $setup = ['build_ms' => timeStep($cold), 'load_ms' => $warm === null ? null : timeStep($warm)];
    $router = $warm === null ? $router : $warm();

    $reports405 = !in_array($key, WITHOUT_405, true);
    verify($label, $router, $norm, $routes, $reports405);
    $ns = [];
    foreach (SCENARIOS as $name => [$method, $path]) {
        $ns[$name] = (string) $name === '405' && !$reports405 ? null : timeDispatch($router, $method, $path);
    }

    array_map('unlink', glob("{$dir}/*") ?: []);
    rmdir($dir);
    echo json_encode(['ns' => $ns, 'setup' => $setup]);
}

/** Child process: one router on one mixed-traffic table; prints median ns per dispatch. */
function mixedWorker(string $key, string $table): void
{
    $routes = mixedTables()[$table];
    $dir = sys_get_temp_dir() . '/sagitta-bench-' . getmypid();
    mkdir($dir);
    [$label, $cold, $warm, $norm] = routers($routes, $dir)[$key];
    $router = $cold();
    $router = $warm === null ? $router : $warm();

    mt_srand(7);
    $requests = [];
    $verifyStart = hrtime(true);
    foreach ($routes as $route) {
        for ($i = 0; $i < 3; $i++) {
            $url = translate($route['path'], static fn (string $name, ?string $constraint): string => str_contains($constraint ?? '', 'a-z') ? 'bob' : (string) mt_rand(1, 99999));
            [$status, $handler] = $norm($router->dispatch($route['method'], $url));
            if ($status !== 1 || $handler !== $route['name']) {
                // Not a harness fault: the router's own matching picked another route. Report instead of timing it.
                array_map('unlink', glob("{$dir}/*") ?: []);
                rmdir($dir);
                echo json_encode(['omit' => "it answered {$route['method']} {$url} with " . ($status === 1 ? "the handler of {$handler}, not {$route['name']}" : 'status ' . $status)]);

                return;
            }
            $requests[] = [$route['method'], $url];
        }
    }
    $pass = hrtime(true) - $verifyStart;
    shuffle($requests);

    // A router that needs seconds per pass is dropped; the others get as many passes as fit a few seconds.
    $passes = $pass > SLOW_PASS_NS ? 0 : max(6, min(60, intdiv(3_000_000_000, max(1, $pass))));
    $samples = [];
    for ($i = 0; $i < $passes; $i++) {
        $start = hrtime(true);
        foreach ($requests as [$method, $url]) {
            $router->dispatch($method, $url);
        }
        $samples[] = (hrtime(true) - $start) / count($requests);
    }

    array_map('unlink', glob("{$dir}/*") ?: []);
    rmdir($dir);
    echo json_encode($passes === 0 ? ['omit' => 'one pass over ' . count($requests) . ' requests took ' . round($pass / 1e9, 1) . ' s'] : median(array_slice($samples, intdiv($passes, 3))));
}

/** Runs one child process and returns its decoded JSON output. */
function child(array $command, string $what): mixed
{
    exec(implode(' ', array_map('escapeshellarg', $command)), $output, $code);
    $result = json_decode((string) end($output), true);
    if ($code !== 0 || $result === null) {
        fwrite(STDERR, "{$what} failed (exit {$code})\n");
        exit(1);
    }

    return $result;
}

/** Parent process: runs every router under every configuration and writes the reports. */
function main(array $options): void
{
    $repeats = (int) ($options['repeats'] ?? 5);
    $cpu = $options['cpu'] ?? '2';
    $pin = trim((string) shell_exec('command -v taskset')) !== '' ? ['taskset', '-c', $cpu] : [];
    $labels = array_map(static fn (array $r): string => $r[0], routers([], ''));

    $runs = [];
    $mixed = [];
    $omitted = [];
    foreach (CONFIGS as $config => $flags) {
        for ($repeat = 1; $repeat <= $repeats; $repeat++) {
            foreach (array_keys($labels) as $key) {
                $base = [...$pin, PHP_BINARY, ...$flags, __FILE__, "--worker={$key}"];
                $runs[$config][$key][] = child($base, "{$key} ({$config})");
                foreach (array_keys(mixedTables()) as $table) {
                    if (isset($omitted[$config][$key][$table])) {
                        continue;
                    }
                    $result = child([...$base, "--table={$table}"], "{$key} on {$table} ({$config})");
                    if (is_array($result)) {
                        $omitted[$config][$key][$table] = $result['omit'];
                    } else {
                        $mixed[$config][$key][$table][] = $result;
                    }
                }
                fwrite(STDERR, sprintf("%s run %d/%d %s\n", $config, $repeat, $repeats, $key));
            }
        }
    }

    $summary = [];
    foreach ($runs as $config => $byRouter) {
        foreach ($byRouter as $key => $list) {
            foreach (array_keys(SCENARIOS) as $scenario) {
                $values = array_filter(array_column(array_column($list, 'ns'), $scenario), static fn (mixed $v): bool => $v !== null);
                $summary[$config][$key]['ns'][$scenario] = $values === [] ? null : median($values);
            }
            foreach ($mixed[$config][$key] ?? [] as $table => $values) {
                $summary[$config][$key]['mixed'][$table] = median($values);
            }
            foreach ($omitted[$config][$key] ?? [] as $table => $why) {
                $summary[$config][$key]['omitted'][$table] = $why;
            }
            foreach (['build_ms', 'load_ms'] as $step) {
                $values = array_column(array_column($list, 'setup'), $step);
                $summary[$config][$key]['setup'][$step] = $values[0] === null ? null : median($values);
            }
        }
    }

    $meta = [
        'date' => date('c'), 'php' => PHP_VERSION, 'routes' => count(require __DIR__ . '/routes.php'), 'repeats' => $repeats,
        'cpu' => trim((string) shell_exec("grep -m1 'model name' /proc/cpuinfo | cut -d: -f2")), 'pinned_to_cpu' => $pin === [] ? null : $cpu,
        'batch' => (BATCHES - WARMUP_BATCHES) . ' timed batches of up to ' . BATCH . ' calls',
    ];
    @mkdir(__DIR__ . '/results');
    file_put_contents(__DIR__ . '/results/latest.json', json_encode(['meta' => $meta, 'labels' => $labels, 'results' => $summary], JSON_PRETTY_PRINT) . "\n");
    file_put_contents(__DIR__ . '/results/latest.md', markdown($meta, $labels, $summary));
}

/** Table cells for one row: the fastest bold, missing values as a dash. */
function cells(array $values): string
{
    $best = min(array_filter($values, static fn (mixed $v): bool => $v !== null));

    return implode(' | ', array_map(
        static fn (?float $v): string => $v === null ? '—' : ($v === $best ? sprintf('**%.0f**', $v) : sprintf('%.0f', $v)),
        $values,
    ));
}

function markdown(array $meta, array $labels, array $summary): string
{
    $md = "# Benchmark results\n\nThese are the widely used PHP routers, compared on one shared route table of {$meta['routes']} routes. "
        . "League Route and Slim match with FastRoute, so the FastRoute columns stand for them too. The numbers describe this table, "
        . "these workloads and this machine; they do not rank routers in general.\n\n"
        . "PHP {$meta['php']}, {$meta['cpu']}; median of {$meta['repeats']} processes, each the median of {$meta['batch']}. "
        . "Times are nanoseconds per dispatch; lower is better, the fastest in each row is bold.\n\n"
        . "- Klein and bramus/router can only run a callback, so each route gets a trivial one. Klein also keeps scanning the remaining routes after a match, which is its default. Klein, Aura.Router and pecee also build their request "
        . "object (and Klein a response) as their API requires; the request is reused while the URL is unchanged.\n"
        . "- AltoRouter and bramus/router cannot tell a wrong method from an unknown path, so their 405 cell is a dash.\n";
    foreach ($summary as $config => $byRouter) {
        $md .= "\n## {$config}\n\n| scenario | " . implode(' | ', $labels) . " |\n|---|" . str_repeat('---:|', count($labels)) . "\n";
        foreach (array_keys(SCENARIOS) as $scenario) {
            $md .= "| {$scenario} | " . cells(array_map(static fn (string $key): ?float => $byRouter[$key]['ns'][$scenario], array_keys($labels))) . " |\n";
        }
    }
    $md .= "\n## Mixed traffic\n\nEvery route of a table requested with three random-valued URLs, shuffled with a fixed seed; nanoseconds per dispatch, "
        . "median of {$meta['repeats']} processes. Here the URL changes on every call, so request objects are rebuilt each time. "
        . "A router is dropped from a table when one pass over its requests takes more than 2 seconds or when its own matching resolves a request to the wrong route (the reason is listed below that config's table).\n";
    foreach ($summary as $config => $byRouter) {
        $md .= "\n### {$config}\n\n| table | " . implode(' | ', $labels) . " |\n|---|" . str_repeat('---:|', count($labels)) . "\n";
        foreach (array_keys($byRouter['sagitta-compiled']['mixed']) as $table) {
            $md .= "| {$table} | " . cells(array_map(static fn (string $key): ?float => $byRouter[$key]['mixed'][$table] ?? null, array_keys($labels))) . " |\n";
        }
        foreach ($labels as $key => $label) {
            foreach ($byRouter[$key]['omitted'] ?? [] as $table => $why) {
                $md .= "\n{$label} omitted on {$table}: {$why}.\n";
            }
        }
    }
    $md .= "\n## Setup time\n\nMedian of five runs in one process (autoloading excluded; opcache is per-process here, so load is a warm re-read). Build is route table to ready "
        . "router, including writing the cache file where the router has one; load reads that file back.\n";
    foreach ($summary as $config => $byRouter) {
        $md .= "\n### {$config}\n\n| router | build (ms) | load from file (µs) |\n|---|---:|---:|\n";
        foreach ($labels as $key => $label) {
            $setup = $byRouter[$key]['setup'];
            $md .= sprintf("| %s | %.2f | %s |\n", $label, $setup['build_ms'], $setup['load_ms'] === null ? 'n/a' : sprintf('%.1f', $setup['load_ms'] * 1000));
        }
    }

    return $md;
}

$options = getopt('', ['worker:', 'table:', 'repeats:', 'cpu:']);
if (isset($options['worker'])) {
    isset($options['table']) ? mixedWorker((string) $options['worker'], (string) $options['table']) : worker((string) $options['worker']);
} else {
    main($options);
}
