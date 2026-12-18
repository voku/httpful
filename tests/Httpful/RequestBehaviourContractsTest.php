<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Curl\Curl;
use Httpful\Exception\NetworkErrorException;
use Httpful\Request;
use PHPUnit\Framework\TestCase;

/**
 * Request behaviour that the mutation tests showed was not pinned down yet.
 *
 * @internal
 */
final class RequestBehaviourContractsTest extends TestCase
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
        $decoded = \json_decode((string) $request->send()->getRawBody(), true);
        static::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param mixed ...$arguments
     *
     * @return mixed
     */
    private static function callPrivate(Request $request, string $method, ...$arguments)
    {
        $reflection = new \ReflectionMethod($request, $method);
        $reflection->setAccessible(true);

        return $reflection->invokeArgs($reflection->isStatic() ? null : $request, $arguments);
    }

    private static function failingCurl(int $httpStatusCode, int $curlErrorCode = 0, string $curlErrorMessage = ''): Curl
    {
        $curl = new Curl();
        $curl->error = true;
        $curl->httpStatusCode = $httpStatusCode;
        if ($curlErrorCode !== 0) {
            $curl->curlError = true;
            $curl->curlErrorCode = $curlErrorCode;
            $curl->curlErrorMessage = $curlErrorMessage;
        } else {
            $curl->httpError = true;
        }

        return $curl;
    }

    private static function retryDecider(Request $request): callable
    {
        $decider = $request->_curlPrep()->_curl()->getRetryDecider();
        static::assertIsCallable($decider);

        return $decider;
    }

    public function testGetAndDeleteAppendTheParamsToTheUri(): void
    {
        static::assertSame('http://example.com/p?a=b', Request::get('http://example.com/p', ['a' => 'b'])->getUriString());
        static::assertSame('http://example.com/p?x=1&a=b', Request::get('http://example.com/p?x=1', ['a' => 'b'])->getUriString());
        static::assertSame('http://example.com/p', Request::get('http://example.com/p', [])->getUriString());

        static::assertSame('http://example.com/p?a=b', Request::delete('http://example.com/p', ['a' => 'b'])->getUriString());
        static::assertSame('http://example.com/p?x=1&a=b', Request::delete('http://example.com/p?x=1', ['a' => 'b'])->getUriString());
        static::assertSame('http://example.com/p', Request::delete('http://example.com/p', [])->getUriString());
    }

    public function testEnableKeepAliveDefaultsToFiveMinutes(): void
    {
        static::assertSame(300, Request::get('http://example.com/')->enableKeepAlive()->getIterator()['keep_alive']);
    }

    public function testEnableKeepAliveRejectsANonPositiveValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid keep-alive input: 0');

        Request::get('http://example.com/')->enableKeepAlive(0);
    }

    public function testFollowRedirectsClampsTheLimitAtZero(): void
    {
        static::assertSame(0, Request::get('http://example.com/')->followRedirects(-5)->getIterator()['max_redirects']);
        static::assertSame(0, Request::get('http://example.com/')->followRedirects(0)->getIterator()['max_redirects']);
        static::assertSame(4, Request::get('http://example.com/')->followRedirects(4)->getIterator()['max_redirects']);
    }

    public function testGetHeaderTrimsSpacesAndTabs(): void
    {
        $request = Request::get('http://example.com/')
            ->withHeader('X-Single', " \tvalue\t ")
            ->withHeader('X-List', [' a ', "\tb\t"]);

        static::assertSame(['value'], $request->getHeader('X-Single'));
        static::assertSame(['a', 'b'], $request->getHeader('X-List'));
    }

    public function testHasDigestAuthNeedsUserPasswordAndDigest(): void
    {
        static::assertTrue(Request::get('http://example.com/')->withDigestAuth('user', 'secret')->hasDigestAuth());
        static::assertFalse(Request::get('http://example.com/')->withDigestAuth('user', '')->hasDigestAuth());
        static::assertFalse(
            Request::get('http://example.com/')
                ->withCurlOption(\CURLOPT_HTTPAUTH, \CURLAUTH_BASIC)
                ->withBasicAuth('user', 'secret')
                ->hasDigestAuth()
        );
    }

    public function testResetClosesAndReplacesTheCurlHandle(): void
    {
        $request = Request::get('http://example.com/')->_curlPrep();
        $oldCurl = $request->_curl();
        static::assertInstanceOf(Curl::class, $oldCurl);
        static::assertNotFalse($oldCurl->getCurl());

        $request->reset();

        static::assertFalse($oldCurl->getCurl());
        static::assertNotSame($oldCurl, $request->_curl());
        static::assertTrue($request->hasBeenInitialized());
    }

    public function testWithTimeoutRejectsAValueThatDoesNotStartWithADigit(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Request::get('http://example.com/')->withTimeout('x1');
    }

    public function testWithRetryRejectsTrailingCharacters(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        Request::get('http://example.com/')->withRetry('3x');
    }

    public function testWithRetryDelayRejectsTrailingCharacters(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage("Invalid retry delay provided: '1.5s'");

        Request::get('http://example.com/')->withRetryDelay('1.5s');
    }

    public function testRetryOnAllErrorsEnablesRetryAllErrors(): void
    {
        static::assertTrue(Request::get('http://example.com/')->retryOnAllErrors()->getIterator()['retry_all_errors']);
    }

    public function testCacheFilesAreWritableByDefault(): void
    {
        if (!\defined('CURLOPT_ALTSVC_CTRL') && !\defined('CURLOPT_HSTS_CTRL')) {
            self::markTestSkipped('Alt-Svc and HSTS curl options are not supported by this build.');
        }

        $request = Request::get('http://example.com/');
        $file = \sys_get_temp_dir() . '/httpful-cache-test';

        if (\defined('CURLOPT_ALTSVC_CTRL')) {
            static::assertSame(
                $request->withAltSvcCache($file, false)->getIterator()['additional_curl_opts'][\CURLOPT_ALTSVC_CTRL],
                $request->withAltSvcCache($file)->getIterator()['additional_curl_opts'][\CURLOPT_ALTSVC_CTRL]
            );
        }

        if (\defined('CURLOPT_HSTS_CTRL')) {
            static::assertSame(
                $request->withHstsCache($file, false)->getIterator()['additional_curl_opts'][\CURLOPT_HSTS_CTRL],
                $request->withHstsCache($file)->getIterator()['additional_curl_opts'][\CURLOPT_HSTS_CTRL]
            );
        }
    }

    public function testBuildResponseWithoutCurlNamesTheUri(): void
    {
        $this->expectException(NetworkErrorException::class);
        $this->expectExceptionMessage('Unable to build the response for "http://example.com/x". => "curl" === null');

        $request = Request::get('http://example.com/x');
        (function () {
            $this->curl = null;
        })->call($request);

        $request->_buildResponse('');
    }

    public function testAMissingCurlConstantIsNamedInTheError(): void
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('The installed cURL extension does not support CURL_HTTPFUL_DOES_NOT_EXIST.');

        self::callPrivate(Request::get('http://example.com/'), '_requireCurlConstant', 'CURL_HTTPFUL_DOES_NOT_EXIST');
    }

    public function testProtocolVersionOneZeroIsSentAsHttp10(): void
    {
        $echo = self::echoOf(Request::get(self::echoUrl())->withProtocolVersion('1.0'));

        static::assertSame('HTTP/1.0', $echo['protocol']);
    }

    public function testResolveKeepsEveryEntry(): void
    {
        $entries = ['a.example:80:127.0.0.1', 'b.example:80:127.0.0.1'];

        static::assertSame($entries, Request::get('http://example.com/')->withResolve($entries)->getIterator()['additional_curl_opts'][\CURLOPT_RESOLVE]);
        static::assertSame($entries, Request::get('http://example.com/')->withConnectTo($entries)->getIterator()['additional_curl_opts'][\CURLOPT_CONNECT_TO]);
    }

    /**
     * @return array<string, array{0: string, 1: string, 2: bool}>
     */
    public function tlsRangeProvider(): array
    {
        return [
            '1.0 .. 1 is allowed'     => ['1.0', '1', true],
            '1.1 .. 1.0 is rejected'  => ['1.1', '1.0', false],
            '1.1 .. 1.1 is allowed'   => ['1.1', '1.1', true],
            '1.2 .. 1.1 is rejected'  => ['1.2', '1.1', false],
            '1.3 .. 1.2 is rejected'  => ['1.3', '1.2', false],
            '1.2 .. 1.3 is allowed'   => ['1.2', '1.3', true],
        ];
    }

    /**
     * @dataProvider tlsRangeProvider
     */
    public function testTlsVersionRanges(string $minimum, string $maximum, bool $allowed): void
    {
        if (!$allowed) {
            $this->expectException(\InvalidArgumentException::class);
            $this->expectExceptionMessage('The minimum TLS version cannot be greater than the maximum TLS version.');
        }

        $request = Request::get('http://example.com/')->withTlsVersion($minimum, $maximum);

        static::assertArrayHasKey(\CURLOPT_SSLVERSION, $request->getIterator()['additional_curl_opts']);
    }

    public function testTheMaximumTls13UsesTheMaxConstant(): void
    {
        $request = Request::get('http://example.com/')->withTlsVersion('1.2', '1.3');

        static::assertSame(
            \CURL_SSLVERSION_TLSv1_2 | \CURL_SSLVERSION_MAX_TLSv1_3,
            $request->getIterator()['additional_curl_opts'][\CURLOPT_SSLVERSION]
        );
    }

    /**
     * @return array<string, array{0: int, 1: bool}>
     */
    public function retryableStatusProvider(): array
    {
        return [
            '408' => [408, true],
            '428' => [428, false],
            '429' => [429, true],
            '430' => [430, false],
            '499' => [499, false],
            '500' => [500, true],
            '501' => [501, false],
            '502' => [502, true],
            '503' => [503, true],
            '504' => [504, true],
        ];
    }

    /**
     * @dataProvider retryableStatusProvider
     */
    public function testRetryableStatusCodes(int $status, bool $retryable): void
    {
        $decider = self::retryDecider(Request::get('http://example.com/')->withRetry(1)->withRetryDelay(0));

        static::assertSame($retryable, $decider(self::failingCurl($status)));
    }

    public function testACurlErrorIsNotRetriedBecauseOfTheStatusCode(): void
    {
        $decider = self::retryDecider(Request::get('http://example.com/')->withRetry(1)->withRetryDelay(0));

        static::assertFalse($decider(self::failingCurl(503, \CURLE_COULDNT_RESOLVE_HOST, 'Could not resolve host')));
    }

    public function testConnectionRefusedIsOnlyRetriedWhenEnabled(): void
    {
        $decider = self::retryDecider(Request::get('http://example.com/')->withRetry(1)->withRetryDelay(0));

        static::assertFalse($decider(self::failingCurl(0, \CURLE_COULDNT_CONNECT, 'Connection refused')));
    }

    public function testTheDefaultBackoffDoublesTheDelay(): void
    {
        // 1 s, then 2 s, then 4 s: with a 3.5 s budget the third retry no longer fits
        $decider = self::retryDecider(Request::get('http://example.com/')->withRetry(5)->withRetryMaxTime(3.5));
        $curl = self::failingCurl(503);

        static::assertTrue($decider($curl));
        static::assertTrue($decider($curl));
        static::assertFalse($decider($curl));
    }

    public function testAnEmptyHeaderValueIsSentAsAnEmptyHeader(): void
    {
        $echo = self::echoOf(Request::get(self::echoUrl())->withHeader('X-Empty', ''));

        static::assertArrayHasKey('x-empty', $echo['headers']);
        static::assertSame('', $echo['headers']['x-empty']);
    }

    public function testAdditionalCurlOptionsAreApplied(): void
    {
        $echo = self::echoOf(Request::get(self::echoUrl())->withCurlOption(\CURLOPT_REFERER, 'https://referer.example/'));

        static::assertSame('https://referer.example/', $echo['headers']['referer'] ?? null);
    }

    public function testADownloadIsSentAsGet(): void
    {
        $file = (string) \tempnam(\sys_get_temp_dir(), 'httpful-download-');

        try {
            Request::delete(self::echoUrl())->withDownload($file)->send();

            $echo = \json_decode((string) \file_get_contents($file), true);
            static::assertIsArray($echo);
            static::assertSame('GET', $echo['method']);
        } finally {
            if (\file_exists($file)) {
                \unlink($file);
            }
        }
    }

    public function testUserAgentAppendsServerSoftwareAndBrowserAgent(): void
    {
        $backup = $_SERVER;

        try {
            $_SERVER['SERVER_SOFTWARE'] = 'nginx/1.2.3';
            $_SERVER['HTTP_USER_AGENT'] = 'browser/4.5';
            unset($_SERVER['TERM_PROGRAM'], $_SERVER['TERM_PROGRAM_VERSION']);

            $userAgent = Request::get('http://example.com/')->buildUserAgent();

            static::assertStringStartsWith('User-Agent: Http/PhpClient (cURL/', $userAgent);
            static::assertStringEndsWith(' PHP/' . \PHP_VERSION . ' (' . \PHP_OS . ') nginx/1.2.3 browser/4.5)', $userAgent);

            unset($_SERVER['SERVER_SOFTWARE']);
            $_SERVER['TERM_PROGRAM'] = 'term';
            $_SERVER['TERM_PROGRAM_VERSION'] = '7';

            static::assertStringEndsWith(
                ' PHP/' . \PHP_VERSION . ' (' . \PHP_OS . ') term/7 browser/4.5)',
                Request::get('http://example.com/')->buildUserAgent()
            );
        } finally {
            $_SERVER = $backup;
        }
    }
}
