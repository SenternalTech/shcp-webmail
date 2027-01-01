<?php
// SPDX-License-Identifier: MIT
// Moved from shcp-installer tests/unit/shcp_sso_master_proxy_worker.php (shcp-master#5390 B3).

// installer#914: tokens are Ed25519-signed, exactly as shcp-base
// RoundcubeSsoService does: sign("shcp-webmail-sso-v1." . base64(payload)).
// SSO_SEED is the base64 32-byte seed; the plugin under test is given only the
// public key derived from it.
function sso_seed_bytes(string $env): string
{
    $seed = base64_decode((string) getenv($env), true);
    if ($seed === false || strlen($seed) !== SODIUM_CRYPTO_SIGN_SEEDBYTES) {
        fwrite(STDERR, "$env must be base64 of a 32-byte seed\n");
        exit(2);
    }
    return $seed;
}
function sso_public_key_b64(): string
{
    return base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair(sso_seed_bytes('SSO_SEED'))));
}
function sso_sign(string $payload_b64, string $seed_env = 'SSO_SEED'): string
{
    $sk = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(sso_seed_bytes($seed_env)));
    return $payload_b64 . '.' . bin2hex(sodium_crypto_sign_detached('shcp-webmail-sso-v1.' . $payload_b64, $sk));
}

/**
 * Test harness worker for the shcp_sso master-proxy auth path (shcp-master#1635).
 *
 * Provides a fake rcmail / rcube_plugin API so the plugin's real hook methods
 * (inject_imap_auth, inject_smtp_auth), the real check_sso_token flow, and the
 * real init() task-gating can be exercised and their outputs captured, without
 * a running Roundcube. The nonce reservation runs against a real SQLite
 * cache_shared table, exactly as tests/unit/shcp_sso_atomic_nonce_worker.php.
 */

if ($argc < 2) {
    fwrite(STDERR, "usage: worker.php <mode> [args...]\n");
    exit(2);
}

/** Simulates the redirect()+exit() at the end of a successful SSO login. */
final class SsoRedirect extends Exception
{
    public array $target;
    public function __construct(array $target)
    {
        parent::__construct('redirect');
        $this->target = $target;
    }
}

/**
 * One ordered log shared by every fake collaborator, so a test can assert the
 * SEQUENCE of the post-login calls (login -> session hardening -> log_login ->
 * login_after -> redirect), not merely that each happened.
 */
final class CallLog
{
    /** @var array<int,string> */
    public static array $calls = [];
}

final class TestConfig
{
    /** @var array<string,mixed> */
    public array $values = [];
    /** @var array<string,int> */
    public array $reads = [];

    public function get(string $name, $default = null)
    {
        $this->reads[$name] = ($this->reads[$name] ?? 0) + 1;
        return array_key_exists($name, $this->values) ? $this->values[$name] : $default;
    }
}

final class TestOutput
{
    public function redirect($args = [], $delay = 1, $secure = false): void
    {
        CallLog::$calls[] = 'redirect';
        throw new SsoRedirect((array) $args);
    }
}

final class TestUser
{
    public $ID = null;
}

final class TestPlugins
{
    public function exec_hook($hook, $args = [])
    {
        CallLog::$calls[] = 'hook:' . $hook;
        return $args + ['abort' => false];
    }
}

final class TestSession
{
    public string $id = 'anon-sessid-0001';

    public function remove($var = null): void
    {
        CallLog::$calls[] = 'remove:' . (string) $var;
    }

    public function regenerate_id($destroy = true): bool
    {
        CallLog::$calls[] = 'regenerate_id';
        // A real regenerate changes the session id; model that so a test can
        // assert the id actually rotated across the SSO hop.
        $this->id = 'authed-sessid-' . bin2hex(random_bytes(4));
        return true;
    }

    public function set_auth_cookie(): void
    {
        CallLog::$calls[] = 'set_auth_cookie';
    }

    public function called(string $prefix): bool
    {
        foreach (CallLog::$calls as $c) {
            if (str_starts_with($c, $prefix)) {
                return true;
            }
        }
        return false;
    }
}

