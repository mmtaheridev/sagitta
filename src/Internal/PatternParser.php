<?php

declare(strict_types=1);

namespace Sagitta\Internal;

use InvalidArgumentException;

/**
 * Splits a route pattern into path segments and validates it, once, at
 * registration-compile time so the generated dispatcher never re-checks.
 *
 * A segment is either a plain string (a literal) or a placeholder descriptor
 * [kind, key, captures]: kind is 'any' (default constraint), 'digit'
 * ([0-9]+ / \d+), 'whole' (one regex-constrained placeholder filling the segment)
 * or 're' (placeholders mixed with text, captured by one anchored regex);
 * key is the segment's regex body, which also identifies the segment shape
 * so routes sharing a shape share a tree node.
 */
final class PatternParser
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

    /** Flags any unescaped, non-lookaround "(" outside a character class. */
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
     * @return array{0:list<string|array{0:string,1:string,2:int}>,1:list<string>,2:bool}
     *         [segments, placeholder names in order (catch-all last), hasCatchAll]
     */
    public static function parse(string $pattern): array
    {
        $catchAll = null;
        $subject = $pattern;
        if (preg_match(self::CATCH_ALL_REGEX, $pattern, $found) === 1) {
            $catchAll = $found[1];
            $subject = substr($pattern, 0, -strlen($found[0]));
        }

        $tokens = self::tokenize(substr($subject, 1), $pattern);

        $names = [];
        foreach ($tokens as $token) {
            if ($token[0] === 'var') {
                $names[] = $token[1];
            }
        }

        $segments = [];
        if ($subject !== '') {
            foreach (self::splitSegments($tokens) as $parts) {
                $segments[] = self::buildSegment($parts);
            }
        }

        if ($catchAll !== null) {
            if (in_array($catchAll, $names, true)) {
                throw new InvalidArgumentException(
                    "Duplicate placeholder name \"{$catchAll}\" in pattern \"{$pattern}\".",
                );
            }
            $names[] = $catchAll;
        }

        return [$segments, $names, $catchAll !== null];
    }

    /** @return list<array{0:'lit',1:string}|array{0:'var',1:string,2:string}> */
    private static function tokenize(string $subject, string $pattern): array
    {
        preg_match_all(self::VARIABLE_REGEX, $subject, $matches, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);

        $tokens = [];
        $seen = [];
        $cursor = 0;

        foreach ($matches as $set) {
            [$placeholder, $offset] = $set[0];

            $literal = substr($subject, $cursor, $offset - $cursor);
            if ($literal !== '') {
                self::assertNoStrayBraces($literal, $pattern);
                $tokens[] = ['lit', $literal];
            }

            $name = $set[1][0];
            if (isset($seen[$name])) {
                throw new InvalidArgumentException("Duplicate placeholder name \"{$name}\" in pattern \"{$pattern}\".");
            }
            $seen[$name] = true;

            $constraint = (isset($set[2]) && trim($set[2][0]) !== '') ? $set[2][0] : self::DEFAULT_CONSTRAINT;
            self::validateConstraint($name, $constraint, $pattern);
            $tokens[] = ['var', $name, $constraint];

            $cursor = $offset + strlen($placeholder);
        }

        $tail = substr($subject, $cursor);
        if ($tail !== '') {
            self::assertNoStrayBraces($tail, $pattern);
            $tokens[] = ['lit', $tail];
        }

        return $tokens;
    }

    /**
     * Cuts the token stream at every "/" that sits in literal text; a "/" inside a
     * constraint never separates segments.
     *
     * @param list<array<int,string>> $tokens
     * @return list<list<array<int,string>>>
     */
    private static function splitSegments(array $tokens): array
    {
        $segments = [];
        $current = [];

        foreach ($tokens as $token) {
            if ($token[0] === 'var') {
                $current[] = $token;
                continue;
            }
            foreach (explode('/', $token[1]) as $i => $piece) {
                if ($i > 0) {
                    $segments[] = $current;
                    $current = [];
                }
                if ($piece !== '') {
                    $current[] = ['lit', $piece];
                }
            }
        }
        $segments[] = $current;

        return $segments;
    }

    /**
     * @param list<array<int,string>> $parts
     * @return string|array{0:string,1:string,2:int}
     */
    private static function buildSegment(array $parts): string|array
    {
        $literal = '';
        $regex = '';
        $captures = 0;
        foreach ($parts as $part) {
            if ($part[0] === 'lit') {
                $literal .= $part[1];
                $regex .= preg_quote($part[1], '~');
            } else {
                $captures++;
                $regex .= '(' . $part[2] . ')';
            }
        }

        if ($captures === 0) {
            return $literal;
        }

        // Only a lone placeholder can use the cheaper non-regex checks.
        if ($captures === 1 && count($parts) === 1) {
            if ($parts[0][2] === self::DEFAULT_CONSTRAINT) {
                return ['any', '([^/]+)', 1];
            }
            if ($parts[0][2] === '[0-9]+' || $parts[0][2] === '\d+') {
                return ['digit', '([0-9]+)', 1];
            }
        }

        // A lone placeholder captures its whole segment, so the regex only has to say yes or no.
        return [count($parts) === 1 ? 'whole' : 're', $regex, $captures];
    }

    private static function assertNoStrayBraces(string $literal, string $pattern): void
    {
        if (str_contains($literal, '{') || str_contains($literal, '}')) {
            throw new InvalidArgumentException("Brace found outside a valid placeholder in pattern \"{$pattern}\".");
        }
    }

    /**
     * Rejects constraints that cannot work inside one path segment.
     *
     * The slash probes are a best-effort guard, not a proof: a constraint whose accepted
     * values could contain "/" only through an exotic construction passes, and then simply
     * never matches, because segment values never contain a slash. Constraints are not
     * screened for catastrophic backtracking either; a pathological one is bounded by PCRE's
     * backtrack limit and surfaces as a plain non-match, as in every regex-based router.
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

        // A bad pattern raises a warning as well as returning false; only the exception is wanted.
        set_error_handler(static fn (): bool => true);
        try {
            $valid = preg_match($anchored, '') !== false;
            $error = preg_last_error_msg();
            $spansSegments = $valid && (preg_match($anchored, '/') === 1 || preg_match($anchored, 'x/x') === 1);
        } finally {
            restore_error_handler();
        }

        if (!$valid) {
            throw new InvalidArgumentException(
                "Constraint for \"{$name}\" in pattern \"{$pattern}\" is not a valid regular expression: {$error}",
            );
        }

        if ($spansSegments) {
            throw new InvalidArgumentException(
                "Constraint for \"{$name}\" in pattern \"{$pattern}\" may match across segments; "
                . 'use a trailing {name*} catch-all instead.',
            );
        }
    }
}
