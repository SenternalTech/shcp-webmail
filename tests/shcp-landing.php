<?php
// SPDX-License-Identifier: MIT
//
// shcp_sso with Roundcube's own login form off (shcp-base#8449): no password
// sign-in is accepted, and every page that would show the form sends the browser
// to the mail sign-in instead: shcp_landing_url when set, else "/" on the host
// that served webmail (https://mail.<domain>/). There is no escape back to the
// form (_shcp_direct is gone). Logout goes to the sign-in's signed-out page.
// Run as `php tests/shcp-landing.php`; exits non-zero on the first failed check.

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
    public const INPUT_GP = 3;

    /** @var list<array{string, string, int}> */
    public static array $cookies = [];

    public static function setcookie(string $name, string $value, int $exp = 0, bool $http_only = true): void
    {
        self::$cookies[] = [$name, $value, $exp];
    }

    public static function get_input_string(string $name, int $source): string
    {
        $value = null;
        if ($source & self::INPUT_GET) {
            $value = $_GET[$name] ?? null;
        }
        if ($value === null && ($source & self::INPUT_POST)) {
            $value = $_POST[$name] ?? null;
        }

        return is_string($value) ? $value : '';
    }
}

class RedirectIssued extends Exception
{
}

class TestOutput
{
    public ?string $location = null;

    public function redirect(mixed $p, int $delay = 0, bool $secure = false): never
    {
        // rcmail::url() returns an absolute https URL unchanged; the stub pins that contract.
        if (!is_string($p) || !preg_match('#^https?://#', $p)) {
            throw new RuntimeException('redirect() was handed something other than an absolute URL');
        }
        $this->location = $p;
        throw new RedirectIssued($p);
    }

