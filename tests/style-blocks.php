<?php
// SPDX-License-Identifier: MIT
//
// The assembled payload's rcube_utils::mod_css_styles(): every block keeps its place and its
// allowed rules, and a style sheet with many blocks is finished in time.
// Usage: style-blocks.php PAYLOAD
define('INSTALL_PATH', rtrim($argv[1], '/') . '/');
define('RCUBE_INSTALL_PATH', INSTALL_PATH);
require INSTALL_PATH . 'vendor/autoload.php';
require INSTALL_PATH . 'program/lib/Roundcube/bootstrap.php';

$n = 200000;
$cases = [
    'two rules' => ['p { color: red } .a, b { top: 1px }', '#c p { color: red; } #c .va, #c b { top: 1px; }'],
    'block in a block' => ['@media print { p { color: red } } i { top: 0 }', '@media print { #c p { color: red; } } #c i { top: 0; }'],
    'empty block' => ['p {} b { top: 0 }', '#c p {} #c b { top: 0; }'],
    'block without an end' => ['p { color: red', '#c p { color: red; }'],
    'text after the last block' => ['p { top: 0 } b', '#c p { top: 0; } #c b'],
    'many blocks' => [str_repeat('p{}', $n), str_repeat('#c p{}', $n)],
];

foreach ($cases as $name => [$css, $expected]) {
    set_time_limit(5);
    $result = rcube_utils::mod_css_styles($css, 'c', false, 'v');
    if ($result !== $expected) {
        fwrite(STDERR, "FAIL $name: " . substr($result, 0, 200) . "\n");
        exit(1);
    }
    echo "PASS $name\n";
}
