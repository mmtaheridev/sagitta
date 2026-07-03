<?php

declare(strict_types=1);

namespace Sagitta;

use Closure;
use InvalidArgumentException;
use LogicException;
use ReflectionClass;
use ReflectionMethod;
use Sagitta\Internal\Compiler;
use Sagitta\Internal\Matcher;
use Sagitta\Internal\Node;

/**
 * Public entry point: register routes with add()/attach(), then dispatch().
 */
final class Router
{
    public const int NOT_FOUND = 0;
    public const int FOUND = 1;
    public const int METHOD_NOT_ALLOWED = 2;

    /** @var list<array{0: list<string>, 1: string, 2: mixed}> raw registrations: [methods, pattern, handler] */
    private array $routes = [];

    private ?Matcher $matcher = null;

    /** True once loaded from a compiled cache file; further registration is rejected. */
    private bool $loadedFromFile = false;

    /** Appends a route registration; parsing/validation is deferred to compile time. */
    public function add(string|array $methods, string $pattern, mixed $handler): void
    {
        if ($this->loadedFromFile) {
            throw new LogicException('Cannot add routes to a router loaded from a compiled file.');
        }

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
        $this->matcher = null;
    }

    /** Scans a class's methods for #[RouteAttribute] and registers them; registration-time only. */
    public function attach(string $class): void
    {
        if ($this->loadedFromFile) {
            throw new LogicException('Cannot add routes to a router loaded from a compiled file.');
        }

        $ref = new ReflectionClass($class);
        foreach ($ref->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            foreach ($method->getAttributes(RouteAttribute::class) as $attr) {
                $route = $attr->newInstance();
                $this->add($route->methods, $route->path, [$class, $method->getName()]);
            }
        }
    }

    /**
     * Matches a method and URI against the compiled route table.
     *
     * Deliberate non-behavior: the URI is not passed through rawurldecode() (decoding policy is
     * the caller's choice), no trailing-slash normalization is applied ("/users" and "/users/"
     * are distinct routes), and $method is not uppercased here (only at add() time) — a
     * lowercase method simply won't match, since $_SERVER['REQUEST_METHOD'] is already uppercase
     * per the CGI spec.
     *
     * @return array{0:int}|array{0:int,1:mixed,2:array<string,string>}|array{0:int,1:list<string>}
     */
    public function dispatch(string $method, string $uri): array
    {
        $this->matcher ??= new Matcher(Compiler::compile($this->routes));

        $pos = strpos($uri, '?');
        if ($pos !== false) {
            $uri = substr($uri, 0, $pos);
        }
        if ($uri === '') {
            $uri = '/';
        } elseif ($uri[0] !== '/') {
            $uri = '/' . $uri;
        }

        return $this->matcher->match($method, $uri);
    }

    /** Compiles and writes the table as a pure-array PHP file for opcache-backed reuse across FPM requests. */
    public function compileToFile(string $path): void
    {
        $arrays = Compiler::compileToArrays($this->routes);

        foreach ($arrays as [$static, $dynamic, $wildcard]) {
            self::assertCacheableHandlers($static);
            self::assertCacheableHandlers($dynamic);
            self::assertCacheableHandlers($wildcard);
        }

        file_put_contents($path, "<?php\n\nreturn " . var_export($arrays, true) . ";\n", LOCK_EX);
    }

    /** Loads a table previously written by compileToFile(); bypasses add()/compile entirely. */
    public static function fromCompiledFile(string $path): self
    {
        $arrays = require $path;

        $nodes = [];
        foreach ($arrays as $method => $data) {
            $nodes[$method] = Node::fromArray($data);
        }

        $router = new self();
        $router->matcher = new Matcher($nodes);
        $router->loadedFromFile = true;

        return $router;
    }

    /** Recursively rejects Closure/object handlers, which var_export() cannot round-trip into a cache file. */
    private static function assertCacheableHandlers(mixed $value): void
    {
        if ($value instanceof Closure) {
            throw new LogicException('Closure handlers cannot be cached to file.');
        }

        if (is_object($value)) {
            throw new LogicException('Object handlers cannot be cached to file.');
        }

        if (is_array($value)) {
            foreach ($value as $item) {
                self::assertCacheableHandlers($item);
            }
        }
    }
}
