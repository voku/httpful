<?php

declare(strict_types=1);

namespace Httpful;

use Httpful\Curl\Curl;
use Httpful\Curl\MultiCurl;
use Httpful\Curl\RedirectGuard;
use Httpful\Exception\ClientErrorException;
use Httpful\Exception\NetworkErrorException;
use Httpful\Exception\RequestException;
use Psr\Http\Message\MessageInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\StreamInterface;
use Psr\Http\Message\UriInterface;
use Psr\Log\LoggerInterface;
use voku\helper\UTF8;

/**
 * @implements \IteratorAggregate<string, mixed>
 * @phpstan-consistent-constructor
 */
class Request implements \IteratorAggregate, RequestInterface
{
    const MAX_REDIRECTS_DEFAULT = 25;

    const SERIALIZE_PAYLOAD_ALWAYS = 1;

    const SERIALIZE_PAYLOAD_NEVER = 0;

    const SERIALIZE_PAYLOAD_SMART = 2;

    /**
     * "Request"-template object
     *
     * @var Request|null
     */
    private $template;

    /**
     * @var array<string, mixed>
     */
    private $helperData = [];

    /**
     * @var UriInterface|null
     */
    private $uri;

    /**
     * @var string
     */
    private $uri_cache;

    /**
     * @var string
     */
    private $ssl_key = '';

    /**
     * @var string
     */
    private $ssl_cert = '';

    /**
     * @var string
     */
    private $ssl_key_type = '';

    /**
     * @var string|null
     */
    private $ssl_passphrase;

    /**
     * @var float|int|null
     */
    private $timeout;

    /**
     * @var float|int|null
     */
    private $connection_timeout;

    /**
     * @var string
     */
    private $method = Http::GET;

    /**
     * @var Headers
     */
    private $headers;

    /**
     * @var string
     */
    private $raw_headers = '';

    /**
     * TLS peer and host verification; on by default, see disableStrictSSL()
     *
     * @var bool
     */
    private $strict_ssl = true;

    /**
     * @var string
     */
    private $cache_control = '';

    /**
     * @var string
     */
    private $content_type = '';

    /**
     * @var string
     */
    private $content_charset = '';

    /**
     * @var string
     *             <p>e.g.: "gzip" or "deflate"</p>
     */
    private $content_encoding = '';

    /**
     * @var int|null
     *               <p>e.g.: 80 or 443</p>
     */
    private $port;

    /**
     * @var int
     */
    private $keep_alive = 300;

    /**
     * @var string
     */
    private $expected_type = '';

    /**
     * @var array<int, mixed>
     */
    private $additional_curl_opts = [];

    /**
     * @var bool
     */
    private $auto_parse = true;

    /**
     * @var int
     */
    private $serialize_payload_method = self::SERIALIZE_PAYLOAD_SMART;

    /**
     * @var string
     */
    private $username = '';

    /**
     * @var string
     */
    private $password = '';

    /**
     * @var string|null
     */
    private $serialized_payload;

    /**
     * @var \CURLFile[]|string|string[]
     */
    private $payload = [];

    /**
     * @var array<string|int, mixed>
     */
    private $params = [];

    /**
     * @var callable|null
     */
    private $parse_callback;

    /**
     * @var callable|LoggerInterface|null
     */
    private $error_handler;

    /**
     * @var callable[]
     */
    private $send_callbacks = [];

    /**
     * @var bool
     */
    private $follow_redirects = false;

    /**
     * @var int
     */
    private $max_redirects = self::MAX_REDIRECTS_DEFAULT;

    /**
     * @var array<string, callable>
     */
    private $payload_serializers = [];

    /**
     * Curl Object
     */
    private ?Curl $curl = null;

    /**
     * MultiCurl Object
     */
    private ?MultiCurl $curlMulti = null;

    /**
     * The cookies of this request and of all its copies, if a cookie file or a cookie jar is used
     */
    private ?\CurlShareHandle $curlCookies = null;

    /**
     * @var bool
     */
    private $debug = false;

    /**
     * @var string
     */
    private $protocol_version = Http::HTTP_1_1;

    /**
     * @var int|string|null
     */
    private $curl_http_version;

    /**
     * @var bool
     */
    private $retry_by_possible_encoding_error = false;

    /**
     * @var int
     */
    private $retry = 0;

    /**
     * @var float|int|null
     */
    private $retry_delay;

    /**
     * @var float|int|null
     */
    private $retry_max_time;

    /**
     * @var bool
     */
    private $retry_all_errors = false;

    /**
     * @var bool
     */
    private $retry_connection_refused = false;

    /**
     * @var callable|string|null
     */
    private $file_path_for_download;

    /**
     * @var int|null
     */
    private $max_response_size;

    /**
     * The Client::get, Client::post, ... syntax is preferred as it is more readable.
     *
     * @param string|null  $method   Http Method
     * @param string|null  $mime     Mime Type to Use
     * @param Request|null $template "Request"-template object
     */
    public function __construct(
        ?string $method = null,
        ?string $mime = null,
        ?self $template = null
    ) {
        $this->initialize();

        $this->template = $template;
        $this->headers = new Headers();

        // fallback
        if (!isset($this->template)) {
            $this->template = new static(Http::GET, null, $this);
        }

        $this->_setDefaultsFromTemplate()
            ->_setMethod($method)
            ->_withContentType($mime, Mime::PLAIN)
            ->_withExpectedType($mime, Mime::PLAIN);
    }

    /**
     * Every with*() method starts with "clone $this": without this, the clone would share the "Headers" object with the
     * original request, and changing the headers of the new request would change the original as well.
     *
     * The clone also gets its own cURL handle: the options stay set on a handle, so a shared one would send e.g. the login
     * of one request with the next request, too. Only the cookies of a cookie file or a cookie jar are shared.
     *
     * @return void
     */
    public function __clone()
    {
        $this->headers = clone $this->headers;
        $this->curl = new Curl();
        $this->curlMulti = null;
    }

    /**
     * Does the heavy lifting.  Uses de facto HTTP
     * library cURL to set up the HTTP request.
     * Note: It does NOT actually send the request
     *
     * @throws \Exception
     *
     * @return static
     *
     * @internal
     */
    public function _curlPrep(): self
    {
        // Check for required stuff.
        if ($this->uri === null) {
            throw new RequestException($this, 'Attempting to send a request before defining a URI endpoint.');
        }

        // init
        $this->initialize();
        $curl = $this->curl;
        if ($curl === null) {
            throw new NetworkErrorException('Unable to initialize cURL.');
        }

        $this->_uriPrep();

        if ($this->payload === []) {
            $this->serialized_payload = null;
        } else {
            $this->serialized_payload = $this->_serializePayload($this->payload);

            if (
                $this->serialized_payload !== ''
                &&
                $this->content_charset
                &&
                !$this->isUpload()
            ) {
                $this->serialized_payload = UTF8::encode(
                    $this->content_charset,
                    (string) $this->serialized_payload
                );
            }
        }

        if ($this->send_callbacks !== []) {
            foreach ($this->send_callbacks as $callback) {
                /** @noinspection VariableFunctionsUsageInspection */
                \call_user_func($callback, $this);
            }
        }

        $curl->setUrl((string) $this->uri);

        $ch = $curl->getCurl();
        if ($ch === false) {
            throw new NetworkErrorException('Unable to connect to "' . $this->_uriWithoutSecrets() . '". => "curl_init" === false');
        }

        $curl->setOpt(\CURLOPT_IPRESOLVE, \CURL_IPRESOLVE_WHATEVER);

        if ($this->method === Http::POST) {
            // Use CURLOPT_POST to have browser-like POST-to-GET redirects for 301, 302 and 303
            $curl->setOpt(\CURLOPT_POST, true);
        } else {
            $curl->setOpt(\CURLOPT_CUSTOMREQUEST, $this->method);
        }

        if ($this->method === Http::HEAD) {
            $curl->setOpt(\CURLOPT_NOBODY, true);
        }

        if ($this->hasBasicAuth()) {
            $curl->setOpt(\CURLOPT_USERPWD, $this->username . ':' . $this->password);
        }

        if ($this->hasClientSideCert()) {
            if (!\file_exists($this->ssl_key)) {
                throw new RequestException($this, 'Could not read Client Key');
            }

            if (!\file_exists($this->ssl_cert)) {
                throw new RequestException($this, 'Could not read Client Certificate');
            }

            $curl->setOpt(\CURLOPT_SSLCERTTYPE, $this->ssl_key_type);
            $curl->setOpt(\CURLOPT_SSLKEYTYPE, $this->ssl_key_type);
            $curl->setOpt(\CURLOPT_SSLCERT, $this->ssl_cert);
            $curl->setOpt(\CURLOPT_SSLKEY, $this->ssl_key);
            if ($this->ssl_passphrase !== null) {
                $curl->setOpt(\CURLOPT_SSLKEYPASSWD, $this->ssl_passphrase);
            }
        }

        $curl->setOpt(\CURLOPT_TCP_NODELAY, true);

        if ($this->hasTimeout()) {
            $curl->setOpt(\CURLOPT_TIMEOUT_MS, self::_curlMilliseconds($this->timeout ?? 0));
        }

        if ($this->hasConnectionTimeout()) {
            $curl->setOpt(\CURLOPT_CONNECTTIMEOUT_MS, self::_curlMilliseconds($this->connection_timeout ?? 0));

            if (\DIRECTORY_SEPARATOR !== '\\' && $this->connection_timeout < 1) {
                $curl->setOpt(\CURLOPT_NOSIGNAL, true);
            }
        }

        if ($this->follow_redirects === true) {
            $curl->setOpt(\CURLOPT_FOLLOWLOCATION, true);
            $curl->setOpt(\CURLOPT_MAXREDIRS, $this->max_redirects);
        }

        $curl->setOpt(\CURLOPT_SSL_VERIFYPEER, $this->strict_ssl);
        // zero is safe for all curl versions
        $verifyValue = $this->strict_ssl + 0;
        // support for value 1 removed in cURL 7.28.1 value 2 valid in all versions
        if ($verifyValue > 0) {
            ++$verifyValue;
        }
        $curl->setOpt(\CURLOPT_SSL_VERIFYHOST, $verifyValue);

        $curl->setOpt(\CURLOPT_RETURNTRANSFER, true);

        $curl->setOpt(\CURLOPT_ENCODING, $this->content_encoding);

        if ($this->port !== null) {
            $curl->setOpt(\CURLOPT_PORT, $this->port);
        }

        $curl->setOpt(\CURLOPT_PROTOCOLS, \CURLPROTO_HTTP | \CURLPROTO_HTTPS);

        $curl->setOpt(\CURLOPT_REDIR_PROTOCOLS, \CURLPROTO_HTTP | \CURLPROTO_HTTPS);

        // A download is sent as GET (see below), so it has no body to send.
        $sendsBody = !$this->file_path_for_download
                     &&
                     $this->serialized_payload !== null
                     &&
                     $this->serialized_payload !== '';

        if ($sendsBody) {
            $curl->setOpt(\CURLOPT_POSTFIELDS, $this->serialized_payload);

            // An array is sent as multipart/form-data: cURL builds that body and knows its length.
            if (!$this->isUpload() && !\is_array($this->serialized_payload)) {
                $this->headers->forceSet('Content-Length', \strlen((string) $this->serialized_payload));
            }
        } elseif ($this->method === Http::POST) {
            // Without a body, cURL reads one from its read callback and asks the server for "100 Continue" first.
            $curl->setOpt(\CURLOPT_POSTFIELDS, '');
        }

        // init
        $headers = [];

        // Solve a bug on squid proxy, NONE/411 when miss content length.
        if (
            !$sendsBody
            &&
            !$this->headers->offsetExists('Content-Length')
            &&
            !$this->isUpload()
        ) {
            $this->headers->forceSet('Content-Length', 0);
        }

        foreach ($this->headers as $header => $value) {
            foreach ($value as $valueInner) {
                $headers[] = "{$header}: {$valueInner}";
            }
        }

        if ($this->keep_alive) {
            $headers[] = 'Connection: Keep-Alive';
            $headers[] = 'Keep-Alive: ' . $this->keep_alive;
        } else {
            $headers[] = 'Connection: close';
        }

        if (!$this->headers->offsetExists('User-Agent')) {
            $headers[] = $this->buildUserAgent();
        }

        if ($this->content_charset) {
            $contentType = $this->content_type . '; charset=' . $this->content_charset;
        } else {
            $contentType = $this->content_type;
        }
        $headers[] = 'Content-Type: ' . $contentType;

        if ($this->cache_control) {
            $headers[] = 'Cache-Control: ' . $this->cache_control;
        }

        // allow custom Accept header if set
        if (!$this->headers->offsetExists('Accept')) {
            // http://pretty-rfc.herokuapp.com/RFC2616#header.accept
            $accept = 'Accept: */*; q=0.5, text/plain; q=0.8, text/html;level=3;';

            if (!empty($this->expected_type)) {
                $accept .= 'q=0.9, ' . $this->expected_type;
            }

            $headers[] = $accept;
        }

        $url = \parse_url((string) $this->uri);

        if (\is_array($url) === false) {
            throw new ClientErrorException('Unable to connect to "' . $this->_uriWithoutSecrets() . '". => "parse_url" === false');
        }

        $path = ($url['path'] ?? '/') . (isset($url['query']) ? '?' . $url['query'] : '');
        $this->raw_headers = "{$this->method} {$path} HTTP/{$this->protocol_version}\r\n";
        $this->raw_headers .= \implode("\r\n", $headers);
        $this->raw_headers .= "\r\n";

        // DEBUG
        //var_dump($this->_headers->toArray(), $this->_raw_headers);

        // cURL sends the same "Host" header itself. If it is set here, cURL 8.18 also uses this host for the cookies after a
        // redirect, so another host would get the cookies of this one.
        $host = ($url['host'] ?? '') . (isset($url['port']) ? ':' . $url['port'] : '');
        $headers = \array_values(\array_diff($headers, ['Host: ' . $host]));

        if ($sendsBody) {
            // cURL sets the Content-Length of the body itself. The raw headers show it, but a header set here would also
            // be sent on the GET without a body that follows a 302 redirect, and the server would wait for that body.
            $headers = \array_values(
                \array_filter(
                    $headers,
                    static function (string $header): bool {
                        return \stripos($header, 'Content-Length:') !== 0;
                    }
                )
            );
        }

        /** @noinspection AlterInForeachInspection */
        foreach ($headers as &$header) {
            $pos_tmp = \strpos($header, ': ');
            if (
                $pos_tmp !== false
                &&
                \strlen($header) - 2 === $pos_tmp
            ) {
                // curl requires a special syntax to send empty headers
                $header = \substr_replace($header, ';', -2);
            }
        }
        $curl->setOpt(\CURLOPT_HTTPHEADER, $headers);

        // PHP collects the sent headers for CURLINFO_HEADER_OUT through cURL's debug callback, which takes the place of
        // the verbose output. Switching it off also switches CURLOPT_VERBOSE off, so this comes before both are set.
        $curl->setOpt(\CURLINFO_HEADER_OUT, !$this->debug && empty($this->additional_curl_opts[\CURLOPT_VERBOSE]));

        if ($this->debug) {
            $curl->setOpt(\CURLOPT_VERBOSE, true);
        }

        if ($this->curlCookies !== null) {
            $curl->setOpt(\CURLOPT_SHARE, $this->curlCookies);
        }

        $redirectGuard = null;
        if (empty($this->additional_curl_opts[\CURLOPT_UNRESTRICTED_AUTH])) {
            // A download is sent as GET (see below), so these options have no effect on it.
            $bodyOptions = $this->file_path_for_download ? [] : $this->additional_curl_opts;
            $uploads = !empty($bodyOptions[\CURLOPT_UPLOAD]) || !empty($bodyOptions[\CURLOPT_PUT]);
            $keepsBody = (int) ($bodyOptions[\CURLOPT_POSTREDIR] ?? 0);

            $redirectGuard = new RedirectGuard(
                $this->additional_curl_opts[\CURLOPT_HTTPHEADER] ?? $headers,
                $sendsBody || $uploads || !\in_array($bodyOptions[\CURLOPT_POSTFIELDS] ?? '', ['', false, []], true),
                // cURL changes a POST to a GET, but not an upload
                \array_keys(\array_filter([
                    301 => !$uploads && !($keepsBody & \CURL_REDIR_POST_301),
                    302 => !$uploads && !($keepsBody & \CURL_REDIR_POST_302),
                    303 => !($keepsBody & \CURL_REDIR_POST_303),
                ])),
                $this->additional_curl_opts[\CURLOPT_MAXREDIRS] ?? ($this->follow_redirects ? $this->max_redirects : self::MAX_REDIRECTS_DEFAULT)
            );
        }
        $curl->setRedirectGuard($redirectGuard);

        // If there are some additional curl opts that the user wants to set, we can tack them in here.
        foreach ($this->additional_curl_opts as $curlOpt => $curlVal) {
            if ($redirectGuard !== null && ($curlOpt === \CURLOPT_HEADERFUNCTION || $curlOpt === \CURLOPT_WRITEHEADER)) {
                $curlOpt = \CURLOPT_HEADERFUNCTION;
                $curlVal = $redirectGuard->createHeaderFunction($curlVal);
            }

            $curl->setOpt($curlOpt, $curlVal);
        }

        $this->_configureRetryBehavior();
        $curl->setOpt(\CURLOPT_HTTP_VERSION, $this->_resolveCurlHttpVersion());

        $this->_prepareResponseBody($curl);

        return $this;
    }

