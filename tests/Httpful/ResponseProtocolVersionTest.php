<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Http;
use Httpful\Response;
use PHPUnit\Framework\TestCase;

/**
 * A protocol version given as a number is stored as the string that is on the wire.
 *
 * @internal
 */
final class ResponseProtocolVersionTest extends TestCase
{
    /**
     * @return array<string, array{0: float|int|string, 1: string}>
     */
    public static function protocolVersionProvider(): array
    {
        return [
            'float 1.0'  => [1.0, Http::HTTP_1_0],
            'float 1.1'  => [1.1, Http::HTTP_1_1],
            'float 2.0'  => [2.0, Http::HTTP_2_0],
            'int 2'      => [2, Http::HTTP_2_0],
            'float 3.0'  => [3.0, Http::HTTP_3],
            'string 1.0' => ['1.0', '1.0'],
            'string 2.0' => ['2.0', '2.0'],
        ];
    }

    /**
     * @dataProvider protocolVersionProvider
     *
     * @param float|int|string $version
     */
    public function testAProtocolVersionIsReturnedAsTheVersionString($version, string $expected): void
    {
        $response = (new Response())->withProtocolVersion($version);

        static::assertSame($expected, $response->getProtocolVersion());
        static::assertSame($expected, $response->getMetaData()['protocol_version']);
    }

    public function testTheOriginalResponseKeepsItsVersion(): void
    {
        $response = new Response('', "HTTP/2 200 OK\r\n\r\n", null, ['protocol_version' => '2']);

        $response->withProtocolVersion(1.0);

        static::assertSame('2', $response->getProtocolVersion());
    }
}
