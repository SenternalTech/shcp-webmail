<?php
// SPDX-License-Identifier: MIT
//
// TinyMCE 5.10.9 has no free fix for GHSA-vg35-5wq7-3x7w, GHSA-q742-qvgc-gc2f and
// GHSA-w9jx-4g6g-rp7x, so shcp-webmail relies on Roundcube's washer: foreign HTML on every
// path into the compose editor must reach it without data-mce-* attributes, noscript or
// media embeds. Runs the assembled payload's own washer. Usage: editor-wash.php PAYLOAD
define('INSTALL_PATH', rtrim($argv[1], '/') . '/');
$config = sys_get_temp_dir() . '/shcp-editor-wash-' . bin2hex(random_bytes(6));
mkdir($config, 0700);
copy(INSTALL_PATH . 'config/defaults.inc.php', "$config/defaults.inc.php");
copy(INSTALL_PATH . 'config/mimetypes.php', "$config/mimetypes.php");
file_put_contents("$config/config.inc.php", "<?php\n\$config = ['db_dsnw' => 'sqlite:///$config/db.sqlite?mode=0600', 'des_key' => '" . bin2hex(random_bytes(12)) . "', 'plugins' => [], 'log_driver' => 'stdout'];\n");
putenv("ROUNDCUBE_CONFIG_DIR=$config");
register_shutdown_function(fn() => array_map("unlink", glob("$config/*")) && rmdir($config));
require INSTALL_PATH . 'program/include/clisetup.php';
$rc = rcmail::get_instance();
$rc->output = new rcmail_output_html('mail', false);

final class editor_paths extends rcmail_action_mail_compose
{
    public static function part(string $body, string $mode, bool $safe, array $params = []): string
    {
        self::$COMPOSE = ['mode' => $mode];
        self::$MESSAGE = (object) ['is_safe' => $safe];
        self::$CID_MAP = [];
        return self::prepare_html_body($body, $params);
    }
}

$samples = [
    'vg35 iframe object' => '<img class="mce-object mce-object-iframe" data-mce-object="iframe" data-mce-p-src="javascript:alert(1)" src="data:image/gif;base64,R0lGODlhAQABAAAAACw=">',
    'vg35 script object' => '<img data-mce-object="script" data-mce-html="%3Cscript%3Ealert(1)%3C%2Fscript%3E">',
    'vg35 video srcdoc' => '<span class="mce-preview-object" data-mce-object="video" data-mce-p-srcdoc="&lt;script&gt;alert(1)&lt;/script&gt;" data-mce-html="x"></span>',
    'vg35 upper case' => '<IMG DATA-MCE-OBJECT="iframe" DATA-MCE-P-SRC="javascript:alert(1)">',
    'q742 href' => '<a href="https://example.com/" data-mce-href="javascript:alert(1)">x</a>',
    'q742 src' => '<img src="https://example.com/a.png" data-mce-src="javascript:alert(1)">',
    'q742 style' => '<p style="color:red" data-mce-style="background:url(javascript:alert(1))">x</p>',
    'q742 unquoted' => '<a href=https://example.com/ data-mce-href=javascript:alert(1)>x</a>',
    'q742 entity name' => '<a href="https://example.com/" data&#45;mce&#45;href="javascript:alert(1)">x</a>',
    'w9jx noscript title' => '<noscript><p title="</noscript><img src=x onerror=alert(1)>"></p></noscript>',
    'w9jx nested' => '<div><noscript><noscript><img src=x onerror=alert(1)></noscript></noscript></div>',
    'w9jx upper case' => '<NoScript><style></NoScript><img src=x onerror=alert(1)></style></NoScript>',
    'w9jx broken tag' => '<noscript<img src=x onerror=alert(1)>><noscript/><img src=x onerror=alert(2)>',
    'v98h protected comment' => '<!--mce:protected %3Cscript%3Ealert(1)%3C%2Fscript%3E--><p>x</p>',
    'media embeds' => '<iframe src="https://example.com/"></iframe><object data="x.swf"></object><embed src="x.swf"><video src="x.mp4" poster="x"></video><audio src="x.mp3"></audio><script>alert(1)</script>',
    'svg data-mce' => '<svg><a data-mce-href="javascript:alert(1)"><text>x</text></a></svg>',
    'whole document' => '<html><head><meta charset="utf-8"><script>alert(1)</script></head><body data-mce-style="x" onload="alert(1)"><noscript>n</noscript><p data-mce-bogus="1">x</p></body></html>',
];

$paths = [];
foreach ([false, true] as $safe) {
    $s = $safe ? 'remote allowed' : 'remote blocked';
    $paths["reply ($s)"] = fn($h) => editor_paths::part($h, rcmail_sendmail::MODE_REPLY, $safe);
    $paths["forward ($s)"] = fn($h) => editor_paths::part($h, rcmail_sendmail::MODE_FORWARD, $safe);
    $paths["edit as new ($s)"] = fn($h) => editor_paths::part($h, rcmail_sendmail::MODE_EDIT, $safe);
    $paths["open draft ($s)"] = fn($h) => editor_paths::part($h, rcmail_sendmail::MODE_DRAFT, $safe);
}
$paths['body in a compose URL'] = fn($h) => editor_paths::part($h, '', false, ['safe' => false]);
$paths['HTML signature / canned response'] = fn($h) => rcmail_action_settings_index::wash_html($h);

// What reaches the editor is judged as a DOM, parsed as HTML5 the way a browser and TinyMCE parse it:
// text inside an attribute is inert. Dom\HTMLDocument does not depend on the host's libxml.
function through(string $html): ?string
{
    $doc = Dom\HTMLDocument::createFromString('<!DOCTYPE html><body>' . $html, LIBXML_NOERROR);
    foreach ((new Dom\XPath($doc))->query('//comment()') as $comment) {
        return 'comment ' . trim($comment->data);
    }
    foreach ($doc->body->querySelectorAll('*') as $node) {
        $tag = strtolower($node->localName);
        if (in_array($tag, ['noscript', 'iframe', 'object', 'embed', 'script', 'frame', 'frameset', 'source', 'param', 'track', 'base', 'meta'], true)) {
            return "element $tag";
        }
        foreach ($node->attributes as $attr) {
            $name = strtolower($attr->name);
            if (str_starts_with($name, 'data-') || str_starts_with($name, 'on') || in_array($name, ['srcdoc', 'formaction'], true)
                || in_array($tag, ['video', 'audio'], true)
                || preg_match('/^\s*(javascript|vbscript|data:text)/i', $attr->value)) {
                return "attribute $tag $name=\"{$attr->value}\"";
            }
        }
    }
    return null;
}

// The judge must pass clean HTML and catch the samples themselves, or a pass here proves nothing.
if (($why = through('<div id="x"><p class="a" title="&lt;/noscript&gt;">x</p><img src="https://example.com/a.png" alt="a" /><video></video></div>')) !== null) {
    fwrite(STDERR, "judge flags clean HTML: $why\n");
    exit(1);
}
$caught = count(array_filter($samples, fn($html) => through($html) !== null));
if ($caught < count($samples) - 1) {
    fwrite(STDERR, "judge catches only $caught of " . count($samples) . " unwashed samples\n");
    exit(1);
}

$failed = 0;
foreach ($paths as $path => $wash) {
    foreach ($samples as $name => $html) {
        $out = $wash($html);
        if (($why = through($out)) !== null) {
            $failed++;
            fwrite(STDERR, "THROUGH $path / $name: $why\n  $out\n");
        }
    }
}
printf("%d paths x %d samples, %d through\n", count($paths), count($samples), $failed);
exit($failed ? 1 : 0);
