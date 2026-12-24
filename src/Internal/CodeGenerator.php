<?php

declare(strict_types=1);

namespace Sagitta\Internal;

use Closure;
use LogicException;
use Sagitta\Dispatcher;

/**
 * Turns the registered routes into the source of a dispatcher class.
 *
 * Dynamic routes become one segment tree per HTTP method and the tree is
 * emitted as straight-line PHP (byte switches, substr_compare chains,
 * ctype/preg checks per placeholder) instead of being walked at request
 * time. The same source can be evaluated in memory, where handlers live in a
 * constructor-injected list so closures work, or written to a file with the
 * handlers inlined as literals so opcache and JIT can see everything.
 *
 * Every user-supplied string reaches the generated code only through
 * var_export(), never by concatenation.
 */
final class CodeGenerator
{
    /** @var array<string, array> catch-free dynamic tree per method */
    private array $shaped = [];

    /** @var array<string, array> catch-all tree per method */
    private array $catchAll = [];

    /** @var array<string, array<string, array>> prebuilt FOUND results of static routes */
    private array $static = [];

    /** @var array<int, mixed> handlers of dynamic routes by registration index (in-memory mode) */
    private array $handlers = [];

    /** @var array{0: ?array, 1: ?array} shaped and catch-all trees of every method merged, for the 404/405 pre-check */
    private array $union = [null, null];

    /** @var bool while true, matched routes are emitted as "return true;" instead of a result */
    private bool $probing = false;

    /** @var array<string, true> every registered method, in first-registration order */
    private array $methods = [];

    /** @param list<array{0: list<string>, 1: string, 2: mixed}> $routes */
    private function __construct(array $routes, private readonly bool $inline)
    {
        foreach ($routes as $index => [$methods, $pattern, $handler]) {
            if ($inline) {
                self::assertCacheable($handler);
            }
            [$segments, $names, $isCatchAll] = PatternParser::parse($pattern);

            foreach ($methods as $method) {
                $this->methods[$method] = true;

                if ($names === []) {
                    if (isset($this->static[$method][$pattern])) {
                        throw new LogicException("Duplicate static route for pattern \"{$pattern}\".");
                    }
                    $this->static[$method][$pattern] = [Dispatcher::FOUND, $handler, []];
                    continue;
                }

                if ($method === $methods[0]) {
                    $this->insert($this->union[(int) $isCatchAll], $segments, ['', []], $isCatchAll, $pattern, false);
                }

                $this->handlers[$index] = $handler;
                $expr = $inline ? var_export($handler, true) : "\$this->handlers[{$index}]";
                if ($isCatchAll) {
                    $this->insert($this->catchAll[$method], $segments, [$expr, $names], true, $pattern);
                } else {
                    $this->insert($this->shaped[$method], $segments, [$expr, $names], false, $pattern);
                }
            }
        }
    }

    /**
     * Builds a dispatcher in memory; handlers may be closures or objects.
     *
     * @param list<array{0: list<string>, 1: string, 2: mixed}> $routes
     */
    public static function compile(array $routes): Dispatcher
    {
        $generator = new self($routes, false);
        $static = $generator->static;
        $handlers = $generator->handlers;
        $body = $generator->classBody();

        return eval("declare(strict_types=1);\nreturn new class(\$static, \$handlers) implements \\Sagitta\\Dispatcher {\n{$body}};");
    }

    /**
     * Returns the source of a self-contained PHP file that returns a dispatcher.
     *
     * @param list<array{0: list<string>, 1: string, 2: mixed}> $routes
     */
    public static function source(array $routes): string
    {
        $generator = new self($routes, true);
        $static = var_export($generator->static, true);
        $body = $generator->classBody();

        return "<?php\n\ndeclare(strict_types=1);\n\n// Generated file; changes are lost when it is rebuilt.\n"
            . "return new class implements \\Sagitta\\Dispatcher {\nprivate const STATIC_ROUTES = {$static};\n{$body}};\n";
    }

    /** Rejects handlers that var_export() cannot round-trip into a file. */
    private static function assertCacheable(mixed $value): void
    {
        if ($value instanceof Closure) {
            throw new LogicException('Closure handlers cannot be cached to file.');
        }
        if (is_object($value)) {
            throw new LogicException('Object handlers cannot be cached to file.');
        }
        if (is_array($value)) {
            foreach ($value as $item) {
                self::assertCacheable($item);
            }
        }
    }

