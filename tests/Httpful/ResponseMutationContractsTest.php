<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Exception\ResponseException;
use Httpful\Request;
use Httpful\Response;
use Httpful\Stream;
use PHPUnit\Framework\TestCase;

/**
 * Response behaviour that the mutation tests showed was not pinned down yet.
 *
 * @internal
 */
final class ResponseMutationContractsTest extends TestCase
{
    private const HEADERS = "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\nX-A: 1\r\n";

    public function testDebugInfoListsRequestStatusHintHeadersAndBody(): void
    {
        $request = Request::get('http://example.com/x')->withBody(Stream::create(''));
        $response = new Response('hello', self::HEADERS, $request);

        static::assertSame(
            "--- Request ---\n"
            . "GET http://example.com/x\n"
            . "Host: example.com\n"
            . "\n"
            . "=== Response Debug Info ===\n"
            . "Status : 200 OK\n"
            . "Hint   : Request was successful (200 OK).\n"
            . "\n"
            . "--- Response Headers ---\n"
            . "Content-Type: text/plain\n"
            . "X-A: 1\n"
            . "\n"
            . "--- Response Body ---\n"
            . 'hello',
            $response->debugInfo()
        );
    }

    public function testDebugInfoShowsANonEmptyRequestBody(): void
    {
        $request = Request::get('http://example.com/x')->withBody(Stream::create('payload'));

        static::assertStringContainsString(
            "Host: example.com\n\npayload\n\n=== Response Debug Info ===\n",
            (new Response('hello', self::HEADERS, $request))->debugInfo()
        );
    }

    public function testAMalformedStatusLineIsQuotedInTheError(): void
    {
        $this->expectException(ResponseException::class);
        $this->expectExceptionMessage('Unable to parse response code from HTTP response due to malformed response: "garbage"');

        new Response('', 'garbage');
    }

