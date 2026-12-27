<?php
// SPDX-License-Identifier: MIT
//
// A browser that sends no Sec-Fetch-Site (Safari before 16.4) cannot prove the
// hand-off POST came from the mail sign-in on mail.<domain>: its Origin is that
// host, which is neither the panel's origin nor a listed panel host. Such a
// hand-off is not refused into a dead end; it gets a click-through, as the panel
// does for a GET it did not send (shcp-base #7811): a page naming the mailbox
// whose button re-posts the token with Roundcube's own session-bound request
// token. A browser that sends Sec-Fetch-Site never gets it.
// Run as `php tests/shcp-click-through.php`; exits non-zero on the first failed check.

class rcube_plugin
{
    public array $hooks = [];

    public function require_plugin($name): bool
    {
        return true;
    }

    public function add_hook(string $name, array $callback): void
    {
        $this->hooks[$name][] = $callback;
    }
}

class rcube
{
    public static array $errors = [];

    public static function write_log(string $name, string $message): void
    {
    }

    public static function raise_error(array $error, bool $log = false, bool $terminate = false): void
    {
        self::$errors[] = $error['message'] ?? '';
    }
}

class rcube_utils
{
    public const INPUT_GET = 1;
    public const INPUT_POST = 2;

    public static function get_input_string(string $name, int $source): string
    {
        $value = ($source & self::INPUT_POST) ? ($_POST[$name] ?? null) : ($_GET[$name] ?? null);

        return is_string($value) ? $value : '';
    }
}

class TestConfig
{
    public function __construct(public array $values)
    {
    }

    public function get(string $name, mixed $default = null): mixed
    {
        return array_key_exists($name, $this->values) ? $this->values[$name] : $default;
    }
}

class rcmail
{
    public string $task = 'login';
    public static self $instance;
    /** What Roundcube's check_request() would answer: the POST's _token is this session's request token. */
    public bool $requestValid = false;

    public function __construct(public TestConfig $config)
    {
        self::$instance = $this;
    }

    public static function get_instance(): self
    {
        return self::$instance;
    }

    public function check_request(int $mode): bool
    {
        return $mode === rcube_utils::INPUT_POST && $this->requestValid;
    }

    public function get_request_token(): string
    {
        return 'session-request-token';
    }

    public function gettext(string $name): string
    {
        return ['continue' => 'Continue', 'email' => 'Email'][$name] ?? $name;
    }
}

require __DIR__ . '/../plugins/shcp_sso/shcp_sso.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$verdict = new ReflectionMethod(shcp_sso::class, 'handoff_verdict');
$decide = static function (array $config, array $server, array $post = [], bool $requestValid = false) use ($verdict): string {
    $rcmail = new rcmail(new TestConfig($config));
    $rcmail->requestValid = $requestValid;
    $_SERVER = $server;
    $_POST = $post;

    return $verdict->invoke(new shcp_sso());
};

$panel = 'https://panel.example.test';
foreach ([
    'before cutover' => ['shcp_sso_panel_hosts' => ['panel.example.test']],
    'after cutover' => ['shcp_sso_panel_hosts' => ['panel.example.test'], 'shcp_sso_panel_origin' => $panel],
] as $mode => $config) {
    $mailHost = ['HTTP_ORIGIN' => 'https://mail.customer.test'];
    $continue = ['_sso_token' => 't', '_shcp_continue' => '1', '_token' => 'session-request-token'];

    check($decide($config, ['HTTP_SEC_FETCH_SITE' => 'same-origin', 'HTTP_ORIGIN' => 'https://mail.customer.test']) === 'accept', "$mode: a modern browser's same-origin hand-off is accepted");
    check($decide($config, $mailHost) === 'confirm', "$mode: no Sec-Fetch-Site from the mail host gets the click-through, not a dead end");
    check($decide($config, []) === 'confirm', "$mode: no Sec-Fetch-Site and no Origin gets the click-through");
    check($decide($config, ['HTTP_ORIGIN' => 'null']) === 'confirm', "$mode: an opaque Origin gets the click-through");
    check($decide($config, $mailHost, $continue, requestValid: true) === 'accept', "$mode: the click-through's own button is accepted");
    check($decide($config, $mailHost, $continue, requestValid: false) === 'confirm', "$mode: a continue without this session's request token is asked again");
    check($decide($config, $mailHost, ['_sso_token' => 't', '_token' => 'session-request-token'], requestValid: true) === 'confirm', "$mode: a request token alone is not the button");

    foreach (['cross-site', 'same-site', 'none'] as $site) {
        check($decide($config, ['HTTP_SEC_FETCH_SITE' => $site, 'HTTP_ORIGIN' => 'https://evil.test']) === 'refuse', "$mode: $site is refused, never offered the click-through");
        check($decide($config, ['HTTP_SEC_FETCH_SITE' => $site, 'HTTP_ORIGIN' => 'https://evil.test'], $continue, requestValid: true) === 'refuse', "$mode: $site cannot use the button either");
    }
}
echo "PASS SHCP SSO click-through verdict\n";

$page = new ReflectionMethod(shcp_sso::class, 'click_through_page');
new rcmail(new TestConfig(['product_name' => 'Mail <b>']));
$html = $page->invoke(new shcp_sso(), 'payload.sig"><x', 'a&b@customer.test');
check(preg_match('#<form method="post" action="">#', $html) === 1, 'the button posts back to the URL that was asked');
check(str_contains($html, '<input type="hidden" name="_sso_token" value="payload.sig&quot;&gt;&lt;x">'), 'the token is carried, escaped');
check(str_contains($html, '<input type="hidden" name="_token" value="session-request-token">'), 'Roundcube\'s session-bound request token is carried');
check(str_contains($html, '<input type="hidden" name="_shcp_continue" value="1">'), 'the button marks itself');
check(str_contains($html, 'a&amp;b@customer.test'), 'the mailbox is named, escaped');
check(str_contains($html, 'Mail &lt;b&gt;') && !str_contains($html, '<b>'), 'the product name is escaped');
check(str_contains($html, '>Continue</button>'), 'one Continue button');
check(!str_contains($html, '<script'), 'no script: the person clicks');
echo "PASS SHCP SSO click-through page\n";
