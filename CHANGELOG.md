# Changelog

## 4.1.1 (2026-12-24)

- fix deprecation notices with PHP 8.4 and newer: `curl_close()` for every request, `finfo_close()` in `withAttachment()`
  and the missing `$escape` parameter for CSV. The behavior is the same as before.

## 4.1.0 (2026-12-22)

This release fixes several security issues, please update. Some of the fixes change the behavior, e.g. of redirects to
another host. They are in a minor version, so that you get them with a normal update.

- security: every request has its own cURL handle. Before, a request shared the handle with all of its copies (every
  `with*()` call returns a copy) and with the requests from `Request::fromTemplate()`, and cURL options stay set on a
  handle: after a request with `withBasicAuth()`, the other requests sent this login too, also to another host. The same
  applied to `withCurlOption()`, `followRedirects()` and the client certificate.
  A copy therefore opens a new connection; sending the same request object again still reuses its connection.
  The copies of a request with `withCookieJar()` or `withCookieFile()` still share their cookies, but these cookies are
  no longer sent with requests that have no or another cookie jar.
- security: a redirect to another host (also to another port, or from https to http) no longer gets your own headers,
  e.g. `X-Api-Key`: only headers like `Accept*`, `Content-*` and `User-Agent` are sent on. cURL already did this for
  `Authorization` and `Cookie`. The redirect from http to https on the same host still gets the other headers.
  The same applies to `withCurlOption()` with `CURLOPT_COOKIE` and `CURLOPT_REFERER`, and with cURL 8.18 to the cookies
  from `withCookieFile()` and `withCookieJar()`: another host got the cookies of the first host.
  The body is no longer sent to another host either: a redirect which needs it (e.g. 307 or 308) is not followed and
  ends in a `NetworkErrorException`; 301, 302 and 303 are followed without the body, as before.
  If you trust all of these hosts, `withCurlOption(CURLOPT_UNRESTRICTED_AUTH, true)` sends everything to them, also the
  login.
- security: `withCacheControl()`, `withContentCharset()`, `withContentEncoding()`, `withContentType()`,
  `withExpectedType()` and `withMimeType()` accept no line breaks and other control characters, like `withHeader()`:
  they throw an `InvalidArgumentException`. In the default user agent (it contains the user agent of the visitor),
  they are replaced with a space.
- security: the name and the value of a header can no longer end with a line feed
- security: `(string) $response` no longer calls `unserialize()` on the body, so the remote server can not create
  objects with it
- security: new method `withMaxResponseSize()`: a response body with more bytes ends in a `NetworkErrorException`. The
  limit is for the decoded body, because a small response with gzip can become about 1000 times larger (194 KB needed
  400 MB of memory in a test). There is still no limit without this method, so use it for servers that you do not trust.
- security: error messages and `NetworkErrorException` no longer contain the login, the query and the fragment of the
  URL, because they often end in a log. `$exception->getRequest()->getUri()` still has the complete URL.
- security: `Response::debugInfo()` shows `***` instead of secrets in the URL and in the headers, e.g. for
  `Authorization`, `Cookie`, `X-Api-Key` or `?token=`. The bodies are still shown unchanged.
- security: the default user agent is now only `Http/PhpClient`. Before, it told every server the versions of PHP, cURL
  and your web server, and the user agent of your visitor. Use `withUserAgent()` for your own one.
- security: `withCookie()` and `withAddedCookie()` throw an `InvalidArgumentException` for a `;` in the name or the value
  and for a `=` in the name, because the value could add more cookies. Use `rawurlencode()` for such a value.
- security: `Uri::withHost()` and `Uri::fromParts()` throw an `InvalidArgumentException` for a host with a login, a path or
  a port, e.g. `good.example@evil.example`. Use `withPort()` for the port.
- security: a download does not write through a symbolic link any more, and only resumes a file of the same user
- security: a file name for a download is always a file name: before, `withDownload('phpinfo')` called this function
- fix `withParam()` and `withParams()`: the parameters were not sent
- fix the query of a URL: it is sent as it is. Before, `?id=1&id=2` was sent as `?id=2`, `?a.b=1` as `?a_b=1` and `?flag`
  as `?flag=`, which also broke signed URLs.
