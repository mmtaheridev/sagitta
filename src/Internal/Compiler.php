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

            // A "*}" occurring anywhere other than the stripped trailing
            // catch-all is a misplaced or duplicated catch-all marker.
            if (str_contains($subject, '*}')) {
                throw new InvalidArgumentException(
                    "Catch-all placeholder must be the final segment of pattern \"{$pattern}\".",
                );
            }
        } else {
            $subject = $pattern;

            if (str_contains($pattern, '*}')) {
                throw new InvalidArgumentException(
                    "Catch-all placeholder is only allowed as the final segment of pattern \"{$pattern}\".",
                );
            }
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

    private static function validateConstraint(string $name, string $constraint, string $pattern): void
    {
        if (str_contains($constraint, '(') && preg_match(self::CAPTURING_GROUP_REGEX, $constraint) === 1) {
            throw new InvalidArgumentException(
                "Constraint for \"{$name}\" in pattern \"{$pattern}\" must not contain capturing groups.",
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

            $chunks[] = ['~^(?|' . implode('|', $alternatives) . ')$~', $records];
        }

        return $chunks;
    }
}