    /**
     * @return Curl|null
     */
    public function _curl()
    {
        return $this->curl;
    }

    /**
     * @return MultiCurl|null
     */
    public function _curlMulti()
    {
        return $this->curlMulti;
    }

    /**
     * Takes care of building the query string to be used in the request URI.
     *
     * Any existing query string parameters, either passed as part of the URI
     * via uri() method, or passed via get() and friends will be preserved,
     * with additional parameters (added via withParams() or withParam()) appended.
     * An additional parameter replaces the existing one with the same name.
     *
     * @internal
     *
     * @return void
     */
    public function _uriPrep()
    {
        if ($this->uri === null) {
            throw new ClientErrorException('Unable to connect. => "uri" === null');
        }

        $query = $this->uri->getQuery();

        if ($this->params === []) {
            // A query without a parameter ("?&") is dropped.
            if (\trim($query, '&') === '') {
                $this->_withUri($this->uri->withQuery(''), true);
            }

            return;
        }

        // The other parameters stay as they are, because "parse_str()" would change them, e.g. "?id=1&id=2" or "?a.b=1".
        $pairs = [];
        foreach (\explode('&', $query) as $pair) {
            $name = \urldecode(\explode('=', $pair, 2)[0]);
            // "a[b]" belongs to the parameter "a[b]" and to the array "a"
            $isReplaced = \array_key_exists($name, $this->params) || \array_key_exists(\explode('[', $name, 2)[0], $this->params);
            if ($pair !== '' && !$isReplaced) {
                $pairs[] = $pair;
            }
        }

        $params = \http_build_query($this->params, '', '&', \PHP_QUERY_RFC3986);
        if ($params !== '') {
            $pairs[] = $params;
        }

        // The host does not change, so a "Host" header that was set by hand has to stay.
        $this->_withUri($this->uri->withQuery(\implode('&', $pairs)), true);
    }

    /**
     * Callback invoked after payload has been serialized but before the request has been built.
     *
     * @param callable $callback (Request $request)
     *
     * @return static
     */
    public function beforeSend(callable $callback): self
    {
        $this->send_callbacks[] = $callback;

        return $this;
    }

    /**
     * The default user agent. It contains no versions and nothing about the server or its visitor.
     *
     * @return string
     *
     * @see Request::withUserAgent()
     */
    public function buildUserAgent(): string
    {
        return 'User-Agent: Http/PhpClient';
    }

    /**
     * Use Client Side Cert Authentication
     *
     * @param string      $key          file path to client key
     * @param string      $cert         file path to client cert
     * @param string|null $passphrase   for client key
     * @param string      $ssl_key_type default PEM
     *
     * @return static
     */
    public function clientSideCertAuth($cert, $key, $passphrase = null, $ssl_key_type = 'PEM'): self
    {
        $this->ssl_cert = $cert;
        $this->ssl_key = $key;
        $this->ssl_key_type = $ssl_key_type;
        $this->ssl_passphrase = $passphrase;

        return $this;
    }

    /**
     * @param string      $cert
     * @param string      $key
     * @param string|null $passphrase
     * @param string      $ssl_key_type
     *
     * @return static
     *
     * @see Request::clientSideCertAuth()
     */
    public function withClientSideCertificateAuth($cert, $key, $passphrase = null, $ssl_key_type = 'PEM'): self
    {
        return (clone $this)->clientSideCertAuth($cert, $key, $passphrase, $ssl_key_type);
    }

    /**
     * @see Request::initialize()
     *
     * @return void
     */
    public function close()
    {
        if ($this->curl && $this->hasBeenInitialized()) {
            $this->curl->close();
        }

        if ($this->curlMulti && $this->hasBeenInitializedMulti()) {
            $this->curlMulti->close();
        }
    }

    /**
     * HTTP Method Get
     *
     * @param string|UriInterface $uri
     * @param string              $file_path
     *
     * @return static
     */
    public static function download($uri, $file_path): self
    {
        if ($uri instanceof UriInterface) {
            $uri = (string) $uri;
        }

        /** @var static $request */
        $request = new static(Http::GET);
        $request = $request->withUriFromString($uri);
        $request = $request->withDownload($file_path);
        $request = $request->withCacheControl('no-cache');
        $request = $request->withContentEncoding(Encoding::NONE);

        /** @var static $request */
        return $request;
    }

    /**
     * HTTP Method Delete
     *
     * @param string|UriInterface $uri
     * @param array<string|int, mixed>|null $params
     * @param string|null         $mime
     *
     * @return static
     */
    public static function delete($uri, ?array $params = null, ?string $mime = null): self
    {
        if ($uri instanceof UriInterface) {
            $uri = (string) $uri;
        }

        $paramsString = '';
        if ($params !== null) {
            $paramsString = \http_build_query(
                $params,
                '',
                '&',
                \PHP_QUERY_RFC3986
            );
            if ($paramsString) {
                $paramsString = (\strpos($uri, '?') !== false ? '&' : '?') . $paramsString;
            }
        }

        /** @var static $request */
        $request = new static(Http::DELETE);
        $request = $request->withUriFromString($uri . $paramsString);

        return $request->withMimeType($mime);
    }

    /**
     * @return static
     *
     * @see Request::enableAutoParsing()
     */
    public function disableAutoParsing(): self
    {
        return $this->_autoParse(false);
    }

    /**
     * @return static
     *
     * @see Request::enableKeepAlive()
     */
    public function disableKeepAlive(): self
    {
        $this->keep_alive = 0;

        return $this;
    }

    /**
     * @return static
     */
    public function disableRetryByPossibleEncodingError(): self
    {
        $this->retry_by_possible_encoding_error = false;

        return $this;
    }

    /**
     * @return static
     *
     * @see Request::enableStrictSSL()
     */
    public function disableStrictSSL(): self
    {
        return $this->_strictSSL(false);
    }

    /**
     * @return static
     *
     * @see Request::followRedirects()
     */
    public function doNotFollowRedirects(): self
    {
        return $this->followRedirects(false);
    }

    /**
     * @return static
     *
     * @see Request::disableAutoParsing()
     */
    public function enableAutoParsing(): self
    {
        return $this->_autoParse(true);
    }

    /**
     * @param int $seconds
     *
     * @return static
     *
     * @see Request::disableKeepAlive()
     */
    public function enableKeepAlive(int $seconds = 300): self
    {
        if ($seconds <= 0) {
            throw new \InvalidArgumentException(
                'Invalid keep-alive input: ' . \var_export($seconds, true)
            );
        }

        $this->keep_alive = $seconds;

        return $this;
    }

    /**
     * @return static
     */
    public function enableRetryByPossibleEncodingError(): self
    {
        $this->retry_by_possible_encoding_error = true;

        return $this;
    }

    /**
     * @return static
     *
     * @see Request::disableStrictSSL()
     */
    public function enableStrictSSL(): self
    {
        return $this->_strictSSL(true);
    }

    /**
     * @return static
     */
    public function expectsCsv(): self
    {
        return $this->withExpectedType(Mime::CSV);
    }

    /**
     * @return static
     */
    public function expectsForm(): self
    {
        return $this->withExpectedType(Mime::FORM);
    }

    /**
     * @return static
     */
    public function expectsHtml(): self
    {
        return $this->withExpectedType(Mime::HTML);
    }

    /**
     * @return static
     */
    public function expectsJavascript(): self
    {
        return $this->withExpectedType(Mime::JS);
    }

    /**
     * @return static
     */
    public function expectsJs(): self
    {
        return $this->withExpectedType(Mime::JS);
    }

    /**
     * @return static
     */
    public function expectsJson(): self
    {
        return $this->withExpectedType(Mime::JSON);
    }

    /**
     * @return static
     */
    public function expectsPlain(): self
    {
        return $this->withExpectedType(Mime::PLAIN);
    }

    /**
     * @return static
     */
    public function expectsText(): self
    {
        return $this->withExpectedType(Mime::PLAIN);
    }

    /**
     * @return static
     */
    public function expectsUpload(): self
    {
        return $this->withExpectedType(Mime::UPLOAD);
    }

    /**
     * @return static
     */
    public function expectsXhtml(): self
    {
        return $this->withExpectedType(Mime::XHTML);
    }

