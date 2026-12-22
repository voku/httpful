<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\ClientMulti;
use Httpful\Exception\NetworkErrorException;
use Httpful\Mime;
use Httpful\Request;
use Httpful\Response;
use PHPUnit\Framework\TestCase;

/**
 * What cURL sends to another host when it follows a redirect.
 *
 * @internal
 */
final class RedirectToOtherHostTest extends TestCase
{
    private const FIRST = 'http://first.test/request-echo.php';

    private const OTHER = 'http://other.test/request-echo.php';

    /**
     * Every host name and port leads to the local test server.
     */
    private static function prepare(Request $request): Request
    {
        return $request
            ->withConnectTo('::' . \TEST_SERVER)
            ->withNoProxy('*')
            ->withHeader('X-Api-Key', 'secret')
            ->withHeader('Authorization', 'Bearer secret')
            ->withHeader('Cookie', 'id=secret')
            ->withHeader('X-Accept', 'secret')
            ->withHeader('Accept-Language', 'de')
            ->withHeader('If-None-Match', '"1"')
            ->withUserAgent('my-client')
            ->withTimeout(5)
            ->withErrorHandler(static function (): void {
            })
            ->followRedirects(3);
    }

    private static function redirect(string $location, int $code = 302, string $from = self::FIRST): string
    {
        return $from . '?' . \http_build_query(['code' => $code, 'location' => $location]);
    }

    private static function post(string $url): Request
    {
        return self::prepare(Request::post($url, ['password' => 'secret'], Mime::JSON));
    }

    /**
     * @return array{method: string, uri: string, headers: array<string, string>, body: string}
     */
    private static function echoOf(Response $response): array
    {
        // a request with a JSON body also expects JSON, so its response is already decoded
        $body = $response->getRawBody();
        $decoded = \is_array($body) ? $body : \json_decode((string) $body, true);
        static::assertIsArray($decoded);

        return $decoded;
    }

    /**
     * @param array{headers: array<string, string>, body: string} $echo
     */
    private static function assertNoSecrets(array $echo): void
    {
        static::assertStringNotContainsString('secret', (string) \json_encode($echo));
        static::assertSame('de', $echo['headers']['accept-language'] ?? null);
        static::assertSame('"1"', $echo['headers']['if-none-match'] ?? null);
        static::assertSame('my-client', $echo['headers']['user-agent'] ?? null);
        static::assertArrayHasKey('accept', $echo['headers']);
        static::assertArrayHasKey('content-type', $echo['headers']);
    }

