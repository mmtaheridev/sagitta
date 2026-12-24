<?php

declare(strict_types=1);

namespace Sagitta;

/**
 * Marks a controller method as a route. Read only at registration time by
 * Router::attach(); it carries no request-time behavior.
 *
 * PSR-4 requires this class to be named RouteAttribute (matching the file
 * name); use an import alias at the call site for the pretty #[Route(...)]
 * spelling:
 *
 *     use Sagitta\RouteAttribute as Route;
 *
 *     final class UserController
 *     {
 *         #[Route('GET', '/users/{id}')]
 *         public function show(string $id): string { ... }
 *     }
 */
#[\Attribute(\Attribute::TARGET_METHOD | \Attribute::IS_REPEATABLE)]
final readonly class RouteAttribute
{
    /** @param string|list<string> $methods */
    public function __construct(
        public string|array $methods,
        public string $path,
    ) {
    }
}
