<?php

declare(strict_types=1);

namespace App\Tests\Unit\Catalog\Search;

use App\Tests\Support\Search\ElasticsearchReferences;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The rule of {@see ElasticsearchClientUsersTest} on made-up files: every way to reach the Elasticsearch client, the one
 * the guard once missed (a namespace import, an alias, the factory) included, is found; a file without such a reference is not.
 */
final class ElasticsearchReferencesTest extends TestCase
{
    /**
     * @return iterable<string, array{string}>
     */
    public static function bypasses(): iterable
    {
        yield 'the plain import of the client' => ["<?php\nnamespace App\\Foo;\nuse Elastic\\Elasticsearch\\Client;\nfinal class A { public function __construct(private Client \$c) {} }"];
        yield 'an import of the namespace and a qualified name' => ["<?php\nnamespace App\\Foo;\nuse Elastic\\Elasticsearch;\nfinal class A { public function __construct(private Elasticsearch\\Client \$c) {} }"];
        yield 'an alias of the namespace' => ["<?php\nnamespace App\\Foo;\nuse Elastic\\Elasticsearch as Es;\nfinal class A { public function __construct(private Es\\Client \$c) {} }"];
        yield 'an alias of the client' => ["<?php\nnamespace App\\Foo;\nuse Elastic\\Elasticsearch\\Client as Es;\nfinal class A { public function __construct(private Es \$c) {} }"];
        yield 'a group import' => ["<?php\nnamespace App\\Foo;\nuse Elastic\\Elasticsearch\\{Response\\Elasticsearch, Client};\nfinal class A {}"];
        yield 'a fully qualified name without an import' => ["<?php\nnamespace App\\Foo;\nfinal class A { public function make(): object { return \\Elastic\\Elasticsearch\\ClientBuilder::create()->build(); } }"];
        yield 'a name of the namespace written in the braced namespace' => ["<?php\nnamespace App\\Foo {\nuse Elastic\\Elasticsearch\\Client;\nfinal class A { public function __construct(private Client \$c) {} }\n}"];
        yield 'the transport of the client' => ["<?php\nnamespace App\\Foo;\nuse Elastic\\Transport\\Exception\\NoNodeAvailableException;\nfinal class A {}"];
        yield 'the factory of the client in its own namespace' => ["<?php\nnamespace App\\Catalog\\Infrastructure\\Search;\nfinal class A { public function __construct(private ElasticsearchClientFactory \$f) {} }"];
        yield 'the factory imported' => ["<?php\nnamespace App\\Foo;\nuse App\\Catalog\\Infrastructure\\Search\\ElasticsearchClientFactory;\nfinal class A { public function __construct(private ElasticsearchClientFactory \$f) {} }"];
        yield 'the factory through an import of its namespace' => ["<?php\nnamespace App\\Foo;\nuse App\\Catalog\\Infrastructure\\Search;\nfinal class A { public function __construct(private Search\\ElasticsearchClientFactory \$f) {} }"];
        yield 'the factory fully qualified' => ["<?php\nnamespace App\\Foo;\nfinal class A { public function make(): void { new \\App\\Catalog\\Infrastructure\\Search\\ElasticsearchClientFactory('x', 1.0); } }"];
        yield 'a class name in a string' => ["<?php\nnamespace App\\Foo;\nfinal class A { public function make(): object { \$c = 'Elastic\\\\Elasticsearch\\\\ClientBuilder'; return \$c::create()->build(); } }"];
        yield 'the service of the client in an attribute' => ["<?php\nnamespace App\\Foo;\nuse Symfony\\Component\\DependencyInjection\\Attribute\\Autowire;\nfinal class A { public function __construct(#[Autowire('@app.search.client')] private object \$c) {} }"];
        yield 'the service of the long requests in an interpolated string' => ["<?php\nnamespace App\\Foo;\nfinal class A { public function id(string \$x): string { return \"@app.search.long_request_client{\$x}\"; } }"];
    }

    #[DataProvider('bypasses')]
    public function testEveryWayToTheClientIsFound(string $php): void
    {
        self::assertNotSame([], ElasticsearchReferences::in($php));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function innocents(): iterable
    {
        yield 'no reference' => ["<?php\nnamespace App\\Foo;\nfinal class A {}"];
        yield 'a comment that names the client' => ["<?php\nnamespace App\\Foo;\n// use Elastic\\Elasticsearch\\Client;\n/** @see \\Elastic\\Elasticsearch\\Client and ElasticsearchClientFactory */\nfinal class A {}"];
        yield 'a class of the project that only starts with the name' => ["<?php\nnamespace App\\Foo;\nuse App\\Shared\\Infrastructure\\Health\\Probe\\ElasticsearchProbe;\nfinal class A { public function __construct(private ElasticsearchProbe \$p) {} }"];
        yield 'a trait and a closure in a class' => ["<?php\nnamespace App\\Foo;\nfinal class A { use \\App\\Foo\\T; public function f(int \$x): \\Closure { return function () use (\$x): int { return \$x; }; } }"];
        yield 'a text about Elasticsearch' => ["<?php\nnamespace App\\Foo;\nfinal class A { public function m(): string { return 'Elasticsearch is unreachable'; } }"];
        yield 'an unrelated name that an import shadows' => ["<?php\nnamespace App\\Foo;\nuse App\\Other\\Client;\nfinal class A { public function __construct(private Client \$c) {} }"];
    }

    #[DataProvider('innocents')]
    public function testAFileWithoutAReferenceIsNotFlagged(string $php): void
    {
        self::assertSame([], ElasticsearchReferences::in($php));
    }

    public function testTheFoundNamesAreResolved(): void
    {
        $found = ElasticsearchReferences::in("<?php\nnamespace App\\Foo;\nuse Elastic\\Elasticsearch;\nfinal class A { public function __construct(private Elasticsearch\\Client \$c) {} }");

        self::assertContains('Elastic\\Elasticsearch\\Client', $found);
    }
}
