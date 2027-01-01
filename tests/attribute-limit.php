<?php
// SPDX-License-Identifier: MIT
//
// The assembled payload's rcube_washtml keeps the first 200 attributes of an element, and the
// text and the other elements of the message. Usage: attribute-limit.php PAYLOAD
define('INSTALL_PATH', rtrim($argv[1], '/') . '/');
define('RCUBE_INSTALL_PATH', INSTALL_PATH);
require INSTALL_PATH . 'vendor/autoload.php';
require INSTALL_PATH . 'program/lib/Roundcube/bootstrap.php';

$names = static function ($from, $to, $prefix = 'a') {
    return " $prefix" . implode("=\"1\" $prefix", range($from, $to)) . '="1"';
};
$cases = [
    'ordinary tag' => ['<p class="x" title="t">b</p>', '<p class="x" title="t">b</p>'],
    '200 attributes' => ['<p' . $names(1, 199) . ' class="x">b</p>', '<p class="x">b</p>'],
    '201 attributes' => ['<p' . $names(1, 200) . ' class="x">b</p><i class="y">c</i>', '<p>b</p><i class="y">c</i>'],
    'two body tags' => ['<body' . $names(1, 150) . '><body' . $names(151, 300) . ' class="x">b', 'b'],
    'many attributes' => ['<p' . $names(1, 50000) . '>b</p>', '<p>b</p>'],
    'many declarations' => ['<svg' . $names(1, 10000, 'xmlns:a') . '></svg>b', '<svg></svg>b'],
];

foreach ($cases as $name => [$html, $expected]) {
    set_time_limit(5);
    $washer = new rcube_washtml(['show_washed' => false, 'add_comments' => false]);
    $washer->add_callback('body', static function ($tag, $attribs, $content) {
        return "<div$attribs>$content</div>";
    });
    $result = $washer->wash('<html><body>' . $html . '</body></html>');
    if ($result !== "<div>$expected</div>") {
        fwrite(STDERR, "FAIL $name: " . substr($result, 0, 200) . "\n");
        exit(1);
    }
    echo "PASS $name\n";
}
