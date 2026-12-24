<?php

declare(strict_types=1);

namespace Sagitta;

/**
 * The one operation every compiled routing table exposes, so a router built
 * at runtime and one loaded from a generated file are interchangeable.
 */
interface Dispatcher
{
    public const int NOT_FOUND = 0;
    public const int FOUND = 1;
    public const int METHOD_NOT_ALLOWED = 2;

    /**
     * Resolves a request path (no query string) to a result array.
     *
     * @return array{0:int}|array{0:int,1:mixed,2:array<string,string>}|array{0:int,1:list<string>}
     */
    public function dispatch(string $method, string $path): array;
}
