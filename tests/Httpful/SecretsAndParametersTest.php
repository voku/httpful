<?php

declare(strict_types=1);

namespace Httpful\tests;

use Http\Promise\Promise;
use Httpful\ClientMulti;
use Httpful\Curl\Curl;
use Httpful\Curl\MultiCurl;
use Httpful\Curl\MultiCurlPromise;
use Httpful\Exception\ClientErrorException;
use Httpful\Exception\NetworkErrorException;
use Httpful\Request;
use Httpful\Response;
use Httpful\Uri;
use PHPUnit\Framework\TestCase;

/**
 * What a request sends, and what ends in error messages and logs.
 *
 * @internal
 */
final class SecretsAndParametersTest extends TestCase
{
    /**
     * @var array<int, string>
     */
    private $files = [];

    protected function tearDown(): void
    {
        foreach ($this->files as $file) {
            if (\is_link($file) || \is_file($file)) {
                \unlink($file);
            }
        }
    }

    private static function url(string $query = ''): string
    {
        return 'http://' . \TEST_SERVER . '/request-echo.php' . $query;
    }

    /**
     * @return array<string, mixed>
     */
    private static function echoOf(Request $request): array
    {
        $echo = \json_decode((string) $request->disableAutoParsing()->withTimeout(5)->send()->getRawBody(), true);
        static::assertIsArray($echo);

        return $echo;
    }

    private static function refused(string $login = '', string $rest = ''): Request
    {
        return Request::get('http://' . $login . '127.0.0.1:1/' . $rest)->withErrorHandler(static function (): void {
        });
    }

    private function newFile(string $suffix = ''): string
    {
        $file = \sys_get_temp_dir() . '/httpful-' . \bin2hex(\random_bytes(8)) . $suffix;
        \array_push($this->files, $file, $file . '.pccdownload');

        return $file;
    }

    // ---- query ----

    /**
     * @return array<string, array{string}>
     */
    public function provideQueries(): array
    {
        return [
            'the same name twice' => ['?id=1&id=2'],
            'a dot in the name'   => ['?a.b=1'],
            'no value'            => ['?flag'],
            'an encoded space'    => ['?a=1%20b&c=1+d'],
            'an encoded slash'    => ['?path=%2Fa%2fb'],
            'an equals sign'      => ['?a==b'],
        ];
    }

    /**
     * @dataProvider provideQueries
     */
    public function testAQueryIsSentAsItIs(string $query): void
    {
        static::assertSame('/request-echo.php' . $query, self::echoOf(Request::get(self::url($query)))['uri']);
    }

    /**
     * @return array<string, array{string, array<string|int, mixed>, string}>
     */
    public function provideParameters(): array
    {
        return [
            'no query'                       => ['', ['a' => 'b'], '?a=b'],
            'special characters'             => ['', ['a b' => 'c&d e'], '?a%20b=c%26d%20e'],
            'the other parameters stay'      => ['?id=1&id=2&a.b=1&flag', ['a' => 'b'], '?id=1&id=2&a.b=1&flag&a=b'],
            'the same name is replaced'      => ['?id=1&x=2&id=3', ['id' => '4'], '?x=2&id=4'],
            'the same name without a value'  => ['?id&x=2', ['id' => '4'], '?x=2&id=4'],
            'an encoded name is replaced'    => ['?a%20b=1&a+b=2', ['a b' => '3'], '?a%20b=3'],
            'an array is replaced'           => ['?l[]=1&l%5b%5d=2&l%5Bk%5D=3&li=4', ['l' => ['5', '6']], '?li=4&l%5B0%5D=5&l%5B1%5D=6'],
            'a name with brackets'           => ['?l[a]=1&l[b]=2', ['l[a]' => '3'], '?l%5Bb%5D=2&l%5Ba%5D=3'],
            'only separators'                => ['?&', ['a' => 'b'], '?a=b'],
            'a parameter without a value'    => ['?x=1', ['a' => null, 'l' => []], '?x=1'],
        ];
    }

    /**
     * @dataProvider provideParameters
     *
     * @param array<string|int, mixed> $params
     */
    public function testParametersAreSent(string $query, array $params, string $expected): void
    {
        $request = Request::get(self::url($query))->withParams($params);

        static::assertSame('/request-echo.php' . $expected, self::echoOf($request)['uri']);
    }

    public function testParametersAreSentOnceIfTheRequestIsSentAgain(): void
    {
        $request = Request::get(self::url('?x=1'))->withParams(['a' => 'b', 'l[k]' => 'c'])->disableAutoParsing();

        for ($i = 0; $i < 2; ++$i) {
            static::assertSame('/request-echo.php?x=1&a=b&l%5Bk%5D=c', \json_decode((string) $request->send()->getRawBody(), true)['uri']);
        }
    }