    /**
     * @return static
     */
    public function expectsXml(): self
    {
        return $this->withExpectedType(Mime::XML);
    }

    /**
     * @return static
     */
    public function expectsYaml(): self
    {
        return $this->withExpectedType(Mime::YAML);
    }

    /**
     * If the response is a 301 or 302 redirect, automatically
     * send off another request to that location
     *
     * Another host (also another port, or from https to http) gets no headers which could contain a secret, e.g.
     * "Authorization", "Cookie" or your own headers, and no body: a redirect which would send the body to another host
     * (e.g. 307) ends in a NetworkErrorException. If you trust all of these hosts, you can send everything to them via
     * "withCurlOption(\CURLOPT_UNRESTRICTED_AUTH, true)".
     *
     * @param bool $follow follow or not to follow or maximal number of redirects
     *
     * @return static
     */
    public function followRedirects(bool|int $follow = true): self
    {
        $new = clone $this;

        if ($follow === false) {
            $new->max_redirects = 0;
            $new->follow_redirects = false;

            return $new;
        }

        if ($follow === true) {
            $new->max_redirects = static::MAX_REDIRECTS_DEFAULT;
        } else {
            $new->max_redirects = \max(0, $follow);
        }

        $new->follow_redirects = true;

        return $new;
    }

    /**
     * HTTP Method Get
     *
     * @param string|UriInterface $uri
     * @param array<string|int, mixed>|null $params
     * @param string              $mime
     *
     * @return static
     */
    public static function get($uri, ?array $params = null, ?string $mime = null): self
    {
        if ($uri instanceof UriInterface) {
            $uri = (string) $uri;
        }

        $paramsString = '';
        if ($params !== null) {
            $paramsString = \http_build_query(
                $params,
                '',
                '&',
                \PHP_QUERY_RFC3986
            );
            if ($paramsString) {
                $paramsString = (\strpos($uri, '?') !== false ? '&' : '?') . $paramsString;
            }
        }

        /** @var static $request */
        $request = new static(Http::GET);
        $request = $request->withUriFromString($uri . $paramsString);

        return $request->withMimeType($mime);
    }

    /**
     * Gets the body of the message.
     *
     * @return StreamInterface returns the body as a stream
     */
    public function getBody(): StreamInterface
    {
        return Http::stream($this->payload);
    }

    /**
     * Retrieves a message header value by the given case-insensitive name.
     *
     * This method returns an array of all the header values of the given
     * case-insensitive header name.
     *
     * If the header does not appear in the message, this method MUST return an
     * empty array.
     *
     * @param string $name case-insensitive header field name
     *
     * @return string[] An array of string values as provided for the given
     *                  header. If the header does not appear in the message, this method MUST
     *                  return an empty array.
     */
    public function getHeader($name): array
    {
        if ($this->headers->offsetExists($name)) {
            /** @var mixed $value */
            $value = $this->headers->offsetGet($name);

            if (!\is_array($value)) {
                return [\trim((string) $value, " \t")];
            }

            foreach ($value as $keyInner => $valueInner) {
                $value[$keyInner] = \trim($valueInner, " \t");
            }

            return $value;
        }

        return [];
    }

    /**
     * Retrieves a comma-separated string of the values for a single header.
     *
     * This method returns all of the header values of the given
     * case-insensitive header name as a string concatenated together using
     * a comma.
     *
     * NOTE: Not all header values may be appropriately represented using
     * comma concatenation. For such headers, use getHeader() instead
     * and supply your own delimiter when concatenating.
     *
     * If the header does not appear in the message, this method MUST return
     * an empty string.
     *
     * @param string $name case-insensitive header field name
     *
     * @return string A string of values as provided for the given header
     *                concatenated together using a comma. If the header does not appear in
     *                the message, this method MUST return an empty string.
     */
    public function getHeaderLine($name): string
    {
        return \implode(', ', $this->getHeader($name));
    }

    /**
     * @return array<string, string[]>
     */
    public function getHeaders(): array
    {
        return $this->headers->toArray();
    }

    /**
     * Retrieves the HTTP method of the request.
     *
     * @return string returns the request method
     */
    public function getMethod(): string
    {
        return $this->method;
    }

    /**
     * Retrieves the HTTP protocol version as a string.
     *
     * The string MUST contain only the HTTP version number (e.g., "1.1", "1.0").
     *
     * @return string HTTP protocol version
     */
    public function getProtocolVersion(): string
    {
        return $this->protocol_version;
    }

    /**
     * Retrieves the message's request target.
     *
     * Retrieves the message's request-target either as it will appear (for
     * clients), as it appeared at request (for servers), or as it was
     * specified for the instance (see withRequestTarget()).
     *
     * In most cases, this will be the origin-form of the composed URI,
     * unless a value was provided to the concrete implementation (see
     * withRequestTarget() below).
     *
     * If no URI is available, and no request-target has been specifically
     * provided, this method MUST return the string "/".
     *
     * @return string
     */
    public function getRequestTarget(): string
    {
        if ($this->uri === null) {
            return '/';
        }

        $target = $this->uri->getPath();

        if (!$target) {
            $target = '/';
        }

        if ($this->uri->getQuery() !== '') {
            $target .= '?' . $this->uri->getQuery();
        }

        return $target;
    }

    /**
     * @return null|Uri|UriInterface
     */
    public function getUriOrNull(): ?UriInterface
    {
        return $this->uri;
    }

    /**
     * @return Uri|UriInterface
     */
    public function getUri(): UriInterface
    {
        if ($this->uri === null) {
            throw new RequestException($this, 'URI is not set.');
        }

        return $this->uri;
    }

    /**
     * Checks if a header exists by the given case-insensitive name.
     *
     * @param string $name case-insensitive header field name
     *
     * @return bool Returns true if any header names match the given header
     *              name using a case-insensitive string comparison. Returns false if
     *              no matching header name is found in the message.
     */
    public function hasHeader($name): bool
    {
        return $this->headers->offsetExists($name);
    }

    /**
     * Return an instance with the specified header appended with the given value.
     *
     * Existing values for the specified header will be maintained. The new
     * value(s) will be appended to the existing list. If the header did not
     * exist previously, it will be added.
     *
     * This method MUST be implemented in such a way as to retain the
     * immutability of the message, and MUST return an instance that has the
     * new header and/or value.
     *
     * @param string          $name  case-insensitive header field name to add
     * @param string|string[] $value header value(s)
     *
     * @throws \InvalidArgumentException for invalid header names or values
     *
     * @return static
     */
    public function withAddedHeader($name, $value): MessageInterface
    {
        /** @var mixed $headerName */
        $headerName = $name;
        if (!\is_string($headerName) || $headerName === '') {
            throw new \InvalidArgumentException('Header name must be an RFC 7230 compatible string.');
        }

        $new = clone $this;

        if (!\is_array($value)) {
            $value = [$value];
        }

        if ($new->headers->offsetExists($headerName)) {
            /** @var mixed $currentValues */
            $currentValues = $new->headers->offsetGet($headerName);
            if (!\is_array($currentValues)) {
                $currentValues = [$currentValues];
            }
            $new->headers->forceSet($headerName, \array_merge_recursive($currentValues, $value));
        } else {
            $new->headers->forceSet($headerName, $value);
        }

        return $new;
    }

    /**
     * Return an instance with the specified message body.
     *
     * The body MUST be a StreamInterface object.
     *
     * This method MUST be implemented in such a way as to retain the
     * immutability of the message, and MUST return a new instance that has the
     * new body stream.
     *
     * @param StreamInterface $body
     *
     * @throws \InvalidArgumentException when the body is not valid
     *
     * @return static
     */
    public function withBody(StreamInterface $body): MessageInterface
    {
        $stream = Http::stream($body);

        return (clone $this)->_setBody($stream, null);
    }

    /**
     * Return an instance with the provided value replacing the specified header.
     *
     * While header names are case-insensitive, the casing of the header will
     * be preserved by this function, and returned from getHeaders().
     *
     * This method MUST be implemented in such a way as to retain the
     * immutability of the message, and MUST return an instance that has the
     * new and/or updated header and value.
     *
     * @param string          $name  case-insensitive header field name
     * @param string|string[] $value header value(s)
     *
     * @throws \InvalidArgumentException for invalid header names or values
     *
     * @return static
     */
    public function withHeader($name, $value): self
    {
        $new = clone $this;

        if (!\is_array($value)) {
            $value = [$value];
        }

        $new->headers->forceSet($name, $value);

        return $new;
    }

    /**
     * Return an instance with the provided HTTP method.
     *
     * While HTTP method names are typically all uppercase characters, HTTP
     * method names are case-sensitive and thus implementations SHOULD NOT
     * modify the given string.
     *
     * This method MUST be implemented in such a way as to retain the
     * immutability of the message, and MUST return an instance that has the
     * changed request method.
     *
     * @param string $method
     *                       <p>\Httpful\Http::GET, \Httpful\Http::POST, ...</p>
     *
     * @throws \InvalidArgumentException for invalid HTTP methods
     *
     * @return static
     */
    public function withMethod($method): RequestInterface
    {
        $new = clone $this;

        $new->_setMethod($method);

        return $new;
    }

    /**
     * Return an instance with the specified HTTP protocol version.
     *
     * The version string MUST contain only the HTTP version number (e.g.,
     * "2, 1.1", "1.0").
     *
     * This method MUST be implemented in such a way as to retain the
     * immutability of the message, and MUST return an instance that has the
     * new protocol version.
     *
     * @param string $version
     *                        <p>Http::HTTP_*</p>
     *
     * @return static
     */
    public function withProtocolVersion($version): MessageInterface
    {
        $new = clone $this;

        // (string) 1.0 is "1" and (string) 2.0 is "2": accept the versions as numbers and with or without ".0"
        $version = (string) $version;
        $version = [
            '1'   => Http::HTTP_1_0,
            '2.0' => Http::HTTP_2_0,
            '3.0' => Http::HTTP_3,
        ][$version] ?? $version;

        $new->protocol_version = $version;
        $new->curl_http_version = null;

        switch ($version) {
            case Http::HTTP_1_0:
                $new->curl_http_version = \CURL_HTTP_VERSION_1_0;

                break;
            case Http::HTTP_1_1:
                $new->curl_http_version = \CURL_HTTP_VERSION_1_1;

                break;
            case Http::HTTP_2_0:
                $new->curl_http_version = \CURL_HTTP_VERSION_2_0;

                break;
            case Http::HTTP_3:
                $new->curl_http_version = 'CURL_HTTP_VERSION_3';

                break;
        }

        return $new;
    }

    /**
     * @return static
     */
    public function withHttp2Tls(): self
    {
        return $this->_withCurlHttpVersion(Http::HTTP_2_0, 'CURL_HTTP_VERSION_2TLS');
    }

    /**
     * @return static
     */
    public function withHttp2PriorKnowledge(): self
    {
        return $this->_withCurlHttpVersion(Http::HTTP_2_0, 'CURL_HTTP_VERSION_2_PRIOR_KNOWLEDGE');
    }

    /**
     * @return static
     *
     * @see Request::withHttp2PriorKnowledge()
     */
    public function useHttp2PriorKnowledge(): self
    {
        return $this->withHttp2PriorKnowledge();
    }

    /**
     * @return static
     */
    public function withHttp3(): self
    {
        return $this->_withCurlHttpVersion(Http::HTTP_3, 'CURL_HTTP_VERSION_3');
    }

    /**
     * @return static
     *
     * @see Request::withHttp3()
     */
    public function useHttp3(): self
    {
        return $this->withHttp3();
    }

    /**
     * @return static
     */
    public function withHttp3Only(): self
    {
        return $this->_withCurlHttpVersion(Http::HTTP_3, 'CURL_HTTP_VERSION_3ONLY');
    }

    /**
     * @return static
     *
     * @see Request::withHttp3Only()
     */
    public function useHttp3Only(): self
    {
        return $this->withHttp3Only();
    }

    /**
     * Return an instance with the specific request-target.
     *
     * If the request needs a non-origin-form request-target — e.g., for
     * specifying an absolute-form, authority-form, or asterisk-form —
     * this method may be used to create an instance with the specified
     * request-target, verbatim.
     *
     * This method MUST be implemented in such a way as to retain the
     * immutability of the message, and MUST return an instance that has the
     * changed request target.
     *
     * @see http://tools.ietf.org/html/rfc7230#section-5.3 (for the various
     *     request-target forms allowed in request messages)
     *
     * @param mixed $requestTarget
     *
     * @return static
     */
    public function withRequestTarget($requestTarget): RequestInterface
    {
        if (\preg_match('#\\s#', $requestTarget)) {
            throw new \InvalidArgumentException('Invalid request target provided; cannot contain whitespace');
        }

        $new = clone $this;

        if ($new->uri !== null) {
            $new->_withUri($new->uri->withPath($requestTarget));
        }

        return $new;
    }

