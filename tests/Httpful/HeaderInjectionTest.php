<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Headers;
use Httpful\Mime;
use Httpful\Request;
use PHPUnit\Framework\TestCase;

/**
 * No value of a header can end the header, also not with a single line feed at the end.
 *
 * @internal
 */
final class HeaderInjectionTest extends TestCase
{
    /**
     * @return array<string, array{0: callable(string): mixed}>
     */
    public static function headerProvider(): array
    {
        $url = 'http://' . \TEST_SERVER . '/request-echo.php';

        return [
            'Headers: name'           => [static function (string $value) {
                return new Headers([$value => 'a']);
            }],
            'Headers: value'          => [static function (string $value) {
                return new Headers(['X-Test' => $value]);
            }],
            'Headers: list of values' => [static function (string $value) {
                return new Headers(['X-Test' => ['a', $value]]);
            }],
            'withHeader'              => [static function (string $value) use ($url) {
                return Request::get($url)->withHeader('X-Test', $value);
            }],
            'withCacheControl'        => [static function (string $value) use ($url) {
                return Request::get($url)->withCacheControl($value);
            }],
            'withContentCharset'      => [static function (string $value) use ($url) {
                return Request::get($url)->withContentCharset($value);
            }],
            'withContentEncoding'     => [static function (string $value) use ($url) {
                return Request::get($url)->withContentEncoding($value);
            }],
            'withContentType'         => [static function (string $value) use ($url) {
                return Request::get($url)->withContentType($value);
            }],
            'withExpectedType'        => [static function (string $value) use ($url) {
                return Request::get($url)->withExpectedType($value);
            }],
            'withMimeType'            => [static function (string $value) use ($url) {
                return Request::get($url)->withMimeType($value);
            }],
            'Request::get'            => [static function (string $value) use ($url) {
                return Request::get($url, null, $value);
            }],
        ];
    }

    /**
     * @dataProvider headerProvider
     *
     * @param callable(string): mixed $create
     */
    public function testALineBreakIsNotAllowed(callable $create): void
    {
        foreach (["a\r\nX-Other: 1", "a\nX-Other: 1", "a\r\n", "a\n", "a\r", "a\0"] as $value) {
            try {
                $create($value);
                static::fail('Accepted: ' . \json_encode($value));
            } catch (\InvalidArgumentException $exception) {
                static::assertStringContainsString('must be', $exception->getMessage());
            }
        }

        static::assertIsObject($create('a'));
    }

    public function testTheValuesAreSent(): void
    {
        $request = Request::get('http://' . \TEST_SERVER . '/request-echo.php')
            ->withCacheControl('no-cache')
            ->withContentType(Mime::HTML)
            ->withContentCharset('utf-8')
            ->withContentEncoding('gzip')
            ->withExpectedType(Mime::JSON);

        $headers = $request->send()->getRawBody()['headers'];

        static::assertSame('no-cache', $headers['cache-control']);
        static::assertSame('text/html; charset=UTF-8', $headers['content-type']);
        static::assertSame('gzip', $headers['accept-encoding']);
        static::assertStringContainsString(Mime::JSON, $headers['accept']);
    }

    public function testTheUserAgentOfTheVisitorCanNotAddAHeader(): void
    {
        $before = $_SERVER['HTTP_USER_AGENT'] ?? null;
        $_SERVER['HTTP_USER_AGENT'] = "Browser/1.0\r\nX-Other: 1\n";

        try {
            $body = Request::get('http://' . \TEST_SERVER . '/request-echo.php')->send()->getRawBody();
        } finally {
            if ($before === null) {
                unset($_SERVER['HTTP_USER_AGENT']);
            } else {
                $_SERVER['HTTP_USER_AGENT'] = $before;
            }
        }

        $headers = \json_decode((string) $body, true)['headers'];

        static::assertStringEndsWith(' Browser/1.0 X-Other: 1 )', $headers['user-agent']);
        static::assertArrayNotHasKey('x-other', $headers);
        static::assertArrayHasKey('accept', $headers);
    }
}