    public function testParametersKeepTheHostHeader(): void
    {
        $request = Request::get(self::url())->withHeader('Host', 'other.example')->withParam('a', 'b');

        static::assertSame('other.example', self::echoOf($request)['headers']['host']);
    }

    public function testAnEmptyQueryKeepsTheHostHeader(): void
    {
        $echo = self::echoOf(Request::get(self::url('?&'))->withHeader('Host', 'other.example'));

        static::assertSame('/request-echo.php', $echo['uri']);
        static::assertSame('other.example', $echo['headers']['host']);
    }

    // ---- login ----

    /**
     * @return array<string, array{string|null, string|null, string|null}>
     */
    public function provideLogins(): array
    {
        return [
            'user and password' => ['user', 'pass', 'user:pass'],
            'empty password'    => ['user', '', 'user:'],
            'no password'       => ['user', null, 'user:'],
            'password 0'        => ['user', '0', 'user:0'],
            'token as password' => ['', 'token', ':token'],
            'nothing'           => ['', '', null],
            'null'              => [null, null, null],
        ];
    }

    /**
     * @dataProvider provideLogins
     */
    public function testTheLoginIsSent(?string $user, ?string $password, ?string $expected): void
    {
        $request = Request::get(self::url())->withBasicAuth($user, $password);

        static::assertSame($expected !== null, $request->hasBasicAuth());
        static::assertSame(
            $expected === null ? null : 'Basic ' . \base64_encode($expected),
            self::echoOf($request)['headers']['authorization'] ?? null
        );
    }

    public function testTheClientCertificateIsOnlySetForTheCopy(): void
    {
        $request = Request::get('http://example.com/');
        $copy = $request->withClientSideCertificateAuth('/cert.pem', '/key.pem');

        static::assertFalse($request->hasClientSideCert());
        static::assertTrue($copy->hasClientSideCert());
    }

    // ---- cookies ----

    /**
     * @return array<string, array{string, string}>
     */
    public function provideBrokenCookies(): array
    {
        return [
            'a second cookie in the value' => ['a', '1; admin=1'],
            'a second cookie in the name'  => ['a;admin', '1'],
            'a value in the name'          => ['a=1', '2'],
        ];
    }

    /**
     * @dataProvider provideBrokenCookies
     */
    public function testACookieCanNotAddAnotherCookie(string $name, string $value): void
    {
        foreach (['withCookie', 'withAddedCookie'] as $method) {
            try {
                Request::get('http://example.com/')->{$method}($name, $value);
                static::fail($method . '() accepts the cookie.');
            } catch (\InvalidArgumentException $e) {
                static::assertStringStartsWith('The name of a cookie can not contain', $e->getMessage());
            }
        }
    }

    public function testACookieCanContainAnEqualsSign(): void
    {
        static::assertSame('a=b=c', self::echoOf(Request::get(self::url())->withCookie('a', 'b=c'))['headers']['cookie']);
    }

    public function testClientMultiOnlySendsExistingCookies(): void
    {
        $cookies = [];
        $multi = new ClientMulti(static function (Response $response) use (&$cookies): void {
            $cookies[] = \json_decode((string) $response->getRawBody(), true)['headers']['cookie'] ?? null;
        });
        $request = Request::get(self::url())->disableAutoParsing();

        $multi->add_request($request);
        $multi->start();
        $multi->add_request($request->withCurlOption(\CURLOPT_COOKIE, 'own=1'));
        $multi->start();
        $multi->curlMulti->setCookie('all', '2');
        $multi->add_request($request);
        $multi->start();

        static::assertSame([null, 'own=1', 'all=2'], $cookies);
    }

    // ---- host ----

    /**
     * @return array<string, array{string}>
     */
    public function provideInvalidHosts(): array
    {
        return [
            'a login'            => ['good.example@evil.example'],
            'a path'             => ['evil.example/good.example'],
            'a backslash'        => ['evil.example\good.example'],
            'a query'            => ['evil.example?good.example'],
            'a fragment'         => ['evil.example#good.example'],
            'a port'             => ['evil.example:81'],
            'a space'            => ['evil.example good.example'],
            'a line break'       => ["evil.example\n"],
            'an open bracket'    => ['[::1'],
            'a closing bracket'  => ['::1]'],
            'IPv6 without them'  => ['::1'],
            'more after IPv6'    => ['[::1].example'],
            'a login in IPv6'    => ['[a@b]'],
            'empty brackets'     => ['[]'],
        ];
    }

