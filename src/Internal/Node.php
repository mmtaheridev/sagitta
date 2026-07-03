<?php

declare(strict_types=1);

namespace Sagitta\Internal;

/**
 * Immutable per-method routing table: static paths, shape-bucketed dynamic
 * routes, and catch-all routes, ready for direct array-lookup matching.
 */
final readonly class Node
{
    public function __construct(
        /** @var array<string, mixed> exact path => handler */
        public array $static,
        /** @var array<int, array{0: array<string, list<array{0:string,1:list<array{0:mixed,1:list<string>}>}>>, 1: ?list<array{0:string,1:list<array{0:mixed,1:list<string>}>}>}> */
        public array $dynamic,
        /** @var list<array{0:string,1:list<array{0:mixed,1:list<string>}>}> */
        public array $wildcard,
    ) {
    }

    /** Packs the node back into a plain array so it can be var_export()-ed into a cache file. */
    public function toArray(): array
    {
        return [$this->static, $this->dynamic, $this->wildcard];
    }

    /** Rebuilds a Node from the plain array produced by toArray()/var_export(). */
    public static function fromArray(array $data): self
    {
        return new self($data[0], $data[1], $data[2]);
    }
}