    /**
     * Returns an instance with the provided URI.
     *
     * This method MUST update the Host header of the returned request by
     * default if the URI contains a host component. If the URI does not
     * contain a host component, any pre-existing Host header MUST be carried
     * over to the returned request.
     *
     * You can opt-in to preserving the original state of the Host header by
     * setting `$preserveHost` to `true`. When `$preserveHost` is set to
     * `true`, this method interacts with the Host header in the following ways:
     *
     * - If the Host header is missing or empty, and the new URI contains
     *   a host component, this method MUST update the Host header in the returned
     *   request.
     * - If the Host header is missing or empty, and the new URI does not contain a
     *   host component, this method MUST NOT update the Host header in the returned
     *   request.
     * - If a Host header is present and non-empty, this method MUST NOT update
     *   the Host header in the returned request.
     *
     * This method MUST be implemented in such a way as to retain the
     * immutability of the message, and MUST return an instance that has the
     * new UriInterface instance.
     *
     * @see http://tools.ietf.org/html/rfc3986#section-4.3
     *
     * @param UriInterface $uri          new request URI to use
     * @param bool         $preserveHost preserve the original state of the Host header
     *
     * @return static
     */
    public function withUri(UriInterface $uri, $preserveHost = false): RequestInterface
    {
        return (clone $this)->_withUri($uri, $preserveHost);
    }

    /**
     * Return an instance without the specified header.
     *
     * Header resolution MUST be done without case-sensitivity.
     *
     * This method MUST be implemented in such a way as to retain the
     * immutability of the message, and MUST return an instance that removes
     * the named header.
     *
     * @param string $name case-insensitive header field name to remove
     *
     * @return static
     */
    public function withoutHeader($name): self
    {
        $new = clone $this;

        $new->headers->forceUnset($name);

        return $new;
    }

    /**
     * @return string
     */
    public function getContentType(): string
    {
        return $this->content_type;
    }

    /**
     * @return callable|LoggerInterface|null
     */
    public function getErrorHandler()
    {
        return $this->error_handler;
    }

    /**
     * @return string
     */
    public function getExpectedType(): string
    {
        return $this->expected_type;
    }

    /**
     * @return string
     */
    public function getHttpMethod(): string
    {
        return $this->method;
    }

    /**
     * @return \ArrayObject<string, mixed>
     */
    public function getIterator(): \ArrayObject
    {
        // init
        /** @var \ArrayObject<string, mixed> $elements */
        $elements = new \ArrayObject();

        foreach (\get_object_vars($this) as $f => $v) {
            $elements[$f] = $v;
        }

        return $elements;
    }

    /**
     * @return callable|null
     */
    public function getParseCallback()
    {
        return $this->parse_callback;
    }

    /**
     * @return array<int|string, \CURLFile|string>
     */
    public function getPayload(): array
    {
        return \is_string($this->payload) ? [$this->payload] : $this->payload;
    }

    /**
     * @return string
     */
    public function getRawHeaders(): string
    {
        return $this->raw_headers;
    }

    /**
     * @return callable[]
     */
    public function getSendCallback(): array
    {
        return $this->send_callbacks;
    }

    /**
     * @return int
     */
    public function getSerializePayloadMethod(): int
    {
        return $this->serialize_payload_method;
    }

    /**
     * @return mixed|null
     */
    public function getSerializedPayload()
    {
        return $this->serialized_payload;
    }

    /**
     * @return string
     */
    public function getUriString(): string
    {
        return (string) $this->uri;
    }

    /**
     * Is this request setup for basic auth?
     *
     * @return bool
     */
    public function hasBasicAuth(): bool
    {
        // An empty password is allowed, and some APIs expect the token as password without a username.
        return (string) $this->username !== '' || (string) $this->password !== '';
    }

    /**
     * @return bool has the internal curl (non-multi) request been initialized?
     */
    public function hasBeenInitialized(): bool
    {
        if (!$this->curl) {
            return false;
        }

        return $this->curl->getCurl() !== false;
    }

    /**
     * @return bool has the internal curl (multi) request been initialized?
     */
    public function hasBeenInitializedMulti(): bool
    {
        if (!$this->curlMulti) {
            return false;
        }

        return $this->curlMulti->getMultiCurl() !== null;
    }

    /**
     * @return bool is this request setup for client side cert?
     */
    public function hasClientSideCert(): bool
    {
        return $this->ssl_cert && $this->ssl_key;
    }

    /**
     * @return bool does the request have a connection timeout?
     */
    public function hasConnectionTimeout(): bool
    {
        return isset($this->connection_timeout);
    }

    /**
     * Is this request setup for digest auth?
     *
     * @return bool
     */
    public function hasDigestAuth(): bool
    {
        return $this->password
               &&
               $this->username
               &&
               $this->additional_curl_opts[\CURLOPT_HTTPAUTH] === \CURLAUTH_DIGEST;
    }

    /**
     * @return bool
     */
    public function hasParseCallback(): bool
    {
        return $this->parse_callback !== null;
    }

    /**
     * @return bool is this request setup for using proxy?
     */
    public function hasProxy(): bool
    {
        /**
         *  We must be aware that proxy variables could come from environment also.
         *  In curl extension, http proxy can be specified not only via CURLOPT_PROXY option,
         *  but also by environment variable called http_proxy.
         */
        return (
            isset($this->additional_curl_opts[\CURLOPT_PROXY])
            && \is_string($this->additional_curl_opts[\CURLOPT_PROXY])
        ) || \getenv('http_proxy');
    }

    /**
     * @return bool does the request have a timeout?
     */
    public function hasTimeout(): bool
    {
        return isset($this->timeout);
    }

    /**
     * HTTP Method Head
     *
     * @param string|UriInterface $uri
     *
     * @return static
     */
    public static function head($uri): self
    {
        if ($uri instanceof UriInterface) {
            $uri = (string) $uri;
        }

        /** @var static $request */
        $request = new static(Http::HEAD);
        $request = $request->withUriFromString($uri);

        return $request->withMimeType(Mime::PLAIN);
    }

    /**
     * @see Request::close()
     *
     * @return void
     */
    public function initializeMulti()
    {
        if (!$this->curlMulti || $this->hasBeenInitializedMulti()) {
            $this->curlMulti = new MultiCurl();
        }
    }

    /**
     * @see Request::close()
     *
     * @return void
     */
    public function initialize()
    {
        if (!$this->curl || !$this->hasBeenInitialized()) {
            $this->curl = new Curl();
        }
    }

    /**
     * @return bool
     */
    public function isAutoParse(): bool
    {
        return $this->auto_parse;
    }

    /**
     * @return bool
     */
    public function isJson(): bool
    {
        return $this->content_type === Mime::JSON;
    }

    /**
     * @return bool
     */
    public function isStrictSSL(): bool
    {
        return $this->strict_ssl;
    }

    /**
     * @return bool
     */
    public function isUpload(): bool
    {
        return $this->content_type === Mime::UPLOAD;
    }

    /**
     * @return static
     *
     * @see Request::serializePayloadMode()
     */
    public function neverSerializePayload(): self
    {
        return $this->serializePayloadMode(static::SERIALIZE_PAYLOAD_NEVER);
    }

    /**
     * @return static
     *
     * @see Request::serializePayloadMode()
     */
    public function alwaysSerializePayload(): self
    {
        return $this->serializePayloadMode(static::SERIALIZE_PAYLOAD_ALWAYS);
    }

    /**
     * HTTP Method Options
     *
     * @param string|UriInterface $uri
     *
     * @return static
     */
    public static function options($uri): self
    {
        if ($uri instanceof UriInterface) {
            $uri = (string) $uri;
        }

        /** @var static $request */
        $request = new static(Http::OPTIONS);

        return $request->withUriFromString($uri);
    }

    /**
     * HTTP Method Patch
     *
     * @param string|UriInterface $uri
     * @param mixed               $payload data to send in body of request
     * @param string              $mime    MIME to use for Content-Type
     *
     * @return static
     */
    public static function patch($uri, $payload = null, ?string $mime = null): self
    {
        if ($uri instanceof UriInterface) {
            $uri = (string) $uri;
        }

        /** @var static $request */
        $request = new static(Http::PATCH);
        $request = $request->withUriFromString($uri);

        return $request->_setBody($payload, null, $mime);
    }

    /**
     * HTTP Method Query (RFC 10008)
     *
     * QUERY carries the query itself in the request body, but is safe and
     * idempotent. RFC 10008 requires the server to reject the request when the
     * Content-Type is missing or inconsistent with the content, so callers
     * should pass the MIME type that describes $payload.
     *
     * @param string|UriInterface $uri
     * @param mixed               $payload data to send in body of request
     * @param string              $mime    MIME to use for Content-Type
     *
     * @return static
     */
    public static function query($uri, $payload = null, ?string $mime = null): self
    {
        if ($uri instanceof UriInterface) {
            $uri = (string) $uri;
        }

        /** @var static $request */
        $request = new static(Http::QUERY);
        $request = $request->withUriFromString($uri);

        return $request->_setBody($payload, null, $mime);
    }

    /**
     * HTTP Method Post
     *
     * @param string|UriInterface $uri
     * @param mixed               $payload data to send in body of request
     * @param string              $mime    MIME to use for Content-Type
     *
     * @return static
     */
    public static function post($uri, $payload = null, ?string $mime = null): self
    {
        if ($uri instanceof UriInterface) {
            $uri = (string) $uri;
        }

        /** @var static $request */
        $request = new static(Http::POST);
        $request = $request->withUriFromString($uri);

        return $request->_setBody($payload, null, $mime);
    }

    /**
     * HTTP Method Put
     *
     * @param string|UriInterface $uri
     * @param mixed               $payload data to send in body of request
     * @param string              $mime    MIME to use for Content-Type
     *
     * @return static
     */
    public static function put($uri, $payload = null, ?string $mime = null): self
    {
        if ($uri instanceof UriInterface) {
            $uri = (string) $uri;
        }

        /** @var static $request */
        $request = new static(Http::PUT);
        $request = $request->withUriFromString($uri);

        return $request->_setBody($payload, null, $mime);
    }

    /**
     * Register a callback that will be used to serialize the payload
     * for a particular mime type.  When using "*" for the mime
     * type, it will use that parser for all responses regardless of the mime
     * type.  If a custom '*' and 'application/json' exist, the custom
     * 'application/json' would take precedence over the '*' callback.
     *
     * @param string   $mime     mime type we're registering
     * @param callable $callback takes one argument, $payload,
     *                           which is the payload that we'll be
     *
     * @return static
     */
    public function registerPayloadSerializer($mime, callable $callback): self
    {
        $new = clone $this;

        $new->payload_serializers[Mime::getFullMime($mime)] = $callback;

        return $new;
    }

    /**
     * @return void
     */
    public function reset()
    {
        $this->headers = new Headers();

        $this->close();
        $this->initialize();
    }

    /**
     * Actually send off the request, and parse the response.
     *
     * @param callable|null $onSuccessCallback
     * @param callable|null $onCompleteCallback
     * @param callable|null $onBeforeSendCallback
     * @param callable|null $onErrorCallback
     *
     * @throws NetworkErrorException when unable to parse or communicate w server
     *
     * @return MultiCurl
     */
    public function initMulti(
        $onSuccessCallback = null,
        $onCompleteCallback = null,
        $onBeforeSendCallback = null,
        $onErrorCallback = null
    ) {
        $this->initializeMulti();
        \assert($this->curlMulti instanceof MultiCurl);

        if ($onSuccessCallback !== null) {
            $this->curlMulti->success(
                static function (Curl $instance) use ($onSuccessCallback) {
                    if ($instance->request instanceof self) {
                        $response = $instance->request->_buildResponse($instance->rawResponse, $instance);
                    } else {
                        $response = $instance->rawResponse;
                    }

                    $onSuccessCallback(
                        $response,
                        $instance->request,
                        $instance
                    );
                }
            );
        }

        if ($onCompleteCallback !== null) {
            $this->curlMulti->complete(
                static function (Curl $instance) use ($onCompleteCallback) {
                    if ($instance->request instanceof self) {
                        $response = $instance->request->_buildResponse($instance->rawResponse, $instance);
                    } else {
                        $response = $instance->rawResponse;
                    }

                    $onCompleteCallback(
                        $response,
                        $instance->request,
                        $instance
                    );
                }
            );
        }

        if ($onBeforeSendCallback !== null) {
            $this->curlMulti->beforeSend(
                static function (Curl $instance) use ($onBeforeSendCallback) {
                    if ($instance->request instanceof self) {
                        $response = $instance->request->_buildResponse($instance->rawResponse, $instance);
                    } else {
                        $response = $instance->rawResponse;
                    }

                    $onBeforeSendCallback(
                        $response,
                        $instance->request,
                        $instance
                    );
                }
            );
        }

        if ($onErrorCallback !== null) {
            $this->curlMulti->error(
                static function (Curl $instance) use ($onErrorCallback) {
                    if ($instance->request instanceof self) {
                        $response = $instance->request->_buildResponse($instance->rawResponse, $instance);
                    } else {
                        $response = $instance->rawResponse;
                    }

                    $onErrorCallback(
                        $response,
                        $instance->request,
                        $instance
                    );
                }
            );
        }

        return $this->curlMulti;
    }