final class TestRoundcubeSqliteDb
{
    public string $db_provider;
    private PDO $pdo;
    private bool $error = false;

    public function __construct(string $path)
    {
        $this->db_provider = getenv('SSO_DB_PROVIDER') ?: 'sqlite';
        $this->pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_TIMEOUT => 10,
        ]);
        $this->pdo->exec('PRAGMA journal_mode = WAL');
        $this->pdo->exec('PRAGMA busy_timeout = 10000');
    }

    public function table_name(string $table, bool $quoted = false): string
    {
        return $quoted ? '"' . $table . '"' : $table;
    }

    public static function encode($input, bool $serialized = false)
    {
        return $serialized ? base64_encode(serialize($input)) : $input;
    }

    public function query(string $sql, ...$params)
    {
        try {
            $statement = $this->pdo->prepare(
                $this->db_provider === 'sqlite' ? str_replace('`', '"', $sql) : $sql
            );
            $statement->execute($params);
            $this->error = false;
            return $statement;
        } catch (Throwable $error) {
            $this->error = true;
            return false;
        }
    }

    public function is_error($result = null): bool
    {
        return $result === false || $this->error;
    }

    public function affected_rows($result = null): int
    {
        return $result === false || $result === null ? 0 : $result->rowCount();
    }

    public function execute(string $sql): void
    {
        $this->pdo->exec($sql);
    }
}

class rcube_plugin
{
    // Mirrors Roundcube 1.6: nullable, no task restriction by default.
    public $task = null;
    /** @var array<int,string> */
    public array $registered_hooks = [];

    public function require_plugin($name): bool
    {
        return true;
    }

    public function add_hook($name, $callback): void
    {
        $this->registered_hooks[] = $name . ':' . (is_array($callback) ? $callback[1] : 'closure');
    }
}

class rcube
{
    /** @var array<int,array> */
    public static array $errors = [];
    /** @var array<int,string> */
    public static array $log_lines = [];

    /** @var array<int,string> */
    public static array $written = [];

    public static function write_log($name, $line): void
    {
        self::$written[] = $name . ': ' . $line;
    }

    public static function raise_error(array $error, bool $log = true, bool $terminate = false): void
    {
        self::$errors[] = $error;
        if (($log || $terminate) && !empty($error['message'])) {
            self::$log_lines[] = self::log_bug_line($error);
        }
    }

    /**
     * The line upstream rcube::log_bug() (Roundcube 1.6.19; unchanged since 1.6.15) writes for a
     * logged error, reproduced byte-for-byte: the message, then the request
     * method and REQUEST_URI, with POSTed _task/_action (and nothing else from
     * the body) appended. installer#929 asserts against THIS, so it must track
     * upstream rather than whatever the plugin happens to pass in 'message'.
     */
    private static function log_bug_line(array $arg): string
    {
        $program = !empty($arg['type']) ? strtoupper($arg['type']) : 'PHP';
        $uri = $_SERVER['REQUEST_URI'] ?? '';

        if (($_SERVER['REQUEST_METHOD'] ?? '') == 'POST') {
            $post_query = [];
            foreach (['_task', '_action'] as $name) {
                if (isset($_POST[$name]) && !isset($_GET[$name])) {
                    $post_query[$name] = $_POST[$name];
                }
            }
            if (!empty($post_query)) {
                $uri .= (strpos($uri, '?') != false ? '&' : '?')
                    . http_build_query($post_query, '', '&');
            }
        }

        return sprintf('%s Error: %s%s (%s %s)',
            $program,
            $arg['message'],
            !empty($arg['file']) ? sprintf(' in %s on line %d', $arg['file'], $arg['line']) : '',
            $_SERVER['REQUEST_METHOD'] ?? '',
            strip_tags($uri)
        );
    }
}

/** Mirrors Roundcube 1.6.19's (unchanged since 1.6.15) source bitmask and superglobal lookup order. */
class rcube_utils
{
    public const INPUT_GET = 1;
    public const INPUT_POST = 2;
    public const INPUT_COOKIE = 4;
    public const INPUT_GP = 3;
    public const INPUT_GPC = 7;

