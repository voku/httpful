<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Client;
use Httpful\Factory;
use Httpful\Handlers\CsvMimeHandler;
use Httpful\Handlers\DefaultMimeHandler;
use Httpful\Handlers\FormMimeHandler;
use Httpful\Http;
use Httpful\Mime;
use Httpful\Setup;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\StreamInterface;

/**
 * Setup's mime handler registry, the Client shortcuts, the Factory messages and Http::stream().
 *
 * @internal
 */
final class SetupClientFactoryHttpContractsTest extends TestCase
{
    protected function tearDown(): void
    {
        Setup::reset();
    }

    /**
     * @param mixed $value
     */
    private static function setSetupProperty(string $name, $value): void
    {
        $property = new \ReflectionProperty(Setup::class, $name);
        if (\PHP_VERSION_ID < 80100) {
            $property->setAccessible(true);
        }
        $property->setValue(null, $value);
    }

    private static function echoUrl(string $query = ''): string
    {
        return 'http://' . \TEST_SERVER . '/request-echo.php' . ($query !== '' ? '?' . $query : '');
    }

    public function testResetRegistersTheDefaultHandlers(): void
    {
        Setup::registerMimeHandler(Mime::CSV, new DefaultMimeHandler());
        Setup::reset();

        static::assertInstanceOf(CsvMimeHandler::class, Setup::setupGlobalMimeType(Mime::CSV));
        static::assertInstanceOf(FormMimeHandler::class, Setup::setupGlobalMimeType(Mime::FORM));
    }

    public function testTheDefaultJsonHandlerDecodesAsArray(): void
    {
        Setup::reset();

        static::assertSame(['a' => 1], Setup::setupGlobalMimeType(Mime::JSON)->parse('{"a":1}'));
    }

    public function testInitKeepsARegisteredHandlerAndRegistersTheOthers(): void
    {
        $csv = new DefaultMimeHandler();

        // CSV is the first default: an already registered CSV handler must not stop the others
        self::setSetupProperty('mime_registrar', [Mime::CSV => $csv]);
        self::setSetupProperty('mime_registered', false);
        Setup::initMimeHandlers();

        static::assertSame($csv, Setup::setupGlobalMimeType(Mime::CSV));
        static::assertTrue(Setup::hasParserRegistered(Mime::FORM));
        static::assertTrue(Setup::hasParserRegistered(Mime::YAML));
    }

    public function testInitRunsOnlyOnce(): void
    {
        Setup::reset();

        self::setSetupProperty('mime_registrar', []);
        Setup::initMimeHandlers();

        static::assertFalse(Setup::hasParserRegistered(Mime::CSV));
    }

    public function testClientDeleteSendsADelete(): void
    {
        $response = Client::delete(self::echoUrl());

        static::assertSame('DELETE', $response->getRawBody()['method'] ?? null);
    }

    public function testClientDownloadHasNoTimeoutByDefault(): void
    {
        $file = \sys_get_temp_dir() . '/httpful-client-download-' . \uniqid('', true);

        try {
            $response = Client::download(self::echoUrl('sleep_ms=1300'), $file);

            static::assertSame(200, $response->getStatusCode());
            static::assertFileExists($file);
        } finally {
            @\unlink($file);
        }
    }

    public function testClientDownloadStopsAtTheGivenTimeout(): void
    {
        $file = \sys_get_temp_dir() . '/httpful-client-download-' . \uniqid('', true);
        // Client::download() has no error handler of its own, so keep its error_log() line out of the test output
        $errorLog = \ini_set('error_log', \DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null');

        try {
            Client::download(self::echoUrl('sleep_ms=1300'), $file, 0.5);
            static::fail('a timeout was expected');
        } catch (\Httpful\Exception\NetworkErrorException $e) {
            static::assertTrue($e->wasTimeout());
        } finally {
            \ini_set('error_log', (string) $errorLog);
            @\unlink($file);
            @\unlink($file . '.pccdownload');
        }
    }

    public function testClientDownloadConnectTimeoutIsATenthOfTheTimeout(): void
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

        $file = \sys_get_temp_dir() . '/httpful-client-download-' . \uniqid('', true);
        // Client::download() has no error handler of its own, so keep its error_log() line out of the test output
        $errorLog = \ini_set('error_log', \DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null');
        $start = \microtime(true);

        try {
            Client::download('http://' . $address . '/', $file, 3);
            static::fail('a connect timeout was expected');
        } catch (\Httpful\Exception\NetworkErrorException $e) {
            // 0.3 seconds to connect, not the whole 3 seconds and not a refused connection
            $elapsed = \microtime(true) - $start;
            static::assertTrue($e->wasTimeout(), 'the connect attempt should time out');
            static::assertGreaterThan(0.2, $elapsed);
            static::assertLessThan(2, $elapsed);
        } finally {
            \ini_set('error_log', (string) $errorLog);
            @\unlink($file);
            @\unlink($file . '.pccdownload');
            foreach ($fillers as $filler) {
                if (\is_resource($filler)) {
                    \fclose($filler);
                }
            }
            \fclose($server);
        }
    }

    public function testFactoryNamesAnInvalidFileMode(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('The mode z is invalid.');

        (new Factory())->createStreamFromFile(\sys_get_temp_dir() . '/httpful-missing-' . \uniqid('', true), 'z');
    }

    public function testFactoryUploadedFileSizeIsZeroForAStreamOfUnknownSize(): void
    {
        $stream = $this->createMock(StreamInterface::class);
        $stream->method('getSize')->willReturn(null);

        static::assertSame(0, (new Factory())->createUploadedFile($stream)->getSize());
    }

    public function testIdempotentMethods(): void
    {
        static::assertSame(
            [Http::HEAD, Http::GET, Http::PUT, Http::DELETE, Http::OPTIONS, Http::TRACE, Http::PATCH, Http::QUERY],
            Http::idempotentMethods()
        );
    }

    public function testAStringStreamIsNotSerializedAndStartsAtTheBeginning(): void
    {
        $serialized = \serialize(['a' => 1]);

        static::assertSame($serialized, Http::stream($serialized, ['serialized' => true])->getContentsUnserialized());
        static::assertSame('abc', Http::stream('abc')->getContents());
    }

    public function testAnInvalidStreamResourceNamesTheType(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Invalid resource type: object');

        Http::stream(new \stdClass());
    }
}