    /**
     * Actually send off the request, and parse the response.
     *
     * @throws NetworkErrorException when unable to parse or communicate w server
     *
     * @return Response
     */
    public function send(): Response
    {
        $this->_curlPrep();
        $curl = $this->curl;
        if ($curl === null) {
            throw new NetworkErrorException('Unable to initialize cURL.');
        }

        $result = $curl->exec();

        if (
            $result === false
            &&
            $this->retry_by_possible_encoding_error
        ) {
            // Possibly a gzip issue makes curl unhappy.
            if (
                \in_array($curl->errorCode, [\CURLE_WRITE_ERROR, \CURLE_BAD_CONTENT_ENCODING], true)
            ) {
                // Docs say 'identity,' but 'none' seems to work (sometimes?).
                $curl->setOpt(\CURLOPT_ENCODING, 'none');
                // cURL has closed the file of a download, and with it the limit is gone
                $this->_prepareResponseBody($curl);

                $result = $curl->exec();

                if ($result === false) {
                    if (
                        \in_array($curl->errorCode, [\CURLE_WRITE_ERROR, \CURLE_BAD_CONTENT_ENCODING], true)
                    ) {
                        $curl->setOpt(\CURLOPT_ENCODING, 'identity');
                        $this->_prepareResponseBody($curl);

                        $result = $curl->exec();
                    }
                }
            }
        }

        if (!$this->keep_alive) {
            $this->close();
        }

        return $this->_buildResponse($result);
    }

    /**
     * @return static
     */
    public function sendsCsv(): self
    {
        return $this->withContentType(Mime::CSV);
    }

    /**
     * @return static
     */
    public function sendsForm(): self
    {
        return $this->withContentType(Mime::FORM);
    }

    /**
     * @return static
     */
    public function sendsHtml(): self
    {
        return $this->withContentType(Mime::HTML);
    }

    /**
     * @return static
     */
    public function sendsJavascript(): self
    {
        return $this->withContentType(Mime::JS);
    }

    /**
     * @return static
     */
    public function sendsJs(): self
    {
        return $this->withContentType(Mime::JS);
    }

    /**
     * @return static
     */
    public function sendsJson(): self
    {
        return $this->withContentType(Mime::JSON);
    }

    /**
     * @return static
     */
    public function sendsPlain(): self
    {
        return $this->withContentType(Mime::PLAIN);
    }

    /**
     * @return static
     */
    public function sendsText(): self
    {
        return $this->withContentType(Mime::PLAIN);
    }

    /**
     * @return static
     */
    public function sendsUpload(): self
    {
        return $this->withContentType(Mime::UPLOAD);
    }

    /**
     * @return static
     */
    public function sendsXhtml(): self
    {
        return $this->withContentType(Mime::XHTML);
    }

    /**
     * @return static
     */
    public function sendsXml(): self
    {
        return $this->withContentType(Mime::XML);
    }

    /**
     * Determine how/if we use the built in serialization by
     * setting the serialize_payload_method
     * The default (SERIALIZE_PAYLOAD_SMART) is...
     *  - if payload is not a scalar (object/array)
     *    use the appropriate serialize method according to
     *    the Content-Type of this request.
     *  - if the payload IS a scalar (int, float, string, bool)
     *    than just return it as is.
     * When this option is set SERIALIZE_PAYLOAD_ALWAYS,
     * it will always use the appropriate
     * serialize option regardless of whether payload is scalar or not
     * When this option is set SERIALIZE_PAYLOAD_NEVER,
     * it will never use any of the serialization methods.
     * Really the only use for this is if you want the serialize methods
     * to handle strings or not (e.g. Blah is not valid JSON, but "Blah"
     * is).  Forcing the serialization helps prevent that kind of error from
     * happening.
     *
     * @param int $mode Request::SERIALIZE_PAYLOAD_*
     *
     * @return static
     */
    public function serializePayloadMode(int $mode): self
    {
        $new = clone $this;

        $new->serialize_payload_method = $mode;

        return $new;
    }

    /**
     * This method is the default behavior
     *
     * @return static
     *
     * @see Request::serializePayloadMode()
     */
    public function smartSerializePayload(): self
    {
        return $this->serializePayloadMode(static::SERIALIZE_PAYLOAD_SMART);
    }

    /**
     * Specify a HTTP timeout
     *
     * @param float|int $timeout seconds to timeout the HTTP call
     *
     * @return static
     */
    public function withTimeout($timeout): self
    {
        if (!\preg_match('/^\d+(\.\d+)?/', (string) $timeout)) {
            throw new \InvalidArgumentException(
                'Invalid timeout provided: ' . \var_export($timeout, true)
            );
        }

        $new = clone $this;

        $new->timeout = $timeout;

        return $new;
    }

    /**
     * Abort the request with a "NetworkErrorException" if the response body has more bytes.
     *
     * Without it, there is no limit: the server decides how much memory the response needs, and a small response with gzip
     * can become about 1000 times larger. The limit is for the decoded body, also of a download.
     *
     * INFO: with "CURLOPT_HEADER", the headers of the response count, too.
     *
     * @param int|null $bytes <p>null === no limit</p>
     *
     * @return static
     */
    public function withMaxResponseSize(?int $bytes): self
    {
        if ($bytes !== null && $bytes < 0) {
            throw new \InvalidArgumentException('Invalid maximum response size provided: ' . $bytes);
        }

        $new = clone $this;
        $new->max_response_size = $bytes;

        return $new;
    }

    /**
     * @param int|string $maximum_number_of_retries
     *
     * @return static
     */
    public function withRetry($maximum_number_of_retries): self
    {
        if (!\preg_match('/^\d+$/', (string) $maximum_number_of_retries)) {
            throw new \InvalidArgumentException(
                'Invalid retry count provided: ' . \var_export($maximum_number_of_retries, true)
            );
        }

        $new = clone $this;
        $new->retry = (int) $maximum_number_of_retries;

        return $new;
    }

    /**
     * @param int|string $maximum_number_of_retries
     *
     * @return static
     *
     * @see Request::withRetry()
     */
    public function retry($maximum_number_of_retries): self
    {
        return $this->withRetry($maximum_number_of_retries);
    }

    /**
     * @param float|int $delay seconds between retry attempts
     *
     * @return static
     */
    public function withRetryDelay($delay): self
    {
        $new = clone $this;
        $new->retry_delay = $this->_normalizeDurationValue($delay, 'retry delay');

        return $new;
    }

    /**
     * @param float|int $delay
     *
     * @return static
     *
     * @see Request::withRetryDelay()
     */
    public function retryAfter($delay): self
    {
        return $this->withRetryDelay($delay);
    }

    /**
     * @param float|int $max_time overall retry budget in seconds
     *
     * @return static
     */
    public function withRetryMaxTime($max_time): self
    {
        $new = clone $this;
        $new->retry_max_time = $this->_normalizeDurationValue($max_time, 'retry max time');

        return $new;
    }

    /**
     * @param float|int $max_time
     *
     * @return static
     *
     * @see Request::withRetryMaxTime()
     */
    public function retryForAtMost($max_time): self
    {
        return $this->withRetryMaxTime($max_time);
    }

    /**
     * @return static
     */
    public function withRetryAllErrors(bool $retry_all_errors = true): self
    {
        $new = clone $this;
        $new->retry_all_errors = $retry_all_errors;

        return $new;
    }

    /**
     * @return static
     *
     * @see Request::withRetryAllErrors()
     */
    public function retryOnAllErrors(): self
    {
        return $this->withRetryAllErrors(true);
    }

    /**
     * @return static
     *
     * @see Request::withRetryAllErrors()
     */
    public function doNotRetryOnAllErrors(): self
    {
        return $this->withRetryAllErrors(false);
    }

    /**
     * @return static
     */
    public function withRetryConnectionRefused(bool $retry_connection_refused = true): self
    {
        $new = clone $this;
        $new->retry_connection_refused = $retry_connection_refused;

        return $new;
    }

    /**
     * @return static
     *
     * @see Request::withRetryConnectionRefused()
     */
    public function retryOnConnectionRefused(): self
    {
        return $this->withRetryConnectionRefused(true);
    }

    /**
     * @return static
     *
     * @see Request::withRetryConnectionRefused()
     */
    public function doNotRetryOnConnectionRefused(): self
    {
        return $this->withRetryConnectionRefused(false);
    }

    /**
     * Shortcut for useProxy to configure SOCKS 4 proxy
     *
     * @param string   $proxy_host    Hostname or address of the proxy
     * @param int      $proxy_port    Port of the proxy. Default 80
     * @param int|null $auth_type     Authentication type or null. Accepted values are CURLAUTH_BASIC, CURLAUTH_NTLM.
     *                                Default null, no authentication
     * @param string   $auth_username Authentication username. Default null
     * @param string   $auth_password Authentication password. Default null
     *
     * @return static
     *
     * @see Request::withProxy
     */
    public function useSocks4Proxy(
        $proxy_host,
        $proxy_port = 80,
        $auth_type = null,
        $auth_username = null,
        $auth_password = null
    ): self {
        return $this->withProxy(
            $proxy_host,
            $proxy_port,
            $auth_type,
            $auth_username,
            $auth_password,
            Proxy::SOCKS4
        );
    }

    /**
     * Shortcut for useProxy to configure SOCKS 5 proxy
     *
     * @param string      $proxy_host
     * @param int         $proxy_port
     * @param int|null    $auth_type
     * @param string|null $auth_username
     * @param string|null $auth_password
     *
     * @return static
     *
     * @see Request::withProxy
     */
    public function useSocks5Proxy(
        $proxy_host,
        $proxy_port = 80,
        $auth_type = null,
        $auth_username = null,
        $auth_password = null
    ): self {
        return $this->withProxy(
            $proxy_host,
            $proxy_port,
            $auth_type,
            $auth_username,
            $auth_password,
            Proxy::SOCKS5
        );
    }

    /**
     * @param string $name
     * @param string $value
     *
     * @throws \InvalidArgumentException if the name or the value would change the other cookies
     *
     * @return static
     */
    public function withAddedCookie(string $name, string $value): self
    {
        return $this->withAddedHeader('Cookie', self::_cookiePair($name, $value));
    }

    /**
     * @param array<string,string> $files
     *
     * @return static
     */
    public function withAttachment($files): self
    {
        $new = clone $this;

        $fInfo = \finfo_open(\FILEINFO_MIME_TYPE);
        if ($fInfo === false) {
            /** @noinspection ForgottenDebugOutputInspection */
            \error_log('finfo_open() did not work');

            return $new;
        }

        foreach ($files as $key => $file) {
            $mimeType = \finfo_file($fInfo, $file);
            if ($mimeType !== false) {
                if (\is_string($new->payload)) {
                    $new->payload = []; // reset
                }
                $new->payload[$key] = \curl_file_create($file, $mimeType, \basename($file));
            }
        }

        \finfo_close($fInfo);

        return $new->_withContentType(Mime::UPLOAD);
    }

    /**
     * User Basic Auth.
     *
     * Only use when over SSL/TSL/HTTPS.
     *
     * @param string $username
     * @param string $password
     *
     * @return static
     */
    public function withBasicAuth($username, $password): self
    {
        $new = clone $this;
        $new->username = $username;
        $new->password = $password;

        return $new;
    }

    /**
     * @param string $username
     * @param string $password
     *
     * @return static
     *
     * @see Request::withBasicAuth()
     */
    public function authenticateWithBasicAuth($username, $password): self
    {
        return $this->withBasicAuth($username, $password);
    }

    /**
     * @param string $token
     *
     * @return static
     */
    public function withBearerToken(string $token): self
    {
        return $this->withHeader('Authorization', 'Bearer ' . $token);
    }

    /**
     * @param string $token
     *
     * @return static
     *
     * @see Request::withBearerToken()
     */
    public function authenticateWithBearerToken(string $token): self
    {
        return $this->withBearerToken($token);
    }

    /**
     * @param array<string|int, mixed> $body
     *
     * @return static
     */
    public function withBodyFromArray(array $body)
    {
        return $this->_setBody($body, null);
    }

    /**
     * @param string $body
     *
     * @return static
     */
    public function withBodyFromString(string $body)
    {
        $stream = Http::stream($body);

        return $this->_setBody($stream->getContents(), null);
    }

    /**
     * Specify a HTTP connection timeout
     *
     * @param float|int $connection_timeout seconds to timeout the HTTP connection
     *
     * @throws \InvalidArgumentException
     *
     * @return static
     */
    public function withConnectionTimeoutInSeconds($connection_timeout): self
    {
        if (!\preg_match('/^\d+(\.\d+)?/', (string) $connection_timeout)) {
            throw new \InvalidArgumentException(
                'Invalid connection timeout provided: ' . \var_export($connection_timeout, true)
            );
        }

        $new = clone $this;

        $new->connection_timeout = $connection_timeout;

        return $new;
    }