- fix `withBasicAuth()` without a password or without a username (e.g. a token as password): no login was sent
- fix `withClientSideCertificateAuth()`: it changed the request it was called on, now it returns a changed copy
- fix the promise of `sendAsync()` and `ClientPromise`: it is `rejected` if a request got no response, e.g. because of a
  refused connection. Before, it was always `fulfilled`. An HTTP error like 404 is a response.
- fix `ClientMulti`: every request had an empty `Cookie` header, and a cookie from `withCurlOption(CURLOPT_COOKIE, ...)`
  was lost
- fix `withDownload()` together with `withRetry()`: the file started with the body of the failed response, e.g. an error
  page, and the request was successful
- fix `withDownload()` together with `enableRetryByPossibleEncodingError()`: there was no file if the second try worked
- security: a response header with a very long cookie name of spaces no longer needs seconds of CPU time
- fix `(string) $response` for an empty JSON array or object, or an empty form: `[]` instead of `a:0:{}`

## 4.0.1 (2026-12-18)

- fix `Request::serializePayloadMode()`, `alwaysSerializePayload()`, `neverSerializePayload()` and
  `smartSerializePayload()` changing the request they were called on: they now return a changed copy, like the
  `with*()` methods. Code that called them without using the returned request has to use it now.
- fix: the Composer dist archive no longer ships "infection.json5" and "renovate.json"

## 4.0.0 (2026-12-18)

- breaking change: verify TLS certificates by default (`CURLOPT_SSL_VERIFYPEER` on, `CURLOPT_SSL_VERIFYHOST` 2).
  Before, every request without an explicit `enableStrictSSL()` accepted any certificate, so HTTPS gave no
  protection against a man-in-the-middle (upstream nategood/httpful made the same change in 1.0.0).
  Call `disableStrictSSL()` for a server with a self-signed certificate, or `withCaBundle()` for a private CA.
