<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Curl\Curl;
use PHPUnit\Framework\TestCase;

/**
 * The Curl setters, checked by what the local echo server (tests/static/request-echo.php) receives.
 *
 * @internal
 */
final class CurlSetterContractsTest extends TestCase
{
    private static function echoUrl(string $query = ''): string
    {
        return 'http://' . \TEST_SERVER . '/request-echo.php' . ($query !== '' ? '?' . $query : '');
    }

    private static function port(): int
    {
        return (int) \substr(\TEST_SERVER, (int) \strrpos(\TEST_SERVER, ':') + 1);
    }

    /**
     * @return array<string, mixed>
     */
    private static function echoOf(Curl $curl): array
    {
        try {
            $body = $curl->exec();
            static::assertIsString($body);
            $decoded = \json_decode($body, true);
            static::assertIsArray($decoded, $body);

            return $decoded;
        } finally {
            $curl->close();
        }
    }

    public function testRefererAndReferrerAreSent(): void
    {
        $curl = new Curl(self::echoUrl());
        $curl->setReferer('http://referer.example/');
        static::assertSame('http://referer.example/', self::echoOf($curl)['headers']['referer'] ?? null);

        $curl = new Curl(self::echoUrl());
        $curl->setReferrer('http://referrer.example/');
        static::assertSame('http://referrer.example/', self::echoOf($curl)['headers']['referer'] ?? null);
    }

    public function testUserAgentIsSent(): void
    {
        $curl = new Curl(self::echoUrl());
        $curl->setUserAgent('httpful-test/1.0');

        static::assertSame('httpful-test/1.0', self::echoOf($curl)['headers']['user-agent'] ?? null);
    }

    public function testCookieIsSent(): void
    {
        $curl = new Curl(self::echoUrl());
        $curl->setCookie('flavour', 'oat meal');

        static::assertSame('flavour=oat%20meal', self::echoOf($curl)['headers']['cookie'] ?? null);
    }

    public function testRangeIsSent(): void
    {
        $curl = new Curl(self::echoUrl());
        $curl->setRange('0-3');

        static::assertSame('bytes=0-3', self::echoOf($curl)['headers']['range'] ?? null);
    }

    public function testBasicAuthenticationReplacesDigest(): void
    {
        $curl = new Curl(self::echoUrl());
        $curl->setDigestAuthentication('someone', 'other');
        $curl->setBasicAuthentication('user', 'secret');

        static::assertSame('Basic ' . \base64_encode('user:secret'), self::echoOf($curl)['headers']['authorization'] ?? null);
    }

    public function testDigestAuthenticationAnswersTheChallengeWithUserAndPassword(): void
    {
        $curl = new Curl(self::echoUrl('digest=1'));
        $curl->setDigestAuthentication('user', 'secret');

        $authorization = (string) (self::echoOf($curl)['headers']['authorization'] ?? '');
        static::assertStringStartsWith('Digest ', $authorization);

        \preg_match_all('/(\w+)=(?:"([^"]*)"|([^,\s]*))/', $authorization, $matches, \PREG_SET_ORDER);
        $fields = [];
        foreach ($matches as $match) {
            $fields[$match[1]] = $match[2] !== '' ? $match[2] : ($match[3] ?? '');
        }

        static::assertSame('user', $fields['username'] ?? null);

        // the response hash proves that the password was used
        $ha1 = \md5('user:' . $fields['realm'] . ':secret');
        $ha2 = \md5('GET:' . $fields['uri']);
        static::assertSame(
            \md5($ha1 . ':' . $fields['nonce'] . ':' . $fields['nc'] . ':' . $fields['cnonce'] . ':' . $fields['qop'] . ':' . $ha2),
            $fields['response'] ?? null
        );
    }

    public function testPortIsUsed(): void
    {
        $curl = new Curl('http://localhost/request-echo.php');
        $curl->setPort(self::port());

        static::assertSame('GET', self::echoOf($curl)['method']);
    }

    public function testProxyHostPortAndCredentialsAreUsed(): void
    {
        $curl = new Curl('http://proxied.example/request-echo.php');
        $curl->setProxy('localhost', self::port(), 'proxy-user', 'proxy-secret');

        // the local server acts as the proxy: it gets the absolute URI and the proxy credentials
        $echo = self::echoOf($curl);

        static::assertSame('http://proxied.example/request-echo.php', $echo['uri']);
        static::assertSame('Basic ' . \base64_encode('proxy-user:proxy-secret'), $echo['headers']['proxy-authorization'] ?? null);
    }

