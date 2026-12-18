<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Curl\Curl;
use Httpful\Curl\MultiCurl;
use Httpful\Curl\MultiCurlPromise;
use Httpful\Exception\ClientErrorException;
use Httpful\Exception\RequestException;
use Httpful\Handlers\DefaultMimeHandler;
use Httpful\Handlers\HtmlMimeHandler;
use Httpful\Handlers\JsonMimeHandler;
use Httpful\Http;
use Httpful\Request;
use Httpful\Response;
use Httpful\ServerRequest;
use Httpful\Stream;
use Httpful\UploadedFile;
use PHPUnit\Framework\TestCase;

/**
 * Defaults and edge cases of the small classes: exceptions, handlers, Stream, UploadedFile, ServerRequest and the
 * multi curl promise.
 *
 * @internal
 */
final class ValueObjectContractsTest extends TestCase
{
    /**
     * @return array<string, array{0: string}>
     */
    public function provideHttp3TransferVersionConstants(): array
    {
        return [
            'CURL_HTTP_VERSION_3'     => ['CURL_HTTP_VERSION_3'],
            'CURL_HTTP_VERSION_3ONLY' => ['CURL_HTTP_VERSION_3ONLY'],
        ];
    }

    /**
     * @dataProvider provideHttp3TransferVersionConstants
     */
    public function testAnHttp3TransferVersionIsReportedAsHttp3(string $constant): void
    {
        if (!\defined($constant)) {
            static::markTestSkipped($constant . ' is not defined by this PHP build.');
        }

        $response = new Response(
            '',
            "HTTP/1.1 200 OK\r\n\r\n",
            Request::get('http://example.com/'),
            ['http_version' => (int) \constant($constant)]
        );

        static::assertSame(Http::HTTP_3, $response->getTransferHttpVersion());
    }

    public function testExceptionCodesDefaultToZero(): void
    {
        static::assertSame(0, (new ClientErrorException('failed'))->getCode());
        static::assertSame(0, (new RequestException(Request::get('http://example.com/'), 'failed'))->getCode());
    }

    public function testDefaultMimeHandlerInitIsPublic(): void
    {
        $handler = new DefaultMimeHandler();
        $handler->init([]);

        static::assertSame('body', $handler->parse('body'));
    }

    public function testHtmlMimeHandlerSerializesToAString(): void
    {
        static::assertSame('123', (new HtmlMimeHandler())->serialize(123));
    }

    public function testJsonMimeHandlerOptions(): void
    {
        static::assertSame(['a' => 1], (new JsonMimeHandler([]))->parse('{"a":1}'));
        static::assertEquals((object) ['a' => 1], (new JsonMimeHandler(['decode_as_array' => 0]))->parse('{"a":1}'));
        static::assertSame(['a' => 1], (new JsonMimeHandler(['decode_as_array' => 'yes']))->parse('{"a":1}'));
    }

    public function testJsonMimeHandlerAcceptsNullInAnyCase(): void
    {
        static::assertNull((new JsonMimeHandler())->parse('NULL'));
    }

    public function testStreamSizeOptionIsAnInteger(): void
    {
        $resource = \fopen('php://temp', 'r+b');
        static::assertIsResource($resource);

        static::assertSame(3, (new Stream($resource, ['size' => '3']))->getSize());
    }

    public function testADetachedStreamDetachesToNull(): void
    {
        $stream = Stream::createNotNull('abc');
        static::assertIsResource($stream->detach());

        static::assertNull($stream->detach());
    }

    public function testAStreamFromNullIsNotSerialized(): void
    {
        $stream = Stream::create(null);
        static::assertInstanceOf(Stream::class, $stream);

        static::assertSame('', $stream->getContentsUnserialized());
    }

    public function testAnUploadedFileCanBeMovedOnlyOnce(): void
    {
        $target = \sys_get_temp_dir() . '/httpful-upload-' . \uniqid('', true);
        $file = new UploadedFile(Stream::createNotNull('content'), 7, \UPLOAD_ERR_OK);
        $file->moveTo($target);

        try {
            $file->moveTo($target . '.second');
            static::fail('RuntimeException expected');
        } catch (\RuntimeException $e) {
            static::assertSame('Cannot retrieve stream after it has already been moved', $e->getMessage());
        } finally {
            @\unlink($target);
            @\unlink($target . '.second');
        }
    }

    public function testAnUploadedStreamIsCopiedCompletely(): void
    {
        // larger than one copy chunk (1 MiB)
        $content = \str_repeat('0123456789abcdef', 70000);
        $target = \sys_get_temp_dir() . '/httpful-upload-' . \uniqid('', true);

        try {
            (new UploadedFile(Stream::createNotNull($content), \strlen($content), \UPLOAD_ERR_OK))->moveTo($target);

            static::assertSame(\strlen($content), \filesize($target));
            static::assertSame(\md5($content), \md5_file($target));
        } finally {
            @\unlink($target);
        }
    }

    public function testWithoutAMissingAttributeReturnsTheSameRequest(): void
    {
        $request = new ServerRequest('GET');

        static::assertSame($request, $request->withoutAttribute('missing'));
    }

    public function testAPromiseUnwrapsByDefault(): void
    {
        $multi = new MultiCurl();
        $promise = new MultiCurlPromise($multi);

        static::assertSame($multi, $promise->wait());
        static::assertSame('fulfilled', $promise->getState());
    }

    public function testAFailedPromiseIsLogged(): void
    {
        $curl = new Curl('http://' . \TEST_SERVER . '/request-echo.php');

        // the handle already belongs to another multi handle, so starting fails
        $other = \curl_multi_init();
        $handle = $curl->getCurl();
        static::assertNotFalse($handle);
        \curl_multi_add_handle($other, $handle);

        $multi = new MultiCurl();
        $multi->addCurl($curl);
        $promise = new MultiCurlPromise($multi);

        $log = (string) \tempnam(\sys_get_temp_dir(), 'httpful-log-');
        $errorLog = \ini_set('error_log', $log);

        try {
            static::assertNull($promise->wait(false));
            static::assertSame('rejected', $promise->getState());
            static::assertStringContainsString('cURL multi add handle error', (string) \file_get_contents($log));
        } finally {
            \ini_set('error_log', (string) $errorLog);
            @\unlink($log);
            \curl_multi_remove_handle($other, $handle);
            \curl_multi_close($other);
        }
    }
}