    /**
     * Adds one route to a method's tree. A node is [l: literal children, p: placeholder
     * children keyed by shape, end: route ending here, w: catch-all route ending here].
     * Placeholder children keep first-appearance order, which is their match order.
     *
     * A non-strict insert (the merged tree) tolerates routes that share a shape.
     *
     * @param array{0:string,1:list<string>} $entry
     */
    private function insert(?array &$root, array $segments, array $entry, bool $isCatchAll, string $pattern, bool $strict = true): void
    {
        $root ??= [];
        $node = &$root;
        foreach ($segments as $segment) {
            if (is_string($segment)) {
                $node['l'][$segment] ??= [];
                $node = &$node['l'][$segment];
            } else {
                $node['p'][$segment[1]] ??= [$segment[0], "~^{$segment[1]}$~D", $segment[2], []];
                $node = &$node['p'][$segment[1]][3];
            }
        }

        $slot = $isCatchAll ? 'w' : 'end';
        if (!$strict) {
            $node[$slot] ??= $entry;

            return;
        }
        if (isset($node[$slot])) {
            throw new LogicException("Duplicate route pattern (after compilation) for \"{$pattern}\".");
        }
        $node[$slot] = $entry;
    }

    /** Emits the members of the dispatcher class (everything inside its braces). */
    private function classBody(): string
    {
        // Array keys turn numeric method names into ints; the generated code compares strings.
        $dynamic = array_map('strval', array_keys($this->shaped + $this->catchAll));
        $index = array_flip($dynamic);

        $out = $this->inline ? '' : "public function __construct(private readonly array \$static, private readonly array \$handlers)\n{\n}\n";

        $staticGet = fn (string $method): string => ($this->inline ? 'self::STATIC_ROUTES[' : '$this->static[')
            . var_export($method, true) . '][$path]';
        $staticHas = fn (string $method): string => 'isset(' . $staticGet($method) . ')';

        $out .= "public function dispatch(string \$method, string \$path): array\n{\n";
        if ($this->inline) {
            // One fused lookup measures faster than isset() followed by a second fetch.
            $out .= "if ((\$found = self::STATIC_ROUTES[\$method][\$path] ?? null) !== null) {\nreturn \$found;\n}\n";
        } else {
            $out .= "if ((\$found = \$this->static[\$method][\$path] ?? null) !== null) {\nreturn \$found;\n}\n";
        }
        // Static routes never need the guard; every tree below assumes a leading "/".
        $out .= "if ((\$path[0] ?? '') !== '/') {\nreturn [0];\n}\n";

        $cases = [];
        foreach ($dynamic as $method) {
            $cases[$method] = $this->body($method);
        }
        $out .= self::switchOn('$method', $cases);

        if (isset($this->methods['GET'])) {
            $out .= "if (\$method === 'HEAD') {\nif ({$staticHas('GET')}) {\nreturn {$staticGet('GET')};\n}\n";
            if (isset($index['GET'])) {
                $out .= "if ((\$result = \$this->match{$index['GET']}(\$path)) !== null) {\nreturn \$result;\n}\n";
            }
            $out .= "}\n";
        }

        // With several methods owning dynamic routes, one merged-tree check can rule them all out at once.
        $merged = count($dynamic) > 1;
        $out .= $merged ? "\$possible = \$this->matchAny(\$path);\n\$allowed = [];\n" : "\$allowed = [];\n";
        foreach (array_map('strval', array_keys($this->methods)) as $method) {
            $quoted = var_export($method, true);
            $dynamicProbe = ($merged ? '$possible && ' : '') . "\$this->match" . ($index[$method] ?? '') . '($path) !== null';
            $probe = $staticHas($method) . (isset($index[$method]) ? " || {$dynamicProbe}" : '');
            $out .= "if (\$method !== {$quoted} && ({$probe})) {\n\$allowed[] = {$quoted};\n}\n";
        }
        $out .= "return \$allowed === [] ? [0] : [2, \$allowed];\n}\n";

        foreach ($dynamic as $method) {
            $out .= "private function match{$index[$method]}(string \$path): ?array\n{\n" . $this->body($method) . "return null;\n}\n";
        }

        if ($merged) {
            $this->probing = true;
            $out .= "private function matchAny(string \$path): bool\n{\n"
                . ($this->union[0] === null ? '' : $this->node($this->union[0], '', 1, 1, []))
                . ($this->union[1] === null ? '' : $this->node($this->union[1], '', 1, 1, []))
                . "return false;\n}\n";
            $this->probing = false;
        }

        return $out;
    }

    /** Emits the match attempt for one method: shaped routes first, then catch-alls. */
    private function body(string $method): string
    {
        return (isset($this->shaped[$method]) ? $this->node($this->shaped[$method], '', 1, 1, []) : '')
            . (isset($this->catchAll[$method]) ? $this->node($this->catchAll[$method], '', 1, 1, []) : '');
    }