    public static function get_input_value($fname, $source, $allow_html = false, $charset = null)
    {
        $value = null;
        if (($source & self::INPUT_GET) && isset($_GET[$fname])) {
            $value = $_GET[$fname];
        }
        if (($source & self::INPUT_POST) && isset($_POST[$fname])) {
            $value = $_POST[$fname];
        }
        if (($source & self::INPUT_COOKIE) && isset($_COOKIE[$fname])) {
            $value = $_COOKIE[$fname];
        }
        return $value;
    }

    public static function get_input_string($fname, $source, $allow_html = false, $charset = null)
    {
        $value = self::get_input_value($fname, $source, $allow_html, $charset);
        return is_string($value) ? $value : '';
    }
}

/**
 * Put the token where a transport would: 'post' is the panel's auto-submitted
 * form (body field, bare URI); 'get' is a ?_sso_token= link, which lands in
 * $_GET AND in REQUEST_URI/QUERY_STRING exactly as the SAPI populates them.
 */
function deliver_token(string $token, string $transport): void
{
    $_GET = [];
    $_POST = [];
    if ($transport === 'get') {
        $query = '_sso_token=' . urlencode($token);
        $_GET['_sso_token'] = $token;
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['QUERY_STRING'] = $query;
        $_SERVER['REQUEST_URI'] = '/webmail/?' . $query;
        return;
    }
    $_POST['_sso_token'] = $token;
    $_SERVER['REQUEST_METHOD'] = 'POST';
    $_SERVER['QUERY_STRING'] = '';
    $_SERVER['REQUEST_URI'] = '/webmail/';
}

/**
 * SC-682: the browser headers the plugin checks, as the SAPI exposes
 * them. SSO_SEC_FETCH_SITE unset means the panel's own hand-off form
 * ("same-origin"); set to '' it means a browser that sends no such header.
 * SSO_ORIGIN unset or '' sends no Origin. SSO_PANEL_HOSTS is the
 * comma-separated $config['shcp_sso_panel_hosts'] (unset: not configured).
 */
function deliver_browser_headers(TestConfig $config): void
{
    unset($_SERVER['HTTP_SEC_FETCH_SITE'], $_SERVER['HTTP_ORIGIN']);
    $site = getenv('SSO_SEC_FETCH_SITE');
    if ($site === false) {
        $site = 'same-origin';
    }
    if ($site !== '') {
        $_SERVER['HTTP_SEC_FETCH_SITE'] = $site;
    }
    $origin = getenv('SSO_ORIGIN');
    if ($origin !== false && $origin !== '') {
        $_SERVER['HTTP_ORIGIN'] = $origin;
    }
    $hosts = getenv('SSO_PANEL_HOSTS');
    if ($hosts !== false) {
        $config->values['shcp_sso_panel_hosts'] = array_values(array_filter(explode(',', $hosts), 'strlen'));
    }
}

class rcmail
{
    private static self $instance;
    public TestConfig $config;
    public TestUser $user;
    public TestOutput $output;
    public TestSession $session;
    public TestPlugins $plugins;
    public $task = 'login';

    public bool $login_result = true;
    /** @var array<string,mixed>|null */
    public ?array $login_call = null;

    private ?TestRoundcubeSqliteDb $db = null;

    public function __construct()
    {
        $this->config = new TestConfig();
        $this->user = new TestUser();
        $this->output = new TestOutput();
        $this->session = new TestSession();
        $this->plugins = new TestPlugins();
        self::$instance = $this;
    }

    public static function get_instance(): self
    {
        return self::$instance;
    }

    public function attach_db(string $path): void
    {
        $this->db = new TestRoundcubeSqliteDb($path);
    }

    public function get_dbh(): ?TestRoundcubeSqliteDb
    {
        return $this->db;
    }

