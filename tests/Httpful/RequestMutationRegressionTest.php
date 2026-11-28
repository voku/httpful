<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Curl\Curl;
use Httpful\Request;
use PHPUnit\Framework\TestCase;

/**
 * @internal
 */
final class RequestMutationRegressionTest extends TestCase
{
    public function testTimeoutDoesNotMutateOriginalRequest(): void
    {
        $original = Request::get('http://example.com/');
        $updated = $original->withTimeout(3);

        self::assertNotSame($original, $updated);
        self::assertFalse($original->hasTimeout());
        self::assertTrue($updated->hasTimeout());
        self::assertSame(3, $updated->getIterator()['timeout']);
    }

    public function testInvalidTimeoutReportsRejectedValue(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessageMatches("/^Invalid timeout provided: 'invalid-timeout'$/");

        Request::get('http://example.com/')->withTimeout('invalid-timeout');
    }

    public function testSendCallbackDoesNotMutateOriginalRequest(): void
    {
        $original = Request::get('http://example.com/');
        $callback = static function (Request $request): void {
            self::assertTrue($request->hasTimeout());
        };

        $updated = $original->withSendCallback($callback)->withTimeout(3);

        self::assertSame([], $original->getSendCallback());
        self::assertSame([$callback], $updated->getSendCallback());

        try {
            $updated->_curlPrep();
        } finally {
            $updated->close();
        }
    }

    public function testHstsAliasDefaultsToWritableCache(): void
    {
        if (
            !\defined('CURLOPT_HSTS')
            || !\defined('CURLOPT_HSTS_CTRL')
            || !\defined('CURLHSTS_ENABLE')
            || !\defined('CURLHSTS_READONLYFILE')
        ) {
            self::markTestSkipped('HSTS curl options are not supported by this build.');
        }

        $original = Request::get('http://example.com/');
        $writable = $original->useHstsCache('/tmp/httpful-hsts.cache');
        $readOnly = $original->useHstsCache('/tmp/httpful-hsts.cache', true);

        self::assertSame(
            \CURLHSTS_ENABLE,
            $writable->getIterator()['additional_curl_opts'][\CURLOPT_HSTS_CTRL]
        );
        self::assertSame(
            \CURLHSTS_ENABLE | \CURLHSTS_READONLYFILE,
            $readOnly->getIterator()['additional_curl_opts'][\CURLOPT_HSTS_CTRL]
        );
    }

    public function testResponseCookiesAreIndexedByCookieName(): void
    {
        $curl = new Curl('http://' . \TEST_SERVER . '/cookie-echo.php?set_cookie=1');

        try {
            self::assertNotFalse($curl->exec());
            self::assertSame(200, $curl->httpStatusCode);
            self::assertSame('yes', $curl->getResponseCookie('minted'));
            self::assertSame(['minted' => 'yes'], $curl->getResponseCookies());
        } finally {
            $curl->close();
        }
    }
}
