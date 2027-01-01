<?php
// SPDX-License-Identifier: MIT
//
// The assembled payload's rcmail_action_mail_index::wash_html(): the element that stands for
// <body> keeps the class or id that the style rules of the message are bound to.
// Usage: body-class.php PAYLOAD
$config = sys_get_temp_dir() . '/body-class-' . getmypid();
mkdir($config, 0700);
define('INSTALL_PATH', rtrim($argv[1], '/') . '/');
copy(INSTALL_PATH . 'config/defaults.inc.php', "$config/defaults.inc.php");
file_put_contents("$config/config.inc.php", "<?php\n\$config = ['db_dsnw' => 'sqlite::memory:', 'plugins' => []];\n");
register_shutdown_function(static function () use ($config) {
    array_map('unlink', glob("$config/*"));
    rmdir($config);
});
putenv("ROUNDCUBE_CONFIG_DIR=$config");
require INSTALL_PATH . 'program/include/clisetup.php';
$rcmail = rcmail::get_instance();
$rcmail->output = new rcmail_output_html('mail', false);

$view  = ['css_prefix' => 'v1', 'container_id' => 'part1', 'body_class' => 'rcmBody'];
$reply = ['css_prefix' => 'v1', 'container_id' => 'part1'];
$cases = [
    'view, plain body' => [$view, '', 'class="rcmBody" id="part1"'],
    'view, class' => [$view, ' class="main wide"', 'class="rcmBody v1main v1wide" id="part1"'],
    'view, our class name' => [$view, ' CLASS="rcmBody"', 'class="rcmBody v1rcmBody" id="part1"'],
    'view, empty class' => [$view, ' class=""', 'class="rcmBody" id="part1"'],
    'view, id' => [$view, ' id="top"', 'class="rcmBody" id="v1top"'],
    'view, class and id' => [$view, ' id="top" class="main"', 'class="rcmBody v1main" id="v1top"'],
    'reply, plain body' => [$reply, '', 'id="part1"'],
    'reply, class' => [$reply, ' class="main"', 'id="part1" class="v1main"'],
    'reply, id' => [$reply, ' id="top"', 'id="part1"'],
    'reply, class and id' => [$reply, ' class="main" id="top"', 'id="part1" class="v1main"'],
    'no container' => [['css_prefix' => 'v1'], ' class="main" id="top"', 'class="v1main" id="v1top"'],
];

foreach ($cases as $name => [$params, $attribs, $expected]) {
    $html   = "<html><body$attribs><p>b</p></body></html>";
    $result = rcmail_action_mail_index::wash_html($html, $params + ['safe' => false, 'add_comments' => false]);
    if (trim($result) !== "<div $expected><p>b</p></div>") {
        fwrite(STDERR, "FAIL $name: $result\n");
        exit(1);
    }
    echo "PASS $name\n";
}