    /**
     * Emits a switch over string labels. Numeric-looking labels become strict ifs, because
     * switch compares loosely and "10" == "1e1" would send the wrong request down a branch.
     * A case body that does not return leaves the whole construct, so later code still runs.
     *
     * @param array<int|string, string> $cases label => code
     */
    private static function switchOn(string $subject, array $cases): string
    {
        $switch = '';
        $strict = '';
        foreach ($cases as $label => $code) {
            $label = (string) $label;
            $quoted = var_export($label, true);
            if (is_numeric($label)) {
                $strict .= "if ({$subject} === {$quoted}) {\n{$code}}\n";
            } else {
                $switch .= "case {$quoted}:\n{$code}break;\n";
            }
        }

        return ($switch === '' ? '' : "switch ({$subject}) {\n{$switch}}\n") . $strict;
    }

    /** "$variable + constant" as a PHP expression. */
    private static function offset(string $variable, int $constant): string
    {
        if ($variable === '') {
            return (string) $constant;
        }

        return $constant === 0 ? $variable : "{$variable} + {$constant}";
    }

    /**
     * The return statement for a matched route.
     *
     * @param array{0:string,1:list<string>} $entry
     * @param list<string> $values PHP expressions for each captured value, in order
     */
    private function result(array $entry, array $values): string
    {
        if ($this->probing) {
            return 'return true;';
        }

        $params = [];
        foreach ($entry[1] as $i => $name) {
            $params[] = var_export($name, true) . ' => ' . $values[$i];
        }

        return "return [1, {$entry[0]}, [" . implode(', ', $params) . ']];';
    }

    /** True when the node has anything below it besides a route ending right here. */
    private static function hasChildren(array $node): bool
    {
        return isset($node['l']) || isset($node['p']) || isset($node['w']);
    }

    /**
     * Emits the matching code for one tree node.
     *
     * The position in the path is "$variable + $constant"; constant offsets let long
     * literal runs be checked with one substr_compare instead of a segment at a time.
     * No emitted offset exceeds the path length, which substr_compare/strpos require.
     * Literals are tried before placeholders and failed branches fall through, so a
     * later alternative is still reached when an earlier one dead-ends (backtracking).
     *
     * @param list<string> $vars expressions holding the values captured so far
     * @param bool $located the caller already emitted the code that finds this node's segment
     */
    private function node(array $node, string $variable, int $constant, int $depth, array $vars, bool $located = false): string
    {
        $literals = $node['l'] ?? [];
        $holders = $node['p'] ?? [];
        $catchAll = $node['w'] ?? null;
        $at = self::offset($variable, $constant);
        $out = '';

        if ($holders === [] && $catchAll === null && count($literals) === 1) {
            return $this->chain($node, $variable, $constant, $depth, $vars);
        }

        // Separate first bytes let a switch pick the only candidate literal in one jump. It pays
        // only while most literals are alone behind their byte; otherwise it is a second switch.
        if (count($literals) > 1 && !isset($literals[''])) {
            $groups = [];
            foreach ($literals as $segment => $child) {
                $groups[((string) $segment)[0]][$segment] = $child;
            }
            $alone = count(array_filter($groups, static fn (array $group): bool => count($group) === 1));
            if (count($groups) > 1 && $alone * 2 >= count($literals)) {
                $cases = [];
                foreach ($groups as $byte => $group) {
                    $cases[$byte] = $this->node(['l' => $group], $variable, $constant, $depth, $vars);
                }
                $out .= self::switchOn("(\$path[{$at}] ?? '')", $cases);
                $literals = [];
            }
        }

        if ($literals !== [] || $holders !== []) {
            $out .= $this->segmentLevel($literals, $holders, $variable, $constant, $depth, $vars, $located);
        }

        if ($catchAll !== null) {
            $out .= "if (isset(\$path[{$at}])) {\n" . $this->result($catchAll, [...$vars, "\\substr(\$path, {$at})"]) . "\n}\n";
        }

        return $out;
    }

    /**
     * A run of single-literal nodes collapses into one prefix comparison. Ends are
     * compared to the end of the path (no length), prefixes only over their own length.
     */
    private function chain(array $node, string $variable, int $constant, int $depth, array $vars): string
    {
        $at = self::offset($variable, $constant);
        $literals = $node['l'];
        $prefix = '';
        $out = '';

        while (true) {
            $segment = (string) array_key_first($literals);
            $child = $literals[$segment];
            $prefix .= $segment;

            if (isset($child['end'])) {
                $out .= "if (\\substr_compare(\$path, " . var_export($prefix, true) . ", {$at}) === 0) {\n"
                    . $this->result($child['end'], $vars) . "\n}\n";
            }
            if (!self::hasChildren($child)) {
                return $out;
            }

            $prefix .= '/';
            $node = $child;
            $literals = $child['l'] ?? [];
            if (isset($child['end']) || isset($child['p']) || isset($child['w']) || count($literals) !== 1) {
                break;
            }
        }

        $length = strlen($prefix);

        return $out . "if (\\substr_compare(\$path, " . var_export($prefix, true) . ", {$at}, {$length}) === 0) {\n"
            . $this->node($node, $variable, $constant + $length, $depth, $vars) . "}\n";
    }

