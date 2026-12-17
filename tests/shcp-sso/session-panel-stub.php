<?php
// SPDX-License-Identifier: MIT

// A one-shot TLS listener standing in for the panel's /api/internal/mail/sso-session
// (SC-webmail-sso-session-credential-bound). args: <port> <cert> <key> <status> <request log>
[, $port, $cert, $key, $status, $log] = $argv;
$ctx = stream_context_create(['ssl' => ['local_cert' => $cert, 'local_pk' => $key, 'verify_peer' => false]]);
$server = stream_socket_server('ssl://127.0.0.1:' . $port, $errno, $errstr, STREAM_SERVER_BIND | STREAM_SERVER_LISTEN, $ctx);
if ($server === false) {
    fwrite(STDERR, "listen: $errstr\n");
    exit(1);
}
touch($log . '.ready');
$conn = @stream_socket_accept($server, 20);
if ($conn === false) {
    exit(1);
}
$request = '';
while (!str_contains($request, "\r\n\r\n") && ($chunk = fread($conn, 8192)) !== false && $chunk !== '') {
    $request .= $chunk;
}
if (preg_match('/Content-Length: (\d+)/i', $request, $m)) {
    $body = substr($request, strpos($request, "\r\n\r\n") + 4);
    while (strlen($body) < (int) $m[1] && ($chunk = fread($conn, 8192)) !== false && $chunk !== '') {
        $body .= $chunk;
    }
    $request = substr($request, 0, strpos($request, "\r\n\r\n") + 4) . $body;
}
file_put_contents($log, $request);
fwrite($conn, 'HTTP/1.0 ' . $status . " X\r\nContent-Type: application/json\r\n\r\n{}");
fclose($conn);
