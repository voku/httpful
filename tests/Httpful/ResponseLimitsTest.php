<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\ClientMulti;
use Httpful\Curl\Curl;
use Httpful\Exception\ClientErrorException;
use Httpful\Exception\NetworkErrorException;
use Httpful\Http;
use Httpful\Request;
use Httpful\Response;
use PHPUnit\Framework\TestCase;

/**
 * What a server can do to the client with a large response.
 *
 * @internal
 */
final class ResponseLimitsTest extends TestCase
{
    /**
     * @param array<string, int> $query
     */
    private static function request(array $query, string $method = Http::GET): Request
    {
        return (new Request($method))
            ->withUriFromString('http://' . \TEST_SERVER . '/large-response.php?' . \http_build_query($query))
            ->withTimeout(10)
            ->withErrorHandler(static function (): void {
            });
    }

    /**
     * @param array<string, int|string> $query
     */
    private static function failingRequest(array $query): Request
    {
        return self::request([])->withUriFromString(
            'http://' . \TEST_SERVER . '/failed-first-response.php?' . \http_build_query($query + ['id' => \uniqid('', true)])
        );
    }

    private static function assertTooLarge(Request $request, int $limit): void
    {
        try {
            $request->send();
            static::fail('The response is larger than the limit.');
        } catch (NetworkErrorException $e) {
            static::assertSame(\CURLE_FILESIZE_EXCEEDED, $e->getCode());
            static::assertSame(\CURLE_FILESIZE_EXCEEDED, $e->getCurlErrorNumber());
            static::assertStringEndsWith(': The response body is larger than ' . $limit . ' bytes.', $e->getMessage());
        }
    }

    /**
     * @return array<string, array{array<string, int>}>
     */
    public function provideEncodings(): array
    {
        return [
            'plain' => [[]],
            // about 200 bytes are sent
            'gzip' => [['gzip' => 1]],
        ];
    }

    /**
     * @dataProvider provideEncodings
     *
     * @param array<string, int> $encoding
     */
    public function testMaxResponseSize(array $encoding): void
    {
        $body = \str_repeat('a', 100000);
        $request = self::request(['bytes' => 100000] + $encoding);

        static::assertSame($body, $request->send()->getRawBody());
        static::assertSame($body, $request->withMaxResponseSize(100000)->send()->getRawBody());
        self::assertTooLarge($request->withMaxResponseSize(99999), 99999);
        self::assertTooLarge($request->withMaxResponseSize(0), 0);

        // the last call wins, and the other requests are not changed
        static::assertSame($body, $request->withMaxResponseSize(10)->withMaxResponseSize(null)->send()->getRawBody());
        static::assertSame($body, $request->send()->getRawBody());
    }

    /**
     * An encoding that cURL can not decode is retried without it, but not a response that is too large.
     */
    public function testTooLargeResponseIsRequestedOnlyOnce(): void
    {
        $request = self::request(['bytes' => 1000, 'gzip' => 1])
            ->enableRetryByPossibleEncodingError()
            ->withRetry(1)
            ->withRetryDelay(0)
            ->withMaxResponseSize(999);
        self::assertTooLarge($request, 999);

        $curl = $request->_curl();
        static::assertNotNull($curl);
        static::assertSame(1, $curl->getAttempts());
    }

    public function testMaxResponseSizeIsForEveryResponse(): void
    {
        $request = self::request(['bytes' => 600])->withMaxResponseSize(1000);
        for ($i = 0; $i < 3; ++$i) {
            static::assertSame(\str_repeat('a', 600), $request->send()->getRawBody());
        }

        $request = self::request(['bytes' => 1001])->withMaxResponseSize(1000);
        for ($i = 0; $i < 2; ++$i) {
            self::assertTooLarge($request, 1000);
        }

        // the size is also counted again for a retry
        $request = self::request(['bytes' => 600, 'status' => 503])
            ->withMaxResponseSize(1000)
            ->withRetry(2)
            ->withRetryDelay(0);
        $response = $request->send();
        static::assertSame(503, $response->getStatusCode());
        static::assertSame(\str_repeat('a', 600), $response->getRawBody());
        $curl = $request->_curl();
        static::assertNotNull($curl);
        static::assertSame(3, $curl->getAttempts());
    }