    /**
     * @param string $ca_bundle_path
     *
     * @return static
     */
    public function withCaBundle(string $ca_bundle_path): self
    {
        return $this->_withNamedCurlOption('CURLOPT_CAINFO', $ca_bundle_path);
    }

    /**
     * @param string $ca_bundle_path
     *
     * @return static
     *
     * @see Request::withCaBundle()
     */
    public function useCaBundle(string $ca_bundle_path): self
    {
        return $this->withCaBundle($ca_bundle_path);
    }

    /**
     * @param string $ca_path
     *
     * @return static
     */
    public function withCaPath(string $ca_path): self
    {
        return $this->_withNamedCurlOption('CURLOPT_CAPATH', $ca_path);
    }

    /**
     * @param string $ca_path
     *
     * @return static
     *
     * @see Request::withCaPath()
     */
    public function useCaPath(string $ca_path): self
    {
        return $this->withCaPath($ca_path);
    }

    /**
     * @param int|string $minimum_version
     * @param int|string $maximum_version
     *
     * @return static
     */
    public function withTlsVersion($minimum_version, $maximum_version = null): self
    {
        [$minimum_option, $minimum_rank] = $this->_normalizeTlsVersionOption($minimum_version, false);
        $ssl_version = $minimum_option;

        if ($maximum_version !== null) {
            [$maximum_option, $maximum_rank] = $this->_normalizeTlsVersionOption($maximum_version, true);

            if (
                $minimum_rank !== null
                &&
                $maximum_rank !== null
                &&
                $minimum_rank > $maximum_rank
            ) {
                throw new \InvalidArgumentException('The minimum TLS version cannot be greater than the maximum TLS version.');
            }

            $ssl_version |= $maximum_option;
        }

        return $this->_withNamedCurlOption('CURLOPT_SSLVERSION', $ssl_version);
    }

    /**
     * @param int|string $minimum_version
     * @param int|string $maximum_version
     *
     * @return static
     *
     * @see Request::withTlsVersion()
     */
    public function useTlsVersion($minimum_version, $maximum_version = null): self
    {
        return $this->withTlsVersion($minimum_version, $maximum_version);
    }

    /**
     * @param string $pinned_public_key
     *
     * @return static
     */
    public function withPinnedPublicKey(string $pinned_public_key): self
    {
        return $this->_withNamedCurlOption('CURLOPT_PINNEDPUBLICKEY', $pinned_public_key);
    }

    /**
     * @param string $pinned_public_key
     *
     * @return static
     *
     * @see Request::withPinnedPublicKey()
     */
    public function pinPublicKey(string $pinned_public_key): self
    {
        return $this->withPinnedPublicKey($pinned_public_key);
    }

    /**
     * @param string $cache_control
     *                              <p>e.g. 'no-cache', 'public', ...</p>
     *
     * @return static
     */
    public function withCacheControl(string $cache_control): self
    {
        $new = clone $this;

        if (empty($cache_control)) {
            return $new;
        }

        $new->cache_control = self::_headerValue($cache_control);

        return $new;
    }

    /**
     * @param string $charset
     *                        <p>e.g. "UTF-8"</p>
     *
     * @return static
     */
    public function withContentCharset(string $charset): self
    {
        $new = clone $this;

        if (empty($charset)) {
            return $new;
        }

        $new->content_charset = UTF8::normalize_encoding(self::_headerValue($charset));

        return $new;
    }

    /**
     * @param int $port
     *
     * @return static
     */
    public function withPort(int $port): self
    {
        $new = clone $this;

        $new->port = $port;
        if ($new->uri) {
            $new->uri = $new->uri->withPort($port);
            $new->_updateHostFromUri();
        }

        return $new;
    }

    /**
     * @param string $encoding
     *
     * @return static
     */
    public function withContentEncoding(string $encoding): self
    {
        $new = clone $this;

        $new->content_encoding = self::_headerValue($encoding);

        return $new;
    }

    /**
     * @param string|null $mime     use a constant from Mime::*
     * @param string|null $fallback use a constant from Mime::*
     *
     * @return static
     */
    public function withContentType($mime, ?string $fallback = null): self
    {
        return (clone $this)->_withContentType($mime, $fallback);
    }

    /**
     * @return static
     */
    public function withContentTypeCsv(): self
    {
        $new = clone $this;
        $new->content_type = Mime::getFullMime(Mime::CSV);

        return $new;
    }

    /**
     * @return static
     */
    public function withContentTypeForm(): self
    {
        $new = clone $this;
        $new->content_type = Mime::getFullMime(Mime::FORM);

        return $new;
    }

    /**
     * @return static
     */
    public function withContentTypeHtml(): self
    {
        $new = clone $this;
        $new->content_type = Mime::getFullMime(Mime::HTML);

        return $new;
    }

    /**
     * @return static
     */
    public function withContentTypeJson(): self
    {
        $new = clone $this;
        $new->content_type = Mime::getFullMime(Mime::JSON);

        return $new;
    }

    /**
     * @return static
     */
    public function withContentTypePlain(): self
    {
        $new = clone $this;
        $new->content_type = Mime::getFullMime(Mime::PLAIN);

        return $new;
    }

    /**
     * @return static
     */
    public function withContentTypeXml(): self
    {
        $new = clone $this;
        $new->content_type = Mime::getFullMime(Mime::XML);

        return $new;
    }

    /**
     * @return static
     */
    public function withContentTypeYaml(): self
    {
        return $this->withContentType(Mime::YAML);
    }

    /**
     * @param string $name
     * @param string $value
     *
     * @throws \InvalidArgumentException if the name or the value would change the other cookies
     *
     * @return static
     */
    public function withCookie(string $name, string $value): self
    {
        return $this->withHeader('Cookie', self::_cookiePair($name, $value));
    }

    /**
     * @param string $cookie_file
     *
     * @return static
     */
    public function withCookieFile(string $cookie_file): self
    {
        return $this->_withNamedCurlOption('CURLOPT_COOKIEFILE', $cookie_file);
    }

    /**
     * @param string $cookie_file
     *
     * @return static
     *
     * @see Request::withCookieFile()
     */
    public function useCookieFile(string $cookie_file): self
    {
        return $this->withCookieFile($cookie_file);
    }

    /**
     * @param string $cookie_jar
     *
     * @return static
     */
    public function withCookieJar(string $cookie_jar): self
    {
        return $this->_withNamedCurlOption('CURLOPT_COOKIEJAR', $cookie_jar);
    }

    /**
     * @param string $cookie_jar
     *
     * @return static
     *
     * @see Request::withCookieJar()
     */
    public function useCookieJar(string $cookie_jar): self
    {
        return $this->withCookieJar($cookie_jar);
    }

    /**
     * Semi-reluctantly added this as a way to add in curl opts
     * that are not otherwise accessible from the rest of the API.
     *
     * @param int   $curl_opt
     * @param mixed $curl_opt_val
     *
     * @return static
     */
    public function withCurlOption($curl_opt, $curl_opt_val): self
    {
        $new = clone $this;

        $new->_withCurlOptionValue($curl_opt, $curl_opt_val);

        return $new;
    }

    /**
     * @param string $filename
     *
     * @return static
     */
    public function withAltSvcCache(string $filename = '', bool $read_only = false): self
    {
        $new = $this->_withNamedCurlOption('CURLOPT_ALTSVC', $filename);

        return $new->_withNamedCurlOption(
            'CURLOPT_ALTSVC_CTRL',
            $this->_buildAltSvcControlValue($read_only)
        );
    }

    /**
     * @return static
     *
     * @see Request::withAltSvcCache()
     */
    public function useAltSvcCache(string $filename = '', bool $read_only = false): self
    {
        return $this->withAltSvcCache($filename, $read_only);
    }

    /**
     * @param string|null $filename
     *
     * @return static
     */
    public function withHstsCache($filename = null, bool $read_only = false): self
    {
        $new = $this->_withNamedCurlOption('CURLOPT_HSTS', $filename);

        return $new->_withNamedCurlOption(
            'CURLOPT_HSTS_CTRL',
            $this->_buildHstsControlValue($read_only)
        );
    }

    /**
     * @param string|null $filename
     *
     * @return static
     *
     * @see Request::withHstsCache()
     */
    public function useHstsCache($filename = null, bool $read_only = false): self
    {
        return $this->withHstsCache($filename, $read_only);
    }

    /**
     * User Digest Auth.
     *
     * @param string $username
     * @param string $password
     *
     * @return static
     */
    public function withDigestAuth($username, $password): self
    {
        $new = clone $this;

        $new = $new->withCurlOption(\CURLOPT_HTTPAUTH, \CURLAUTH_DIGEST);

        return $new->withBasicAuth($username, $password);
    }

    /**
     * Callback called to handle HTTP errors. When nothing is set, defaults
     * to logging via `error_log`.
     *
     * @param callable|LoggerInterface|null $error_handler
     *
     * @return static
     */
    public function withErrorHandler($error_handler): self
    {
        $new = clone $this;

        $new->error_handler = $error_handler;

        return $new;
    }

    /**
     * @param string|null $mime     use a constant from Mime::*
     * @param string|null $fallback use a constant from Mime::*
     *
     * @return static
     */
    public function withExpectedType($mime, ?string $fallback = null): self
    {
        return (clone $this)->_withExpectedType($mime, $fallback);
    }

    /**
     * @param string[]|string[][] $header
     *
     * @return static
     */
    public function withHeaders(array $header): self
    {
        $new = clone $this;

        foreach ($header as $name => $value) {
            $new = $new->withAddedHeader($name, $value);
        }

        return $new;
    }

    /**
     * Helper function to set the Content type and Expected as same in one swoop.
     *
     * @param string|null $mime
     *                          <p>\Httpful\Mime::JSON, \Httpful\Mime::XML, ...</p>
     *
     * @return static
     */
    public function withMimeType($mime): self
    {
        return (clone $this)->_withMimeType($mime);
    }

    /**
     * @param string $username
     * @param string $password
     *
     * @return static
     */
    public function withNtlmAuth($username, $password): self
    {
        $new = clone $this;

        $new = $new->withCurlOption(\CURLOPT_HTTPAUTH, \CURLAUTH_NTLM);

        return $new->withBasicAuth($username, $password);
    }

    /**
     * Add additional parameter to be appended to the query string.
     *
     * @param int|string|null $key
     * @param int|string|null $value
     *
     * @return static
     */
    public function withParam($key, $value): self
    {
        $new = clone $this;

        if (
            isset($key, $value)
            &&
            $key !== ''
        ) {
            $new->params[$key] = $value;
        }

        return $new;
    }

    /**
     * Add additional parameters to be appended to the query string.
     *
     * Takes an associative array of key/value pairs as an argument.
     *
     * @param array<string|int, mixed> $params
     *
     * @return static this
     */
    public function withParams(array $params): self
    {
        $new = clone $this;

        $new->params = \array_merge($new->params, $params);

        return $new;
    }

    /**
     * Use a custom function to parse the response.
     *
     * @param callable $callback Takes the raw body of
     *                           the http response and returns a mixed
     *
     * @return static
     */
    public function withParseCallback(callable $callback): self
    {
        $new = clone $this;

        $new->parse_callback = $callback;

        return $new;
    }

    /**
     * Use proxy configuration
     *
     * @param string   $proxy_host    Hostname or address of the proxy
     * @param int      $proxy_port    Port of the proxy. Default 80
     * @param int|null $auth_type     Authentication type or null. Accepted values are CURLAUTH_BASIC, CURLAUTH_NTLM.
     *                                Default null, no authentication
     * @param string   $auth_username Authentication username. Default null
     * @param string   $auth_password Authentication password. Default null
     * @param int      $proxy_type    Proxy-Type for Curl. Default is "Proxy::HTTP"
     *
     * @return static
     */
    public function withProxy(
        $proxy_host,
        $proxy_port = 80,
        $auth_type = null,
        $auth_username = null,
        $auth_password = null,
        $proxy_type = Proxy::HTTP
    ): self {
        $new = clone $this;

        $new = $new->withCurlOption(\CURLOPT_PROXY, "{$proxy_host}:{$proxy_port}");
        $new = $new->withCurlOption(\CURLOPT_PROXYTYPE, $proxy_type);

        if (\in_array($auth_type, [\CURLAUTH_BASIC, \CURLAUTH_NTLM], true)) {
            $new = $new->withCurlOption(\CURLOPT_PROXYAUTH, $auth_type);
            $new = $new->withCurlOption(\CURLOPT_PROXYUSERPWD, "{$auth_username}:{$auth_password}");
        }

        return $new;
    }

