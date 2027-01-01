<?php
// SPDX-License-Identifier: MIT
//
// The assembled payload has one password driver: shcp_sso's session check and Roundcube's
// password plugin load the same class in one request, whichever of them comes first.
// Usage: one-driver.php PAYLOAD
if (!isset($argv[2])) {
    foreach (['password shcp_sso', 'shcp_sso password'] as $order) {
        passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg($argv[1]) . " $order", $status);
        if ($status !== 0) {
            fwrite(STDERR, "FAIL: $order\n");
            exit(1);
        }
        echo "PASS: $order\n";
    }
    exit(0);
}

$work = sys_get_temp_dir() . '/shcp-one-driver-' . bin2hex(random_bytes(8));
mkdir($work, 0700);
register_shutdown_function(static function () use ($work) {
    array_map('unlink', glob("$work/*"));
    rmdir($work);
});
define('INSTALL_PATH', realpath($argv[1]) . '/');
define('RCMAIL_CONFIG_DIR', $work);
copy(INSTALL_PATH . 'config/defaults.inc.php', "$work/defaults.inc.php");
file_put_contents("$work/token", str_repeat('0', 32));
// Port 1 answers nothing: the check is over as soon as the driver is loaded.
file_put_contents("$work/config.inc.php", '<?php $config = ' . var_export([
    'password_driver' => 'shcp', 'log_dir' => $work, 'temp_dir' => $work, 'db_dsnw' => 'sqlite:///:memory:',
    'shcp_password_token_file' => "$work/token", 'shcp_sso_session_endpoint' => 'https://127.0.0.1:1/',
], true) . ';');
require INSTALL_PATH . 'program/include/iniset.php';

$rcmail = rcmail::get_instance();
foreach (array_slice($argv, 2) as $name) {
    require_once INSTALL_PATH . "plugins/$name/$name.php";
    $plugin = new $name($rcmail->plugins);
    if ($name === 'password') {
        (new ReflectionProperty($plugin, 'rc'))->setValue($plugin, $rcmail);
        $driver = (new ReflectionMethod($plugin, '_load_driver'))->invoke($plugin);
        if (!$driver instanceof rcube_shcp_password) {
            exit(1);
        }
    } else {
        (new ReflectionMethod($plugin, 'ask_session_status'))->invoke($plugin, 'token');
    }
    if (!class_exists('rcube_shcp_password', false)) {
        fwrite(STDERR, "$name did not load the driver\n");
        exit(1);
    }
}
