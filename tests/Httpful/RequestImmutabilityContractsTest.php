<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Mime;
use Httpful\Request;
use Httpful\Stream;
use PHPUnit\Framework\TestCase;

/**
 * Every with*() method must leave the request it was called on unchanged and return a new instance.
 *
 * @internal
 */
final class RequestImmutabilityContractsTest extends TestCase
{
    /**
     * @return array<string, array{0: callable(Request): mixed}>
     */
    public function withMethodProvider(): array
    {
        return [
            'withBody'                  => [static function (Request $r) {
                return $r->withBody(Stream::create('body'));
            }],
            'withHeader'                => [static function (Request $r) {
                return $r->withHeader('X-Test', 'value');
            }],
            'withMethod'                => [static function (Request $r) {
                return $r->withMethod('PUT');
            }],
            'withProtocolVersion'       => [static function (Request $r) {
                return $r->withProtocolVersion('2.0');
            }],
            'registerPayloadSerializer' => [static function (Request $r) {
                return $r->registerPayloadSerializer(Mime::JSON, static function ($payload) {
                    return 'serialized';
                });
            }],
            'withRetry'                 => [static function (Request $r) {
                return $r->withRetry(3);
            }],
            'withRetryDelay'            => [static function (Request $r) {
                return $r->withRetryDelay(2);
            }],
            'withRetryMaxTime'          => [static function (Request $r) {
                return $r->withRetryMaxTime(30);
            }],
            'withRetryAllErrors'        => [static function (Request $r) {
                return $r->withRetryAllErrors(true);
            }],
            'withAttachment'            => [static function (Request $r) {
                return $r->withAttachment(['file' => __FILE__]);
            }],
            'withCacheControl'          => [static function (Request $r) {
                return $r->withCacheControl('no-cache');
            }],
            'withContentCharset'        => [static function (Request $r) {
                return $r->withContentCharset('ISO-8859-1');
            }],
            'withPort'                  => [static function (Request $r) {
                return $r->withPort(8080);
            }],
            'withContentTypeCsv'        => [static function (Request $r) {
                return $r->withContentTypeCsv();
            }],
            'withContentTypeForm'       => [static function (Request $r) {
                return $r->withContentTypeForm();
            }],
            'withContentTypeHtml'       => [static function (Request $r) {
                return $r->withContentTypeHtml();
            }],
            'withContentTypePlain'      => [static function (Request $r) {
                return $r->withContentTypePlain();
            }],
            'withContentTypeXml'        => [static function (Request $r) {
                return $r->withContentTypeXml();
            }],
            'withCurlOption'            => [static function (Request $r) {
                return $r->withCurlOption(\CURLOPT_MAXREDIRS, 3);
            }],
            'withDigestAuth'            => [static function (Request $r) {
                return $r->withDigestAuth('user', 'secret');
            }],
            'withErrorHandler'          => [static function (Request $r) {
                return $r->withErrorHandler(static function () {
                });
            }],
            'withExpectedType'          => [static function (Request $r) {
                return $r->withExpectedType(Mime::XML);
            }],
            'withHeaders'               => [static function (Request $r) {
                return $r->withHeaders(['X-One' => '1', 'X-Two' => '2']);
            }],
            'withNtlmAuth'              => [static function (Request $r) {
                return $r->withNtlmAuth('user', 'secret');
            }],
            'withParam'                 => [static function (Request $r) {
                return $r->withParam('a', 'b');
            }],
            'withParams'                => [static function (Request $r) {
                return $r->withParams(['a' => 'b', 'c' => 'd']);
            }],
            'withParseCallback'         => [static function (Request $r) {
                return $r->withParseCallback(static function ($body) {
                    return $body;
                });
            }],
            'withProxy'                 => [static function (Request $r) {
                return $r->withProxy('proxy.example.com', 3128);
            }],
            'withDownload'              => [static function (Request $r) {
                return $r->withDownload(\sys_get_temp_dir() . '/httpful-download-test');
            }],
            'withHttp2Tls'              => [static function (Request $r) {
                return $r->withHttp2Tls();
            }],
            'followRedirects'           => [static function (Request $r) {
                return $r->followRedirects();
            }],
            'withAddedHeader'           => [static function (Request $r) {
                return $r->withAddedHeader('X-Original', 'more');
            }],
            'withoutHeader'             => [static function (Request $r) {
                return $r->withoutHeader('X-Original');
            }],
            'withBasicAuth'             => [static function (Request $r) {
                return $r->withBasicAuth('user', 'secret');
            }],
            'withHeaders (empty)'       => [static function (Request $r) {
                return $r->withHeaders([]);
            }],
            'withContentEncoding'       => [static function (Request $r) {
                return $r->withContentEncoding('gzip');
            }],
            'serializePayloadMode'      => [static function (Request $r) {
                return $r->serializePayloadMode(Request::SERIALIZE_PAYLOAD_ALWAYS);
            }],
            'alwaysSerializePayload'    => [static function (Request $r) {
                return $r->alwaysSerializePayload();
            }],
            'neverSerializePayload'     => [static function (Request $r) {
                return $r->neverSerializePayload();
            }],
            'smartSerializePayload'     => [static function (Request $r) {
                return $r->smartSerializePayload();
            }],
        ];
    }

    /**
     * @dataProvider withMethodProvider
     *
     * @param callable(Request): mixed $with
     */
    public function testWithMethodsLeaveTheOriginalRequestUnchanged(callable $with): void
    {
        $request = Request::post('http://example.com/path?x=1', ['a' => 'z'], Mime::JSON)
            ->withHeader('X-Original', 'yes')
            ->withCacheControl('public')
            ->withContentCharset('UTF-8');
        $snapshot = clone $request;
        $curl = $request->_curl();
        $headers = $request->getHeaders();

        $new = $with($request);

        static::assertInstanceOf(Request::class, $new);
        static::assertNotSame($request, $new);
        self::assertEqualsExceptForTheCurlHandle($snapshot, $request);
        static::assertSame($curl, $request->_curl());
        static::assertNotSame($curl, $new->_curl());
        // compared as arrays as well, so the check does not depend on how clone copies the Headers object
        static::assertSame($headers, $request->getHeaders());
    }

    public function testEmptyCacheControlKeepsTheCurrentValue(): void
    {
        $request = Request::get('http://example.com/')->withCacheControl('no-cache');

        self::assertEqualsExceptForTheCurlHandle($request, $request->withCacheControl(''));
    }

    public function testEmptyContentCharsetKeepsTheCurrentValue(): void
    {
        $request = Request::get('http://example.com/')->withContentCharset('ISO-8859-1');

        self::assertEqualsExceptForTheCurlHandle($request, $request->withContentCharset(''));
    }

    /**
     * Every copy of a request has its own cURL handle, everything else must be equal.
     */
    public static function assertEqualsExceptForTheCurlHandle(Request $expected, Request $actual): void
    {
        $expected = clone $expected;
        $curl = new \ReflectionProperty(Request::class, 'curl');
        if (\PHP_VERSION_ID < 80100) {
            $curl->setAccessible(true);
        }
        $curl->setValue($expected, $actual->_curl());

        static::assertEquals($expected, $actual);
    }
}