    /**
     * @return static
     */
    public function withProxyTunnel(bool $tunnel = true): self
    {
        return $this->_withNamedCurlOption('CURLOPT_HTTPPROXYTUNNEL', $tunnel);
    }

    /**
     * @return static
     *
     * @see Request::withProxyTunnel()
     */
    public function useProxyTunnel(): self
    {
        return $this->withProxyTunnel(true);
    }

    /**
     * @return static
     *
     * @see Request::withProxyTunnel()
     */
    public function doNotUseProxyTunnel(): self
    {
        return $this->withProxyTunnel(false);
    }

    /**
     * @param string[]|string $hosts
     *
     * @return static
     */
    public function withNoProxy($hosts): self
    {
        if (\is_array($hosts)) {
            $hosts = \implode(',', $hosts);
        }

        return $this->_withNamedCurlOption('CURLOPT_NOPROXY', (string) $hosts);
    }

    /**
     * @param string[]|string $hosts
     *
     * @return static
     *
     * @see Request::withNoProxy()
     */
    public function noProxy($hosts): self
    {
        return $this->withNoProxy($hosts);
    }

    /**
     * @param string[]|string $entries
     *
     * @return static
     */
    public function withResolve($entries): self
    {
        return $this->_withNamedCurlOption(
            'CURLOPT_RESOLVE',
            $this->_normalizeCurlStringList($entries, 'resolve entries')
        );
    }

    /**
     * @param string[]|string $entries
     *
     * @return static
     *
     * @see Request::withResolve()
     */
    public function resolve($entries): self
    {
        return $this->withResolve($entries);
    }

    /**
     * @param string[]|string $entries
     *
     * @return static
     */
    public function withConnectTo($entries): self
    {
        return $this->_withNamedCurlOption(
            'CURLOPT_CONNECT_TO',
            $this->_normalizeCurlStringList($entries, 'connect-to entries')
        );
    }

    /**
     * @param string[]|string $entries
     *
     * @return static
     *
     * @see Request::withConnectTo()
     */
    public function connectTo($entries): self
    {
        return $this->withConnectTo($entries);
    }

    /**
     * @param string|null $key
     * @param mixed|null  $fallback
     *
     * @return mixed
     */
    public function getHelperData($key = null, $fallback = null)
    {
        if ($key !== null) {
            return $this->helperData[$key] ?? $fallback;
        }

        return $this->helperData;
    }

    /**
     * @return void
     */
    public function clearHelperData()
    {
        $this->helperData = [];
    }

    /**
     * @param string $key
     * @param mixed  $value
     *
     * @return static
     */
    public function addHelperData(string $key, $value): self
    {
        $this->helperData[$key] = $value;

        return $this;
    }

    /**
     * @param callable|null $send_callback
     *
     * @return static
     */
    public function withSendCallback($send_callback): self
    {
        $new = clone $this;

        if (!empty($send_callback)) {
            $new->send_callbacks[] = $send_callback;
        }

        return $new;
    }

    /**
     * @param callable $callback
     *
     * @return static
     */
    public function withSerializePayload(callable $callback): self
    {
        return $this->registerPayloadSerializer('*', $callback);
    }

    /**
     * @param string $file_path
     *
     * @return Request
     */
    public function withDownload($file_path): self
    {
        $new = clone $this;

        $new->file_path_for_download = $file_path;

        return $new;
    }

    /**
     * @param string $file_path
     *
     * @return static
     *
     * @see Request::withDownload()
     */
    public function downloadTo($file_path): self
    {
        /** @var static $request */
        $request = $this->withDownload($file_path);

        return $request;
    }

    /**
     * @return \Http\Promise\Promise
     */
    public function sendAsync()
    {
        return (new ClientPromise())->sendAsyncRequest($this);
    }

    /**
     * @param Request $template
     *
     * @return static
     */
    public static function fromTemplate(self $template): self
    {
        return new static(null, null, $template);
    }

    /**
     * @param string $uri
     * @param bool   $useClone
     *
     * @return static
     */
    public function withUriFromString(string $uri, bool $useClone = true): self
    {
        if ($useClone) {
            return (clone $this)->withUri(new Uri($uri));
        }

        return $this->_withUri(new Uri($uri));
    }

    /**
     * Sets user agent.
     *
     * @param string $userAgent
     *
     * @return static
     */
    public function withUserAgent($userAgent): self
    {
        return $this->withHeader('User-Agent', $userAgent);
    }

    /**
     * Takes a curl result and generates a Response from it.
     *
     * @param false|mixed $result
     * @param Curl|null   $curl
     *
     * @throws NetworkErrorException
     *
     * @return Response
     *
     * @internal
     */
    public function _buildResponse($result, ?Curl $curl = null): Response
    {
        // fallback
        if ($curl === null) {
            $curl = $this->curl;
        }

        if ($curl === null) {
            throw new NetworkErrorException('Unable to build the response for "' . $this->_uriWithoutSecrets() . '". => "curl" === null');
        }

        if ($result === false) {
            $curlErrorNumber = $curl->getErrorCode();
            if ($curlErrorNumber) {
                $curlErrorString = (string) $curl->getErrorMessage();

                $this->_error($curlErrorString);

                $exception = new NetworkErrorException(
                    'Unable to connect to "' . $this->_uriWithoutSecrets() . '": ' . $curlErrorNumber . ' ' . $curlErrorString,
                    $curlErrorNumber,
                    null,
                    $curl,
                    $this
                );

                $exception->setCurlErrorNumber($curlErrorNumber)->setCurlErrorString($curlErrorString);

                throw $exception;
            }

            $this->_error('Unable to connect to "' . $this->_uriWithoutSecrets() . '".');

            throw new NetworkErrorException('Unable to connect to "' . $this->_uriWithoutSecrets() . '".');
        }

        $curl_info = $curl->getInfo();

        $headers = $curl->getRawResponseHeaders();
        $rawResponse = $curl->getRawResponse();

        if ($rawResponse === false) {
            $body = '';
        } elseif ($rawResponse === true && $this->file_path_for_download && \is_string($this->file_path_for_download)) {
            $body = \file_get_contents($this->file_path_for_download);
            if ($body === false) {
                throw new \ErrorException('file_get_contents return false for: ' . $this->file_path_for_download);
            }
        } else {
            $body = UTF8::remove_left(
                (string) $rawResponse,
                $headers
            );
        }

        // get the protocol + version
        $protocol_version_regex = "/HTTP\/(?<version>[\d\.]*+)/i";
        $protocol_version_matches = [];
        $protocol_version = null;
        \preg_match($protocol_version_regex, $headers, $protocol_version_matches);
        if (isset($protocol_version_matches['version'])) {
            $protocol_version = $protocol_version_matches['version'];
        }
        $curl_info['protocol_version'] = $protocol_version;

        // DEBUG
        //var_dump($body, $headers);

        return new Response(
            $body,
            $headers,
            $this,
            $curl_info
        );
    }

    /**
     * @return void
     */
    private function _configureRetryBehavior(): void
    {
        $curl = $this->curl;
        if ($curl === null) {
            throw new \LogicException('cURL is not initialized.');
        }

        $curl->attempts = 0;
        $curl->retries = 0;

        if ($this->retry <= 0) {
            $curl->setRetry(0);

            return;
        }

        $curl->setRetry($this->_createRetryDecider());
    }

    /**
     * Where the response body is written to, and its maximum size.
     */
    private function _prepareResponseBody(Curl $curl): void
    {
        if ($this->file_path_for_download) {
            $curl->download($this->file_path_for_download);
            $curl->setOpt(\CURLOPT_CUSTOMREQUEST, 'GET');
            $curl->setOpt(\CURLOPT_HTTPGET, true);
            $this->disableAutoParsing();
        }

        if ($this->max_response_size !== null) {
            if (isset($this->additional_curl_opts[\CURLOPT_WRITEFUNCTION]) || isset($this->additional_curl_opts[\CURLOPT_FILE])) {
                throw new ClientErrorException('"withMaxResponseSize()" can not be used together with "CURLOPT_WRITEFUNCTION" or "CURLOPT_FILE".');
            }

            $curl->setMaxResponseSize($this->max_response_size);
        }
    }

    /**
     * @return callable
     */
    private function _createRetryDecider(): callable
    {
        $maximum_number_of_retries = $this->retry;
        $retry_delay = $this->retry_delay;
        $retry_max_time = $this->retry_max_time;
        $retry_all_errors = $this->retry_all_errors;
        $retry_connection_refused = $this->retry_connection_refused;
        $started_at = null;
        $retry_attempts = 0;

        return static function (Curl $curl) use (
            $maximum_number_of_retries,
            $retry_delay,
            $retry_max_time,
            $retry_all_errors,
            $retry_connection_refused,
            &$started_at,
            &$retry_attempts
        ): bool {
            if ($retry_attempts >= $maximum_number_of_retries) {
                return false;
            }

            if (
                !$retry_all_errors
                &&
                !self::_isRetryableError($curl, $retry_connection_refused)
            ) {
                return false;
            }

            $delay_in_seconds = $retry_delay;
            if ($delay_in_seconds === null) {
                $delay_in_seconds = \min(600.0, (float) (2 ** $retry_attempts));
            }

            if ($started_at === null) {
                $started_at = \microtime(true);
            }

            if (
                $retry_max_time !== null
                &&
                ((\microtime(true) - $started_at) + $delay_in_seconds) > $retry_max_time
            ) {
                return false;
            }

            if ($delay_in_seconds > 0) {
                \usleep((int) \round($delay_in_seconds * 1000000));
            }

            ++$retry_attempts;

            return true;
        };
    }

    /**
     * A value which becomes a part of a header: the rules are the same as for "withHeader()".
     *
     * @throws \InvalidArgumentException
     */
    private static function _headerValue(string $value): string
    {
        return (new Headers(['X' => $value]))->toArray()['X'][0];
    }

    /**
     * @return bool
     */
    private static function _isRetryableError(Curl $curl, bool $retry_connection_refused): bool
    {
        if ($curl->isCurlError()) {
            if ($curl->getCurlErrorCode() === \CURLE_OPERATION_TIMEOUTED) {
                return true;
            }

            if (
                $retry_connection_refused
                &&
                $curl->getCurlErrorCode() === \CURLE_COULDNT_CONNECT
                &&
                \stripos((string) $curl->getCurlErrorMessage(), 'Connection refused') !== false
            ) {
                return true;
            }

            return false;
        }

        return \in_array(
            $curl->getHttpStatusCode(),
            [408, 429, 500, 502, 503, 504],
            true
        );
    }

    /**
     * @return int
     */
    private static function _requireCurlConstant(string $constant_name): int
    {
        if (!\defined($constant_name)) {
            throw new \RuntimeException('The installed cURL extension does not support ' . $constant_name . '.');
        }

        return (int) \constant($constant_name);
    }

    /**
     * @return static
     */
    private function _withCurlHttpVersion(string $protocol_version, string $curl_http_version_constant_name): self
    {
        $new = clone $this;
        $new->protocol_version = $protocol_version;
        $new->curl_http_version = $curl_http_version_constant_name;

        return $new;
    }

    /**
     * @return int
     */
    private function _resolveCurlHttpVersion(): int
    {
        if (\is_int($this->curl_http_version)) {
            return $this->curl_http_version;
        }

        if (\is_string($this->curl_http_version) && $this->curl_http_version !== '') {
            return self::_requireCurlConstant($this->curl_http_version);
        }

        switch ((string) $this->protocol_version) {
            case Http::HTTP_1_0:
                return \CURL_HTTP_VERSION_1_0;
            case Http::HTTP_1_1:
                return \CURL_HTTP_VERSION_1_1;
            case Http::HTTP_2_0:
                return \CURL_HTTP_VERSION_2_0;
            case Http::HTTP_3:
                return self::_requireCurlConstant('CURL_HTTP_VERSION_3');
            default:
                return \CURL_HTTP_VERSION_NONE;
        }
    }

    /**
     * @param mixed $value
     *
     * @return static
     */
    private function _withNamedCurlOption(string $curl_option_constant_name, $value): self
    {
        $new = clone $this;
        $new->_withCurlOptionValue(self::_requireCurlConstant($curl_option_constant_name), $value);

        return $new;
    }

    /**
     * @param mixed $curl_opt_val
     *
     * @return static
     */
    private function _withCurlOptionValue(int $curl_opt, $curl_opt_val): self
    {
        $this->additional_curl_opts[$curl_opt] = $curl_opt_val;

        // The copies of this request have their own cURL handle, so without this e.g. the session cookie from the login
        // would not be sent with the next request.
        if ($curl_opt === \CURLOPT_COOKIEFILE || $curl_opt === \CURLOPT_COOKIEJAR) {
            $this->curlCookies = \curl_share_init();
            \curl_share_setopt($this->curlCookies, \CURLSHOPT_SHARE, \CURL_LOCK_DATA_COOKIE);
        }

        return $this;
    }