    public function login($user, $pass, $host = null, $cookiecheck = false): bool
    {
        $this->login_call = ['user' => $user, 'pass' => $pass, 'host' => $host];
        CallLog::$calls[] = $this->login_result ? 'login:ok' : 'login:fail';
        return $this->login_result;
    }

    public int $killed = 0;

    // The click-through page (a hand-off with no Sec-Fetch-Site) renders with these.
    public function gettext(string $name): string
    {
        return $name;
    }

    public function get_request_token(): string
    {
        return 'request-token';
    }

    public function kill_session(): void
    {
        $this->killed++;
        $_SESSION = [];
    }

    public function log_login($user = null, $failed_login = false, $error_code = 0): void
    {
        CallLog::$calls[] = $failed_login ? 'log_login:failed' : 'log_login';
    }
}

function flag_value(shcp_sso $plugin): int
{
    $prop = new ReflectionProperty(shcp_sso::class, 'sso_active');
    $prop->setAccessible(true);
    return $prop->getValue($plugin) ? 1 : 0;
}

function show_imap(array $a): string
{
    return 'IMAP'
        . '|auth_type=' . ($a['auth_type'] ?? '')
        . '|auth_cid=' . ($a['auth_cid'] ?? '')
        . '|auth_pw=' . ($a['auth_pw'] ?? '')
        . '|pass=' . ($a['pass'] ?? '')
        . '|user=' . ($a['user'] ?? '');
}

function show_smtp(array $a): string
{
    return 'SMTP'
        . '|smtp_auth_type=' . ($a['smtp_auth_type'] ?? '')
        . '|smtp_auth_cid=' . ($a['smtp_auth_cid'] ?? '')
        . '|smtp_auth_pw=' . ($a['smtp_auth_pw'] ?? '')
        . '|smtp_user=' . ($a['smtp_user'] ?? '');
}

function show_sieve(array $a): string
{
    return 'SIEVE'
        . '|auth_type=' . ($a['auth_type'] ?? '')
        . '|auth_cid=' . ($a['auth_cid'] ?? '')
        . '|auth_pw=' . ($a['auth_pw'] ?? '')
        . '|user=' . ($a['user'] ?? '');
}

$baseline_imap = ['auth_type' => 'LOGIN', 'auth_cid' => null, 'auth_pw' => null, 'host' => 'mail.host', 'user' => 'bob@example.com'];
$baseline_smtp = ['smtp_auth_type' => 'LOGIN', 'smtp_user' => '%u', 'smtp_pass' => '%p', 'smtp_auth_cid' => null, 'smtp_auth_pw' => null];
$baseline_sieve = ['auth_type' => null, 'auth_cid' => null, 'auth_pw' => null, 'user' => 'bob@example.com', 'password' => ''];

$mode = $argv[1];

// -- token minting / db init (compatible with the plugin's validate_token) ----
if ($mode === 'db-init') {
    $rcmail = new rcmail();
    $rcmail->attach_db($argv[2]);
    $rcmail->get_dbh()->execute('CREATE TABLE IF NOT EXISTS cache_shared (
        cache_key varchar(255) NOT NULL,
        expires datetime DEFAULT NULL,
        data text NOT NULL,
        PRIMARY KEY (cache_key)
    )');
    exit(0);
}

if ($mode === 'mint') {
    [$email, $expires, $nonce] = array_slice($argv, 2, 3);
    // SSO_MINT_ST=<stamp> adds the credential stamp a panel with the session check signs in (shcp-base#7509).
    $payload = base64_encode(json_encode([
        'email' => $email,
        'exp' => (int) $expires,
        'nonce' => $nonce,
    ] + (getenv('SSO_MINT_ST') ? ['st' => (string) getenv('SSO_MINT_ST')] : [])
        + (getenv('SSO_MINT_DAV') ? ['dav_ticket' => (string) getenv('SSO_MINT_DAV')] : [])
        + (getenv('SSO_MINT_WS') ? ['ws' => (string) getenv('SSO_MINT_WS')] : []), JSON_THROW_ON_ERROR));
    // SSO_MINT_SEED signs with a different key (a forger's); SSO_MINT_HMAC=<algo>
    // appends an HMAC keyed with SSO_MINT_HMAC_KEY instead of a signature.
    if (getenv('SSO_MINT_HMAC')) {
        echo $payload, '.', hash_hmac((string) getenv('SSO_MINT_HMAC'), (string) getenv('SSO_MINT_HMAC_MSG_PREFIX') . $payload, (string) getenv('SSO_MINT_HMAC_KEY')), "\n";
    } else {
        echo sso_sign($payload, getenv('SSO_MINT_SEED') ? 'SSO_MINT_SEED' : 'SSO_SEED'), "\n";
    }
    exit(0);
}

