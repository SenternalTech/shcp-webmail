<?php
// SPDX-License-Identifier: MIT

// The panel's /api/internal/mail/sso-session for as many questions as asked: 410 for a token
// whose `ws` is listed in the ended file, the forced status when there is one, else 200.
// args: <port> <cert> <key> <dir>  (dir: ended, status, asked)
[, $port, $cert, $key, $dir] = $argv;
$ctx = stream_context_create(['ssl' => ['local_cert' => $cert, 'local_pk' => $key, 'verify_peer' => false]]);
$server = stream_socket_server('ssl://127.0.0.1:' . $port, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if ($server === false) {
    fwrite(STDERR, "listen: $errstr\n");
    exit(1);
}
touch($dir . '/asked');
while (true) {
    $conn = @stream_socket_accept($server, 3600);
    if ($conn === false) {
        continue;
    }
    $request = '';
    while (!preg_match('/\r\n\r\n.*"token".*\}\z/s', $request) && ($chunk = fread($conn, 8192)) !== false && $chunk !== '') {
        $request .= $chunk;
    }
    $body = json_decode(substr($request, (int) strpos($request, "\r\n\r\n") + 4), true);
    $claim = json_decode((string) base64_decode(explode('.', (string) ($body['token'] ?? ''))[0]), true);
    $ws = (string) ($claim['ws'] ?? '');
    file_put_contents($dir . '/asked', $ws . "\n", FILE_APPEND);
    $forced = trim((string) @file_get_contents($dir . '/status'));
    $ended = in_array($ws, @file($dir . '/ended', FILE_IGNORE_NEW_LINES) ?: [], true);
    fwrite($conn, 'HTTP/1.0 ' . ($forced !== '' ? $forced : ($ended ? '410' : '200')) . " X\r\n\r\n{}");
    fclose($conn);
}