- fix `Request::withHeader()`, `withAddedHeader()`, `withoutHeader()`, `withHeaders()` and `withPort()` changing the
  headers of the original request as well: the clone shared the `Headers` object with it (#69)
- fix a POST with a body that gets a 302 redirect hanging until the timeout: the `Content-Length` of the body was
  also sent on the GET that follows. cURL now sets the length of a body itself.
- fix an empty POST waiting 1 s for `100 Continue`: it is sent with an empty body
- fix a body or a body value of `"0"`, `0` or `false` being dropped
- fix an array body that is not an upload (`neverSerializePayload()`) being sent with `Content-Length: 0`
- fix a download of a request with a body announcing that body: a download is sent as GET without a body
- fix a query that parses to no parameters (`?&`) being replaced by the whole URI
- fix a timeout or connection timeout under 0.5 ms meaning "no limit": it is sent as 1 ms
- fix `withProtocolVersion()` ignoring a float version (`1.0` is `"1"` as a string) and `"2.0"` / `"3.0"`
- fix `CURLOPT_VERBOSE` (`withCurlOption()`) writing no output: `CURLINFO_HEADER_OUT` took it over, so it is off
  while verbose output is on
- fix `Client::download()` ignoring its `$timeout` (the configured copy of the immutable request was discarded)
- fix `Client::sendRequest()` and `ClientMulti::add_request()` dropping the body and protocol version of a PSR-7 request that is not a `Httpful\Request`
- test: cover these and other contracts against the local test server instead of external hosts, so the Infection MSI gate on PHP 8.5 no longer depends on them
- fix `Response::withProtocolVersion()` storing a version given as a number as a number, and `1.0` as `"1"`:
  `getProtocolVersion()` now returns `"1.0"`, `"1.1"`, `"2"` or `"3"` as the string

## 3.3.0 (2026-12-17)

- allow "voku/portable-utf8" `^7.0` next to `~6.1` (7.0 requires "voku/portable-ascii" `^3.0`); the tests pass with both
- add the `QUERY` HTTP method ([RFC 10008](https://www.rfc-editor.org/rfc/rfc10008.html)): `Http::QUERY`, `Request::query()`, `Client::query()` / `Client::query_request()` and `ClientMulti::add_query()`. `QUERY` carries the query in the request body like `POST`, but is classified as safe and idempotent, so it is reported by `Http::safeMethods()` and `Http::idempotentMethods()`.
- allow "php-http/promise" `1.3.*` next to `1.1.*` / `1.0.*`
- require "psr/http-factory" `1.1.*` (was `1.0.*`)

## 3.2.0 (2026-05-05)

- breaking change: require PHP 8.0+
- add async requests via `Request::sendAsync()`
- add request helpers for bearer auth, basic auth, retries, TLS trust, cookies, Alt-Svc / HSTS caches, proxy routing, and HTTP/2 + HTTP/3 selection
- add curl-style aliases such as `authenticateWithBearerToken()`, `authenticateWithBasicAuth()`, `downloadTo()`, and `useHttp*()`
- add response transfer-info helpers for the effective URL, IPs, timings, redirect count, and negotiated HTTP version
- fix direct stream body handling when `Response` is created from an existing stream
- fix `withNtlmAuth()`
- fix `retry_max_time`

## 3.1.0 (2026-04-24)

- test with PHP 8.3 + 8.4 + 8.5
- update dependencies
- increase test coverage
- added debug method into response : `debugInfo()`

## 3.0.1 (2023-07-22)

- "composer.json" -> provide "psr/http-factory-implementation"

## 3.0.0 (2023-07-20)

- minimal PHP version 7.4
- allow to use "psr/http-message" 2.0.* 
- allow to use "psr/log" 2.0.* || 3.0.*

breaking change:
- "Response->hasBody()" was fixed, now it will return `false` for an empty body
- "Request->getUri()" now always returns an `UriInterface` , if we need the old behaviors, use can use "Request->getUriOrNull()"
- "Stream->getContents()" now always returns a `string`, if we need the old behaviors, use can use "Stream->getContentsUnserialized()"
- "psr/http-message" v2 has return types, so you need to use them too, if you extend one of this classes

## 2.4.9 (2023-07-15)

- use "ReturnTypeWillChange" to ignore return type changes from PHP >= 8.1

## 2.4.8 (2023-07-14)

- update dependencies "httplug / http-message"

## 2.4.7 (2021-12-08)

- update "portable-utf8"

## 2.4.6 (2021-10-15)

- fix file upload

## 2.4.5 (2021-09-14)

- "XmlMimeHandler" -> show the broken xml

## 2.4.4 (2021-09-09)

- fixes for phpdoc only

## 2.4.3 (2021-04-07)

- fix for old PHP versions
- use Github Actions

## 2.4.2 (2020-11-18)

- update vendor stuff + fix tests

## 2.4.1 (2020-05-04)

- "Client->download()" -> added timeout parameter
- "HtmlMimeHandler" -> fix non UTF-8 string input
- "Response" -> fix Header-Parsing for empty responses

## 2.4.0 (2020-03-06)

- add "Request->withPort(int $port)"
- fix "Request Body Not Preserved" #7

## 2.3.2 (2020-02-29)

- "ClientMulti" -> add "add_html()"

## 2.3.1 (2020-02-29)

- merge upstream fixes from https://github.com/php-curl-class/php-curl-class/

## 2.3.0 (2020-01-28) 

- optimize "RequestInterface"-integration

## 2.2.0 (2020-01-28) 

- add "ClientPromise" (\Http\Client\HttpAsyncClient)

## 2.1.0 (2019-12-19)

- return $this for many methods from "Curl" & "MultiCurl"
- optimize the speed of "MultiCurl"
- use phpstan (0.12) + add more phpdocs

## 2.0.0 (2019-11-15)

- add $params for "GET" / "DELETE" requests
- free some more memory
- more helpfully exception messages
- fixes callbacks for "ClientMulti"

## 1.0.0 (2019-11-13)

 - fix all bugs reported by phpstan
 - clean-up dependencies
 - fix async support for POST data

## 0.10.0 (2019-11-12)

 - add support for async requests via CurlMulti

## 0.9.0 (2019-07-16)

 - add new header functions + many tests

## 0.8.0 (2019-07-06)

 - fix implementation of PSR standards + many tests

## 0.7.1 (2019-05-01)

 - fix "addHeaders()"

## 0.7.0 (2019-04-30)

 - fix return types of "Handlers"
 - add more helper functions for "Client" (with auto-completion via phpdoc)

## 0.6.0 (2019-04-30)

 - make more properties private && classes final v2
 - fix array usage with "Stream"
 - move "Request->init" into the "__constructor"
 - rename some internal classes + methods

## 0.5.0 (2019-04-29)

 - FEATURE Add "PSR-3" logging
 - FEATURE Add "PSR-18" HTTP Client - "\Httpful\Client"
 - FEATURE Add "PSR-7" - RequestInterface && ResponseInterface
 - fix issues reported by phpstan (level 7)
 - make properties private && classes final v1

## 0.4.x

 - update vendor
 - fix return types

## 0.3.x

 - drop support for < PHP7
 - use return types

## 0.2.x

 - "Add convenience methods for appending parameters to query string." [PR #65](https://github.com/nategood/httpful/pull/65)
 - "Give more information to the Exception object to enable better error handling" [PR #117](https://github.com/nategood/httpful/pull/117)
 - "Solves issue #170: HTTP Header parsing is inconsistent" [PR #182](https://github.com/nategood/httpful/pull/182)
 - "added support for http_proxy environment variable" [PR #183](https://github.com/nategood/httpful/pull/183)
 - "Fix for frameworks that use object proxies" + fixes phpdoc [PR #205](https://github.com/nategood/httpful/pull/205)
 - "ConnectionErrorException cURLError" [PR #207](https://github.com/nategood/httpful/pull/208)
 - "Added explicit support for expectsXXX" [PR #210](https://github.com/nategood/httpful/pull/210)
 - "Add connection timeout" [PR #215](https://github.com/nategood/httpful/pull/215)
 - use "portable-utf8" [voku](https://github.com/voku/httpful/commit/3b4b36bd65bdecd0dafaa7ace336ac9f629a0e5a)
 - fixed code-style / added php-docs / added "alias"-methods ... [voku](https://github.com/voku/httpful/commit/3b82723609d5decc6521b94d336f090bc9d764e3)
 
## 0.2.20

 - MINOR Move Response building logic into separate function [PR #193](https://github.com/nategood/httpful/pull/193)

## 0.2.19

 - FEATURE Before send hook [PR #164](https://github.com/nategood/httpful/pull/164)
 - MINOR More descriptive connection exceptions [PR #166](https://github.com/nategood/httpful/pull/166)

## 0.2.18

 - FIX [PR #149](https://github.com/nategood/httpful/pull/149)
 - FIX [PR #150](https://github.com/nategood/httpful/pull/150)
 - FIX [PR #156](https://github.com/nategood/httpful/pull/156)

## 0.2.17

 - FEATURE [PR #144](https://github.com/nategood/httpful/pull/144) Adds additional parameter to the Response class to specify additional meta data about the request/response (e.g. number of redirect).

## 0.2.16

 - FEATURE Added support for whenError to define a custom callback to be fired upon error. Useful for logging or overriding the default error_log behavior.

## 0.2.15

 - FEATURE [I #131](https://github.com/nategood/httpful/pull/131) Support for SOCKS proxy

## 0.2.14

 - FEATURE [I #138](https://github.com/nategood/httpful/pull/138) Added alternative option for XML request construction. In the next major release this will likely supplant the older version.

## 0.2.13

 - REFACTOR [I #121](https://github.com/nategood/httpful/pull/121) Throw more descriptive exception on curl errors
 - REFACTOR [I #122](https://github.com/nategood/httpful/issues/122) Better proxy scrubbing in Request
 - REFACTOR [I #119](https://github.com/nategood/httpful/issues/119) Better document the mimeType param on Request::body
 - Misc code and test cleanup

## 0.2.12

 - REFACTOR [I #123](https://github.com/nategood/httpful/pull/123) Support new curl file upload method
 - FEATURE [I #118](https://github.com/nategood/httpful/pull/118) 5.4 HTTP Test Server
 - FIX [I #109](https://github.com/nategood/httpful/pull/109) Typo
 - FIX [I #103](https://github.com/nategood/httpful/pull/103)  Handle also CURLOPT_SSL_VERIFYHOST for strictSsl mode

## 0.2.11

 - FIX [I #99](https://github.com/nategood/httpful/pull/99) Prevent hanging on HEAD requests

## 0.2.10

 - FIX [I #93](https://github.com/nategood/httpful/pull/86) Fixes edge case where content-length would be set incorrectly

## 0.2.9

 - FEATURE [I #89](https://github.com/nategood/httpful/pull/89) multipart/form-data support (a.k.a. file uploads)! Thanks @dtelaroli!

## 0.2.8

 - FIX Notice fix for Pull Request 86

## 0.2.7

 - FIX [I #86](https://github.com/nategood/httpful/pull/86) Remove Connection Established header when using a proxy

## 0.2.6

 - FIX [I #85](https://github.com/nategood/httpful/issues/85) Empty Content Length issue resolved

## 0.2.5

 - FEATURE [I #80](https://github.com/nategood/httpful/issues/80) [I #81](https://github.com/nategood/httpful/issues/81) Proxy support added with `useProxy` method.

## 0.2.4

 - FEATURE [I #77](https://github.com/nategood/httpful/issues/77) Convenience method for setting a timeout (seconds) `$req->timeoutIn(10);`
 - FIX [I #75](https://github.com/nategood/httpful/issues/75) [I #78](https://github.com/nategood/httpful/issues/78) Bug with checking if digest auth is being used.

## 0.2.3

 - FIX Overriding default Mime Handlers
 - FIX [PR #73](https://github.com/nategood/httpful/pull/73) Parsing http status codes

## 0.2.2

 - FEATURE Add support for parsing JSON responses as associative arrays instead of objects
 - FEATURE Better support for setting constructor arguments on Mime Handlers

## 0.2.1

 - FEATURE [PR #72](https://github.com/nategood/httpful/pull/72) Allow support for custom Accept header

## 0.2.0

 - REFACTOR [PR #49](https://github.com/nategood/httpful/pull/49) Broke headers out into their own class
 - REFACTOR [PR #54](https://github.com/nategood/httpful/pull/54) Added more specific Exceptions
 - FIX [PR #58](https://github.com/nategood/httpful/pull/58) Fixes throwing an error on an empty xml response
 - FEATURE [PR #57](https://github.com/nategood/httpful/pull/57) Adds support for digest authentication

## 0.1.6

 - Ability to set the number of max redirects via overloading `followRedirects(int max_redirects)`
 - Standards Compliant fix to `Accepts` header
 - Bug fix for bootstrap process when installed via Composer

## 0.1.5

 - Use `DIRECTORY_SEPARATOR` constant [PR #33](https://github.com/nategood/httpful/pull/32)
 - [PR #35](https://github.com/nategood/httpful/pull/35)
 - Added the raw\_headers property reference to response.
 - Compose request header and added raw\_header to Request object.
 - Fixed response has errors and added more comments for clarity.
 - Fixed header parsing to allow the minimum (status line only) and also cater for the actual CRLF ended headers as per RFC2616.
 - Added the perfect test Accept: header for all Acceptable scenarios see  @b78e9e82cd9614fbe137c01bde9439c4e16ca323 for details.
 - Added default User-Agent header
  - `User-Agent: Httpful/0.1.5` + curl version + server software + PHP version
 - To bypass this "default" operation simply add a User-Agent to the request headers even a blank User-Agent is sufficient and more than simple enough to produce me thinks.
 - Completed test units for additions.
 - Added phpunit coverage reporting and helped phpunit auto locate the tests a bit easier.

## 0.1.4

 - Add support for CSV Handling [PR #32](https://github.com/nategood/httpful/pull/32)

## 0.1.3

 - Handle empty responses in JsonParser and XmlParser

## 0.1.2

 - Added support for setting XMLHandler configuration options
 - Added examples for overriding XmlHandler and registering a custom parser
 - Removed the httpful.php download (deprecated in favor of httpful.phar)

## 0.1.1

 - Bug fix serialization default case and phpunit tests

## 0.1.0

 - Added Support for Registering Mime Handlers
 - Created AbstractMimeHandler type that all Mime Handlers must extend
 - Pulled out the parsing/serializing logic from the Request/Response classes into their own MimeHandler classes
 - Added ability to register new mime handlers for mime types
