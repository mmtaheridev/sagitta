<?php

declare(strict_types=1);

namespace Sagitta\Internal;

use Sagitta\Router;

/**
 * Hot-path lookup: method partition, then static/dynamic/wildcard tiers.
 * Every allocation and lookup here is deliberate; see inline notes.
 */
final class Matcher
{
    /** @param array<string, Node> $nodes */
    public function __construct(private readonly array $nodes)
    {
    }

    /** @return array dispatch-result triple; see Router constants */
    public function match(string $method, string $path): array
    {
        $node = $this->nodes[$method] ?? null;
        if ($node !== null && ($result = $this->matchNode($node, $path)) !== null) {
            return $result;
        }

        if ($method === 'HEAD') {
            $node = $this->nodes['GET'] ?? null;
            if ($node !== null && ($result = $this->matchNode($node, $path)) !== null) {
                return $result;
            }
        }

        // Miss path only: probing every other method for the Allow header is
        // deliberately not optimized (rare relative to hits).
        $allowed = [];
        foreach ($this->nodes as $m => $n) {
            if ($m === $method) {
                continue;
            }
            if ($this->matchNode($n, $path) !== null) {
                $allowed[] = $m;
            }
        }

        return $allowed === [] ? [Router::NOT_FOUND] : [Router::METHOD_NOT_ALLOWED, $allowed];
    }

    /** @return ?array{0:int,1:mixed,2:array<string,string>} FOUND triple or null */
    private function matchNode(Node $node, string $path): ?array
    {
        // Static tier first: one hash lookup on the request path, whose
        // zend_string hash is already computed and cached by the engine.
        // '?? null' single-fetch (never isset()+fetch) is unambiguous here
        // only because add() rejects null handlers, so a null result can
        // only mean "no static route for this path", never "matched but
        // the handler happens to be null".
        $handler = $node->static[$path] ?? null;
        if ($handler !== null) {
            return [Router::FOUND, $handler, []];
        }

        if ($node->dynamic !== []) {
            // substr_count instead of explode: gives the segment count
            // without allocating an array of segment strings we'd never use
            // (the bucket regex matches against the full path, not segments).
            $count = substr_count($path, '/');
            $byCount = $node->dynamic[$count] ?? null;
            if ($byCount !== null) {
                // First segment via strpos/substr instead of explode: avoids
                // allocating the full segment array just to read one entry.
                $slash = strpos($path, '/', 1);
                $first = $slash === false ? substr($path, 1) : substr($path, 1, $slash - 1);

                // $byCount, $chunk and $route below are all packed
                // integer-keyed arrays (0, 1, ...), never string keys such
                // as 'literal'/'regex': integer-keyed array access compiles
                // to offset arithmetic in the engine, skipping the string
                // hashing that a string key would require.
                //
                // Literal-first probe before param-first: a literal first
                // segment always beats a parameter first segment for the
                // same path shape, independent of registration order.
                $chunks = $byCount[0][$first] ?? null;
                if ($chunks !== null && ($r = $this->matchChunks($chunks, $path)) !== null) {
                    return $r;
                }
                // Slot 1 is always present (Compiler emits it explicitly,
                // even as null) so a direct read here is safe and avoids a
                // redundant '?? null' on a key that's guaranteed to exist.
                $chunks = $byCount[1];
                if ($chunks !== null && ($r = $this->matchChunks($chunks, $path)) !== null) {
                    return $r;
                }
            }
        }

        if ($node->wildcard !== [] && ($r = $this->matchChunks($node->wildcard, $path)) !== null) {
            return $r;
        }

        return null;
    }

    /** @param list<array{0:string,1:list<array{0:mixed,1:list<string>}>}> $chunks */
    private function matchChunks(array $chunks, string $path): ?array
    {
        foreach ($chunks as $chunk) {
            // Chunks are always MARK-tagged, even for a single route: this
            // keeps the matcher branch-free (no "is this chunk single-route"
            // check) at negligible per-match MARK cost.
            if (preg_match($chunk[0], $path, $m) === 1) {
                // MARK arrives as a string; cast once before use as an
                // integer offset into the chunk's route-record list.
                $route = $chunk[1][(int) $m['MARK']];
                $params = [];
                $i = 1;
                foreach ($route[1] as $name) {
                    // $m may hold trailing captures from wider sibling
                    // branches under (?|; walking only this route's own
                    // varNames ignores them by construction.
                    $params[$name] = $m[$i++];
                }
                return [Router::FOUND, $route[0], $params];
            }
        }
        return null;
    }
}
