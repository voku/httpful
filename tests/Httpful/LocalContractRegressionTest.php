<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Client;
use Httpful\ClientMulti;
use Httpful\Curl\Curl;
use Httpful\Exception\NetworkErrorException;
use Httpful\Factory;
use Httpful\Mime;
use Httpful\Request;
use Httpful\Response;
use Httpful\Uri;
use PHPUnit\Framework\TestCase;

/**
 * Contracts that only external endpoints used to cover, pinned against the
 * local test server (tests/static/request-echo.php) or without any network.
 *
 * @internal
 */
final class LocalContractRegressionTest extends TestCase
{
    private static function echoUrl(string $query = ''): string
    {
        return 'http://' . \TEST_SERVER . '/request-echo.php' . ($query !== '' ? '?' . $query : '');
    }

    /**
     * @return array<string, mixed>
     */
    private static function decodeEcho(string $body): array
    {
        $decoded = \json_decode($body, true);
        static::assertIsArray($decoded, $body);

        return $decoded;
    }

    private static function foreignPostRequest(): ForeignPsrRequest
    {
        $factory = new Factory();

        /** @var \Psr\Http\Message\RequestInterface $request */
        $request = $factory->createRequest('POST', self::echoUrl('q=1'))
            ->withHeader('X-Foreign', 'yes')
            ->withProtocolVersion('1.0')
            ->withBody($factory->createStream('foreign body'));

        return new ForeignPsrRequest($request);
    }

    public function testClientDownloadAppliesTheTimeout(): void
    {
        $file = \tempnam(\sys_get_temp_dir(), 'httpful-download-');
        static::assertIsString($file);

        try {
            Client::download(self::echoUrl('sleep_ms=1500'), $file, 0.3);
            static::fail('The download should have hit the 0.3 second timeout.');
        } catch (NetworkErrorException $e) {
            static::assertStringContainsString('Timeout was reached', $e->getMessage());
        } finally {
            @\unlink($file);
        }
    }

    public function testTlsCertificatesAreVerifiedByDefault(): void
    {
        static::assertTrue((new Request())->isStrictSSL());
        static::assertTrue(Request::get('https://example.com/')->isStrictSSL());
        static::assertTrue((new Factory())->createRequest('GET', 'https://example.com/')->isStrictSSL());

        LocalSelfSignedTlsServer::withServer(static function (string $url): void {
            try {
                Client::get($url);
                self::fail('A self-signed certificate must be rejected without disableStrictSSL().');
            } catch (NetworkErrorException $e) {
                self::assertMatchesRegularExpression('/certificat/i', $e->getMessage());
            }
        });
    }

    public function testClientSendRequestKeepsForeignBodyAndProtocolVersion(): void
    {
        $response = (new Client())->sendRequest(self::foreignPostRequest());
        static::assertInstanceOf(Response::class, $response);

        $echo = self::decodeEcho((string) $response->getRawBody());
        static::assertSame('POST', $echo['method']);
        static::assertSame('/request-echo.php?q=1', $echo['uri']);
        static::assertSame('HTTP/1.0', $echo['protocol']);
        static::assertSame('foreign body', $echo['body']);
        static::assertSame('yes', $echo['headers']['x-foreign'] ?? null);
    }

    public function testClientMultiAddRequestKeepsForeignBodyAndProtocolVersion(): void
    {
        $bodies = [];
        $multi = new ClientMulti(
            static function (Response $response) use (&$bodies) {
                $bodies[] = (string) $response->getRawBody();
            }
        );

        $multi->add_request(self::foreignPostRequest());
        $multi->start();

        static::assertCount(1, $bodies);
        $echo = self::decodeEcho($bodies[0]);
        static::assertSame('/request-echo.php?q=1', $echo['uri']);
        static::assertSame('HTTP/1.0', $echo['protocol']);
        static::assertSame('foreign body', $echo['body']);
    }

    public function testEveryClientMultiAddMethodQueuesItsRequest(): void
    {
        $file = \tempnam(\sys_get_temp_dir(), 'httpful-multi-download-');
        static::assertIsString($file);

        $methods = [];
        $multi = new ClientMulti(
            null,
            static function ($response, Request $request) use (&$methods) {
                $methods[] = $request->getMethod();
            }
        );

        $url = self::echoUrl();
        $multi->add_delete($url)
            ->add_download($url, $file)
            ->add_html($url)
            ->add_get($url)
            ->add_get_dom($url)
            ->add_get_form($url)
            ->add_get_json($url)
            ->get_xml(self::echoUrl('format=xml'))
            ->add_head($url)
            ->add_options($url)
            ->add_patch($url, 'x')
            ->add_query($url, 'x')
            ->add_post($url, 'x')
            ->add_post_dom($url, 'x')
            ->add_post_form($url, ['x' => 'y'])
            ->add_post_json($url, ['x' => 'y'])
            ->add_post_xml(self::echoUrl('format=xml'), 'x')
            ->add_put($url, 'x')
            ->add_request((new Factory())->createRequest('GET', $url));
        $multi->start();
        @\unlink($file);

        \sort($methods);
        static::assertSame(
            [
                'DELETE',
                'GET', 'GET', 'GET', 'GET', 'GET', 'GET', 'GET', 'GET',
                'HEAD',
                'OPTIONS',
                'PATCH',
                'POST', 'POST', 'POST', 'POST', 'POST',
                'PUT',
                'QUERY',
            ],
            $methods
        );
    }

