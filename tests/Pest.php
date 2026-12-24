<?php

declare(strict_types=1);

use Sagitta\Dispatcher;
use Sagitta\Router;

/*
 * Pest bootstrap. Correctness cases run twice: once against the dispatcher the
 * router builds in memory and once against the same routes written to a file
 * and loaded back, because both must behave identically.
 */

uses()->in(__DIR__);

dataset('modes', ['memory', 'file']);

/** Builds the dispatcher for the routes in $router, in memory or through a compiled file. */
function dispatcherFor(Router $router, string $mode): Dispatcher
{
    if ($mode === 'memory') {
        return $router->compile();
    }

    $path = tempFile();
    try {
        $router->compileToFile($path);

        return Router::fromCompiledFile($path);
    } finally {
        if (is_file($path)) {
            unlink($path);
        }
    }
}

/** A unique path in the system temp directory; nothing is created there. */
function tempFile(): string
{
    return sys_get_temp_dir() . '/sagitta_' . bin2hex(random_bytes(6)) . '.php';
}
