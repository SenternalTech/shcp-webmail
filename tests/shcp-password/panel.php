<?php
// SPDX-License-Identifier: MIT
// The panel's side for messages.sh: keeps the request body, answers what the test wrote.
$work = getenv('WORK');
file_put_contents("$work/request", file_get_contents('php://input'));
[$status, $body] = json_decode(file_get_contents("$work/answer"), true);
http_response_code($status);
header('Content-Type: application/json');
echo $body;