    public function testAnEmptyResponseCastsToAnEmptyString(): void
    {
        static::assertSame('', (string) new Response());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function serializedBodyProvider(): array
    {
        return [
            'object'                              => ['O:11:"FooNotFound":0:{}'],
            'object in an array'                  => ['a:1:{i:0;O:11:"FooNotFound":0:{}}'],
            'object that can not be unserialized' => ['O:7:"Closure":0:{}'],
            'array'                               => ['a:1:{i:0;i:1;}'],
            'false'                               => ['b:0;'],
        ];
    }

    /**
     * @dataProvider serializedBodyProvider
     */
    public function testCastingToAStringDoesNotUnserializeTheBody(string $body): void
    {
        $classes = [];
        $autoload = static function (string $class) use (&$classes): void {
            $classes[] = $class;
        };
        \spl_autoload_register($autoload, true, true);

        try {
            foreach (['text/plain', 'application/foo'] as $type) {
                $headers = "HTTP/1.1 200 OK\r\nContent-Type: " . $type . "\r\n";

                static::assertSame($body, (string) new Response($body, $headers));
            }

            $json = "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n";
            $request = Request::get('http://example.com/')->expectsJson();
            static::assertSame($body, (string) new Response((string) \json_encode($body), $json, $request));
        } finally {
            \spl_autoload_unregister($autoload);
        }

        static::assertNotContains('FooNotFound', $classes);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function jsonBodyProvider(): array
    {
        return [
            'object'      => ['{"a":1,"b":{"c":[1.5,null,true]}}'],
            'list'        => ['[1,2]'],
            'empty array' => ['[]'],
        ];
    }

    /**
     * @dataProvider jsonBodyProvider
     */
    public function testAParsedJsonBodyIsCastToJson(string $json): void
    {
        $response = new Response(
            $json,
            "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n",
            Request::get('http://example.com/')->expectsJson()
        );

        static::assertIsArray($response->getRawBody());
        static::assertSame($json, (string) $response);
        static::assertSame('other', (string) $response->withBody(Stream::createNotNull('other')));
    }

    public function testASerializableObjectFromAParseCallbackIsCastToJson(): void
    {
        $request = Request::get('http://example.com/')->withParseCallback(static function ($body): \ArrayObject {
            return new \ArrayObject(['body' => (string) $body]);
        });

        static::assertSame('{"body":"hello"}', (string) new Response('hello', self::HEADERS, $request));
    }

    public function testAnObjectFromAParseCallbackCanBeChangedBeforeTheCast(): void
    {
        $object = new \ArrayObject(['a' => 1]);
        $request = Request::get('http://example.com/')->withParseCallback(static function () use ($object): \ArrayObject {
            return $object;
        });
        $response = new Response('hello', self::HEADERS, $request);

        $object['b'] = 2;
        static::assertSame('{"a":1,"b":2}', (string) $response);

        // can not be serialized
        $object['c'] = static function (): void {
        };
        static::assertSame('{"a":1,"b":2,"c":{}}', (string) $response);
        static::assertSame('other', (string) $response->withBody(Stream::createNotNull('other')));
    }

    public function testWithAddedHeaderKeepsTheCurrentValue(): void
    {
        $response = new Response('hello', self::HEADERS);

        static::assertSame(['1', '2'], $response->withAddedHeader('X-A', '2')->getHeader('X-A'));
        static::assertSame(['1'], $response->getHeader('X-A'));
    }

    public function testWithMethodsLeaveTheOriginalResponseUnchanged(): void
    {
        $response = new Response('hello', self::HEADERS);
        $snapshot = clone $response;

        static::assertNotSame($response, $response->withBody(Stream::create('other')));
        static::assertNotSame($response, $response->withProtocolVersion('1.0'));
        static::assertNotSame($response, $response->withHeaders(['X-B' => '2']));
        static::assertEquals($snapshot, $response);
    }

    public function testWithHeadersWithoutHeadersReturnsANewInstance(): void
    {
        $response = new Response('hello', self::HEADERS);

        static::assertNotSame($response, $response->withHeaders([]));
    }

    public function testTheTransferHttpVersionMapsHttp2Tls(): void
    {
        $response = new Response('hello', self::HEADERS, null, ['http_version' => \CURL_HTTP_VERSION_2TLS]);

        static::assertSame(\Httpful\Http::HTTP_2_0, $response->getTransferHttpVersion());
    }

    public function testMissingTransferInfoCountsAsZero(): void
    {
        static::assertSame(0, (new Response('hello', self::HEADERS))->getRedirectCount());
    }

    public function testTheSuccessMessageNamesCodeAndReason(): void
    {
        static::assertSame('Request was successful (200 OK).', (new Response('hello', self::HEADERS))->getErrorMessage());
    }

    /**
     * @return array<string, array{0: int, 1: string}>
     */
    public function statusHintProvider(): array
    {
        return [
            '401' => [401, 'Unauthorized: '],
            '403' => [403, 'Forbidden: '],
            '405' => [405, 'Method Not Allowed: '],
            '410' => [410, 'Gone: '],
            '422' => [422, 'Unprocessable Entity: '],
            '504' => [504, 'Gateway Timeout: '],
        ];
    }

    /**
     * @dataProvider statusHintProvider
     */
    public function testStatusCodesHaveTheirOwnHint(int $code, string $hint): void
    {
        static::assertStringStartsWith($hint, (new Response())->withStatus($code)->getErrorMessage());

        // the neighbouring codes do not get this hint
        static::assertStringStartsNotWith($hint, (new Response())->withStatus($code - 1)->getErrorMessage());
        static::assertStringStartsNotWith($hint, (new Response())->withStatus($code + 1)->getErrorMessage());
    }

    public function testAutoParsingCanBeDisabled(): void
    {
        $request = Request::get('http://example.com/')->disableAutoParsing();
        $response = new Response('{"a":1}', "HTTP/1.1 200 OK\r\nContent-Type: application/json\r\n", $request);

        // the body is not parsed: the raw body is the body stream
        static::assertInstanceOf(Stream::class, $response->getRawBody());
        static::assertSame('{"a":1}', (string) $response->getRawBody());
    }

    public function testAnUnregisteredSubtypeIsParsedWithItsParentType(): void
    {
        $response = new Response('{"a":1}', "HTTP/1.1 200 OK\r\nContent-Type: application/vnd.api+json\r\n");

        static::assertSame(['a' => 1], $response->getRawBody());
    }

    public function testTheFirstCharsetWins(): void
    {
        $response = new Response('hello', "HTTP/1.1 200 OK\r\nContent-Type: text/plain; charset=ISO-8859-1; charset=UTF-8\r\n");

        static::assertSame('ISO-8859-1', $response->getCharset());
    }
}