    /**
     * @param array{headers: array<string, string>} $echo
     */
    private static function assertAllHeaders(array $echo): void
    {
        static::assertSame('secret', $echo['headers']['x-api-key'] ?? null);
        static::assertSame('Bearer secret', $echo['headers']['authorization'] ?? null);
        static::assertSame('id=secret', $echo['headers']['cookie'] ?? null);
        static::assertSame('de', $echo['headers']['accept-language'] ?? null);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function otherHostProvider(): array
    {
        return [
            'other host'                         => [self::OTHER],
            'subdomain'                          => ['http://www.first.test/request-echo.php'],
            'the first host as a subdomain'      => ['http://first.test.other.test/request-echo.php'],
            'other port'                         => ['http://first.test:8080/request-echo.php'],
            'without a scheme'                   => ['//other.test/request-echo.php'],
            'only one slash'                     => ['http:/other.test/request-echo.php'],
            'three slashes'                      => ['http:///other.test/request-echo.php'],
            'upper case'                         => ['HTTP://OTHER.TEST/request-echo.php'],
            'the first host as a user name'      => ['http://first.test@other.test/request-echo.php'],
            'the first host and port as a login' => ['http://first.test:80@other.test/request-echo.php'],
        ];
    }

    /**
     * @dataProvider otherHostProvider
     */
    public function testAnotherHostGetsNoSecrets(string $location): void
    {
        $echo = self::echoOf(self::prepare(Request::get(self::redirect($location)))->send());

        static::assertSame('/request-echo.php', $echo['uri']);
        self::assertNoSecrets($echo);
    }

    public function testAnUnusualLocationGetsNoSecrets(): void
    {
        // cURL 8.5 goes to the other host, cURL 8.18 reads it as a path on the first host
        $metaData = self::prepare(Request::get(self::redirect("\x0B//other.test/request-echo.php")))->send()->getMetaData();

        static::assertSame(1, $metaData['redirect_count']);
        static::assertStringContainsString('Accept-Language: de', $metaData['request_header']);
        static::assertStringNotContainsString('secret', $metaData['request_header']);

        $this->expectException(NetworkErrorException::class);
        $this->expectExceptionMessage('The redirect to another host was not followed');

        self::post(self::redirect('http:/user:password@other.test/', 307))->send();
    }

    public function testOtherCurlOptionsWithSecretsAreNotSentToAnotherHost(): void
    {
        $request = self::prepare(Request::get(self::redirect(self::OTHER)))
            ->withoutHeader('Cookie')
            ->withCurlOption(\CURLOPT_COOKIE, 'id=secret')
            ->withCurlOption(\CURLOPT_REFERER, 'http://first.test/?token=secret');
        $headers = self::echoOf($request->send())['headers'];

        self::assertNoSecrets(['headers' => $headers, 'body' => '']);
        static::assertArrayNotHasKey('cookie', $headers);
        static::assertArrayNotHasKey('referer', $headers);
    }

    public function testEveryHostGetsItsOwnCookiesFromACookieFile(): void
    {
        $file = (string) \tempnam(\sys_get_temp_dir(), 'httpful-cookies-');
        \file_put_contents($file, "first.test\tFALSE\t/\tFALSE\t0\tid\tfirst\nother.test\tFALSE\t/\tFALSE\t0\tid\tother\n");

        try {
            foreach ([self::OTHER => 'id=other', self::FIRST => 'id=first'] as $location => $cookie) {
                $request = self::prepare(Request::get(self::redirect($location)))->withoutHeader('Cookie')->withCookieFile($file);
                $headers = self::echoOf($request->send())['headers'];

                static::assertSame(\parse_url($location, \PHP_URL_HOST), $headers['host']);
                static::assertSame($cookie, $headers['cookie'] ?? null);
            }
        } finally {
            \unlink($file);
        }
    }

    public function testAnOwnHostHeaderIsStillSent(): void
    {
        $request = self::prepare(Request::get(self::redirect('http://first.test:8080/request-echo.php')));

        static::assertSame('first.test:8080', self::echoOf($request->send())['headers']['host']);
        static::assertSame('own.test', self::echoOf(self::prepare(Request::get(self::FIRST))->withHeader('Host', 'own.test')->send())['headers']['host']);
        static::assertSame('first.test:81', self::echoOf(self::prepare(Request::get('http://first.test:81/request-echo.php'))->send())['headers']['host']);
        static::assertSame('first.test', self::echoOf(self::prepare(Request::get('http://FIRST.test:80/request-echo.php'))->send())['headers']['host']);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function sameHostProvider(): array
    {
        return [
            'absolute path'          => ['/request-echo.php'],
            'relative path'          => ['request-echo.php'],
            'path with a colon'      => ['/request-echo.php?a=b:c'],
            'whole URL'              => [self::FIRST],
            'whole URL with a query' => ['http://first.test/request-echo.php?to=http://other.test/'],
            'upper case'             => ['HTTP://FIRST.TEST/request-echo.php'],
            'upper and lower case'   => [self::redirect(self::FIRST, 302, 'HTTP://FIRST.TEST/request-echo.php')],
            'default port'           => ['http://first.test:80/request-echo.php'],
        ];
    }

    /**
     * @dataProvider sameHostProvider
     */
    public function testTheSameHostGetsAllHeaders(string $location): void
    {
        $echo = self::echoOf(self::prepare(Request::get(self::redirect($location)))->send());

        self::assertAllHeaders($echo);
    }

    public function testTheSamePortGetsAllHeaders(): void
    {
        $url = 'http://first.test:8080/request-echo.php';

        self::assertAllHeaders(self::echoOf(self::prepare(Request::get(self::redirect($url, 302, $url)))->send()));
        self::assertNoSecrets(self::echoOf(self::prepare(Request::get(self::redirect(self::FIRST, 302, $url)))->send()));
    }

    public function testTheFirstHostGetsNoSecretsFromAnotherHost(): void
    {
        $back = self::redirect(self::FIRST . '?back', 302, self::OTHER);
        $echo = self::echoOf(self::prepare(Request::get(self::redirect($back)))->send());

        static::assertSame('/request-echo.php?back', $echo['uri']);
        self::assertNoSecrets($echo);
    }

    public function testAnotherHostAfterTheSameHostGetsNoSecrets(): void
    {
        $echo = self::echoOf(self::prepare(Request::get(self::redirect(self::redirect(self::OTHER))))->send());

        self::assertNoSecrets($echo);
    }

    public function testFromHttpToHttpsKeepsTheHeaders(): void
    {
        LocalSelfSignedTlsServer::withServer(static function (string $url): void {
            $port = \parse_url($url, \PHP_URL_PORT);
            $request = self::prepare(Request::get(self::redirect('https://first.test/')))
                ->withConnectTo(['first.test:443:127.0.0.1:' . $port, 'first.test:80:' . \TEST_SERVER])
                ->disableStrictSSL();

            $sent = $request->send()->getMetaData()['request_header'];

            static::assertStringStartsWith('GET / HTTP/', $sent);
            static::assertStringContainsString("\r\nX-Api-Key: secret\r\n", $sent);
            // cURL itself never sends these two to another port
            static::assertStringNotContainsString('Authorization', $sent);
            static::assertStringNotContainsString('Cookie', $sent);

            // ... but another port is another server
            foreach ([80 => 8443, 8080 => 443] as $from => $to) {
                $url = self::redirect('https://first.test:' . $to . '/', 302, 'http://first.test:' . $from . '/request-echo.php');
                $request = self::prepare(Request::get($url))
                    ->withConnectTo(['first.test:' . $to . ':127.0.0.1:' . $port, 'first.test:' . $from . ':' . \TEST_SERVER])
                    ->disableStrictSSL();

                $sent = $request->send()->getMetaData()['request_header'];

                static::assertStringStartsWith('GET / HTTP/', $sent);
                static::assertStringNotContainsString('secret', $sent);
            }
        });
    }

    public function testFromHttpsToHttpSendsNoSecrets(): void
    {
        LocalSelfSignedTlsServer::withServer(static function (string $url): void {
            $request = self::prepare(Request::get('https://first.test/response'))
                ->withConnectTo(['first.test:443:127.0.0.1:' . \parse_url($url, \PHP_URL_PORT), 'first.test:80:' . \TEST_SERVER])
                ->disableStrictSSL();

            self::assertNoSecrets(self::echoOf($request->send()));
        }, "HTTP/1.0 302 Found\r\nLocation: " . self::FIRST . "\r\nContent-Length: 0\r\n\r\n");
    }

    public function testHttpsOnThePortOfHttpIsAnotherPort(): void
    {
        LocalSelfSignedTlsServer::withServer(static function (string $url): void {
            $request = self::prepare(Request::get('https://first.test:80/response'))
                ->withConnectTo('::127.0.0.1:' . \parse_url($url, \PHP_URL_PORT))
                ->disableStrictSSL();

            $sent = $request->send()->getMetaData()['request_header'];

            static::assertStringStartsWith('GET /other HTTP/', $sent);
            static::assertStringNotContainsString('secret', $sent);
        }, "HTTP/1.0 302 Found\r\nLocation: https://first.test/other\r\nContent-Length: 0\r\n\r\n");
    }

    public function testTheLocationHeaderCanBeWrittenInAnotherWay(): void
    {
        LocalSelfSignedTlsServer::withServer(static function (string $url): void {
            $request = self::prepare(Request::get('https://first.test/response'))
                ->withConnectTo('::127.0.0.1:' . \parse_url($url, \PHP_URL_PORT))
                ->disableStrictSSL();

            $sent = $request->send()->getMetaData()['request_header'];

            static::assertStringStartsWith('GET /other HTTP/', $sent);
            static::assertStringNotContainsString('secret', $sent);
        }, "HTTP/1.0 302 Found\r\nLOCATION://other.test/other\r\nContent-Length: 0\r\n\r\n");
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function redirectWithBodyProvider(): array
    {
        return ['300' => [300], '307' => [307], '308' => [308]];
    }

    /**
     * @dataProvider redirectWithBodyProvider
     */
    public function testAnotherHostGetsNoBody(int $code): void
    {
        try {
            self::post(self::redirect('http://user:password@other.test:8080/path?token=1', $code))->send();
            static::fail('The redirect should not have been followed.');
        } catch (NetworkErrorException $exception) {
            static::assertSame(\CURLE_TOO_MANY_REDIRECTS, $exception->getCurlErrorNumber());
            // no login, path or query: the message can end in a log
            static::assertStringContainsString('The redirect to http://other.test:8080 was not followed', $exception->getMessage());
        }
    }

    /**
     * @dataProvider redirectWithBodyProvider
     */
    public function testTheSameHostGetsTheBody(int $code): void
    {
        $echo = self::echoOf(self::post(self::redirect(self::FIRST, $code))->send());

        static::assertSame('POST', $echo['method']);
        static::assertSame('{"password":"secret"}', $echo['body']);
        self::assertAllHeaders($echo);
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function redirectWithoutBodyProvider(): array
    {
        return ['301' => [301], '302' => [302], '303' => [303]];
    }

    /**
     * @dataProvider redirectWithoutBodyProvider
     */
    public function testARedirectWithoutABodyIsFollowed(int $code): void
    {
        $echo = self::echoOf(self::post(self::redirect(self::OTHER, $code))->send());

        static::assertSame('GET', $echo['method']);
        static::assertSame('', $echo['body']);
        self::assertNoSecrets($echo);

        // the body is gone since the first redirect, so the second one can not send it
        $echo = self::echoOf(self::post(self::redirect(self::redirect(self::OTHER, 307), $code))->send());

        static::assertSame('GET', $echo['method']);
        self::assertNoSecrets($echo);
    }

    public function testARequestWithoutABodyIsFollowed(): void
    {
        $echo = self::echoOf(self::prepare(Request::post(self::redirect(self::OTHER, 307)))->send());

        static::assertSame('POST', $echo['method']);
        self::assertNoSecrets($echo);
    }

    /**
     * @return array<string, array{0: int, 1: int}>
     */
    public static function redirectWithACurlOptionProvider(): array
    {
        return [
            '301' => [301, \CURL_REDIR_POST_301],
            '302' => [302, \CURL_REDIR_POST_302],
            '303' => [303, \CURL_REDIR_POST_303],
        ];
    }

    /**
     * @dataProvider redirectWithACurlOptionProvider
     */
    public function testAnotherHostGetsNoBodyIfTheRedirectKeepsIt(int $code, int $option): void
    {
        // the option for the other redirects changes nothing
        $request = self::post(self::redirect(self::OTHER, $code));
        $echo = self::echoOf($request->withCurlOption(\CURLOPT_POSTREDIR, \CURL_REDIR_POST_ALL & ~$option)->send());

        static::assertSame('GET', $echo['method']);
        self::assertNoSecrets($echo);

        $this->expectException(NetworkErrorException::class);
        $this->expectExceptionMessage('was not followed');

        $request->withCurlOption(\CURLOPT_POSTREDIR, $option)->send();
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function bodyFromACurlOptionProvider(): array
    {
        return ['a form' => ['a=secret'], 'only a zero' => ['0']];
    }

    /**
     * @dataProvider bodyFromACurlOptionProvider
     */
    public function testABodyFromACurlOptionIsNotSentToAnotherHost(string $body): void
    {
        $this->expectException(NetworkErrorException::class);
        $this->expectExceptionMessage('was not followed');

        self::prepare(Request::post(self::redirect(self::OTHER, 307)))
            ->withHeader('Content-Length', (string) \strlen($body))
            ->withCurlOption(\CURLOPT_POSTFIELDS, $body)
            ->send();
    }

    public function testAnEmptyBodyFromACurlOptionIsNoBody(): void
    {
        foreach (['', []] as $body) {
            $request = self::prepare(Request::post(self::redirect(self::OTHER, 307)))->withCurlOption(\CURLOPT_POSTFIELDS, $body);

            self::assertNoSecrets(self::echoOf($request->send()));
        }
    }

    public function testADownloadWithAnUploadOptionIsFollowed(): void
    {
        $file = (string) \tempnam(\sys_get_temp_dir(), 'httpful-redirect-');

        try {
            self::prepare(Request::download(self::redirect(self::OTHER), $file))
                ->withCurlOption(\CURLOPT_UPLOAD, true)
                ->withCurlOption(\CURLOPT_POSTFIELDS, 'a=b')
                ->send();

            $echo = \json_decode((string) \file_get_contents($file), true);
        } finally {
            \unlink($file);
        }

        static::assertSame('GET', $echo['method']);
        static::assertSame('other.test', $echo['headers']['host']);
        self::assertNoSecrets($echo);
    }

    /**
     * Both options replace the header callback which checks the redirects.
     */
    public function testAnOwnHeaderCallbackDoesNotSwitchTheCheckOff(): void
    {
        $lines = '';
        $callback = static function ($curl, string $header) use (&$lines): int {
            $lines .= $header;

            return \strlen($header);
        };
        $file = \fopen('php://temp', 'w+b');
        static::assertIsResource($file);

        foreach ([\CURLOPT_HEADERFUNCTION => $callback, \CURLOPT_WRITEHEADER => $file] as $option => $value) {
            $request = self::prepare(Request::get(self::redirect(self::OTHER)))->withCurlOption($option, $value);
            self::assertNoSecrets(self::echoOf($request->send()));

            try {
                self::post(self::redirect(self::OTHER, 307))->withCurlOption($option, $value)->send();
                static::fail('The redirect should not have been followed.');
            } catch (NetworkErrorException $exception) {
                static::assertStringContainsString('was not followed', $exception->getMessage());
            }
        }

        \rewind($file);
        foreach ([$lines, (string) \stream_get_contents($file)] as $headers) {
            static::assertStringStartsWith("HTTP/1.1 302 Found\r\n", $headers);
            static::assertStringContainsString("\r\nHTTP/1.1 200 OK\r\n", $headers);
            static::assertStringContainsString("\r\nLocation: " . self::OTHER . "\r\n", $headers);
            static::assertStringEndsWith("\r\n\r\n", $headers);
        }
    }

    public function testACallbackOfNullIsNoCallback(): void
    {
        $request = self::prepare(Request::get(self::redirect(self::OTHER)))->withCurlOption(\CURLOPT_HEADERFUNCTION, null);

        self::assertNoSecrets(self::echoOf($request->send()));
    }

    /**
     * @return array<string, array{0: int}>
     */
    public static function redirectWithUploadProvider(): array
    {
        return ['301' => [301], '302' => [302], '307' => [307]];
    }

    /**
     * @dataProvider redirectWithUploadProvider
     */
    public function testAnUploadIsNotSentToAnotherHost(int $code): void
    {
        $file = \fopen(__FILE__, 'rb');
        static::assertIsResource($file);

        try {
            self::prepare(Request::put(self::redirect(self::OTHER, $code)))
                ->withHeader('Content-Length', (string) \filesize(__FILE__))
                ->withCurlOption(\CURLOPT_UPLOAD, true)
                ->withCurlOption(\CURLOPT_INFILE, $file)
                ->withCurlOption(\CURLOPT_INFILESIZE, \filesize(__FILE__))
                ->send();
            static::fail('The redirect should not have been followed.');
        } catch (NetworkErrorException $exception) {
            static::assertStringContainsString('was not followed', $exception->getMessage());
        } finally {
            \fclose($file);
        }
    }

    public function testTooManyRedirectsStillHaveTheirOwnMessage(): void
    {
        $this->expectException(NetworkErrorException::class);
        $this->expectExceptionMessage('Number of redirects hit maximum amount');

        self::prepare(Request::get(self::redirect(self::redirect(self::FIRST))))->followRedirects(1)->send();
    }

    public function testTheUserCanTrustEveryHost(): void
    {
        $echo = self::echoOf(
            self::post(self::redirect(self::OTHER, 307))->withCurlOption(\CURLOPT_UNRESTRICTED_AUTH, true)->send()
        );

        static::assertSame('{"password":"secret"}', $echo['body']);
        self::assertAllHeaders($echo);
    }

    public function testHeadersFromACurlOptionAreNotSentToAnotherHost(): void
    {
        $request = self::prepare(Request::get(self::redirect(self::OTHER)))
            ->withCurlOption(\CURLOPT_HTTPHEADER, ['X-Api-Key: secret', 'X-Empty;', 'Accept-Language: de', 'Accept-Test;']);

        $headers = self::echoOf($request->send())['headers'];

        static::assertSame('de', $headers['accept-language'] ?? null);
        static::assertSame('', $headers['accept-test'] ?? null);
        static::assertArrayNotHasKey('x-api-key', $headers);
        static::assertArrayNotHasKey('x-empty', $headers);
    }

    public function testClientMultiSendsNoSecretsToAnotherHost(): void
    {
        /** @var Response[] $responses */
        $responses = [];
        $client = new ClientMulti(static function (Response $response) use (&$responses): void {
            $responses[] = $response;
        });
        $client->add_request(self::prepare(Request::get(self::redirect(self::OTHER))));
        $client->add_request(self::prepare(Request::get(self::redirect(self::FIRST))));
        $client->add_request(self::post(self::redirect(self::OTHER, 307)));
        $client->start();

        $echos = [];
        foreach ($responses as $response) {
            $echo = self::echoOf($response);
            $echos[$echo['headers']['host']] = $echo;
        }

        static::assertCount(2, $responses);
        self::assertNoSecrets($echos['other.test']);
        self::assertAllHeaders($echos['first.test']);
    }

    /**
     * A retry uses the same handle again.
     */
    public function testTheNextTryStartsWithAllHeaders(): void
    {
        $request = self::post(self::redirect(self::OTHER, 307))->followRedirects(1)->_curlPrep();
        $curl = $request->_curl();
        static::assertNotNull($curl);

        $curl->exec();
        static::assertSame(\CURLE_TOO_MANY_REDIRECTS, $curl->getCurlErrorCode());
        static::assertStringContainsString('was not followed', (string) $curl->getCurlErrorMessage());

        $curl->setOpt(\CURLOPT_URL, self::redirect(self::FIRST, 307));
        $echo = \json_decode((string) $curl->exec(), true);
        static::assertSame(0, $curl->getCurlErrorCode());
        static::assertSame('{"password":"secret"}', $echo['body']);
        self::assertAllHeaders($echo);

        $curl->setOpt(\CURLOPT_URL, self::redirect(self::redirect(self::FIRST, 307), 307));
        $curl->exec();
        static::assertStringContainsString('Number of redirects hit maximum amount', (string) $curl->getCurlErrorMessage());

        $curl->setOpt(\CURLOPT_URL, self::redirect(self::OTHER, 307));
        $curl->exec();
        static::assertStringContainsString('was not followed', (string) $curl->getCurlErrorMessage());
    }

    public function testALoginIsNoRedirect(): void
    {
        $url = self::FIRST . '?' . \http_build_query(['digest' => 1, 'code' => 401, 'location' => self::OTHER]);
        $echo = self::echoOf(
            self::prepare(Request::get($url))->withoutHeader('Authorization')->withDigestAuth('user', 'password')->send()
        );

        static::assertSame('first.test', $echo['headers']['host']);
        static::assertSame('secret', $echo['headers']['x-api-key'] ?? null);
    }
}
