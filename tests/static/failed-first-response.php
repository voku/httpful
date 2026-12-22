<?php

declare(strict_types=1);

// "id": the first requests with an id fail ("fail": 503 or gzip, "fails": how many), the next one gets "bytes" digits, also
// a part of them, and then it starts again

$counter = \sys_get_temp_dir() . '/httpful-failed-' . \md5((string) $_GET['id']);
$failed = \is_file($counter) ? (int) \file_get_contents($counter) : 0;

if ($failed < (int) ($_GET['fails'] ?? 1)) {
    \file_put_contents($counter, (string) ($failed + 1));

    if ($_GET['fail'] === 'gzip') {
        \header('Content-Encoding: gzip');
    } else {
        \http_response_code(503);
    }
    echo \str_repeat('error ', 150);

    return;
}

\unlink($counter);

$body = \substr(\str_repeat('0123456789', (int) $_GET['bytes']), 0, (int) $_GET['bytes']);
if (\preg_match('/^bytes=(\d+)-$/', $_SERVER['HTTP_RANGE'] ?? '', $range) === 1) {
    \http_response_code(206);
    $body = \substr($body, (int) $range[1]);
}

\header('Content-Type: text/plain');
echo $body;
