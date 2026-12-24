<?php
// SPDX-License-Identifier: MIT

// Just enough IMAP for Roundcube to sign in and draw an empty mailbox. SASL PLAIN only, as the
// SSO master proxies in; each sign-in's authzid (the mailbox) is appended to the log.
// args: <port> <log>
[, $port, $log] = $argv;
$server = stream_socket_server('tcp://127.0.0.1:' . $port, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "listen: $errstr\n");
    exit(1);
}
touch($log);
/** @var array<int, array{socket: resource, buffer: string, tag: ?string}> $clients */
$clients = [];
while (true) {
    $read = array_merge([$server], array_column($clients, 'socket'));
    $none = null;
    if (stream_select($read, $none, $none, null) === false) {
        exit(1);
    }
    foreach ($read as $socket) {
        if ($socket === $server) {
            $new = stream_socket_accept($server);
            fwrite($new, "* OK [CAPABILITY IMAP4rev1 AUTH=PLAIN SASL-IR] ready\r\n");
            $clients[(int) $new] = ['socket' => $new, 'buffer' => '', 'tag' => null];
            continue;
        }
        $id = (int) $socket;
        $chunk = fread($socket, 8192);
        if ($chunk === '' || $chunk === false) {
            fclose($socket);
            unset($clients[$id]);
            continue;
        }
        $clients[$id]['buffer'] .= $chunk;
        while (isset($clients[$id]) && ($end = strpos($clients[$id]['buffer'], "\r\n")) !== false) {
            $line = substr($clients[$id]['buffer'], 0, $end);
            $clients[$id]['buffer'] = substr($clients[$id]['buffer'], $end + 2);
            $sasl = null;
            if ($clients[$id]['tag'] !== null) {
                $tag = $clients[$id]['tag'];
                $clients[$id]['tag'] = null;
                $sasl = $line;
                $command = 'AUTHENTICATE';
            } else {
                [$tag, $command, $rest] = explode(' ', $line . '  ', 3);
                $command = strtoupper($command);
                if ($command === 'AUTHENTICATE') {
                    $sasl = explode(' ', trim($rest))[1] ?? null;
                    if ($sasl === null) {
                        $clients[$id]['tag'] = $tag;
                        fwrite($socket, "+ \r\n");
                        continue;
                    }
                }
            }
            $out = '';
            switch ($command) {
                case 'AUTHENTICATE':
                    file_put_contents($log, explode("\0", (string) base64_decode($sasl))[0] . "\n", FILE_APPEND);
                    break;
                case 'CAPABILITY':
                    $out = "* CAPABILITY IMAP4rev1 NAMESPACE\r\n";
                    break;
                case 'NAMESPACE':
                    $out = "* NAMESPACE ((\"\" \"/\")) NIL NIL\r\n";
                    break;
                case 'LIST':
                case 'LSUB':
                    $out = "* $command (\\HasNoChildren) \"/\" INBOX\r\n";
                    break;
                case 'SELECT':
                case 'EXAMINE':
                    $out = "* FLAGS (\\Seen)\r\n* 0 EXISTS\r\n* 0 RECENT\r\n* OK [UIDVALIDITY 1] ok\r\n* OK [UIDNEXT 1] ok\r\n";
                    break;
                case 'STATUS':
                    $out = "* STATUS INBOX (MESSAGES 0 UNSEEN 0 UIDNEXT 1 UIDVALIDITY 1)\r\n";
                    break;
                case 'SEARCH':
                    $out = "* SEARCH\r\n";
                    break;
            }
            fwrite($socket, $out . $tag . " OK done\r\n");
            if ($command === 'LOGOUT') {
                fclose($socket);
                unset($clients[$id]);
            }
        }
    }
}