    public function testProxyCredentialsNeedUserAndPassword(): void
    {
        $curl = new Curl('http://proxied.example/request-echo.php');
        $curl->setProxy('localhost', self::port(), 'proxy-user');
        static::assertArrayNotHasKey('proxy-authorization', self::echoOf($curl)['headers']);

        $curl = new Curl('http://proxied.example/request-echo.php');
        $curl->setProxy('localhost', self::port(), null, 'proxy-secret');
        static::assertArrayNotHasKey('proxy-authorization', self::echoOf($curl)['headers']);
    }

    public function testProxyTypeIsUsed(): void
    {
        $curl = new Curl('http://proxied.example/request-echo.php');
        $curl->setProxy('localhost', self::port());
        $curl->setProxyType(\CURLPROXY_SOCKS5);

        try {
            $curl->exec();
            // an HTTP server is no SOCKS5 proxy
            static::assertTrue($curl->isError());
        } finally {
            $curl->close();
        }
    }

    public function testProxyTunnelSendsConnect(): void
    {
        $curl = new Curl('http://proxied.example/request-echo.php');
        $curl->setProxy('localhost', self::port());
        $curl->setProxyTunnel();

        try {
            $curl->exec();
            // the local server does not tunnel, so the CONNECT fails
            static::assertTrue($curl->isError());
        } finally {
            $curl->close();
        }
    }

    public function testUnsetProxyConnectsDirectly(): void
    {
        $curl = new Curl(self::echoUrl());
        $curl->setProxy('127.0.0.1', 1);
        $curl->unsetProxy();

        static::assertSame('GET', self::echoOf($curl)['method']);
    }

    public function testUnsetProxyRemovesAnEarlierProxy(): void
    {
        // localhost is in no_proxy on many machines, so use a host that only the proxy can reach
        $curl = new Curl('http://proxied.invalid/request-echo.php');
        $curl->setProxy('localhost', self::port());
        $curl->unsetProxy();

        try {
            $curl->exec();
            static::assertTrue($curl->isError());
        } finally {
            $curl->close();
        }
    }

    public function testConnectTimeoutIsUsed(): void
    {
        // a listening socket with a full backlog never completes the TCP handshake
        $context = \stream_context_create(['socket' => ['backlog' => 0]]);
        $server = \stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr, \STREAM_SERVER_BIND | \STREAM_SERVER_LISTEN, $context);
        static::assertIsResource($server, $errstr);
        $address = (string) \stream_socket_get_name($server, false);

        $fillers = [];
        for ($i = 0; $i < 3; ++$i) {
            $fillers[] = @\stream_socket_client('tcp://' . $address, $errno, $errstr, 0.2, \STREAM_CLIENT_CONNECT | \STREAM_CLIENT_ASYNC_CONNECT);
        }

        $curl = new Curl('http://' . $address . '/');
        $curl->setTimeout(6);
        $curl->setConnectTimeout(1);

        $start = \microtime(true);