if ($mode === 'public-key') {
    echo sso_public_key_b64(), "\n";
    exit(0);
}

// -- direct hook injection: gate on/off, from the sidecar fixture ------------
if ($mode === 'inject') {
    // args: <plugin> <sidecar> <on|off>
    $plugin_path = $argv[2];
    $sidecar = $argv[3];
    $gate = $argv[4];
    $rcmail = new rcmail();
    $rcmail->config->values['shcp_sso_master_file'] = $sidecar;
    if ($gate === 'on') {
        $_SESSION['shcp_sso_active'] = true;
    }
    require $plugin_path;
    $plugin = new shcp_sso();
    echo show_imap($plugin->inject_imap_auth($baseline_imap)), "\n";
    echo show_smtp($plugin->inject_smtp_auth($baseline_smtp)), "\n";
    echo show_sieve($plugin->inject_sieve_auth($baseline_sieve)), "\n";
    // SC-676: the master password is read from the sidecar per connection, never kept in the session.
    $master_pw = trim((string) (explode("\n", (string) file_get_contents($sidecar))[1] ?? ''));
    echo 'SESSION_HOLDS_MASTER=' . (($master_pw !== '' && str_contains(serialize($_SESSION ?? []), $master_pw)) ? 1 : 0), "\n";
    exit(0);
}