    /**
     * @dataProvider provideInvalidHosts
     */
    public function testAHostIsOnlyAHost(string $host): void
    {
        foreach (
            [
                static function () use ($host) {
                    return (new Uri('https://good.example/'))->withHost($host);
                },
                static function () use ($host) {
                    return Uri::fromParts(['scheme' => 'https', 'host' => $host]);
                },
            ] as $create
        ) {
            try {
                static::fail('This is accepted: ' . $create());
            } catch (\InvalidArgumentException $e) {
                static::assertSame('The host of a URI is not valid', $e->getMessage());
            }
        }
    }

    public function testValidHosts(): void
    {
        foreach (['example.com', 'my_host', "b\u{fc}cher.example", '127.0.0.1', '[::1]', '[fe80::1%25eth0]', '%c3%bc.example', '0'] as $host) {
            static::assertSame('https://' . $host . '/a', (string) (new Uri('https://good.example/a'))->withHost($host));
        }

        static::assertSame('/a', (string) (new Uri('//good.example/a'))->withHost(''));
    }

    // ---- secrets in messages ----

    public function testAnErrorContainsNoSecrets(): void
    {
        $request = self::refused('user:p@ss@', 'path@home?token=secret#fragment');

        try {
            $request->send();
            static::fail('The connection should be refused.');
        } catch (NetworkErrorException $e) {
            static::assertStringStartsWith('Unable to connect to "http://***@127.0.0.1:1/path@home?***": 7 ', $e->getMessage());
            // the request still has everything
            static::assertStringContainsString('token=secret', (string) $e->getRequest()->getUri());
        }
    }

    public function testAnErrorWithoutSecretsShowsTheUrl(): void
    {
        $this->expectException(NetworkErrorException::class);
        $this->expectExceptionMessage('Unable to connect to "http://127.0.0.1:1/path": 7 ');

        self::refused('', 'path')->send();
    }

    /**
     * @return array<string, array{string, string}>
     */
    public function provideInvalidUris(): array
    {
        return [
            'a login'                      => ['https://user:secret@host:99999/path', 'https://***'],
            'a slash in the password'      => ['https://user:sec/ret@host/path', 'https://***'],
            'a login without a scheme'     => ['//user:secret@host:99999', '//***'],
            'an @ in the query'            => ['http://:80/?mail=a@b.example&token=secret', 'http://***'],
            'a line break in the password' => ["https://user:sec\n/ret@host/path", 'https://***'],
            'a query'                      => ['http://:80/path?token=secret', 'http://:80/path?***'],
            'a fragment'                   => ['http://:80/path#token=secret', 'http://:80/path#***'],
            'nothing to hide'              => ['http://:80/path', 'http://:80/path'],
        ];
    }

    /**
     * @dataProvider provideInvalidUris
     */
    public function testTheErrorForAnInvalidUriContainsNoSecrets(string $uri, string $expected): void
    {
        try {
            new Uri($uri);
            static::fail('The URI is valid.');
        } catch (\InvalidArgumentException $e) {
            static::assertSame('Unable to parse URI: ' . $expected, $e->getMessage());
        }
    }

    public function testDebugInfoContainsNoSecrets(): void
    {
        $request = Request::get('https://user:secret@example.com/a@b?page=2&api%5Fkey=secret&user[password]=secret&flag&token=secret')
            ->withHeader('Authorization', 'Bearer secret')
            ->withHeader('X-Api-Key', 'secret')
            ->withHeader('X-Auth-Token', 'secret')
            ->withHeader('X-Keyword', 'visible')
            ->withCookie('id', 'secret');
        $response = new Response(
            'body',
            "HTTP/1.1 302 Found\r\nSet-Cookie: id=secret\r\nWWW-Authenticate: Basic realm=\"visible\"\r\n"
            . "Location: https://user:secret@example.com/?a=1&sig=secret&session_id=secret#access_token=secret\r\n",
            $request
        );

        $debug = $response->debugInfo();

        static::assertStringNotContainsString('secret', $debug);
        foreach (
            [
                'GET https://***@example.com/a@b?page=2&api%5Fkey=***&user%5Bpassword%5D=***&flag&token=***',
                'Authorization: ***',
                'X-Api-Key: ***',
                'X-Auth-Token: ***',
                'X-Keyword: visible',
                'Cookie: ***',
                'Set-Cookie: ***',
                'WWW-Authenticate: Basic realm="visible"',
                'Location: https://***@example.com/?a=1&sig=***&session_id=***#access_token=***',
            ] as $line
        ) {
            static::assertStringContainsString("\n" . $line . "\n", $debug);
        }
    }

    // ---- promise ----

    /**
     * @return array<string, array{string, string}>
     */
    public function providePromises(): array
    {
        return [
            'a response'          => ['http://' . \TEST_SERVER . '/request-echo.php', Promise::FULFILLED],
            'an HTTP error'       => ['http://' . \TEST_SERVER . '/request-echo.php?status=404', Promise::FULFILLED],
            'a refused connection' => ['http://127.0.0.1:1/', Promise::REJECTED],
        ];
    }

