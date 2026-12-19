<?php
// SPDX-License-Identifier: MIT
//
// shcp_sso composes against Roundcube's real rcube_plugin (PHP 8.4 forbids a child
// adding a type to an inherited untyped property, a fatal `php -l` cannot see:
// shcp-installer#492), and declares no $task of its own, so rcube_plugin_api runs
// it on every task: a `$task = 'login'` skips it on the mail task and the
// post-hand-off reconnect fails with an empty password (shcp-master#1635). Its
// directory states the MIT grant an in-process plugin of GPL Roundcube needs.
// Moved from shcp-installer tests/unit/test_shcp_sso_typed_property.sh
// (shcp-master#5390 B3), which tested a stale samples/ copy against a stand-in base.
// Run as `php tests/shcp-sso/composition.php`; exits non-zero on the first failed check.

function check(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: $message\n");
        exit(1);
    }
    echo "PASS: $message\n";
}

$dir = __DIR__ . '/../../plugins/shcp_sso';
require __DIR__ . '/../../program/lib/Roundcube/rcube_plugin.php';
require $dir . '/shcp_sso.php';

check(class_exists('shcp_sso', false) && is_subclass_of('shcp_sso', 'rcube_plugin'), 'shcp_sso composes against the real rcube_plugin');
$task = new ReflectionProperty('shcp_sso', 'task');
check($task->getDeclaringClass()->getName() === 'rcube_plugin', 'shcp_sso declares no $task, so it runs on every task (shcp-master#1635)');
foreach ((new ReflectionClass('shcp_sso'))->getProperties() as $p) {
    if ($p->getDeclaringClass()->getName() !== 'shcp_sso' || !property_exists('rcube_plugin', $p->getName())) {
        continue;
    }
    $parent = new ReflectionProperty('rcube_plugin', $p->getName());
    check($parent->hasType() || !$p->hasType(), "shcp_sso::\${$p->getName()} adds no type to rcube_plugin's untyped property");
}
$license = (string) @file_get_contents($dir . '/LICENSE');
check(str_starts_with($license, "MIT License\n") && str_contains($license, 'Permission is hereby granted, free of charge'), 'plugins/shcp_sso/LICENSE is the MIT grant');
check(str_contains((string) file_get_contents($dir . '/shcp_sso.php'), '@license MIT'), 'shcp_sso.php carries @license MIT');
echo "Passed\n";