    /**
     * @param array<int, mixed>|string $entries
     *
     * @return string[]
     */
    private function _normalizeCurlStringList($entries, string $description): array
    {
        if (!\is_array($entries)) {
            $entries = [$entries];
        }

        $normalized_entries = [];
        foreach ($entries as $entry) {
            if (!\is_string($entry) || $entry === '') {
                throw new \InvalidArgumentException('Invalid ' . $description . ' provided: ' . \var_export($entry, true));
            }

            $normalized_entries[] = $entry;
        }

        return $normalized_entries;
    }

    /**
     * @param string|int $version
     *
     * @return array{0:int,1:int|null}
     */
    private function _normalizeTlsVersionOption($version, bool $maximum): array
    {
        if (\is_int($version)) {
            return [$version, null];
        }

        $normalized_version = \str_replace(['tls', 'v'], '', \strtolower(\trim((string) $version)));

        if ($normalized_version === 'default') {
            return [self::_requireCurlConstant('CURL_SSLVERSION_DEFAULT'), 0];
        }

        $map = [
            '1'   => ['CURL_SSLVERSION_TLSv1', 1],
            '1.0' => [$maximum ? 'CURL_SSLVERSION_MAX_TLSv1_0' : 'CURL_SSLVERSION_TLSv1_0', 1],
            '1.1' => [$maximum ? 'CURL_SSLVERSION_MAX_TLSv1_1' : 'CURL_SSLVERSION_TLSv1_1', 2],
            '1.2' => [$maximum ? 'CURL_SSLVERSION_MAX_TLSv1_2' : 'CURL_SSLVERSION_TLSv1_2', 3],
            '1.3' => [$maximum ? 'CURL_SSLVERSION_MAX_TLSv1_3' : 'CURL_SSLVERSION_TLSv1_3', 4],
        ];

        if (!isset($map[$normalized_version])) {
            throw new \InvalidArgumentException('Invalid TLS version provided: ' . \var_export($version, true));
        }

        return [self::_requireCurlConstant($map[$normalized_version][0]), $map[$normalized_version][1]];
    }

    /**
     * @return int
     */
    private function _buildAltSvcControlValue(bool $read_only): int
    {
        $control = 0;

        foreach (['CURLALTSVC_H1', 'CURLALTSVC_H2', 'CURLALTSVC_H3'] as $constant_name) {
            if (\defined($constant_name)) {
                $control |= (int) \constant($constant_name);
            }
        }

        if ($control === 0) {
            throw new \RuntimeException('The installed cURL extension does not support Alt-Svc control flags.');
        }

        if ($read_only) {
            $control |= self::_requireCurlConstant('CURLALTSVC_READONLYFILE');
        }

        return $control;
    }

    /**
     * @return int
     */
    private function _buildHstsControlValue(bool $read_only): int
    {
        $control = self::_requireCurlConstant('CURLHSTS_ENABLE');

        if ($read_only) {
            $control |= self::_requireCurlConstant('CURLHSTS_READONLYFILE');
        }

        return $control;
    }

    /**
     * @param float|int $value
     *
     * @return float|int
     */
    private function _normalizeDurationValue($value, string $description)
    {
        if (!\preg_match('/^\d+(\.\d+)?$/', (string) $value)) {
            throw new \InvalidArgumentException(
                'Invalid ' . $description . ' provided: ' . \var_export($value, true)
            );
        }

        return $value + 0;
    }

    /**
     * @param bool $auto_parse perform automatic "smart"
     *                         parsing based on Content-Type or "expectedType"
     *                         If not auto parsing, Response->body returns the body
     *                         as a string
     *
     * @return static
     */
    private function _autoParse(bool $auto_parse = true): self
    {
        $new = clone $this;

        $new->auto_parse = $auto_parse;

        return $new;
    }

    /**
     * cURL reads a timeout of 0 ms as "no limit", so a timeout above 0 that rounds to 0 ms is sent as 1 ms.
     *
     * @param float|int|string $seconds
     *
     * @return int
     */
    private static function _curlMilliseconds($seconds): int
    {
        return \max((int) \round((float) $seconds * 1000), (float) $seconds > 0 ? 1 : 0);
    }

    /**
     * @param string $error
     *
     * @return void
     */
    private function _error($error)
    {
        // global error handling

        $global_error_handler = Setup::getGlobalErrorHandler();
        if ($global_error_handler) {
            if ($global_error_handler instanceof LoggerInterface) {
                // PSR-3 https://github.com/php-fig/fig-standards/blob/master/accepted/PSR-3-logger-interface.md
                $global_error_handler->error($error);
            } elseif (\is_callable($global_error_handler)) {
                // error callback
                /** @noinspection VariableFunctionsUsageInspection */
                \call_user_func($global_error_handler, $error);
            }
        }

        // local error handling

        if (isset($this->error_handler)) {
            if ($this->error_handler instanceof LoggerInterface) {
                // PSR-3 https://github.com/php-fig/fig-standards/blob/master/accepted/PSR-3-logger-interface.md
                $this->error_handler->error($error);
            } elseif (\is_callable($this->error_handler)) {
                // error callback
                \call_user_func($this->error_handler, $error);
            }
        } else {
            /** @noinspection ForgottenDebugOutputInspection */
            \error_log($error);
        }
    }

    /**
     * Turn payload from structured data into a string based on the current Mime type.
     * This uses the auto_serialize option to determine it's course of action.
     *
     * See serialize method for more.
     *
     * Added in support for custom payload serializers.
     * The serialize_payload_method stuff still holds true though.
     *
     * @param array<int|string, mixed>|string $payload
     *
     * @return mixed
     *
     * @see Request::registerPayloadSerializer()
     */
    private function _serializePayload($payload)
    {
        if ($payload === '' || $payload === []) {
            return '';
        }

        if ($this->serialize_payload_method === static::SERIALIZE_PAYLOAD_NEVER) {
            return $payload;
        }

        // When we are in "smart" mode, don't serialize strings/scalars, assume they are already serialized.
        if (
            $this->serialize_payload_method === static::SERIALIZE_PAYLOAD_SMART
            &&
            \is_array($payload)
            &&
            \count($payload) === 1
            &&
            \array_keys($payload)[0] === 0
            &&
            \is_scalar($payload_first = \array_values($payload)[0])
        ) {
            return $payload_first;
        }

        // Use a custom serializer if one is registered for this mime type.
        $issetContentType = isset($this->payload_serializers[$this->content_type]);
        if (
            $issetContentType
            ||
            isset($this->payload_serializers['*'])
        ) {
            if ($issetContentType) {
                $key = $this->content_type;
            } else {
                $key = '*';
            }

            return \call_user_func($this->payload_serializers[$key], $payload);
        }

        return Setup::setupGlobalMimeType($this->content_type)->serialize($payload);
    }

    /**
     * Set the body of the request.
     *
     * @param mixed|null  $payload
     * @param mixed|null  $key
     * @param string|null $mimeType currently, sets the sends AND expects mime type although this
     *                              behavior may change in the next minor release (as it is a potential breaking change)
     *
     * @return static
     */
    private function _setBody($payload, $key = null, ?string $mimeType = null): self
    {
        $this->_withMimeType($mimeType);

        // "0" and 0 are a body or a form value; only nothing is nothing
        if ($payload !== null && $payload !== '' && $payload !== []) {
            if (\is_array($payload)) {
                foreach ($payload as $keyInner => $valueInner) {
                    $this->_setBody($valueInner, $keyInner, $mimeType);
                }

                return $this;
            }

            if ($payload instanceof StreamInterface) {
                $this->payload = (string) $payload;
            } elseif ($key === null) {
                if (\is_string($this->payload)) {
                    $tmpPayload = $this->payload;
                    $this->payload = [];
                    $this->payload[] = $tmpPayload;
                }

                $this->payload[] = $payload;
            } else {
                if (\is_string($this->payload)) {
                    $tmpPayload = $this->payload;
                    $this->payload = [];
                    $this->payload[] = $tmpPayload;
                }

                $this->payload[$key] = $payload;
            }
        }

        // Don't call _serializePayload yet.
        // Wait until we actually send off the request to convert payload to string.
        // At that time, the `serialized_payload` is set accordingly.

        return $this;
    }

    /**
     * Set the defaults on a newly instantiated object
     * Doesn't copy variables prefixed with _
     *
     * @return static
     */
    private function _setDefaultsFromTemplate(): self
    {
        if ($this->template !== null) {
            if (\function_exists('gzdecode')) {
                $this->template->content_encoding = 'gzip';
            } elseif (\function_exists('gzinflate')) {
                $this->template->content_encoding = 'deflate';
            }

            foreach ($this->template as $k => $v) {
                // The cURL handles are not shared, see "__clone()".
                if ($k[0] !== '_' && $k !== 'curl' && $k !== 'curlMulti') {
                    $this->{$k} = $v;
                }
            }
        }

        return $this;
    }

    /**
     * Set the method.  Shouldn't be called often as the preferred syntax
     * for instantiation is the method specific factory methods.
     *
     * @param string|null $method
     *
     * @return static
     */
    private function _setMethod($method): self
    {
        if (empty($method)) {
            return $this;
        }

        if (!\in_array($method, Http::allMethods(), true)) {
            throw new RequestException($this, 'Unknown HTTP method: \'' . \strip_tags($method) . '\'');
        }

        $this->method = $method;

        return $this;
    }

    /**
     * Do we strictly enforce SSL verification?
     *
     * @param bool $strict
     *
     * @return static
     */
    private function _strictSSL($strict): self
    {
        $new = clone $this;

        $new->strict_ssl = $strict;

        return $new;
    }

    /**
     * A ";" would add another cookie.
     *
     * @throws \InvalidArgumentException
     */
    private static function _cookiePair(string $name, string $value): string
    {
        if (\strpbrk($name, '=;') !== false || \strpos($value, ';') !== false) {
            throw new \InvalidArgumentException('The name of a cookie can not contain "=" or ";", and its value can not contain ";". Use "rawurlencode()" for such a value.');
        }

        return $name . '=' . $value;
    }

    /**
     * The URI for error messages, they often end in a log: without the login, the query and the fragment.
     */
    private function _uriWithoutSecrets(): string
    {
        return (string) \preg_replace(['~(?<=//)[^/?#]*(?=@)~', '~(?<=[?#]).*+~s'], '***', (string) $this->uri);
    }

    /**
     * @return void
     */
    private function _updateHostFromUri()
    {
        if ($this->uri === null) {
            return;
        }

        if ($this->uri_cache === \serialize($this->uri)) {
            return;
        }

        $host = $this->uri->getHost();

        if ($host === '') {
            return;
        }

        $port = $this->uri->getPort();
        if ($port !== null) {
            $host .= ':' . $port;
        }

        // Ensure Host is the first header.
        // See: http://tools.ietf.org/html/rfc7230#section-5.4
        $this->headers = new Headers(['Host' => [$host]] + $this->withoutHeader('Host')->getHeaders());

        $this->uri_cache = \serialize($this->uri);
    }

    /**
     * @param string|null $mime     use a constant from Mime::*
     * @param string|null $fallback use a constant from Mime::*
     *
     * @return static
     */
    private function _withContentType($mime, ?string $fallback = null): self
    {
        if (empty($mime) && empty($fallback)) {
            return $this;
        }

        if (empty($mime)) {
            $mime = $fallback;
        }

        $this->content_type = self::_headerValue(Mime::getFullMime($mime));

        if ($this->isUpload()) {
            $this->serialize_payload_method = static::SERIALIZE_PAYLOAD_NEVER;
        }

        return $this;
    }

    /**
     * @param string|null $mime     use a constant from Mime::*
     * @param string|null $fallback use a constant from Mime::*
     *
     * @return static
     */
    private function _withExpectedType($mime, ?string $fallback = null): self
    {
        if (empty($mime) && empty($fallback)) {
            return $this;
        }

        if (empty($mime)) {
            $mime = $fallback;
        }

        $this->expected_type = self::_headerValue(Mime::getFullMime($mime));

        return $this;
    }

    /**
     * Helper function to set the Content type and Expected as same in one swoop.
     *
     * @param string|null $mime mime type to use for content type and expected return type
     *
     * @return static
     */
    private function _withMimeType($mime): self
    {
        if (empty($mime)) {
            return $this;
        }

        $this->expected_type = self::_headerValue(Mime::getFullMime($mime));
        $this->content_type = $this->expected_type;

        if ($this->isUpload()) {
            $this->serialize_payload_method = static::SERIALIZE_PAYLOAD_NEVER;
        }

        return $this;
    }

    /**
     * @param UriInterface $uri
     * @param bool         $preserveHost
     *
     * @return static
     */
    private function _withUri(UriInterface $uri, $preserveHost = false): self
    {
        if ($this->uri === $uri) {
            return $this;
        }

        $this->uri = $uri;

        if (!$preserveHost) {
            $this->_updateHostFromUri();
        }

        return $this;
    }
}
