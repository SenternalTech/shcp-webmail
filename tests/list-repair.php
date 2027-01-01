<?php
// SPDX-License-Identifier: MIT
//
// The assembled payload's rcube_washtml::fix_broken_lists(): a list that stands between two
// items moves into the item before it, everything else stays, and long lists are finished in
// time. Usage: list-repair.php PAYLOAD
require rtrim($argv[1], '/') . '/program/lib/Roundcube/rcube_washtml.php';

$cases = [
    'no list' => ['<p>a</p> < b', '<p>a</p> < b'],
    'list in an item' => ['<ul><li>a<ul><li>b</li></ul></li></ul>', '<ul><li>a<ul><li>b</li></ul></li></ul>'],
    'list after an item' => ['<ul><li>a</li><ul><li>b</li></ul>c</ul>', '<ul><li>a<ul><li>b</li></ul></li>c</ul>'],
    'other kind, upper case' => ['<OL type=1><LI>a</LI> <UL class="x"><LI>b</LI></UL><LI>c</LI></OL>', '<OL type=1><LI>a<UL class="x"><LI>b</LI></UL></LI> <LI>c</LI></OL>'],
    'two lists after an item' => ['<ul><li>a</li><ol>1</ol>x<ol>2</ol>y</ul>', '<ul><li>a<ol>2</ol><ol>1</ol></li>xy</ul>'],
    'list before the first item' => ['<ul><ul><li>a</li></ul></ul>', '<ul><ul><li>a</li></ul></ul>'],
    'list without an end' => ['<ul><li>a</li><ol><li>b', '<ul><li>a</li><ol><li>b'],
    'end tag without an end' => ['<ul><li>a</li><ol><li>b</li></ol', '<ul><li>a</li><ol><li>b</li></ol'],
];
$n = 30000;
$cases['many lists'] = [str_repeat('<ul><li>a</li></ul>', $n), str_repeat('<ul><li>a</li></ul>', $n)];
$cases['many levels'] = [str_repeat('<ul><li>', $n) . str_repeat('</li></ul>', $n), str_repeat('<ul><li>', $n) . str_repeat('</li></ul>', $n)];
$cases['many lists after an item'] = [str_repeat('<ul><li>a</li><ul><li>b</li></ul></ul>', $n), str_repeat('<ul><li>a<ul><li>b</li></ul></li></ul>', $n)];

foreach ($cases as $name => [$html, $expected]) {
    set_time_limit(5);
    rcube_washtml::fix_broken_lists($html);
    if ($html !== $expected) {
        fwrite(STDERR, "FAIL $name: " . substr($html, 0, 200) . "\n");
        exit(1);
    }
    echo "PASS $name\n";
}
