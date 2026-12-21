<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Exception\NetworkErrorException;
use Httpful\Http;
use Httpful\Mime;
use Httpful\Request;
use PHPUnit\Framework\TestCase;

/**
 * What a Request puts on the wire: the query, the body, its length, the timeouts, the protocol version and
 * cURL's verbose output.
 *
 * @internal
 */
final class RequestWireRegressionTest extends TestCase
{
    private static function echoUrl(string $query = ''): string
    {
        return 'http://' . \TEST_SERVER . '/request-echo.php' . ($query !== '' ? '?' . $query : '');
    }

    /**
     * @return array<string, mixed>
     */
    private static function echoOf(Request $request): array
    {
        $decoded = \json_decode((string) $request->withTimeout(5)->send()->getRawBody(), true);
        static::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function emptyQueryProvider(): array
    {
        return [
            'only a question mark'         => ['?'],
            'a query without a parameter'  => ['?&'],
            'a query of empty separators'  => ['?&&'],
        ];
    }

    /**
     * @dataProvider emptyQueryProvider
     */
    public function testAQueryWithoutParametersIsDropped(string $query): void
    {
        $echo = self::echoOf(Request::get(self::echoUrl() . $query));

        static::assertSame('/request-echo.php', $echo['uri']);
    }

    public function testAQueryWithParametersIsKept(): void
    {
        $echo = self::echoOf(Request::get(self::echoUrl('a=1&b=2')));

        static::assertSame('/request-echo.php?a=1&b=2', $echo['uri']);
    }

    public function testATimeoutUnderHalfAMillisecondStillLimitsTheRequest(): void
    {
        // 0.4 ms rounds to 0 ms, which cURL reads as "no timeout"
        $request = Request::get(self::echoUrl('sleep_ms=2000'))
            ->withTimeout(0.0004)
            ->withErrorHandler(static function (): void {
            });

        $start = \microtime(true);

        try {
            $request->send();
            static::fail('The request should have timed out.');
        } catch (NetworkErrorException $exception) {
            static::assertTrue($exception->wasTimeout());
        }

        static::assertLessThan(1.5, \microtime(true) - $start);
    }

    public function testATimeoutOfZeroStillMeansNoLimit(): void
    {
        $echo = self::echoOf(Request::get(self::echoUrl('sleep_ms=50'))->withConnectionTimeoutInSeconds(0)->withTimeout(0));

        static::assertSame('GET', $echo['method']);
    }

    public function testADownloadDoesNotAnnounceABodyItDoesNotSend(): void
    {
        $file = (string) \tempnam(\sys_get_temp_dir(), 'httpful-download-');

        try {
            Request::post(self::echoUrl(), 'payload', Mime::PLAIN)
                ->withTimeout(5)
                ->withDownload($file)
                ->send();

            $echo = \json_decode((string) \file_get_contents($file), true);
            static::assertIsArray($echo);
            static::assertSame('GET', $echo['method']);
            static::assertSame('', $echo['body']);
            static::assertSame('0', $echo['headers']['content-length'] ?? '0');
        } finally {
            if (\file_exists($file)) {
                \unlink($file);
            }
        }
    }

    public function testVerboseOutputIsWritten(): void
    {
        $stderr = \fopen('php://temp', 'w+b');
        static::assertIsResource($stderr);

        Request::get(self::echoUrl())
            ->withCurlOption(\CURLOPT_VERBOSE, true)
            ->withCurlOption(\CURLOPT_STDERR, $stderr)
            ->withTimeout(5)
            ->send();

        \rewind($stderr);
        static::assertStringContainsString('> GET /request-echo.php', (string) \stream_get_contents($stderr));
    }

    /**
     * @return array<string, array{0: float|int|string, 1: string}>
     */
    public static function protocolVersionProvider(): array
    {
        return [
            'float 1.0'  => [1.0, Http::HTTP_1_0],
            'string 1.0' => ['1.0', Http::HTTP_1_0],
            'float 1.1'  => [1.1, Http::HTTP_1_1],
            'float 2.0'  => [2.0, Http::HTTP_2_0],
            'string 2.0' => ['2.0', Http::HTTP_2_0],
            'int 2'      => [2, Http::HTTP_2_0],
            'float 3.0'  => [3.0, Http::HTTP_3],
        ];
    }

    /**
     * @dataProvider protocolVersionProvider
     *
     * @param float|int|string $version
     */
    public function testAProtocolVersionIsKeptWhateverItsType($version, string $expected): void
    {
        static::assertSame($expected, Request::get(self::echoUrl())->withProtocolVersion($version)->getProtocolVersion());
    }

    public function testAFloatProtocolVersionOneIsSentAsHttp10(): void
    {
        $echo = self::echoOf(Request::get(self::echoUrl())->withProtocolVersion(1.0));

        static::assertSame('HTTP/1.0', $echo['protocol']);
    }

    public function testAnArrayBodyThatIsNotAnUploadIsSentWhole(): void
    {
        $echo = self::echoOf(
            Request::post(self::echoUrl(), null, Mime::PLAIN)
                ->neverSerializePayload()
                ->withBodyFromArray(['name' => 'value'])
        );

        static::assertStringContainsString('name="name"', $echo['body']);
        static::assertSame((string) \strlen($echo['body']), $echo['headers']['content-length'] ?? null);
    }

    /**
     * @return array<string, array{0: \Closure(): Request}>
     */
    public static function zeroBodyProvider(): array
    {
        return [
            'payload argument'   => [static function (): Request {
                return Request::post(self::echoUrl(), '0', Mime::PLAIN);
            }],
            'body from a string' => [static function (): Request {
                return Request::post(self::echoUrl(), null, Mime::PLAIN)->withBodyFromString('0');
            }],
            'body from a stream' => [static function (): Request {
                $request = Request::post(self::echoUrl(), null, Mime::PLAIN)->withBody(Http::stream('0'));
                static::assertInstanceOf(Request::class, $request);

                return $request;
            }],
            'form value of zero' => [static function (): Request {
                return Request::post(self::echoUrl(), null, Mime::FORM)
                    ->withBodyFromArray(['count' => 0, 'flag' => '0', 'off' => false])
                    ->withExpectedType(Mime::PLAIN);
            }],
        ];
    }

    /**
     * @dataProvider zeroBodyProvider
     *
     * @param \Closure(): Request $request
     */
    public function testABodyOfZeroIsSent(\Closure $request): void
    {
        $echo = self::echoOf($request());

        static::assertContains($echo['body'], ['0', 'count=0&flag=0&off=0']);
        static::assertSame((string) \strlen($echo['body']), $echo['headers']['content-length'] ?? null);
    }

    public function testAPostWithABodyFollowsARedirect(): void
    {
        $start = \microtime(true);

        $echo = self::echoOf(Request::post(self::echoUrl('redirect=1'), 'payload', Mime::PLAIN)->followRedirects());

        // a 302 turns the POST into a GET without a body, as browsers do
        static::assertSame('GET', $echo['method']);
        static::assertSame('/request-echo.php?redirect=0', $echo['uri']);
        static::assertSame('', $echo['body']);
        static::assertLessThan(2.0, \microtime(true) - $start);
    }

    public function testAPostWithABodyIsSentWithItsLength(): void
    {
        $echo = self::echoOf(Request::post(self::echoUrl(), 'payload', Mime::PLAIN));

        static::assertSame('POST', $echo['method']);
        static::assertSame('payload', $echo['body']);
        static::assertSame('7', $echo['headers']['content-length'] ?? null);
    }

    public function testAnEmptyPostDoesNotWaitForContinue(): void
    {
        $start = \microtime(true);

        $echo = self::echoOf(Request::post(self::echoUrl()));

        static::assertSame('POST', $echo['method']);
        static::assertArrayNotHasKey('expect', $echo['headers']);
        static::assertSame('0', $echo['headers']['content-length'] ?? null);
        static::assertLessThan(0.9, \microtime(true) - $start);
    }

    public function testRawHeadersStillShowTheBodyLength(): void
    {
        $request = Request::post(self::echoUrl(), 'payload', Mime::PLAIN);
        $request->_curlPrep();

        static::assertStringContainsString("\r\nContent-Length: 7\r\n", $request->getRawHeaders());
    }

    /**
     * @return array<string, array{0: \Closure(Request): Request}>
     */
    public static function otherRequestProvider(): array
    {
        return [
            'the original request'       => [static function (Request $request): Request {
                return $request;
            }],
            'a copy'                     => [static function (Request $request): Request {
                return $request->withHeader('X-A', '1');
            }],
            'a request from a template'  => [static function (Request $request): Request {
                return Request::fromTemplate($request);
            }],
        ];
    }

    /**
     * @dataProvider otherRequestProvider
     */
    public function testTheLoginOfARequestIsNotSentWithAnotherOne(\Closure $other): void
    {
        $request = Request::get(self::echoUrl());
        $before = $other($request);

        $echo = self::echoOf($request->withBasicAuth('foo', 'bar'));
        static::assertSame('Basic ' . \base64_encode('foo:bar'), $echo['headers']['authorization'] ?? null);

        static::assertArrayNotHasKey('authorization', self::echoOf($before)['headers']);
        static::assertArrayNotHasKey('authorization', self::echoOf($other($request))['headers']);
    }

    /**
     * @dataProvider otherRequestProvider
     */
    public function testTheLoginOfARequestIsReplaced(\Closure $other): void
    {
        $request = Request::get(self::echoUrl())->withBasicAuth('foo', 'bar');
        static::assertSame('Basic ' . \base64_encode('foo:bar'), self::echoOf($request)['headers']['authorization'] ?? null);

        $echo = self::echoOf($other($request)->withBasicAuth('foo2', 'bar2'));
        static::assertSame('Basic ' . \base64_encode('foo2:bar2'), $echo['headers']['authorization'] ?? null);

        // the login is still a setting that a copy takes over
        static::assertSame('Basic ' . \base64_encode('foo:bar'), self::echoOf($other($request))['headers']['authorization'] ?? null);
    }

    /**
     * @dataProvider otherRequestProvider
     */
    public function testACurlOptionOfARequestIsNotUsedForAnotherOne(\Closure $other): void
    {
        $request = Request::get(self::echoUrl());

        static::assertSame('a=b', self::echoOf($request->withCurlOption(\CURLOPT_COOKIE, 'a=b'))['headers']['cookie'] ?? null);
        static::assertArrayNotHasKey('cookie', self::echoOf($other($request))['headers']);
    }

    /**
     * @return array<string, array{0: \Closure(Request, string): Request}>
     */
    public static function cookieOptionProvider(): array
    {
        return [
            'cookie jar'          => [static function (Request $request, string $file): Request {
                return $request->withCookieJar($file);
            }],
            'cookie file'         => [static function (Request $request, string $file): Request {
                return $request->withCookieFile($file);
            }],
            'cookie file and jar' => [static function (Request $request, string $file): Request {
                return $request->withCookieFile($file)->withCookieJar($file);
            }],
        ];
    }

    /**
     * @dataProvider cookieOptionProvider
     */
    public function testTheCookiesAreOnlySharedWithTheCopiesOfARequestWithCookies(\Closure $withCookies): void
    {
        $files = [];
        foreach ([0, 1, 2] as $i) {
            $files[$i] = (string) \tempnam(\sys_get_temp_dir(), 'httpful-cookies-');
        }

        try {
            $request = Request::get(\str_replace('request-echo.php', 'cookie-echo.php', self::echoUrl()));
            $withCookie = $withCookies($request, $files[0]);
            $otherUser = $withCookies($request, $files[1]);

            // the response keeps the request and its cURL handle
            $response = $withCookie->withUriFromString($withCookie->getUri() . '?set_cookie=1')->send();
            static::assertSame('', (string) $response);

            static::assertSame('minted=yes', (string) $withCookie->send());
            static::assertSame('minted=yes', (string) $withCookie->withHeader('X-A', '1')->send());
            static::assertSame('minted=yes', (string) Request::fromTemplate($withCookie)->send());

            static::assertSame('', (string) $request->send());
            static::assertSame('', (string) $otherUser->send());
            static::assertSame('', (string) $withCookies($withCookie, $files[2])->send());
        } finally {
            \array_map('unlink', $files);
        }
    }

    public function testACopyCanStopFollowingRedirects(): void
    {
        $request = Request::get(self::echoUrl('redirect=1'))->followRedirects();
        static::assertSame(200, $request->withTimeout(5)->send()->getStatusCode());

        static::assertSame(302, $request->doNotFollowRedirects()->withTimeout(5)->send()->getStatusCode());
        static::assertSame(200, $request->withTimeout(5)->send()->getStatusCode());
    }

    public function testEveryRequestHasItsOwnCurlHandles(): void
    {
        $request = Request::get(self::echoUrl());
        $request->initializeMulti();
        $curl = $request->_curl();
        $curlMulti = $request->_curlMulti();
        static::assertNotNull($curl);
        static::assertNotNull($curlMulti);

        foreach ([clone $request, Request::fromTemplate($request)] as $other) {
            static::assertNotNull($other->_curl());
            static::assertNotSame($curl, $other->_curl());
            static::assertNull($other->_curlMulti());

            $other->close();
            static::assertFalse($other->hasBeenInitialized());
            static::assertTrue($request->hasBeenInitialized());
        }

        static::assertSame($curl, $request->_curl());
        static::assertSame($curlMulti, $request->_curlMulti());
    }
}
