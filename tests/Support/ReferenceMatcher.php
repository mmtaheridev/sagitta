<?php

declare(strict_types=1);

namespace Sagitta\Tests\Support;

/**
 * A deliberately naive router used as an oracle: it looks at every route for
 * every request and picks the winner by an explicit ordering, sharing no code
 * with the package.
 *
 * Route specs are structured, not parsed from pattern strings:
 *   ['methods' => list<string>, 'segs' => list<seg>, 'catch' => ?string, 'handler' => string, 'pattern' => string]
 *   seg = ['lit', text] | ['var', name, constraint] | ['mix', list<['lit', text]|['var', name, constraint]>]
 *
 * Precedence, per path segment: a literal beats a placeholder; placeholders
 * with different shapes at the same tree position are ordered by when that
 * shape first appeared there in registration order. Shaped routes beat
 * catch-all routes; among catch-alls a longer prefix beats a shorter one.
 */
final class ReferenceMatcher
{
    private const DEFAULT = '[^/]+';

    /** @var array<string, list<array{0:list<int>,1:array}>> "method|tier" => [rank vector, route] */
    private array $ranked = [];

    /** @var list<string> */
    private array $methodOrder = [];

    /** @param list<array> $routes */
    public function __construct(array $routes)
    {
        $seen = [];
        foreach ($routes as $route) {
            foreach ($route['methods'] as $method) {
                if (!in_array($method, $this->methodOrder, true)) {
                    $this->methodOrder[] = $method;
                }

                $tier = self::tier($route);
                $group = "{$method}|{$tier}";
                $vector = [];
                $prefix = '';
                foreach ($route['segs'] as $seg) {
                    $key = self::shape($seg);
                    if ($seg[0] === 'lit') {
                        $vector[] = 0;
                    } else {
                        $seen[$group][$prefix][$key] ??= count($seen[$group][$prefix] ?? []) + 1;
                        $vector[] = $seen[$group][$prefix][$key];
                    }
                    $prefix .= "\x1f" . $key;
                }
                if ($route['catch'] !== null) {
                    $vector[] = PHP_INT_MAX;
                }
                $this->ranked[$group][] = [$vector, $route];
            }
        }
    }

    /** @return array{0:int}|array{0:int,1:mixed,2:array<string,string>}|array{0:int,1:list<string>} */
    public function dispatch(string $method, string $path): array
    {
        if (($path[0] ?? '') !== '/') {
            return [0];
        }

        $found = $this->find($method, $path);
        if ($found === null && $method === 'HEAD') {
            $found = $this->find('GET', $path);
        }
        if ($found !== null) {
            return [1, $found[0], $found[1]];
        }

        $allowed = [];
        foreach ($this->methodOrder as $other) {
            if ($other !== $method && $this->find($other, $path) !== null) {
                $allowed[] = $other;
            }
        }

        return $allowed === [] ? [0] : [2, $allowed];
    }

    /** @return array{0:mixed,1:array<string,string>}|null */
    private function find(string $method, string $path): ?array
    {
        foreach ($this->ranked["{$method}|static"] ?? [] as [, $route]) {
            if ($route['pattern'] === $path) {
                return [$route['handler'], []];
            }
        }

        foreach (['shaped', 'catch'] as $tier) {
            $best = null;
            foreach ($this->ranked["{$method}|{$tier}"] ?? [] as [$vector, $route]) {
                $params = $this->matches($route, $path);
                if ($params !== null && ($best === null || self::before($vector, $best[0]))) {
                    $best = [$vector, $route['handler'], $params];
                }
            }
            if ($best !== null) {
                return [$best[1], $best[2]];
            }
        }

        return null;
    }

    /** @return array<string,string>|null */
    private function matches(array $route, string $path): ?array
    {
        $count = count($route['segs']);
        $parts = explode('/', substr($path, 1), $route['catch'] === null ? PHP_INT_MAX : $count + 1);
        if ($route['catch'] === null ? count($parts) !== $count : count($parts) !== $count + 1 || end($parts) === '') {
            return null;
        }

        $params = [];
        foreach ($route['segs'] as $i => $seg) {
            $values = self::segment($seg, $parts[$i]);
            if ($values === null) {
                return null;
            }
            $params += $values;
        }
        if ($route['catch'] !== null) {
            $params[$route['catch']] = $parts[$count];
        }

        return $params;
    }

    /** @return array<string,string>|null */
    private static function segment(array $seg, string $value): ?array
    {
        if ($seg[0] === 'lit') {
            return $seg[1] === $value ? [] : null;
        }
        $parts = $seg[0] === 'var' ? [$seg] : $seg[1];
        $regex = '';
        $names = [];
        foreach ($parts as $part) {
            if ($part[0] === 'lit') {
                $regex .= preg_quote($part[1], '~');
            } else {
                $regex .= '(' . $part[2] . ')';
                $names[] = $part[1];
            }
        }
        if (preg_match("~^{$regex}\$~D", $value, $m) !== 1) {
            return null;
        }

        return array_combine($names, array_slice($m, 1));
    }

    /** @param list<int> $a @param list<int> $b */
    private static function before(array $a, array $b): bool
    {
        foreach ($a as $i => $x) {
            if (!isset($b[$i])) {
                return false;
            }
            if ($x !== $b[$i]) {
                return $x < $b[$i];
            }
        }

        return count($a) < count($b);
    }

    /** Which comparison group a route belongs to. */
    public static function tier(array $route): string
    {
        if ($route['catch'] !== null) {
            return 'catch';
        }

        foreach ($route['segs'] as $seg) {
            if ($seg[0] !== 'lit') {
                return 'shaped';
            }
        }

        return 'static';
    }

    /** Identity of a segment's shape: names do not count, constraints do. */
    public static function shape(array $seg): string
    {
        if ($seg[0] === 'lit') {
            return 'L:' . $seg[1];
        }
        if ($seg[0] === 'var') {
            $constraint = in_array($seg[2], ['\d+', '[0-9]+'], true) ? '[0-9]+' : $seg[2];

            return 'P:' . $constraint;
        }

        return 'M:' . json_encode(array_map(static fn (array $p): array => $p[0] === 'lit' ? $p : ['var', $p[2]], $seg[1]));
    }
}