// -- full check_sso_token flow, then post-flow injection ---------------------
if ($mode === 'flow') {
    // args: <plugin> <db> <sidecar> <token> <login:ok|fail> <imap_host> [post|get]
    $plugin_path = $argv[2];
    $db = $argv[3];
    $sidecar = $argv[4];
    $token = $argv[5];
    $login = $argv[6];
    $imap_host = $argv[7] ?? 'imap.example.net';
    $transport = $argv[8] ?? 'post';

    $rcmail = new rcmail();
    $rcmail->attach_db($db);
    // Production has no override seam. Rewrite a private test copy so the
    // behavioral harness can supply a per-worker root-of-trust fixture.
    $publicKeyFile = $db . '.public-key';
    @unlink($publicKeyFile);
    $override = getenv('SSO_PUBLIC_KEY');
    if ($override === false) {
        file_put_contents($publicKeyFile, sso_public_key_b64());
    } elseif ($override !== '') {
        file_put_contents($publicKeyFile, $override);
    }
    // Mutable config values are deliberately irrelevant to verification.
    $rcmail->config->values['shcp_sso_public_key'] = getenv('SSO_CONFIG_PUBLIC_KEY') ?: 'attacker-config-key';
    if (getenv('SSO_LEGACY_SECRET')) {
        $rcmail->config->values['shcp_sso_secret'] = getenv('SSO_LEGACY_SECRET');
    }
    $rcmail->config->values['shcp_sso_master_file'] = $sidecar;
    $rcmail->config->values['imap_host'] = $imap_host;
    // Deliberately DO NOT set 'default_host': a plugin reading it gets null.
    $rcmail->login_result = ($login === 'ok');
    deliver_token($token, $transport);
    deliver_browser_headers($rcmail->config);

    $pluginSource = file_get_contents($plugin_path);
    $testConstant = 'private const PUBLIC_KEY_FILE = ' . var_export($publicKeyFile, true) . ';';
    $pluginSource = str_replace(
        "private const PUBLIC_KEY_FILE = '/etc/shcp-roundcube/sso-public-key';",
        $testConstant,
        $pluginSource,
        $replacementCount,
    );
    if ($replacementCount !== 1) {
        throw new RuntimeException('fixed public-key path seam not found exactly once');
    }
    // The copy runs from a scratch dir: its sibling include must name the real plugin dir.
    $pluginSource = str_replace(
        "require_once __DIR__ . '/LoginLimiter.php';",
        'require_once ' . var_export(dirname(realpath($plugin_path)) . '/LoginLimiter.php', true) . ';',
        $pluginSource,
        $limiterCount,
    );
    if ($limiterCount !== 1) {
        throw new RuntimeException('LoginLimiter include seam not found exactly once');
    }
    $testPlugin = $db . '.plugin.php';
    file_put_contents($testPlugin, $pluginSource);
    // Regression oracle for SC-707: legacy code honored this pre-defined
    // constant. The production plugin must ignore it and read its private path.
    $attackerKeyFile = $db . '.attacker-key';
    file_put_contents($attackerKeyFile, base64_encode(str_repeat('X', 32)));
    define('SHCP_SSO_PUBLIC_KEY_FILE', $attackerKeyFile);
    require $testPlugin;
    // SSO_PANEL_STATUS: the panel's answer to a stamped hand-off (default: it goes on).
    $plugin = new class extends shcp_sso {
        protected function ask_session_status(string $token): int
        {
            return (int) (getenv('SSO_PANEL_STATUS') === false ? 200 : getenv('SSO_PANEL_STATUS'));
        }
    };

    $sessid_before = $rcmail->session->id;
    $redirected = 'NONE';
    try {
        $plugin->check_sso_token([]);
    } catch (SsoRedirect $r) {
        $redirected = $r->target['_task'] ?? 'yes';
    }

    $lc = $rcmail->login_call;
    echo 'FLAG=' . flag_value($plugin), "\n";
    echo 'STAMPED=' . (empty($_SESSION['shcp_sso_stamped']) ? 0 : 1), "\n";
    // The session's proof for check_sso_session(): the very token that logged it in.
    echo 'TOKEN_KEPT=' . ((($_SESSION['shcp_sso_token'] ?? null) === $token) ? 1 : 0), "\n";
    echo 'REDIRECT=' . $redirected, "\n";
    echo 'SESSION_REMOVE_TEMP=' . ($rcmail->session->called('remove:temp') ? 1 : 0), "\n";
    echo 'SESSION_REGEN=' . ($rcmail->session->called('regenerate_id') ? 1 : 0), "\n";
    echo 'SESSION_AUTHCOOKIE=' . ($rcmail->session->called('set_auth_cookie') ? 1 : 0), "\n";
    echo 'SESSID_CHANGED=' . ($rcmail->session->id !== $sessid_before ? 1 : 0), "\n";
    echo 'CALLS=' . implode(',', CallLog::$calls), "\n";
    echo 'LOGIN_USER=' . ($lc['user'] ?? ''), "\n";
    echo 'LOGIN_PASS=' . ($lc['pass'] ?? ''), "\n";
    echo 'LOGIN_HOST=' . ($lc['host'] ?? ''), "\n";
    echo 'READ_IMAP_HOST=' . (($rcmail->config->reads['imap_host'] ?? 0) > 0 ? 1 : 0), "\n";
    echo 'READ_DEFAULT_HOST=' . (($rcmail->config->reads['default_host'] ?? 0) > 0 ? 1 : 0), "\n";
    // Every line Roundcube's log_bug() would have written for this request.
    foreach (rcube::$log_lines as $line) {
        echo 'ERRLOG=' . $line, "\n";
    }
    // Reserved nonce rows after the request: the direct proof a refused
    // submission did not burn the token. Absent table (the broken-DB fixture) = -1.
    $nonce_rows = -1;
    $payload = json_decode((string) base64_decode(explode('.', $token, 2)[0], true), true);
    if (is_array($payload) && is_string($payload['nonce'] ?? null)) {
        $st = $rcmail->get_dbh()->query('SELECT count(*) AS n FROM cache_shared WHERE cache_key = ?', 'shcp_sso.n_' . $payload['nonce']);
        if ($st !== false) {
            $nonce_rows = (int) $st->fetchColumn();
        }
    }
    echo 'NONCE_ROWS=' . $nonce_rows, "\n";
    // Post-flow injection, same plugin instance (proves valid-token → inject).
    echo show_imap($plugin->inject_imap_auth($baseline_imap)), "\n";
    echo show_smtp($plugin->inject_smtp_auth($baseline_smtp)), "\n";
    exit(0);
}