    /**
     * @dataProvider providePromises
     */
    public function testAPromiseKnowsIfTheRequestFailed(string $url, string $expected): void
    {
        foreach ([true, false] as $unwrap) {
            $promise = Request::get($url)->sendAsync();
            static::assertSame(Promise::PENDING, $promise->getState());

            $promise->wait($unwrap);
            static::assertSame($expected, $promise->getState());

            // nothing new to do
            $promise->wait($unwrap);
            static::assertSame($expected, $promise->getState());
        }
    }

    public function testOneFailedRequestRejectsThePromise(): void
    {
        $multi = new ClientMulti();
        $multi->add_request(Request::get(self::url('?sleep_ms=300')));
        $multi->add_request(self::refused());
        $promise = new MultiCurlPromise($multi->curlMulti);

        $promise->wait();
        static::assertSame(Promise::REJECTED, $promise->getState());

        // the next requests have their own result
        $multi->add_request(Request::get(self::url()));
        $promise = new MultiCurlPromise($multi->curlMulti);

        $promise->wait();
        static::assertSame(Promise::FULFILLED, $promise->getState());
    }

    public function testAPromiseIsRejectedIfTheRequestsCanNotStart(): void
    {
        $curl = new Curl(self::url());
        $handle = $curl->getCurl();
        static::assertNotFalse($handle);
        $other = \curl_multi_init();
        \curl_multi_add_handle($other, $handle);

        $multi = new MultiCurl();
        $multi->addCurl($curl);
        $promise = new MultiCurlPromise($multi);

        try {
            $promise->wait();
            static::fail('The handle belongs to another multi handle.');
        } catch (\ErrorException $e) {
            static::assertSame(Promise::REJECTED, $promise->getState());
        } finally {
            \curl_multi_remove_handle($other, $handle);
            \curl_multi_close($other);
        }
    }

    // ---- downloads ----

    public function testADownloadCanHaveTheNameOfAFunction(): void
    {
        $directory = \getcwd();
        static::assertIsString($directory);
        \chdir(\sys_get_temp_dir());
        $this->files[] = \sys_get_temp_dir() . '/phpversion';
        $this->files[] = \sys_get_temp_dir() . '/phpcredits';

        try {
            Request::get(self::url())->withDownload('phpversion')->send();
            static::assertStringContainsString('"method":"GET"', (string) \file_get_contents('phpversion'));

            $multi = new MultiCurl();
            $multi->addDownload(new Curl(self::url()), 'phpcredits');
            $multi->start();
            static::assertStringContainsString('"method":"GET"', (string) \file_get_contents('phpcredits'));
        } finally {
            \chdir($directory);
        }
    }

    public function testADownloadDoesNotWriteThroughALink(): void
    {
        foreach (['', 'content'] as $content) {
            $target = $this->newFile();
            $file = $this->newFile();
            \file_put_contents($target, $content);
            \symlink($target, $file . '.pccdownload');

            Request::get(self::url())->withDownload($file)->send();

            static::assertSame($content, \file_get_contents($target));
            static::assertFalse(\is_link($file));
            static::assertStringStartsWith('{"method":"GET"', (string) \file_get_contents($file));
        }
    }

    public function testADownloadDoesNotWriteThroughALinkWithoutATarget(): void
    {
        $target = $this->newFile();
        $file = $this->newFile();
        \symlink($target, $file . '.pccdownload');

        Request::get(self::url())->withDownload($file)->send();

        static::assertFileDoesNotExist($target);
        static::assertStringStartsWith('{"method":"GET"', (string) \file_get_contents($file));
    }

    public function testOnlyTheOwnFileIsResumed(): void
    {
        $file = $this->newFile();
        static::assertSame(0, Curl::getResumableSize($file));

        \file_put_contents($file, 'content');
        static::assertSame(7, Curl::getResumableSize($file));

        $link = $this->newFile();
        \symlink($file, $link);
        static::assertSame(0, Curl::getResumableSize($link));

        if (\function_exists('posix_geteuid') && \posix_geteuid() === 0) {
            // only root can give a file to another user
            \chown($file, 65534);
            \clearstatcache();
            static::assertSame(0, Curl::getResumableSize($file));
        }
    }

    public function testADownloadThatCanNotBeWrittenIsAnError(): void
    {
        // a directory is in the way
        $file = $this->newFile();
        \mkdir($file . '.pccdownload');

        try {
            @(new Curl(self::url()))->download($file);
            static::fail('The file can not be written.');
        } catch (ClientErrorException $e) {
            static::assertStringStartsWith('Unable to write to file:', $e->getMessage());
        } finally {
            \rmdir($file . '.pccdownload');
        }
    }
}
