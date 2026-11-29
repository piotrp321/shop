<?php

declare(strict_types=1);

namespace App\Tests\Support\Search;

/**
 * The references of a PHP file to the Elasticsearch client, found in its tokens with the names resolved by the
 * namespace and the imports of the file: every name inside the namespaces `Elastic\` (the client, its builder, the
 * transport and the responses), the factory of the client (`ElasticsearchClientFactory`), and a string that names one of
 * them or a service of the client. A name written with an alias (`use Elastic\Elasticsearch as Es`), through a
 * namespace import (`use Elastic\Elasticsearch;` and `Elasticsearch\Client`), in a group `use`, fully qualified without
 * an import or in the namespace of the factory is found like the plain `use Elastic\Elasticsearch\Client;`.
 */
final class ElasticsearchReferences
{
    private const string FACTORY = 'App\\Catalog\\Infrastructure\\Search\\ElasticsearchClientFactory';
    private const array STRING_MARKERS = ['Elastic\\', 'ElasticsearchClientFactory', 'app.search.client', 'app.search.long_request_client'];

    /**
     * @return list<string> the restricted names and strings of the file, without repetitions
     */
    public static function in(string $php): array
    {
        $found = [];
        $namespace = '';
        /** @var array<string, string> $imports alias (lower case) => the full name */
        $imports = [];
        $tokens = array_values(\PhpToken::tokenize($php));
        $count = \count($tokens);
        $depth = 0;
        $namespaceDepth = 0;

        for ($i = 0; $i < $count; ++$i) {
            $token = $tokens[$i];
            if ($token->is('{')) {
                ++$depth;
            } elseif ($token->is('}')) {
                --$depth;
            } elseif ($token->is(\T_CONSTANT_ENCAPSED_STRING) || $token->is(\T_ENCAPSED_AND_WHITESPACE)) {
                $text = str_replace('\\\\', '\\', $token->text);
                foreach (self::STRING_MARKERS as $marker) {
                    if (str_contains($text, $marker)) {
                        $found[] = 'string '.$token->text;
                    }
                }
            } elseif ($token->is(\T_NAMESPACE) && !self::next($tokens, $i + 1)?->is(\T_NAME_RELATIVE) && !self::next($tokens, $i + 1)?->is(\T_NS_SEPARATOR)) {
                $name = self::next($tokens, $i + 1);
                $namespace = null !== $name && $name->is([\T_STRING, \T_NAME_QUALIFIED]) ? $name->text : '';
                $imports = [];
                $namespaceDepth = $depth;
                $i = self::index($tokens, $i + 1) ?? $i;
            } elseif ($token->is(\T_USE) && $depth === $namespaceDepth + ('' !== $namespace && self::bracedNamespace($tokens, $i) ? 1 : 0) && self::isImport($tokens, $i)) {
                [$i, $names] = self::readImport($tokens, $i, $imports);
                foreach ($names as $name) {
                    if (self::restricted($name)) {
                        $found[] = $name;
                    }
                }
            } elseif ($token->is([\T_NAME_FULLY_QUALIFIED, \T_NAME_QUALIFIED, \T_STRING])) {
                $name = self::resolve($token, $namespace, $imports);
                if (self::restricted($name)) {
                    $found[] = $name;
                }
            }
        }

        return array_values(array_unique($found));
    }

    private static function restricted(string $name): bool
    {
        $name = ltrim($name, '\\');

        return str_starts_with($name, 'Elastic\\') || self::FACTORY === $name;
    }

    /**
     * @param array<string, string> $imports
     */
    private static function resolve(\PhpToken $token, string $namespace, array $imports): string
    {
        $text = $token->text;
        if ($token->is(\T_NAME_FULLY_QUALIFIED)) {
            return ltrim($text, '\\');
        }
        $first = explode('\\', $text, 2);
        $alias = strtolower($first[0]);
        if (isset($imports[$alias])) {
            return $imports[$alias].(isset($first[1]) ? '\\'.$first[1] : '');
        }

        return ('' === $namespace ? '' : $namespace.'\\').$text;
    }

    /**
     * A `use` of the top level of the file (an import), not a closure, a trait of a class or the statement after `function`.
     *
     * @param list<\PhpToken> $tokens
     */
    private static function isImport(array $tokens, int $at): bool
    {
        $next = self::next($tokens, $at + 1);

        return null !== $next && !$next->is('(');
    }

    /**
     * @param list<\PhpToken> $tokens
     */
    private static function bracedNamespace(array $tokens, int $at): bool
    {
        for ($i = $at; $i >= 0; --$i) {
            if ($tokens[$i]->is(\T_NAMESPACE)) {
                for ($k = $i; $k < \count($tokens); ++$k) {
                    if ($tokens[$k]->is(';')) {
                        return false;
                    }
                    if ($tokens[$k]->is('{')) {
                        return true;
                    }
                }
            }
        }

        return false;
    }

    /**
     * @param list<\PhpToken> $tokens
     */
    private static function next(array $tokens, int $from): ?\PhpToken
    {
        $index = self::index($tokens, $from);

        return null === $index ? null : $tokens[$index];
    }

    /**
     * @param list<\PhpToken> $tokens
     */
    private static function index(array $tokens, int $from): ?int
    {
        for ($i = $from, $count = \count($tokens); $i < $count; ++$i) {
            if (!$tokens[$i]->is([\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT])) {
                return $i;
            }
        }

        return null;
    }

    /**
     * Reads `use A\B;`, `use A\B as C, D\E;`, `use function A\f;` and `use A\{B, C as D};` from the `use` at $at.
     *
     * @param list<\PhpToken>       $tokens
     * @param array<string, string> $imports the imports of the file, extended
     *
     * @return array{int, list<string>} the index of the last token of the statement and the full names it imports
     */
    private static function readImport(array $tokens, int $at, array &$imports): array
    {
        $names = [];
        $prefix = '';
        $current = null;
        $alias = null;
        $expectAlias = false;
        $count = \count($tokens);
        $i = $at + 1;
        for (; $i < $count; ++$i) {
            $token = $tokens[$i];
            if ($token->is([\T_WHITESPACE, \T_COMMENT, \T_DOC_COMMENT, \T_FUNCTION, \T_CONST])) {
                continue;
            }
            if ($token->is([\T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED, \T_STRING]) && !$expectAlias) {
                $current = $prefix.ltrim($token->text, '\\');
                continue;
            }
            if ($token->is(\T_AS)) {
                $expectAlias = true;
                continue;
            }
            if ($token->is(\T_STRING) && $expectAlias) {
                $alias = $token->text;
                $expectAlias = false;
                continue;
            }
            if ($token->is(\T_NAME_QUALIFIED) || $token->is(\T_NS_SEPARATOR)) {
                continue;
            }
            if ($token->is('{')) {
                // The name before the brace ends with a separator in the group syntax: `A\B\{C, D}`.
                $prefix = rtrim((string) $current, '\\').'\\';
                $current = null;
                continue;
            }
            if ($token->is([',', '}', ';'])) {
                if (null !== $current) {
                    $names[] = $current;
                    $last = explode('\\', $current);
                    $imports[strtolower($alias ?? end($last))] = $current;
                }
                $current = null;
                $alias = null;
                if ($token->is('}')) {
                    $prefix = '';
                }
                if ($token->is(';')) {
                    break;
                }
            }
        }

        return [$i, $names];
    }
}