    public function testMultiCurlIsMarkedStartedWhileRunning(): void
    {
        $startedDuringCallback = null;
        $multi = new ClientMulti(
            static function () use (&$startedDuringCallback, &$multi) {
                $isStarted = new \ReflectionProperty($multi->curlMulti, 'isStarted');
                if (\PHP_VERSION_ID < 80100) {
                    $isStarted->setAccessible(true);
                }
                $startedDuringCallback = $isStarted->getValue($multi->curlMulti);
            }
        );

        $multi->add_get(self::echoUrl());
        $multi->start();

        static::assertTrue($startedDuringCallback);
    }

    public function testCurlSetUrlAppendsArrayQueryData(): void
    {
        $curl = new Curl();

        $curl->setUrl('http://example.com/path', ['a' => '1', 'b' => '2']);
        static::assertSame('http://example.com/path?a=1&b=2', (string) $curl->getUrl());

        $curl->setUrl('http://example.com/path?x=0', ['a' => '1']);
        static::assertSame('http://example.com/path?x=0&a=1', (string) $curl->getUrl());
    }

    public function testCurlVerboseWritesToTheGivenStream(): void
    {
        $stream = \tmpfile();
        static::assertIsResource($stream);

        $curl = new Curl();
        // CURLINFO_HEADER_OUT (on by default) routes the verbose output to PHP's debug callback.
        $curl->setOpt(\CURLINFO_HEADER_OUT, false);
        $curl->verbose(true, $stream);
        $curl->setUrl(self::echoUrl());
        $curl->setOpt(\CURLOPT_RETURNTRANSFER, true);
        $curl->exec();

        \rewind($stream);
        static::assertStringContainsString('GET /request-echo.php', (string) \stream_get_contents($stream));
        \fclose($stream);
    }

    public function testCurlDigestAuthenticationAnswersTheChallenge(): void
    {
        $curl = new Curl();
        $curl->setDigestAuthentication('user', 'secret');
        $curl->setUrl(self::echoUrl('digest=1'));
        $curl->setOpt(\CURLOPT_RETURNTRANSFER, true);
        $curl->exec();

        static::assertSame(200, $curl->getHttpStatusCode());
    }

    public function testCurlProxyAuthSelectsTheProxyAuthMethod(): void
    {
        $curl = new Curl();
        $curl->setOpt(\CURLOPT_PROXY, \TEST_SERVER);
        $curl->setOpt(\CURLOPT_PROXYUSERPWD, 'user:secret');
        $curl->setProxyAuth(\CURLAUTH_DIGEST);
        $curl->setOpt(\CURLINFO_HEADER_OUT, true);
        $curl->setOpt(\CURLOPT_RETURNTRANSFER, true);
        $curl->setUrl('http://httpful.invalid/request-echo.php');
        $curl->exec();

        $sent = (string) $curl->getInfo(\CURLINFO_HEADER_OUT);
        static::assertStringContainsString('GET http://httpful.invalid/request-echo.php', $sent);
        // Digest waits for a challenge; the default (basic) would send the credentials right away.
        static::assertStringNotContainsStringIgnoringCase('Proxy-Authorization: Basic', $sent);
    }

    public function testRetryOnRequestTimeoutStatus(): void
    {
        $curl = new Curl();
        $curl->setUrl(self::echoUrl('status=408'));
        $curl->setOpt(\CURLOPT_RETURNTRANSFER, true);
        $curl->exec();
        static::assertSame(408, $curl->getHttpStatusCode());

        $isRetryable = new \ReflectionMethod(Request::class, '_isRetryableError');
        if (\PHP_VERSION_ID < 80100) {
            $isRetryable->setAccessible(true);
        }
        static::assertTrue($isRetryable->invoke(null, $curl, false));
    }

    public function testCharsetIsAppliedToNonUploadPayloads(): void
    {
        $request = Request::post(self::echoUrl(), 'ä', Mime::PLAIN)
            ->withContentCharset('ISO-8859-1')
            ->_curlPrep();

        static::assertSame("\xE4", $request->getSerializedPayload());
    }