    public function testMaxResponseSizeWithoutBody(): void
    {
        static::assertSame('', self::request(['bytes' => 0])->withMaxResponseSize(0)->send()->getRawBody());
        static::assertSame('', self::request(['bytes' => 1000], Http::HEAD)->withMaxResponseSize(0)->send()->getRawBody());
    }

    public function testOtherErrorsAreNotChangedByMaxResponseSize(): void
    {
        $this->expectException(NetworkErrorException::class);
        $this->expectExceptionCode(\CURLE_COULDNT_CONNECT);

        Request::get('http://127.0.0.1:1/')->withMaxResponseSize(1000)->withErrorHandler(static function (): void {
        })->send();
    }

    public function testMaxResponseSizeOfDownload(): void
    {
        $file = \sys_get_temp_dir() . '/httpful-' . \uniqid('', true);

        try {
            $request = self::request(['bytes' => 100000, 'gzip' => 1])->withDownload($file);

            self::assertTooLarge($request->withMaxResponseSize(99999), 99999);
            static::assertFileDoesNotExist($file);
            static::assertFileDoesNotExist($file . '.pccdownload');

            static::assertSame(\str_repeat('a', 100000), $request->withMaxResponseSize(100000)->send()->getRawBody());
            static::assertSame(\str_repeat('a', 100000), \file_get_contents($file));
        } finally {
            if (\is_file($file)) {
                \unlink($file);
            }
        }
    }

    public function testMaxResponseSizeWithClientMulti(): void
    {
        $bodies = [];
        $errors = [];
        $multi = new ClientMulti(
            static function (Response $response, Request $request) use (&$bodies): void {
                $bodies[$request->getUri()->getQuery()] = $response->getRawBody();
            }
        );
        $multi->curlMulti->error(static function (Curl $curl) use (&$errors): void {
            static::assertNotNull($curl->request);
            $errors[$curl->request->getUri()->getQuery()] = [$curl->getErrorCode(), (string) $curl->getRawResponse()];
        });
        foreach ([500, 1000, 1001, 200000] as $bytes) {
            $multi->add_request(self::request(['bytes' => $bytes, 'gzip' => 1])->withMaxResponseSize(1000));
        }
        $multi->start();

        \ksort($bodies);
        \ksort($errors);
        static::assertSame(['bytes=1000&gzip=1' => \str_repeat('a', 1000), 'bytes=500&gzip=1' => \str_repeat('a', 500)], $bodies);
        static::assertSame(['bytes=1001&gzip=1' => [\CURLE_FILESIZE_EXCEEDED, ''], 'bytes=200000&gzip=1' => [\CURLE_FILESIZE_EXCEEDED, '']], $errors);
    }

    /**
     * @return array<string, array{array<string, int|string>, string, int|null}>
     */
    public function provideFailedDownloads(): array
    {
        $tests = [];
        foreach (['503' => ['fail' => 503], 'gzip' => ['fail' => 'gzip'], 'gzip twice' => ['fail' => 'gzip', 'fails' => 2]] as $fail => $query) {
            foreach (['new' => '', 'resumed' => '0123456'] as $name => $part) {
                foreach ([null, 1000] as $limit) {
                    $tests[$fail . ', ' . $name . ', limit ' . ($limit ?? 'none')] = [$query, $part, $limit];
                }
            }
        }

        return $tests;
    }

    /**
     * The body of a failed response is not a part of the file, and it does not count for the limit.
     *
     * @dataProvider provideFailedDownloads
     *
     * @param array<string, int|string> $query
     */
    public function testDownloadAfterFailedResponse(array $query, string $part, ?int $limit): void
    {
        $file = \sys_get_temp_dir() . '/httpful-' . \uniqid('', true);
        $download = static function (int $bytes) use ($query, $limit, $file): Request {
            return self::failingRequest($query + ['bytes' => $bytes])
                ->withDownload($file)
                ->withMaxResponseSize($limit)
                ->enableRetryByPossibleEncodingError()
                ->withRetry(1)
                ->withRetryDelay(0);
        };

        try {
            $body = \str_repeat('0123456789', 100);
            $request = $download(1000);
            // the second download of the same request is always a new one
            foreach ([$part, ''] as $content) {
                \file_put_contents($file . '.pccdownload', $content);
                static::assertSame($body, $request->send()->getRawBody());
                static::assertSame($body, \file_get_contents($file));
                static::assertFileDoesNotExist($file . '.pccdownload');
                \unlink($file);
            }

            if ($limit !== null) {
                \file_put_contents($file . '.pccdownload', $part);
                try {
                    $download(1008)->send();
                    static::fail('The response is larger than the limit.');
                } catch (NetworkErrorException $e) {
                    static::assertSame(\CURLE_FILESIZE_EXCEEDED, $e->getCode());
                }
                static::assertFileDoesNotExist($file);
                static::assertFileDoesNotExist($file . '.pccdownload');
            }
        } finally {
            foreach ([$file, $file . '.pccdownload'] as $created) {
                if (\is_file($created)) {
                    \unlink($created);
                }
            }
        }
    }