// -- task property: must not exclude the mail task ----------------------------
if ($mode === 'task-filter') {
    $plugin_path = $argv[2];
    $rcmail = new rcmail();
    require $plugin_path;
    $plugin = new shcp_sso();
    $task = $plugin->task;
    $loads_mail = (empty($task) || preg_match('/^(' . $task . ')$/i', 'mail')) ? 1 : 0;
    echo 'TASK=' . ($task === null ? 'NULL' : $task), "\n";
    echo 'LOADS_MAIL=' . $loads_mail, "\n";
    exit(0);
}

// -- init() hook registration per task ---------------------------------------
if ($mode === 'init-hooks') {
    // args: <plugin> <task>
    $plugin_path = $argv[2];
    $task = $argv[3];
    $rcmail = new rcmail();
    $rcmail->task = $task;
    require $plugin_path;
    $plugin = new shcp_sso();
    $plugin->init();
    sort($plugin->registered_hooks);
    echo 'HOOKS=' . implode(',', $plugin->registered_hooks), "\n";
    exit(0);
}

// -- login_failed: every failed login is answered 401 --------------------------
if ($mode === 'login-failed') {
    // args: <plugin>. Status BEFORE the hook, then AFTER it, then that the args
    // (Roundcube's hook payload) come back unchanged.
    $plugin_path = $argv[2];
    $rcmail = new rcmail();
    require $plugin_path;
    $plugin = new shcp_sso();
    $args = ['code' => 0, 'host' => 'unix:///run/shcp-webmail/imap.sock', 'user' => 'probe@example.test'];
    $before = http_response_code();
    $out = $plugin->mark_login_failed($args);
    echo 'BEFORE=' . var_export($before, true), "\n";
    echo 'AFTER=' . var_export(http_response_code(), true), "\n";
    echo 'ARGS=' . ($out === $args ? 'same' : 'changed'), "\n";
    exit(0);
}