    public function testWithAddedHeaderKeepsAScalarHeaderValue(): void
    {
        $request = Request::get('http://example.com/')->withHeader('X-Test', 'a');

        // Headers only store arrays through the public API; force the defensive scalar case.
        $headers = new \ReflectionProperty($request, 'headers');
        if (\PHP_VERSION_ID < 80100) {
            $headers->setAccessible(true);
        }
        $headerStore = $headers->getValue($request);
        $data = new \ReflectionProperty($headerStore, 'data');
        if (\PHP_VERSION_ID < 80100) {
            $data->setAccessible(true);
        }
        $values = $data->getValue($headerStore);
        $values['x-test'] = 'a';
        $data->setValue($headerStore, $values);

        static::assertSame(['a', 'b'], $request->withAddedHeader('X-Test', 'b')->getHeader('X-Test'));
    }

    public function testGetPayloadWrapsAStringPayload(): void
    {
        $request = Request::post('http://example.com/', null, Mime::PLAIN)
            ->withBody((new Factory())->createStream('raw'));

        static::assertSame(['raw'], $request->getPayload());
    }

    public function testInitializeMultiReplacesOnlyAnInitializedMultiCurl(): void
    {
        $request = new Request();
        $request->initializeMulti();
        $first = $request->_curlMulti();
        static::assertNotNull($first);

        // A multi handle that is still open is replaced ...
        $request->initializeMulti();
        $second = $request->_curlMulti();
        static::assertNotNull($second);
        static::assertNotSame($first, $second);

        // ... a closed one is kept.
        $second->close();
        $request->initializeMulti();
        static::assertSame($second, $request->_curlMulti());
    }

    public function testProxyShortcutsDefaultToPort80(): void
    {
        $options = new \ReflectionProperty(Request::class, 'additional_curl_opts');
        if (\PHP_VERSION_ID < 80100) {
            $options->setAccessible(true);
        }

        $request = new Request();
        static::assertSame('proxy.test:80', $options->getValue($request->withProxy('proxy.test'))[\CURLOPT_PROXY]);
        static::assertSame('proxy.test:80', $options->getValue($request->useSocks4Proxy('proxy.test'))[\CURLOPT_PROXY]);
        static::assertSame('proxy.test:80', $options->getValue($request->useSocks5Proxy('proxy.test'))[\CURLOPT_PROXY]);
    }

    public function testWithParamsMergesWithEarlierParams(): void
    {
        $request = Request::get('http://example.com/path')
            ->withParam('a', '1')
            ->withParams(['b' => '2']);
        $request->_uriPrep();

        static::assertSame('a=1&b=2', $request->getUri()->getQuery());
    }

    public function testRedirectErrorMessageNamesCodeAndReason(): void
    {
        static::assertSame(
            'Redirect response (301 Moved Permanently): the resource has moved. Check the Location header.',
            (new Response())->withStatus(301)->getErrorMessage()
        );
    }

    public function testDebugInfoListsRequestHeadersAsNameColonValue(): void
    {
        $request = Request::get('http://example.com/')->withHeader('X-Debug-Test', 'value');
        $response = new Response('', "HTTP/1.1 200 OK\r\nContent-Type: text/plain\r\n", $request);

        static::assertStringContainsString("\nX-Debug-Test: value\n", $response->debugInfo());
    }

    public function testParentTypeKeepsEverythingAfterTheFirstPlus(): void
    {
        $response = new Response('', "HTTP/1.1 200 OK\r\nContent-Type: application/vnd.test+json+zip\r\n", Request::get('http://example.com/'));

        static::assertSame('json+zip', $response->getParentType());
    }

    public function testSameDocumentReferenceNeedsSameSchemeAndEmptyAuthority(): void
    {
        static::assertTrue(Uri::isSameDocumentReference(new Uri('#fragment')));
        static::assertFalse(Uri::isSameDocumentReference(new Uri('//example.com')));
        static::assertFalse(Uri::isSameDocumentReference(new Uri('https://example.com/path'), new Uri('http://example.com/path')));
        static::assertTrue(Uri::isSameDocumentReference(new Uri('http://example.com/path#x'), new Uri('http://example.com/path')));
    }

    public function testOnlyTheFirstSegmentOfARelativePathMustNotContainAColon(): void
    {
        static::assertSame('foo/bar:baz', (new Uri())->withPath('foo/bar:baz')->getPath());
        static::assertSame('urn:isbn:123', (string) new Uri('urn:isbn:123'));

        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('A relative URI must not have a path beginning with a segment containing a colon');
        (new Uri())->withPath('foo:bar');
    }
}
