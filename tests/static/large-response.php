<?php

declare(strict_types=1);

// "bytes": the size of the decoded body, "gzip": how it is sent, "spaces": the length of a cookie name

if (isset($_GET['spaces'])) {
    \header('Set-Cookie: first=1', false);
    \header('Set-Cookie:' . \str_repeat(' ', (int) $_GET['spaces']) . '=;', false);
    \header('Set-Cookie:' . \str_repeat(' ', (int) $_GET['spaces']) . '=;', false);
    \header('Set-Cookie:  last = 2 ; path=/', false);
}

if (isset($_GET['status'])) {
    \http_response_code((int) $_GET['status']);
}

\header('Content-Type: text/plain');

$body = \str_repeat('a', (int) ($_GET['bytes'] ?? 0));
if (isset($_GET['gzip'])) {
    $body = (string) \gzencode($body);
    \header('Content-Encoding: gzip');
}

\header('Content-Length: ' . \strlen($body));
echo $body;