    /**
     * @testWith ["", null]
     *           ["", 1000]
     *           ["0123456", null]
     *           ["0123456", 1000]
     */
    public function testDownloadAfterFailedResponseWithClientMulti(string $part, ?int $limit): void
    {
        $file = \sys_get_temp_dir() . '/httpful-' . \uniqid('', true);
        \file_put_contents($file . '.pccdownload', $part);

        try {
            $multi = new ClientMulti();
            $multi->add_request(
                self::failingRequest(['fail' => 503, 'bytes' => 1000])
                    ->withDownload($file)
                    ->withMaxResponseSize($limit)
                    ->withRetry(1)
                    ->withRetryDelay(0)
            );
            $multi->start();

            static::assertSame(\str_repeat('0123456789', 100), \file_get_contents($file));
        } finally {
            foreach ([$file, $file . '.pccdownload'] as $created) {
                if (\is_file($created)) {
                    \unlink($created);
                }
            }
        }
    }

    /**
     * Only the range of a resumed download is removed for the next try.
     */
    public function testOwnRangeIsKeptAfterFailedResponse(): void
    {
        $file = \sys_get_temp_dir() . '/httpful-' . \uniqid('', true);

        try {
            self::failingRequest(['fail' => 'gzip', 'bytes' => 20])
                ->withCurlOption(\CURLOPT_RANGE, '15-')
                ->withDownload($file)
                ->enableRetryByPossibleEncodingError()
                ->send();
            static::assertSame('56789', \file_get_contents($file));
        } finally {
            if (\is_file($file)) {
                \unlink($file);
            }
        }
    }

    public function testResetRemovesTheLimit(): void
    {
        $curl = new Curl();
        $curl->setMaxResponseSize(10);
        $curl->reset();
        $curl->setUrl('http://' . \TEST_SERVER . '/large-response.php?bytes=1000');

        static::assertSame(\str_repeat('a', 1000), $curl->exec());
    }

    public function testInvalidMaxResponseSize(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid maximum response size provided: -1');

        self::request([])->withMaxResponseSize(-1);
    }

    /**
     * These options replace the function that counts the bytes.
     */
    public function testMaxResponseSizeWithOwnWriteFunction(): void
    {
        $options = [
            \CURLOPT_WRITEFUNCTION => static function ($curl, string $data): int {
                return \strlen($data);
            },
            \CURLOPT_FILE => \fopen('php://memory', 'wb'),
        ];

        foreach ($options as $option => $value) {
            try {
                self::request(['bytes' => 1000])->withCurlOption($option, $value)->withMaxResponseSize(10)->send();
                static::fail('The limit would have no effect.');
            } catch (ClientErrorException $e) {
                static::assertSame('"withMaxResponseSize()" can not be used together with "CURLOPT_WRITEFUNCTION" or "CURLOPT_FILE".', $e->getMessage());
            }
        }
    }

    public function testLongCookieNameNeedsLinearRuntime(): void
    {
        $request = self::request(['spaces' => 90000]);
        $start = \microtime(true);
        $response = $request->send();
        $time = \microtime(true) - $start;

        static::assertSame(200, $response->getStatusCode());
        // a few milliseconds, but more than 3 seconds if the runtime is quadratic
        static::assertLessThan(1, $time);

        $curl = $request->_curl();
        static::assertNotNull($curl);
        static::assertSame(['first' => '1', 'last ' => '2'], $curl->getResponseCookies());
    }
}
