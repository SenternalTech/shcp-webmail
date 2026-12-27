<?php
// SPDX-License-Identifier: MIT
//
// shcp_sso is the one SHCP plugin every server enables; it must bring shcp_editor_clean,
// whose script must reach the HTML pages the compose and signature editors run on.
// Without it, no HTML editor may load at all.
// Usage: editor-clean-loaded.php PAYLOAD [--without-cleaner]
define('INSTALL_PATH', rtrim($argv[1], '/') . '/');
$without = ($argv[2] ?? '') === '--without-cleaner';
$config = sys_get_temp_dir() . '/shcp-editor-clean-' . bin2hex(random_bytes(6));
mkdir($config, 0700);
if ($without) {
    mkdir("$config/plugins");
    foreach (glob(INSTALL_PATH . 'plugins/*', GLOB_ONLYDIR) as $dir) {
        if (basename($dir) !== 'shcp_editor_clean') {
            symlink($dir, "$config/plugins/" . basename($dir));
        }
    }
    define('RCUBE_PLUGINS_DIR', "$config/plugins/");
}
copy(INSTALL_PATH . 'config/defaults.inc.php', "$config/defaults.inc.php");
copy(INSTALL_PATH . 'config/mimetypes.php', "$config/mimetypes.php");
file_put_contents("$config/config.inc.php", "<?php\n\$config = ['db_dsnw' => 'sqlite:///$config/db.sqlite?mode=0600', 'des_key' => '" . bin2hex(random_bytes(12)) . "', 'plugins' => [], 'log_driver' => 'stdout'];\n");
putenv("ROUNDCUBE_CONFIG_DIR=$config");
register_shutdown_function(function () use ($config) {
    array_map('unlink', glob("$config/plugins/*"));
    @rmdir("$config/plugins");
    array_map('unlink', glob("$config/*"));
    rmdir($config);
});
require INSTALL_PATH . 'program/include/clisetup.php';

$rc = rcmail::get_instance();
$rc->output = new rcmail_output_html('mail', false);
$rc->plugins->output = $rc->output;
$rc->plugins->load_plugin('shcp_sso');
$editor = $rc->plugins->exec_hook('html_editor', ['mode' => '']);

if ($without) {
    if (empty($editor['abort'])) {
        fwrite(STDERR, "FAIL: without shcp_editor_clean, shcp_sso still lets the HTML editor load\n");
        exit(1);
    }
    echo "ok   without shcp_editor_clean there is no HTML editor\n";
    exit(0);
}
if (!empty($editor['abort'])) {
    fwrite(STDERR, "FAIL: shcp_sso refuses the HTML editor although shcp_editor_clean loaded\n");
    exit(1);
}

$scripts = (new ReflectionProperty($rc->output, 'script_files'))->getValue($rc->output);
if (!in_array('shcp_editor_clean', $rc->plugins->loaded_plugins(), true)
    || !preg_grep('~^plugins/shcp_editor_clean/shcp_editor_clean\.js~', $scripts['head_bottom'] ?? [])) {
    fwrite(STDERR, "FAIL: loading shcp_sso does not put shcp_editor_clean.js on the page\n");
    exit(1);
}
echo "ok   shcp_sso brings shcp_editor_clean.js\n";

passthru(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__FILE__) . ' ' . escapeshellarg(INSTALL_PATH) . ' --without-cleaner', $rc);
exit($rc);
