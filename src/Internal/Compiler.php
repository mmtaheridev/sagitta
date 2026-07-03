<?php

declare(strict_types=1);

namespace Sagitta\Internal;

use InvalidArgumentException;
use LogicException;

/**
 * Builds the method-partitioned, shape-indexed dispatch table from the raw
 * add() list in one linear pass.
 */
final class Compiler
{
    /** Matches {name} / {name:constraint}, allowing a balanced-brace constraint body. */
    private const string VARIABLE_REGEX = '~\{
        \s* ([a-zA-Z_][a-zA-Z0-9_]*) \s*
        (?:
            : \s* ([^{}]*(?:\{(?-1)\}[^{}]*)*)
        )?
    \}~x';

    /** Detects a trailing catch-all placeholder: /{name*} in final position. */
    private const string CATCH_ALL_REGEX = '~/\{([a-zA-Z_][a-zA-Z0-9_]*)\*\}$~';

    /** FastRoute's capturing-group detector: flags any unescaped, non-lookaround "(" outside a char class. */
    private const string CAPTURING_GROUP_REGEX = '~
        (?:
            \(\?\(
          | \[ [^\]\\\\]* (?: \\\\ . [^\]\\\\]* )* \]
          | \\\\ .
        ) (*SKIP)(*FAIL)
        | \(
          (?!
              \? (?! <(?![!=]) | P< | \' )
            | \*
          )
    ~x';

    private const string DEFAULT_CONSTRAINT = '[^/]+';

    /**
     * Wraps the plain-array table in Node objects here, once, so the matcher's hot path only
     * ever reads readonly property access instead of re-deriving Node instances per request.
     *
     * @param list<array{0: list<string>, 1: string, 2: mixed}> $routes
     * @return array<string, Node>
     */
    public static function compile(array $routes): array
    {
        $nodes = [];
        foreach (self::compileToArrays($routes) as $method => $data) {
            $nodes[$method] = Node::fromArray($data);
        }
        return $nodes;
    }

    /**
     * Kept as a separate pass, producing pure arrays only, so a live router and a router built
     * from a written-to-disk cache file go through byte-identical table construction: this
     * method is the single source of truth both for compile() (wraps the result in Node objects
     * for an in-memory router) and for the cache-file writer (var_export()s the result directly).
     *
     * @param list<array{0: list<string>, 1: string, 2: mixed}> $routes
     * @return array<string, array{0:array,1:array,2:array}>
     */
    public static function compileToArrays(array $routes): array
    {
        $methods = [];

        foreach ($routes as [$methodList, $pattern, $handler]) {
            [$fragment, $skeleton, $varNames, $isWildcard, $wildcardName] = self::parseRoute($pattern);

            foreach ($methodList as $method) {
                if (!isset($methods[$method])) {
                    $methods[$method] = [
                        'static' => [],
                        'dynamic' => [],
                        'wildcard' => [],
                        'seenFragments' => [],
                    ];
                }

                self::bucketRoute(
                    $methods[$method],
                    $pattern,
                    $fragment,
                    $skeleton,
                    $varNames,
                    $isWildcard,
                    $handler,
                );
            }
        }

        $result = [];
        foreach ($methods as $method => $data) {
            $result[$method] = self::assemble($data);
        }

        return $result;
    }

    /**
     * @return array{0:string,1:string,2:list<string>,3:bool,4:?string} [fragment, skeleton, varNames, isWildcard, wildcardName]
     */
    private static function parseRoute(string $pattern): array
    {
        $isWildcard = preg_match(self::CATCH_ALL_REGEX, $pattern, $wc) === 1;
        $wildcardName = null;

        if ($isWildcard) {
            $wildcardName = $wc[1];
            $subject = substr($pattern, 0, strlen($pattern) - strlen($wc[0]));
        } else {
            $subject = $pattern;
        }

        $parts = self::parsePlaceholders($subject, $pattern);

        $fragment = '';
        $skeleton = '';
        $varNames = [];

        foreach ($parts as $part) {
            if ($part[0] === 'lit') {
                $fragment .= preg_quote($part[1], '~');
                $skeleton .= $part[1];
            } else {
                [, $name, $constraint] = $part;
                self::validateConstraint($name, $constraint, $pattern);
                $varNames[] = $name;
                $fragment .= '(' . $constraint . ')';
                $skeleton .= "\0";
            }
        }

        if ($isWildcard) {
            $fragment .= '/(.+)';
            $skeleton .= "/\0";

            if (in_array($wildcardName, $varNames, true)) {
                throw new InvalidArgumentException(
                    "Duplicate placeholder name \"{$wildcardName}\" in pattern \"{$pattern}\".",
                );
            }
            $varNames[] = $wildcardName;
        }

        return [$fragment, $skeleton, $varNames, $isWildcard, $wildcardName];
    }

    /** @return list<array{0:string,1:string}|array{0:string,1:string,2:string}> */
    private static function parsePlaceholders(string $subject, string $pattern): array
    {
        preg_match_all(self::VARIABLE_REGEX, $subject, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        $parts = [];
        $seenNames = [];
        $cursor = 0;

        foreach ($matches as $set) {
            [$placeholder, $offset] = $set[0];

            $literal = substr($subject, $cursor, $offset - $cursor);
            if ($literal !== '') {
                self::assertNoStrayBraces($literal, $pattern);
                $parts[] = ['lit', $literal];
            }

            $name = $set[1][0];
            if (isset($seenNames[$name])) {
                throw new InvalidArgumentException(
                    "Duplicate placeholder name \"{$name}\" in pattern \"{$pattern}\".",
                );
            }
            $seenNames[$name] = true;

            $constraint = (isset($set[2]) && trim($set[2][0]) !== '') ? $set[2][0] : self::DEFAULT_CONSTRAINT;

            $parts[] = ['var', $name, $constraint];

            $cursor = $offset + strlen($placeholder);
        }

        $tail = substr($subject, $cursor);
        if ($tail !== '') {
            self::assertNoStrayBraces($tail, $pattern);
            $parts[] = ['lit', $tail];
        }

        return $parts;
    }

    private static function assertNoStrayBraces(string $literal, string $pattern): void
    {
        if (str_contains($literal, '{') || str_contains($literal, '}')) {
            throw new InvalidArgumentException(
                "Brace found outside a valid placeholder in pattern \"{$pattern}\".",
            );
        }
    }

    /**
     * Validates a placeholder constraint at registration time, once, so the hot path never
     * re-checks it.
     *
     * A constraint must match content within a single path segment; this method cannot prove
     * that statically. The probes below only test the literal strings "/" and "x/x" — a cheap,
     * best-effort partial guard, not a complete check. Any constraint whose accepted values can
     * span an embedded "/" slips past these probes and still compiles cleanly, even without a
     * literal "/" in the regex itself (e.g. ".{8}", since "." matches "/"). Such a route becomes
     * permanently unreachable: the compiler buckets by the pattern skeleton's segment count while
     * the matcher buckets by the real request path's segment count, and for a slash-spanning
     * value those two counts can never agree, so the route silently 404s forever. A complete
     * static check isn't possible without rejecting large classes of ordinary, safe constraints,
     * so this is intentionally left as a documented invariant rather than "fixed" with a stronger
     * heuristic.
     *
     * Constraints are also not screened for catastrophic-backtracking (ReDoS) shapes. A
     * pathological constraint (nested unbounded quantifiers, for example) compiles cleanly, and
     * an adversarial request path can then drive matching into PCRE's backtrack limit; the
     * resulting error return is indistinguishable on the hot path from an ordinary non-match, so
     * the request is silently swallowed as a miss rather than surfaced as an error. This is the
     * same exposure every other regex-based router carries (there is no compile-time way to
     * distinguish a safe constraint from a pathological one in general), and the burn is bounded
     * by PHP's backtrack limit — on the order of one to two milliseconds per request at the
     * default setting, not an unbounded hang. A heuristic screen for "risky" regex shapes both
     * misses real offenders and rejects safe patterns, so none is applied here.
     */
    private static function validateConstraint(string $name, string $constraint, string $pattern): void
    {
        if (str_contains($constraint, '(') && preg_match(self::CAPTURING_GROUP_REGEX, $constraint) === 1) {
            throw new InvalidArgumentException(
                "Constraint for \"{$name}\" in pattern \"{$pattern}\" must not contain capturing groups.",
            );
        }

        if (str_contains($constraint, '~')) {
            throw new InvalidArgumentException(
                "Constraint for \"{$name}\" in pattern \"{$pattern}\" must not contain a literal \"~\" "
                . 'character (used as the regex delimiter).',
            );
        }

        $anchored = '~^(?:' . $constraint . ')$~';

        $probe = @preg_match($anchored, '');
        if ($probe === false) {
            throw new InvalidArgumentException(
                "Constraint for \"{$name}\" in pattern \"{$pattern}\" is not a valid regular expression: "
                . preg_last_error_msg(),
            );
        }

        if (@preg_match($anchored, '/') === 1 || @preg_match($anchored, 'x/x') === 1) {
            throw new InvalidArgumentException(
                "Constraint for \"{$name}\" in pattern \"{$pattern}\" may match across segments; "
                . 'use a trailing {name*} catch-all instead.',
            );
        }
    }

    private static function bucketRoute(
        array &$method,
        string $pattern,
        string $fragment,
        string $skeleton,
        array $varNames,
        bool $isWildcard,
        mixed $handler,
    ): void {
        if ($varNames === [] && !$isWildcard) {
            if (isset($method['static'][$pattern])) {
                throw new LogicException("Duplicate static route for pattern \"{$pattern}\".");
            }
            $method['static'][$pattern] = $handler;
            return;
        }

        $dupKey = ($isWildcard ? 'W' : 'D') . $fragment;
        if (isset($method['seenFragments'][$dupKey])) {
            throw new LogicException("Duplicate route pattern (after compilation) for \"{$pattern}\".");
        }
        $method['seenFragments'][$dupKey] = true;

        if ($isWildcard) {
            $method['wildcard'][] = [$handler, $varNames, $fragment];
            return;
        }

        // segCount/first-segment are computed on the skeleton here and on
        // the raw path in the matcher via identical substr_count/strpos
        // logic, so bucket keys line up by construction at both ends.
        $segCount = substr_count($skeleton, '/');
        $slash = strpos($skeleton, '/', 1);
        $first = $slash === false ? substr($skeleton, 1) : substr($skeleton, 1, $slash - 1);

        if (str_contains($first, "\0")) {
            $method['dynamic'][$segCount][1][] = [$handler, $varNames, $fragment];
        } else {
            $method['dynamic'][$segCount][0][$first][] = [$handler, $varNames, $fragment];
        }
    }

    /** @return array{0:array,1:array,2:array} */
    private static function assemble(array $data): array
    {
        $dynamic = [];
        foreach ($data['dynamic'] as $segCount => $byCount) {
            $literalMap = [];
            foreach (($byCount[0] ?? []) as $first => $entries) {
                $literalMap[$first] = self::buildChunks($entries);
            }

            $paramFirst = isset($byCount[1]) ? self::buildChunks($byCount[1]) : null;

            $dynamic[$segCount] = [$literalMap, $paramFirst];
        }

        $wildcard = $data['wildcard'] === [] ? [] : self::buildChunks($data['wildcard']);

        return [$data['static'], $dynamic, $wildcard];
    }

    /**
     * @param list<array{0:mixed,1:list<string>,2:string}> $entries
     * @return list<array{0:string,1:list<array{0:mixed,1:list<string>}>}>
     */
    private static function buildChunks(array $entries): array
    {
        $chunks = [];

        foreach (array_chunk($entries, 30) as $group) {
            $alternatives = [];
            $records = [];

            foreach ($group as $i => [$handler, $varNames, $fragment]) {
                $alternatives[] = $fragment . '(*MARK:' . $i . ')';
                $records[] = [$handler, $varNames];
            }

            $chunks[] = ['~^(?|' . implode('|', $alternatives) . ')$~D', $records];
        }

        return $chunks;
    }
}
