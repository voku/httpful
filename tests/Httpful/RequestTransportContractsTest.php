<?php

declare(strict_types=1);

namespace Httpful\tests;

use Httpful\Exception\NetworkErrorException;
use Httpful\Http;
use Httpful\Mime;
use Httpful\Request;
use PHPUnit\Framework\TestCase;

/**
 * Request options that only show on the wire: the port, the timeout and the client certificate.
 *
 * @internal
 */
final class RequestTransportContractsTest extends TestCase
{
    /**
     * @var string|null
     */
    private $directory;

    protected function tearDown(): void
    {
        if ($this->directory !== null) {
            foreach ((array) \glob($this->directory . '/*') as $file) {
                @\unlink((string) $file);
            }
            @\rmdir($this->directory);
            $this->directory = null;
        }
    }

    private static function port(): int
    {
        return (int) \substr(\TEST_SERVER, (int) \strrpos(\TEST_SERVER, ':') + 1);
    }

    public function testAPortSetBeforeTheUriIsUsed(): void
    {
        $response = (new Request(Http::GET, Mime::JSON))
            ->withPort(self::port())
            ->withUriFromString('http://localhost/request-echo.php')
            ->send();

        static::assertSame(200, $response->getStatusCode());
        static::assertSame('/request-echo.php', $response->getRawBody()['uri'] ?? null);
    }

    public function testASubMillisecondTimeoutIsRoundedUpNotDropped(): void
    {
        // 0.6 ms is rounded to 1 ms; rounding down to 0 would mean "no timeout"
        $request = Request::get('http://' . \TEST_SERVER . '/request-echo.php?sleep_ms=500')
            ->withTimeout(0.0006)
            ->withErrorHandler(static function (): void {
            });

        $this->expectException(NetworkErrorException::class);

        $request->send();
    }

    public function testAnEmptyPayloadSendsNoBody(): void
    {
        $response = Request::post('http://' . \TEST_SERVER . '/request-echo.php', null, Mime::JSON)->send();

        static::assertSame('POST', $response->getRawBody()['method'] ?? null);
        static::assertSame('', $response->getRawBody()['body'] ?? null);
    }

    public function testARelativeUriSetsNoHostHeader(): void
    {
        static::assertSame([], Request::get('/relative/path')->getHeaders());
    }

    public function testCloseClosesAnInitializedMultiHandle(): void
    {
        $request = Request::get('http://' . \TEST_SERVER . '/request-echo.php');
        $request->initMulti();
        static::assertTrue($request->hasBeenInitializedMulti());

        $request->close();

        static::assertFalse($request->hasBeenInitializedMulti());
    }

    /**
     * @return array<string, string>
     */
    private function clientCertificateFiles(): array
    {
        $this->directory = \sys_get_temp_dir() . '/httpful-client-cert-' . \bin2hex(\random_bytes(8));
        static::assertTrue(\mkdir($this->directory, 0700));

        $key = \openssl_pkey_new(['private_key_bits' => 2048, 'private_key_type' => \OPENSSL_KEYTYPE_RSA]);
        static::assertNotFalse($key);
        $csr = \openssl_csr_new(['commonName' => 'httpful-client'], $key);
        static::assertNotFalse($csr);
        $certificate = \openssl_csr_sign($csr, null, $key, 1);
        static::assertNotFalse($certificate);

        static::assertTrue(\openssl_x509_export($certificate, $certificatePem));
        static::assertTrue(\openssl_pkey_export($key, $keyPem));
        static::assertTrue(\openssl_pkey_export($key, $encryptedKeyPem, 'secret'));

        $der = static function (string $pem): string {
            return (string) \base64_decode((string) \preg_replace('/-----[^-]+-----|\s+/', '', $pem), true);
        };

        $files = [
            'cert.pem'          => $certificatePem,
            'key.pem'           => $keyPem,
            'encrypted-key.pem' => $encryptedKeyPem,
            'combined.pem'      => $certificatePem . $keyPem,
            'cert.der'          => $der($certificatePem),
            'key.der'           => $der($keyPem),
            'garbage.pem'       => "not a certificate\n",
        ];

        $paths = [];
        foreach ($files as $name => $content) {
            $paths[$name] = $this->directory . '/' . $name;
            \file_put_contents($paths[$name], $content);
        }

        return $paths;
    }

    private static function sendsWithClientCertificate(string $url, string $cert, string $key, ?string $passphrase = null, string $type = 'PEM'): bool
    {
        $request = (new Request(Http::GET, Mime::PLAIN))
            ->withUriFromString($url)
            ->disableStrictSSL()
            ->withErrorHandler(static function (): void {
            })
            ->withClientSideCertificateAuth($cert, $key, $passphrase, $type);

        try {
            return $request->send()->getStatusCode() === 200;
        } catch (NetworkErrorException $e) {
            return false;
        }
    }

    public function testClientCertificateOptions(): void
    {
        $files = $this->clientCertificateFiles();

        LocalSelfSignedTlsServer::withServer(static function (string $url) use ($files): void {
            // the plain case works
            static::assertTrue(self::sendsWithClientCertificate($url, $files['cert.pem'], $files['key.pem']));

            // the type is used for the certificate and for the key
            static::assertTrue(self::sendsWithClientCertificate($url, $files['cert.der'], $files['key.der'], null, 'DER'));

            // the certificate file is used: curl would otherwise send no certificate
            static::assertFalse(self::sendsWithClientCertificate($url, $files['garbage.pem'], $files['key.pem']));

            // the key file is used: curl would otherwise read the key from the certificate file
            static::assertFalse(self::sendsWithClientCertificate($url, $files['combined.pem'], $files['garbage.pem']));

            // the passphrase is used
            static::assertTrue(self::sendsWithClientCertificate($url, $files['cert.pem'], $files['encrypted-key.pem'], 'secret'));
        });
    }
}