// -- SC-webmail-sso-session-credential-bound: check_sso_session decisions ----------
if ($mode === 'session-check') {
    // args: <plugin>. The panel's answers are scripted; one line per scenario.
    $plugin_path = $argv[2];
    $rcmail = new rcmail();
    $rcmail->task = 'mail';
    require $plugin_path;
    $make = static function (array $answers) {
        $p = new class extends shcp_sso {
            public array $answers = [];
            public int $asked = 0;
            protected function ask_session_status(string $token): int
            {
                $this->asked++;
                return array_shift($this->answers) ?? 0;
            }
        };
        $p->answers = $answers;
        return $p;
    };
    $scenario = static function (string $name, array $session, array $answers, int $requests = 1) use ($make, $rcmail): void {
        $rcmail->killed = 0;
        $_SESSION = $session;
        $p = $make($answers);
        $task = 'mail';
        for ($i = 0; $i < $requests && $rcmail->killed === 0; $i++) {
            if ($i > 0 && isset($_SESSION['shcp_sso_checked_at'])) {
                $_SESSION['shcp_sso_checked_at'] -= 61;
            }
            $out = $p->check_sso_session(['task' => 'mail', 'action' => 'list']);
            $task = $out['task'];
        }
        echo $name, ' asked=', $p->asked, ' killed=', $rcmail->killed, ' task=', $task, ' misses=', (int) ($_SESSION['shcp_sso_misses'] ?? 0), "\n";
    };
    $stale = time() - 61;
    $sso = ['shcp_sso_active' => true, 'shcp_sso_token' => 'tok', 'shcp_sso_misses' => 0];
    $scenario('direct-login', ['shcp_sso_token' => 'tok', 'shcp_sso_checked_at' => $stale], [410]);
    $scenario('within-interval', $sso + ['shcp_sso_checked_at' => time()], [410]);
    // Every five seconds for a session the panel stamped, every minute after no answer and for an older panel.
    $stamped = ['shcp_sso_stamped' => true] + $sso;
    $scenario('stamped-within-interval', $stamped + ['shcp_sso_checked_at' => time() - 3], [410]);
    $scenario('stamped-after-interval', $stamped + ['shcp_sso_checked_at' => time() - 6], [410]);
    $scenario('stamped-after-a-miss', ['shcp_sso_misses' => 1] + $stamped + ['shcp_sso_checked_at' => time() - 30], [410]);
    $scenario('unstamped-after-interval', $sso + ['shcp_sso_checked_at' => time() - 30], [410]);
    $scenario('current', $sso + ['shcp_sso_checked_at' => $stale], [200]);
    $scenario('gone', $sso + ['shcp_sso_checked_at' => $stale], [410]);
    $scenario('no-answer-twice', $sso + ['shcp_sso_checked_at' => $stale], [0, 0], 2);
    $scenario('no-answer-thrice', $sso + ['shcp_sso_checked_at' => $stale], [0, 0, 0], 3);
    $scenario('answer-resets-misses', $sso + ['shcp_sso_checked_at' => $stale], [0, 0, 200, 0, 0], 5);
    $scenario('no-token', ['shcp_sso_active' => true, 'shcp_sso_checked_at' => time()], [200]);
    $scenario('older-panel', $sso + ['shcp_sso_checked_at' => $stale], [404, 404, 404], 3);
    // feature2 L1 on shcp-master#4871: a stamped token came from a panel that has the endpoint, so its 404 is a miss.
    $scenario('stamped-404-thrice', $sso + ['shcp_sso_checked_at' => $stale, 'shcp_sso_stamped' => true], [404, 404, 404], 3);
    // Every other status is no answer, never a pass (lane5/lane5b on shcp-base#7509): a panel error, the gate
    // refusing the token, a redirect.
    $scenario('server-error-thrice', $sso + ['shcp_sso_checked_at' => $stale], [500, 500, 500], 3);
    $scenario('gate-refused-thrice', $sso + ['shcp_sso_checked_at' => $stale], [403, 403, 403], 3);
    $scenario('mixed-no-answer', $sso + ['shcp_sso_checked_at' => $stale], [500, 0, 302], 3);
    // A check restarts the interval: the next request within it asks nothing.
    $rcmail->killed = 0;
    $_SESSION = $sso + ['shcp_sso_checked_at' => $stale];
    $p = $make([200, 200]);
    $p->check_sso_session(['task' => 'mail', 'action' => 'list']);
    $p->check_sso_session(['task' => 'mail', 'action' => 'list']);
    echo 'checked-then-quiet asked=', $p->asked, ' killed=', $rcmail->killed, "\n";
    exit(0);
}

// -- the loopback client against a real TLS listener -----------------------------
if ($mode === 'session-client') {
    // args: <plugin> <endpoint> <token file> [<pinned cafile>]
    $plugin_path = $argv[2];
    $rcmail = new rcmail();
    $rcmail->task = 'mail';
    $rcmail->config->values['shcp_sso_session_endpoint'] = $argv[3];
    $rcmail->config->values['shcp_password_token_file'] = $argv[4];
    if (isset($argv[5])) {
        $rcmail->config->values['shcp_password_cafile'] = $argv[5];
    }
    require $plugin_path;
    $p = new shcp_sso();
    $ask = new ReflectionMethod($p, 'ask_session_status');
    echo 'STATUS=', $ask->invoke($p, 'tok'), "\n";
    exit(0);
}

fwrite(STDERR, "unknown mode: {$mode}\n");
exit(2);