        try {
            $curl->exec();
            static::assertSame(\CURLE_OPERATION_TIMEOUTED, $curl->getCurlErrorCode());
            static::assertLessThan(4, \microtime(true) - $start);
        } finally {
            $curl->close();
            foreach ($fillers as $filler) {
                if (\is_resource($filler)) {
                    \fclose($filler);
                }
            }
            \fclose($server);
        }
    }

    public function testMaxFilesizeAllowsABodyOfExactlyThatSize(): void
    {
        $url = self::echoUrl('pad=' . \str_repeat('x', 200));

        $curl = new Curl($url);
        $size = \strlen((string) $curl->exec());
        $curl->close();
        static::assertGreaterThan(200, $size);

        $curl = new Curl($url);
        $curl->setMaxFilesize($size);

        try {
            $body = $curl->exec();
            static::assertFalse($curl->isError(), $curl->getErrorMessage());
            static::assertSame($size, \strlen((string) $body));
        } finally {
            $curl->close();
        }
    }

    public function testMaxFilesizeAbortsALargerDownload(): void
    {
        $curl = new Curl(self::echoUrl('pad=' . \str_repeat('x', 2000)));
        $curl->setMaxFilesize(100);

        try {
            $curl->exec();
            static::assertTrue($curl->isError());
            static::assertSame(\CURLE_ABORTED_BY_CALLBACK, $curl->getCurlErrorCode());
        } finally {
            $curl->close();
        }
    }

    public function testVerboseWritesToTheGivenStream(): void
    {
        $stream = \tmpfile();
        static::assertIsResource($stream);

        $curl = new Curl(self::echoUrl());
        // PHP takes over the verbose output for CURLINFO_HEADER_OUT (which Curl turns on), so switch that off first
        $curl->setOpt(\CURLINFO_HEADER_OUT, false);
        $curl->verbose(output: $stream);
        self::echoOf($curl);

        \rewind($stream);
        static::assertStringContainsString('GET /request-echo.php', (string) \stream_get_contents($stream));
        \fclose($stream);
    }

    public function testSetUrlAppendsData(): void
    {
        $curl = new Curl();

        $curl->setUrl('http://example.com/p', ['a' => 'b', 'c' => 'd']);
        static::assertSame('http://example.com/p?a=b&c=d', (string) $curl->getUrl());

        $curl->setUrl('http://example.com/p?x=1', 'a=b');
        static::assertSame('http://example.com/p?x=1&a=b', (string) $curl->getUrl());

        $curl->setUrl('http://example.com/p', '');
        static::assertSame('http://example.com/p', (string) $curl->getUrl());

        $curl->close();
    }

    public function testResponseCookieValuesAreTrimmed(): void
    {
        $curl = new Curl(self::echoUrl('cookie=' . \rawurlencode("token=abc \t; Path=/")));

        try {
            $curl->exec();
            static::assertSame('abc', $curl->getResponseCookie('token'));
        } finally {
            $curl->close();
        }
    }

    public function testResetClearsOptionsAndKeepsTheDefaults(): void
    {
        $curl = new Curl(self::echoUrl());
        $curl->setReferer('http://referer.example/');
        $curl->reset();
        $curl->setUrl(self::echoUrl());

        $echo = self::echoOf($curl);
        static::assertArrayNotHasKey('referer', $echo['headers']);
    }

    public function testADownloadCallbackGetsTheWholeBodyFromTheStart(): void
    {
        $received = null;

        $curl = new Curl(self::echoUrl());
        $curl->download(static function (Curl $instance, $fh) use (&$received): void {
            $received = \stream_get_contents($fh);
        });

        try {
            $curl->exec();
            static::assertIsString($received);
            static::assertSame('GET', \json_decode($received, true)['method'] ?? null);
        } finally {
            $curl->close();
        }
    }

    public function testADownloadCallbackIsNotCalledForAnErrorResponse(): void
    {
        $called = false;

        $curl = new Curl(self::echoUrl('status=404'));
        $curl->download(static function () use (&$called): void {
            $called = true;
        });

        try {
            $curl->exec();
            static::assertTrue($curl->isError());
            static::assertFalse($called);
        } finally {
            $curl->close();
        }
    }

    public function testAFailedDownloadLeavesNoFiles(): void
    {
        $file = \sys_get_temp_dir() . '/httpful-failed-download-' . \uniqid('', true);

        $curl = new Curl(self::echoUrl('status=404'));
        $curl->download($file);

        try {
            $curl->exec();
            static::assertTrue($curl->isError());
            static::assertFileDoesNotExist($file);
            static::assertFileDoesNotExist($file . '.pccdownload');
        } finally {
            $curl->close();
        }
    }

    public function testADownloadReplacesAnExistingFile(): void
    {
        $file = \sys_get_temp_dir() . '/httpful-download-' . \uniqid('', true);
        \file_put_contents($file, 'old content that must go');

        $curl = new Curl(self::echoUrl());
        $curl->download($file);

        try {
            $curl->exec();
            static::assertFalse($curl->isError());
            $echo = \json_decode((string) \file_get_contents($file), true);
            static::assertIsArray($echo);
            static::assertSame('GET', $echo['method']);
            static::assertFileDoesNotExist($file . '.pccdownload');

            // after the download the same handle returns the body again
            $curl->setUrl(self::echoUrl());
            $body = $curl->exec();
            static::assertIsString($body);
            static::assertSame('GET', \json_decode($body, true)['method'] ?? null);
        } finally {
            $curl->close();
            @\unlink($file);
        }
    }
}
