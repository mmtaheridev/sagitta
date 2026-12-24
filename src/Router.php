<?php

declare(strict_types=1);

namespace Sagitta;

use InvalidArgumentException;
use ReflectionClass;
use ReflectionMethod;
use RuntimeException;
use Sagitta\Internal\CodeGenerator;

/**
 * Public entry point: register routes with add()/attach(), then resolve
 * requests with dispatch().
 *
 * Registration only records routes. The first dispatch() turns them into a
 * generated dispatcher object, and any later add()/attach() discards it so
 * the next dispatch() rebuilds with the new route included. For production,
 * compileToFile() writes that generated code to disk so a worker can load it
 * with fromCompiledFile() and skip parsing entirely.
 */
final class Router implements Dispatcher
{
    /** @var list<array{0: list<string>, 1: string, 2: mixed}> raw registrations: [methods, pattern, handler] */
    private array $routes = [];

    private ?Dispatcher $dispatcher = null;

    /** Appends a route registration; parsing/validation is deferred to compile time. */
    public function add(string|array $methods, string $pattern, mixed $handler): void
    {
        $methodList = is_array($methods) ? $methods : [$methods];
        if ($methodList === []) {
            throw new InvalidArgumentException('At least one HTTP method must be provided.');
        }

        $normalized = [];
        foreach ($methodList as $method) {
            if ($method === '') {
                throw new InvalidArgumentException('HTTP method must not be empty.');
            }
            $normalized[] = strtoupper($method);
        }

        if ($handler === null) {
            throw new InvalidArgumentException('Route handlers must be non-null.');
        }

        if ($pattern === '' || $pattern[0] !== '/') {
            throw new InvalidArgumentException("Route pattern must start with \"/\", got \"{$pattern}\".");
        }

        $this->routes[] = [$normalized, $pattern, $handler];
        $this->dispatcher = null;
    }

    /** Scans a class's methods for #[RouteAttribute] and registers them; registration-time only. */
    public function attach(string $class): void
    {
        $ref = new ReflectionClass($class);
        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(RouteAttribute::class) as $attr) {
                $route = $attr->newInstance();
                $this->add($route->methods, $route->path, [$class, $method->getName()]);
            }
        }
    }

    /**
     * Matches a method and path against the registered routes.
     *
     * The path must not carry a query string. It is used as given: no decoding, no
     * trailing-slash normalization ("/users" and "/users/" are distinct), and the method
     * is not uppercased (only at add() time). A path that is empty or does not start
     * with "/" never matches.
     *
     * @return array{0:int}|array{0:int,1:mixed,2:array<string,string>}|array{0:int,1:list<string>}
     */
    public function dispatch(string $method, string $path): array
    {
        return ($this->dispatcher ??= CodeGenerator::compile($this->routes))->dispatch($method, $path);
    }

    /** Returns the generated dispatcher so a long-lived caller can skip this wrapper's extra call. */
    public function compile(): Dispatcher
    {
        return $this->dispatcher ??= CodeGenerator::compile($this->routes);
    }

    /** Writes the routing table as a PHP file for opcache-backed reuse across requests. */
    public function compileToFile(string $path): void
    {
        $source = CodeGenerator::source($this->routes);

        // Write beside the target and rename so a concurrent reader never sees a half-written file.
        $directory = dirname($path);
        if (!is_dir($directory) || !is_writable($directory)) {
            throw new RuntimeException("Cannot write compiled routes to \"{$path}\".");
        }

        $temporary = $path . '.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($temporary, $source) === false) {
            throw new RuntimeException("Cannot write compiled routes to \"{$path}\".");
        }
        if (!@rename($temporary, $path)) {
            @unlink($temporary);
            throw new RuntimeException("Cannot write compiled routes to \"{$path}\".");
        }
        if (function_exists('opcache_invalidate')) {
            @opcache_invalidate($path, true);
        }
    }

    /** Loads the dispatcher a previous compileToFile() wrote; nothing is parsed or compiled. */
    public static function fromCompiledFile(string $path): Dispatcher
    {
        if (!is_file($path)) {
            throw new RuntimeException("Compiled routes file \"{$path}\" does not exist.");
        }

        $dispatcher = require $path;
        if (!$dispatcher instanceof Dispatcher) {
            throw new RuntimeException("File \"{$path}\" is not a compiled routes file.");
        }

        return $dispatcher;
    }
}