    /** True when the node's code opens with segmentLevel() rather than a direct comparison. */
    private static function startsAtSegment(array $node): bool
    {
        return isset($node['p']) && count($node['l'] ?? []) === 0;
    }

    /** Emits the code that finds the segment starting at the offset, whether or not it is the last one. */
    private static function locate(string $variable, int $constant, int $depth): string
    {
        $at = self::offset($variable, $constant);

        return "\$end{$depth} = \\strpos(\$path, '/', {$at});\n"
            . "\$segment{$depth} = \$end{$depth} === false ? \\substr(\$path, {$at}) "
            . ": \\substr(\$path, {$at}, \$end{$depth} - {$variable} - {$constant});\n";
    }

    /**
     * Emits "find the next segment, then try literal children, then placeholder children".
     *
     * @param array<int|string, array> $literals
     * @param array<string, array{0:string,1:string,2:int,3:array}> $holders
     * @param list<string> $vars
     */
    private function segmentLevel(array $literals, array $holders, string $variable, int $constant, int $depth, array $vars, bool $located): string
    {
        $at = self::offset($variable, $constant);
        $segment = "\$segment{$depth}";
        $end = "\$end{$depth}";
        $groups = "\$groups{$depth}";

        $condition = static fn (array $holder): string => match ($holder[0]) {
            'any' => "{$segment} !== ''",
            'digit' => "\\ctype_digit({$segment})",
            'whole' => '\\preg_match(' . var_export($holder[1], true) . ", {$segment}) === 1",
            default => '\\preg_match(' . var_export($holder[1], true) . ", {$segment}, {$groups}) === 1",
        };
        $captured = static fn (array $holder): array => $holder[0] === 're'
            ? [...$vars, ...array_map(static fn (int $i): string => "{$groups}[{$i}]", range(1, $holder[2]))]
            : [...$vars, $segment];

        // When nearly every literal child starts by locating the next segment, do that once before
        // branching: with hundreds of branches, one shared copy stays in the CPU caches.
        $locating = count(array_filter($literals, self::startsAtSegment(...)));
        $hoist = $locating > 1 && $locating * 4 >= 3 * count(array_filter($literals, self::hasChildren(...)));

        $last = [];
        $deeper = [];
        foreach ($literals as $text => $child) {
            if (isset($child['end'])) {
                $last[$text] = $this->result($child['end'], $vars) . "\n";
            }
            if (self::hasChildren($child)) {
                $deeper[$text] = $this->node($child, $end, 1, $depth + 1, $vars, $hoist && self::startsAtSegment($child));
            }
        }
        $atEnd = self::switchOn($segment, $last);
        $inside = self::switchOn($segment, $deeper);
        if ($hoist) {
            $inside = self::locate($end, 1, $depth + 1) . $inside;
        }

        foreach ($holders as $holder) {
            $child = $holder[3];
            if (isset($child['end'])) {
                $atEnd .= "if ({$condition($holder)}) {\n" . $this->result($child['end'], $captured($holder)) . "\n}\n";
            }
            if (self::hasChildren($child)) {
                $inside .= "if ({$condition($holder)}) {\n" . $this->node($child, $end, 1, $depth + 1, $captured($holder)) . "}\n";
            }
        }

        $length = $variable === '' ? (string) $constant : "{$variable} - {$constant}";

        if ($located) {
            return match (true) {
                $atEnd !== '' && $inside !== '' => "if ({$end} === false) {\n{$atEnd}} else {\n{$inside}}\n",
                $atEnd !== '' => "if ({$end} === false) {\n{$atEnd}}\n",
                default => "if ({$end} !== false) {\n{$inside}}\n",
            };
        }

        $find = "{$end} = \\strpos(\$path, '/', {$at});\n";
        $tail = $atEnd === '' ? '' : "{$segment} = \\substr(\$path, {$at});\n{$atEnd}";
        $middle = $inside === '' ? '' : "{$segment} = \\substr(\$path, {$at}, {$end} - {$length});\n{$inside}";

        return match (true) {
            $tail !== '' && $middle !== '' => "{$find}if ({$end} === false) {\n{$tail}} else {\n{$middle}}\n",
            $tail !== '' => "{$find}if ({$end} === false) {\n{$tail}}\n",
            default => "{$find}if ({$end} !== false) {\n{$middle}}\n",
        };
    }
}
