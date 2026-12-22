<?php

declare(strict_types=1);

namespace Httpful\Curl;

/**
 * cURL follows the redirects on its own. It sends "Authorization" and "Cookie" only to the first host, but all other
 * headers (e.g. "X-Api-Key") and for some redirects (e.g. 307) also the body to every host.
 *
 * This class looks at the "Location" header before cURL sends the next request: another host gets only the headers
 * which are the same for everybody, and a redirect which would send the body to another host is not followed.
 *
 * @internal
 */
final class RedirectGuard
{
    /**
     * Headers which describe the request or the client, but do not authenticate it.
     */
    private const HEADERS_FOR_OTHER_HOSTS = '/^(?:Accept|Accept-[a-z-]++|Cache-Control|Connection|Content-[a-z-]++|Expect|If-[a-z-]++|Keep-Alive|Range|User-Agent)[:;]/i';

    /**
     * @var array<int, string>
     */
    private $headers;

    /**
     * @var bool
     */
    private $hasBody;

    /**
     * @var array<int, int>
     */
    private $redirectsWithoutBody;

    /**
     * @var int
     */
    private $maxRedirects;

    /**
     * @var bool whether the current request has a body
     */
    private $sendsBody;

    /**
     * @var bool
     */
    private $isOtherHost = false;

    /**
     * @var string
     */
    private $blockedLocation = '';

    /**
     * @param array<int, string> $headers              all headers, as for CURLOPT_HTTPHEADER
     * @param bool               $hasBody
     * @param array<int, int>    $redirectsWithoutBody the status codes which cURL follows without the body
     * @param int                $maxRedirects         as for CURLOPT_MAXREDIRS
     */
    public function __construct(array $headers, bool $hasBody, array $redirectsWithoutBody, int $maxRedirects)
    {
        $this->headers = $headers;
        $this->hasBody = $hasBody;
        $this->sendsBody = $hasBody;
        $this->redirectsWithoutBody = $redirectsWithoutBody;
        $this->maxRedirects = $maxRedirects;
    }

    /**
     * @param \CurlHandle $curl
     * @param string      $header one line of the response headers
     *
     * @return void
     */
    public function onHeader(\CurlHandle $curl, string $header): void
    {
        $status = \curl_getinfo($curl, \CURLINFO_RESPONSE_CODE);
        if ($status < 300 || $status > 399 || \stripos($header, 'Location:') !== 0) {
            return;
        }

        $location = \trim(\substr($header, 9), " \t\r\n");

        if (\in_array($status, $this->redirectsWithoutBody, true)) {
            $this->sendsBody = false;
        }

        // A relative URL stays on the host. Everything unusual counts as another host, cURL may read it in another way.
        if (\preg_match('~^(?![/\\\\]{2}|[a-z0-9+.-]*+:)[^\x00-\x1F\x7F]++$~Di', $location) === 1) {
            return;
        }

        $current = \parse_url((string) \curl_getinfo($curl, \CURLINFO_EFFECTIVE_URL));
        if (
            isset($current['scheme'], $current['host'])
            &&
            \preg_match('~^(https?)://([\w.-]++|\[[0-9a-f:.]++\])(?::(\d++))?(?:[/?#][^\x00-\x1F\x7F]*+)?$~Di', $location, $next) === 1
            &&
            \strtolower($next[2]) === \strtolower($current['host'])
        ) {
            $defaultPorts = ['http' => 80, 'https' => 443];
            $currentScheme = \strtolower($current['scheme']);
            $currentPort = $current['port'] ?? $defaultPorts[$currentScheme] ?? 0;
            $nextScheme = \strtolower($next[1]);
            $nextPort = (int) ($next[3] ?? $defaultPorts[$nextScheme]);

            if (
                ($nextScheme === $currentScheme && $nextPort === $currentPort)
                ||
                // the usual redirect from http to https
                ($currentScheme === 'http' && $currentPort === 80 && $nextScheme === 'https' && $nextPort === 443)
            ) {
                return;
            }
        }

        // INFO: this also applies to the following redirects, even if they lead back to the first host
        $this->isOtherHost = true;
        $headers = (array) \preg_grep(self::HEADERS_FOR_OTHER_HOSTS, $this->headers);
        // Without a value, cURL does not send CURLOPT_COOKIE and CURLOPT_REFERER. The cookies from a cookie file are not
        // affected, cURL knows their host.
        \array_push($headers, 'Cookie:', 'Referer:');
        \curl_setopt($curl, \CURLOPT_HTTPHEADER, $headers);

        if ($this->sendsBody) {
            // INFO: the message can end in a log, so it contains no login, path or query
            $this->blockedLocation = \preg_match('~^((?:https?:)?//)(?:[^/?#]*@)?+((?:[\w.-]++|\[[0-9a-f:.]++\])(?::\d++)?)(?=[/?#]|$)~i', $location, $target) === 1 ? $target[1] . $target[2] : 'another host';
            \curl_setopt($curl, \CURLOPT_MAXREDIRS, 0);
        }
    }

    /**
     * CURLOPT_HEADERFUNCTION and CURLOPT_WRITEHEADER replace the header callback of this library, so the check has to be
     * a part of the new callback.
     *
     * @param callable|resource|null $target the value of the cURL option
     *
     * @return \Closure
     */
    public function createHeaderFunction($target): \Closure
    {
        return function (\CurlHandle $curl, string $header) use ($target): int {
            $this->onHeader($curl, $header);

            if ($target === null) {
                return \strlen($header);
            }

            if (\is_resource($target)) {
                return (int) \fwrite($target, $header);
            }

            /** @var callable $target */
            return (int) $target($curl, $header);
        };
    }

    /**
     * Prepare the handle for the next try and return the error of this one.
     *
     * @param \CurlHandle $curl
     *
     * @return string an empty string if every redirect was followed
     */
    public function finish(\CurlHandle $curl): string
    {
        $error = $this->blockedLocation === '' ? '' : 'The redirect to ' . $this->blockedLocation . ' was not followed, because the body of the request would be sent to another host (CURLOPT_UNRESTRICTED_AUTH allows it)';

        if ($this->isOtherHost) {
            \curl_setopt($curl, \CURLOPT_HTTPHEADER, $this->headers);
            \curl_setopt($curl, \CURLOPT_MAXREDIRS, $this->maxRedirects);
        }

        $this->sendsBody = $this->hasBody;
        $this->isOtherHost = false;
        $this->blockedLocation = '';

        return $error;
    }
}
