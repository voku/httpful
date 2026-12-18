<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Uri;
use Httpful\UriResolver;
use PHPUnit\Framework\TestCase;

/**
 * Behaviour of Uri / UriResolver that the mutation tests showed was not pinned down yet.
 *
 * @internal
 */
final class UriMutationContractsTest extends TestCase
{
    public function testWithPortReturnsTheSameInstanceForTheSamePort(): void
    {
        $uri = new Uri('http://example.com:8080/');

        static::assertSame($uri, $uri->withPort(8080));
        static::assertNotSame($uri, $uri->withPort(8081));
    }

    public function testWithPortValidatesAnUnvalidatedHttpUri(): void
    {
        // the constructor does not validate: "http:/path" keeps an empty host until a with*() call validates it
        $uri = (new Uri('http:/path'))->withPort(8080);

        static::assertSame('localhost', $uri->getHost());
        static::assertSame('http://localhost:8080/path', (string) $uri);
    }

    public function testWithUserInfoValidatesAnUnvalidatedHttpUri(): void
    {
        $uri = (new Uri('http:/path'))->withUserInfo('user');

        static::assertSame('localhost', $uri->getHost());
        static::assertSame('http://user@localhost/path', (string) $uri);
    }

    public function testWithSchemeHttpSetsTheDefaultHost(): void
    {
        $uri = (new Uri('/path'))->withScheme('http');

        static::assertSame('localhost', $uri->getHost());
        static::assertSame('http://localhost/path', (string) $uri);
    }

    public function testFromPartsSetsTheDefaultHostForHttp(): void
    {
        $uri = Uri::fromParts(['scheme' => 'https', 'path' => '/x']);

        static::assertSame('localhost', $uri->getHost());
        static::assertSame('https://localhost/x', (string) $uri);
    }

    public function testWithPathAddsTheLeadingSlashForASingleCharacterPath(): void
    {
        static::assertSame('/a', (new Uri('http://example.com'))->withPath('a')->getPath());
    }

    public function testTheLeadingSlashFixTriggersTheFullDeprecationMessage(): void
    {
        \error_clear_last();

        (new Uri('http://example.com'))->withPath('a');

        $error = \error_get_last();
        static::assertIsArray($error);
        static::assertSame(\E_USER_DEPRECATED, $error['type']);
        static::assertSame(
            'The path of a URI with an authority must start with a slash "/" or be empty. Automagically fixing the URI '
            . 'by adding a leading slash to the path is deprecated since version 1.4 and will throw an exception instead.',
            $error['message']
        );
    }

    public function testAbsolutePathReferenceNeedsAnEmptyScheme(): void
    {
        // scheme set, no authority (file: has no default host), path starts with "/"
        static::assertFalse(Uri::isAbsolutePathReference(new Uri('file:/etc/hosts')));
        static::assertTrue(Uri::isAbsolutePathReference(new Uri('/etc/hosts')));
    }

    public function testAbsolutePathReferenceAcceptsTheRootPath(): void
    {
        static::assertTrue(Uri::isAbsolutePathReference(new Uri('/')));
    }

    public function testRelativePathReferenceNeedsAnEmptyScheme(): void
    {
        static::assertFalse(Uri::isRelativePathReference(new Uri('mailto:user')));
        static::assertTrue(Uri::isRelativePathReference(new Uri('user')));
    }

    public function testTheRootPathIsNotARelativePathReference(): void
    {
        static::assertFalse(Uri::isRelativePathReference(new Uri('/')));
        static::assertTrue(Uri::isRelativePathReference(new Uri('a')));
    }

    public function testUserInfoKeepsSubDelimiters(): void
    {
        $uri = (new Uri('http://example.com'))->withUserInfo("a!b\$c'd", 'e(f)*g+h,i;j=k');

        static::assertSame("a!b\$c'd:e(f)*g+h,i;j=k", $uri->getUserInfo());
    }

    public function testWithQueryValueOnAnEmptyQueryHasNoLeadingSeparator(): void
    {
        static::assertSame('a=b', Uri::withQueryValue(new Uri('http://example.com/'), 'a', 'b')->getQuery());
        static::assertSame('a=b&c=d', Uri::withQueryValues(new Uri('http://example.com/'), ['a' => 'b', 'c' => 'd'])->getQuery());
    }

    public function testQueryKeysAreComparedDecoded(): void
    {
        $uri = new Uri('http://example.com/?a%20b=1&c=2');

        static::assertSame('c=2', Uri::withoutQueryValue($uri, 'a%20b')->getQuery());
        static::assertSame('c=2&a%20b=3', Uri::withQueryValue($uri, 'a%20b', '3')->getQuery());
    }

    public function testRelativizeKeepsATargetWithoutAuthorityAgainstABaseWithAuthority(): void
    {
        $base = new Uri('file://host/a/b');
        $target = new Uri('file:/x/y');

        static::assertSame($target, UriResolver::relativize($base, $target));
    }

    public function testRelativizeStopsAtTheFirstDifferentSegment(): void
    {
        $base = new Uri('http://example.com/a/x/c/d');
        $target = new Uri('http://example.com/a/y/c/e');

        static::assertSame('../../y/c/e', (string) UriResolver::relativize($base, $target));
    }

    public function testRelativizePrefixesOnlyAFirstSegmentWithAColon(): void
    {
        $base = new Uri('http://example.com/x/y');

        static::assertSame('./b:c', (string) UriResolver::relativize($base, new Uri('http://example.com/x/b:c')));
        static::assertSame('a/b:c', (string) UriResolver::relativize($base, new Uri('http://example.com/x/a/b:c')));
    }

    public function testRemoveDotSegmentsKeepsTheLeadingSlashAfterLeavingTheRoot(): void
    {
        static::assertSame('/a', UriResolver::removeDotSegments('/../a'));
        static::assertSame('/', UriResolver::removeDotSegments('/..'));
        // the result "/" of an empty first segment already starts with a slash
        static::assertSame('//', UriResolver::removeDotSegments('//.'));
    }
}