    /** rcmail_output::header(); exit follows a Location in the plugin, so the stub stops there too. */
    public function header(string $header, bool $replace = true): void
    {
        if (str_starts_with($header, 'Location: ')) {
            $this->location = substr($header, 10);
            throw new RedirectIssued($this->location);
        }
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
    public string $action = '';
    public object $user;
    public TestOutput $output;
    public static self $instance;

    public function __construct(public TestConfig $config, ?int $userId = null)
    {
        $this->user = (object) ['ID' => $userId];
        $this->output = new TestOutput();
        self::$instance = $this;
    }

    public static function get_instance(): self
    {
        return self::$instance;
    }
}

require __DIR__ . '/../plugins/shcp_sso/shcp_sso.php';

function check(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

/**
 * Runs the hooks index.php runs for a request with no Roundcube session (startup, then
 * unauthenticated just before the login page would be sent) and reports where the browser went.
 *
 * @param array<string, mixed> $config
 * @param array<string, string> $get
 * @param array<string, string> $cookies
 */
function landing_redirect(array $config, string $method = 'GET', array $get = [], string $task = 'login', string $action = '', ?int $userId = null, array $cookies = []): ?string
{
    $_GET = $get;
    $_POST = [];
    $_COOKIE = $cookies;
    $_SERVER['REQUEST_METHOD'] = $method;
    rcube::$errors = [];
    rcube_utils::$cookies = [];
    $rcmail = new rcmail(new TestConfig($config), $userId);
    $rcmail->task = $task;
    $rcmail->action = $action;
    $plugin = new shcp_sso();
    $plugin->init();
    try {
        foreach ($plugin->hooks['startup'] ?? [] as $callback) {
            $callback(['task' => $task, 'action' => $action]);
        }
        if ($userId === null) {
            foreach ($plugin->hooks['unauthenticated'] ?? [] as $callback) {
                $callback(['task' => 'login', 'error' => null, 'http_code' => 200]);
            }
        }
    } catch (RedirectIssued $redirect) {
        return $redirect->getMessage();
    }

    return null;
}

/**
 * index.php's password sign-in: the authenticate hook, then login() only when valid and not aborted.
 *
 * @return array<string, mixed>
 */
function password_login(array $config = [], ?callable $later = null): array
{
    $_GET = [];
    $_POST = ['_user' => 'alice@example.test', '_pass' => 'right password'];
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $rcmail = new rcmail(new TestConfig($config));
    $rcmail->action = 'login';
    $plugin = new shcp_sso();
    $plugin->init();
    $handlers = $plugin->hooks['authenticate'] ?? [];
    if ($later !== null) {
        $handlers[] = $later;
    }
    // rcube_plugin_api::exec_hook(): merge each result, stop only on 'break'.
    $auth = ['host' => 'localhost', 'user' => 'alice@example.test', 'pass' => 'right password', 'valid' => true, 'error' => null, 'cookiecheck' => true, 'abort' => false];
    foreach ($handlers as $callback) {
        $ret = $callback($auth);
        if (is_array($ret)) {
            $auth = $ret + $auth;
        }
        if (!empty($auth['break'])) {
            break;
        }
    }

    return $auth;
}

/**
 * @param array<string, mixed> $config
 * @param array<string, string> $cookies
 */
function logout_redirect(array $config, array $cookies = []): ?string
{
    $_COOKIE = $cookies;
    rcube::$errors = [];
    rcube_utils::$cookies = [];
    $rcmail = new rcmail(new TestConfig($config), 7);
    $rcmail->task = 'logout';
    $plugin = new shcp_sso();
    $plugin->init();
    try {
        foreach ($plugin->hooks['logout_after'] ?? [] as $callback) {
            $callback(['user' => 'alice@example.test', 'host' => 'localhost', 'lang' => 'en_US']);
        }
    } catch (RedirectIssued $redirect) {
        return $redirect->getMessage();
    }

    return null;
}

$landing = ['shcp_landing_url' => 'https://panel.example.com/mail-account'];
$signedOut = '/mail-account/webmail-signed-out';

try {
    // Hook wiring: the token check is on the login task only; the form refusal, the password refusal and
    // logout_after are on every task (a session-less request of any task is forced to login).
    new rcmail(new TestConfig([]));
    $plugin = new shcp_sso();
    $plugin->init();
    $startup = array_map(static fn (array $cb): string => $cb[1], $plugin->hooks['startup']);
    check($startup === ['check_sso_token'], 'startup: only the token check');
    check(($plugin->hooks['unauthenticated'][0][1] ?? null) === 'send_to_sign_in', 'unauthenticated hook registered');
    check(($plugin->hooks['authenticate'][0][1] ?? null) === 'refuse_password_login', 'the password refusal is the first authenticate hook');
    check(($plugin->hooks['logout_after'][0][1] ?? null) === 'redirect_after_logout', 'logout_after hook registered');
    // Outside login the hand-off comes first (a POST for another mailbox replaces the open one), then the session
    // re-check (SC-webmail-sso-session-credential-bound), on every task an SSO session can reach: settings
    // (identities, filters, the password form) and the address book matter as much as the mail view.
    foreach (['mail', 'settings', 'addressbook', 'utils'] as $task) {
        $mail = new rcmail(new TestConfig([]));
        $mail->task = $task;
        $plugin = new shcp_sso();
        $plugin->init();
        $startup = array_map(static fn (array $cb): string => $cb[1], $plugin->hooks['startup'] ?? []);
        check($startup === ['check_sso_token', 'check_sso_session'], "task $task: the hand-off, then the session re-check at startup");
    }
    check(isset($plugin->hooks['unauthenticated'], $plugin->hooks['logout_after']), 'unauthenticated and logout_after on every task');

    // Roundcube's form is never shown: with no landing configured the browser goes to "/" on the
    // host that served webmail, which is that domain's mail sign-in on mail.<domain>.
    foreach ([
        'bare GET' => ['GET', [], 'login', ''],
        'explicit _task=login' => ['GET', ['_task' => 'login'], 'login', ''],
        'expired session' => ['GET', ['_task' => 'login', '_err' => 'session'], 'login', ''],
        'the old escape' => ['GET', ['_shcp_direct' => '1'], 'login', ''],
        'a GET of the login action' => ['GET', [], 'login', 'login'],
        'the login POST' => ['POST', [], 'login', 'login'],
        'a POST with no action' => ['POST', [], 'login', ''],
        'the OAuth action' => ['GET', [], 'login', 'oauth'],
        'another task, no session' => ['GET', ['_task' => 'mail'], 'login', ''],
    ] as $case => [$method, $get, $task, $action]) {
        check(landing_redirect([], $method, $get, $task, $action) === '/', $case . ': goes to / with no landing');
        check(landing_redirect($landing, $method, $get, $task, $action) === 'https://panel.example.com/mail-account', $case . ': goes to the landing');
    }
    check(landing_redirect([], 'GET', [], cookies: ['shcp_direct' => '1']) === '/', 'a direct-mode cookie left by the old plugin keeps nothing on the form');
    check(rcube_utils::$cookies === [], 'no direct cookie is set any more');
    check(landing_redirect(['shcp_landing_url' => 'https://panel.example.com/mail-account/']) === 'https://panel.example.com/mail-account', 'trailing slash normalised');

    // A logout clicked after the Roundcube session expired is a session-less GET of the login task: it
    // still ends the sign-in's session.
    check(landing_redirect([], 'GET', ['_task' => 'logout', '_token' => 'abc']) === $signedOut, 'a session-less logout goes to the signed-out page');
    check(landing_redirect($landing, 'GET', ['_task' => 'logout', '_token' => 'abc']) === 'https://panel.example.com/mail-account/webmail-signed-out', 'and to the landing\'s when one is set');

    // A signed-in session is never touched.
    check(landing_redirect([], 'GET', [], 'login', '', 42) === null, 'an authenticated session is untouched');
    check(landing_redirect([], 'GET', [], 'mail', '', 42) === null, 'another task with a session is untouched');

    // A malformed landing is logged and falls back to "/", never to the form.
    check(rcube::$errors === [], 'unset is not an error');
    foreach ([
        'http://panel.example.com/mail-account',
        'https://panel.example.com/mail-account?next=webmail',
        'https://user:pw@panel.example.com/mail-account',
        "https://panel.example.com/mail-account\n",
        'javascript:alert(1)',
        '//evil.example/mail-account',
        ['https://panel.example.com/mail-account'],
    ] as $bad) {
        check(landing_redirect(['shcp_landing_url' => $bad]) === '/', 'malformed URL falls back to /: ' . json_encode($bad));
        check(count(rcube::$errors) === 1 && str_contains(rcube::$errors[0], 'shcp_landing_url'), 'malformed URL is logged: ' . json_encode($bad));
    }

    // No password sign-in: index.php calls login() only for a valid, unaborted authenticate result.
    $auth = password_login();
    check($auth['abort'] === true && $auth['valid'] === false, 'a password sign-in is refused before any password check');
    check($auth['pass'] === '', 'the refused password is not passed on');
    check($auth['break'] === true, 'the refusal ends the authenticate chain');
    $laterRan = false;
    $auth = password_login([], static function (array $a) use (&$laterRan): array {
        $laterRan = true;
        return ['valid' => true, 'abort' => false] + $a;
    });
    check(!$laterRan && $auth['valid'] === false && $auth['abort'] === true, 'no later authenticate handler can turn the refusal into a login');

    // Logout always ends the sign-in's session.
    check(logout_redirect([]) === $signedOut, 'logout goes to the signed-out page on the same host');
    check(logout_redirect($landing) === 'https://panel.example.com/mail-account/webmail-signed-out', 'logout goes to the landing\'s signed-out page');
    check(logout_redirect(['shcp_landing_url' => 'http://panel.example.com/mail-account']) === $signedOut, 'a malformed landing falls back to the same host');
} catch (RuntimeException $e) {
    fwrite(STDERR, 'FAIL: ' . $e->getMessage() . "\n");
    exit(1);
}

echo "shcp-landing: ok\n";
