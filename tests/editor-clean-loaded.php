<?php
// SPDX-License-Identifier: MIT
//
// shcp_sso is the one SHCP plugin every server enables; it must bring shcp_editor_clean,
// whose script must reach the HTML pages the compose and signature editors run on.
// Usage: editor-clean-loaded.php PAYLOAD
define('INSTALL_PATH', rtrim($argv[1], '/') . '/');
$config = sys_get_temp_dir() . '/shcp-editor-clean-' . bin2hex(random_bytes(6));
mkdir($config, 0700);
copy(INSTALL_PATH . 'config/defaults.inc.php', "$config/defaults.inc.php");
copy(INSTALL_PATH . 'config/mimetypes.php', "$config/mimetypes.php");
file_put_contents("$config/config.inc.php", "<?php\n\$config = ['db_dsnw' => 'sqlite:///$config/db.sqlite?mode=0600', 'des_key' => '" . bin2hex(random_bytes(12)) . "', 'plugins' => [], 'log_driver' => 'stdout'];\n");
putenv("ROUNDCUBE_CONFIG_DIR=$config");
register_shutdown_function(fn() => array_map('unlink', glob("$config/*")) && rmdir($config));
require INSTALL_PATH . 'program/include/clisetup.php';

$rc = rcmail::get_instance();
$rc->output = new rcmail_output_html('mail', false);
$rc->plugins->output = $rc->output;
$rc->plugins->load_plugin('shcp_sso');

$scripts = (new ReflectionProperty($rc->output, 'script_files'))->getValue($rc->output);
if (!in_array('shcp_editor_clean', $rc->plugins->loaded_plugins(), true)
    || !preg_grep('~^plugins/shcp_editor_clean/shcp_editor_clean\.js~', $scripts['head_bottom'] ?? [])) {
    fwrite(STDERR, "FAIL: loading shcp_sso does not put shcp_editor_clean.js on the page\n");
    exit(1);
}
echo "ok   shcp_sso brings shcp_editor_clean.js\n";
