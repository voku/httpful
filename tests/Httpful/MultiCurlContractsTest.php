<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Curl\Curl;
use Httpful\Curl\MultiCurl;
use PHPUnit\Framework\TestCase;

/**
 * MultiCurl downloads and handle management against the local echo server (tests/static/request-echo.php).
 *
 * @internal
 */
final class MultiCurlContractsTest extends TestCase
{
    /**
     * @var string
     */
    private $file;

    protected function setUp(): void
    {
        $this->file = \sys_get_temp_dir() . '/httpful-multi-download-' . \uniqid('', true);
    }

    protected function tearDown(): void
    {
        @\unlink($this->file);
        @\unlink($this->file . '.pccdownload');
    }

    private static function echoUrl(): string
    {
        return 'http://' . \TEST_SERVER . '/request-echo.php';
    }

    public function testADownloadWritesTheBodyToTheFile(): void
    {
        $multi = new MultiCurl();
        $multi->addDownload(new Curl(self::echoUrl()), $this->file);
        $multi->start();
        $multi->close();

        static::assertFileExists($this->file);
        $echo = \json_decode((string) \file_get_contents($this->file), true);
        static::assertIsArray($echo);
        static::assertSame('GET', $echo['method']);
        static::assertFileDoesNotExist($this->file . '.pccdownload');
    }

    public function testADownloadResumesAPartialTemporaryFile(): void
    {
        \file_put_contents($this->file . '.pccdownload', 'PARTIAL');

        $multi = new MultiCurl();
        $multi->addDownload(new Curl(self::echoUrl()), $this->file);
        $multi->start();
        $multi->close();

        static::assertFileExists($this->file);
        static::assertFileDoesNotExist($this->file . '.pccdownload');

        $content = (string) \file_get_contents($this->file);
        static::assertStringStartsWith('PARTIAL', $content);

        $echo = \json_decode(\substr($content, \strlen('PARTIAL')), true);
        static::assertIsArray($echo);
        static::assertSame('bytes=7-', $echo['headers']['range'] ?? null);
    }

    public function testADownloadIsAlwaysAPlainGet(): void
    {
        $curl = new Curl(self::echoUrl());
        $curl->setOpt(\CURLOPT_POSTFIELDS, 'x=1');
        $curl->setOpt(\CURLOPT_CUSTOMREQUEST, 'DELETE');

        $multi = new MultiCurl();
        $multi->addDownload($curl, $this->file);
        $multi->start();
        $multi->close();

        $echo = \json_decode((string) \file_get_contents($this->file), true);
        static::assertIsArray($echo);
        static::assertSame('GET', $echo['method']);
        static::assertSame('', $echo['body']);
    }

    public function testCloseClosesTheQueuedHandles(): void
    {
        $curl = new Curl(self::echoUrl());

        $multi = new MultiCurl();
        $multi->addCurl($curl);
        $multi->close();

        static::assertFalse($curl->getCurl());
    }

    public function testAnAddHandleErrorNamesTheCurlMultiError(): void
    {
        $curl = new Curl(self::echoUrl());

        // the handle already belongs to another multi handle
        $other = \curl_multi_init();
        $handle = $curl->getCurl();
        static::assertNotFalse($handle);
        \curl_multi_add_handle($other, $handle);

        $multi = new MultiCurl();
        $multi->addCurl($curl);

        try {
            $multi->start();
            static::fail('ErrorException expected');
        } catch (\ErrorException $e) {
            static::assertSame(
                'cURL multi add handle error: ' . \curl_multi_strerror(\CURLM_ADDED_ALREADY),
                $e->getMessage()
            );
        } finally {
            \curl_multi_remove_handle($other, $handle);
            \curl_multi_close($other);
        }
    }

    /**
     * @return list<string>
     */
    private static function runInOrder(int $requests, int $concurrency, MultiCurl $multi): array
    {
        $events = [];
        $multi->setConcurrency($concurrency);
        $multi->beforeSend(static function (Curl $curl) use (&$events): void {
            $events[] = 'start ' . $curl->getId();
        });
        $multi->success(static function (Curl $curl) use (&$events): void {
            $events[] = 'done ' . $curl->getId();
        });

        $curls = [];
        for ($i = 0; $i < $requests; ++$i) {
            $curls[] = $curl = new Curl(self::echoUrl());
            $multi->addCurl($curl);
        }

        $multi->start();

        foreach ($curls as $curl) {
            // every finished handle is closed
            static::assertFalse($curl->getCurl());
        }

        return $events;
    }

    /**
     * Small: a broken refill loop must fail fast under --enforce-time-limit.
     *
     * @small
     */
    public function testConcurrencyOneRunsTheRequestsOneAfterAnother(): void
    {
        static::assertSame(
            ['start 1', 'done 1', 'start 2', 'done 2', 'start 3', 'done 3'],
            self::runInOrder(3, 1, new MultiCurl())
        );
    }

    /**
     * Small: a broken refill loop must fail fast under --enforce-time-limit.
     *
     * @small
     */
    public function testConcurrencyTwoStartsTwoRequestsAtOnce(): void
    {
        $events = self::runInOrder(3, 2, new MultiCurl());

        static::assertSame(['start 1', 'start 2'], \array_slice($events, 0, 2));
        static::assertCount(6, $events);
        static::assertSame('start 3', $events[3]);
    }
}
