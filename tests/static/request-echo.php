<?php

declare(strict_types=1);

if (isset($_GET['sleep_ms'])) {
    \usleep(1000 * (int) $_GET['sleep_ms']);
}

if (isset($_GET['status'])) {
    \http_response_code((int) $_GET['status']);
}

if (isset($_GET['redirect']) && (int) $_GET['redirect'] > 0) {
    \header('Location: /request-echo.php?redirect=' . ((int) $_GET['redirect'] - 1), true, 302);

    exit;
}

if (isset($_GET['location'])) {
    \header('Location: ' . (string) $_GET['location'], true, (int) ($_GET['code'] ?? 302));
    if (!isset($_GET['digest'])) {
        exit;
    }
}

if (isset($_GET['cookie'])) {
    \header('Set-Cookie: ' . (string) $_GET['cookie']);
}

if (isset($_GET['digest'])) {
    $authorization = (string) ($_SERVER['HTTP_AUTHORIZATION'] ?? $_SERVER['PHP_AUTH_DIGEST'] ?? '');
    if (\stripos($authorization, 'Digest ') !== 0 && \stripos($authorization, 'username=') === false) {
        \http_response_code(401);
        \header('WWW-Authenticate: Digest realm="httpful", qop="auth", nonce="httpful-nonce", opaque="httpful-opaque"');

        exit;
    }
}

$headers = [];
foreach ($_SERVER as $key => $value) {
    if (\strpos($key, 'HTTP_') === 0) {
        $headers[\strtolower(\str_replace('_', '-', \substr($key, 5)))] = $value;
    }
}
if (isset($_SERVER['CONTENT_TYPE'])) {
    $headers['content-type'] = $_SERVER['CONTENT_TYPE'];
}

$echo = [
    'method'   => $_SERVER['REQUEST_METHOD'],
    'protocol' => $_SERVER['SERVER_PROTOCOL'],
    'uri'      => $_SERVER['REQUEST_URI'],
    'headers'  => $headers,
    'body'     => (string) \file_get_contents('php://input'),
];

if (($_GET['format'] ?? '') === 'xml') {
    \header('Content-Type: application/xml');
    echo '<echo method="' . \htmlspecialchars($echo['method'], \ENT_QUOTES) . '"/>';

    exit;
}

\header('Content-Type: application/json');

echo \json_encode($echo);
