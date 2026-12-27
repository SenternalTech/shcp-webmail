<?php

/**
 * SHCP SSO Plugin for Roundcube
 *
 * Enables single sign-on from the SHCP panel to Roundcube webmail.
 * Users click "Open Webmail" in the panel and land directly in their inbox.
 *
 * The panel does not know the mailbox password, so this plugin authenticates
 * Roundcube against Dovecot with a dedicated SSO master credential (SASL PLAIN
 * proxy auth): the mailbox user is the authorization identity (authzid) and the
 * master user/password is the authentication identity. The credential is
 * injected per connection and ONLY for a request that passed SSO token
 * validation — never as a global imap_auth_cid, which would make every login
 * passwordless into any mailbox.
 *
 * Configuration (config.inc.php):
 *   $config['plugins'][] = 'shcp_sso';
 *   // The plugin reads the panel's Ed25519 public key from the root-owned
 *   // fixed path /etc/shcp-roundcube/sso-public-key.
 *   $config['shcp_sso_cache'] = 'db';
 *   // Root-owned sidecar (0640 root:<apache group>) holding two lines:
 *   //   <sso master user>\n<sso master password>
 *   $config['shcp_sso_master_file'] = '/etc/shcp-roundcube/sso-master';
 *   // Host names the panel vhost answers to (no loopback, IPv6 bracketed).
 *   // Only consulted for a browser that sends no Sec-Fetch-Site header.
 *   $config['shcp_sso_panel_hosts'] = ['panel.example.com', '203.0.113.10'];
 *   // Set only once webmail has moved to its own host: the panel's origin as a
 *   // browser serializes it (lower-case host, no default :443). When set, it
 *   // replaces both rules above.
 *   $config['shcp_sso_panel_origin'] = 'https://panel.example.com';
 *   // Roundcube's own login form is off: no password sign-in is accepted,
 *   // and a browser with no Roundcube session goes to the mailbox portal. Unset
 *   // or null (the installer's default): "/" on the host that served webmail.
 *   $config['shcp_landing_url'] = null;
 *
 * Token format: base64(json_payload).hex(ed25519_signature)
 * Payload: {"email": "user@domain.com", "exp": unix_timestamp, "nonce": "random_hex"}
 * Delivery: POST field _sso_token (the panel auto-submits a form). A token in
 * the query string is ignored.
 *
 * @author SHCP
 * @license MIT
 */
require_once __DIR__ . '/LoginLimiter.php';

class shcp_sso extends rcube_plugin
{
    /** Mutable Roundcube config must never be able to redirect the verifier trust root. */
    private const PUBLIC_KEY_FILE = '/etc/shcp-roundcube/sso-public-key';

    /**
     * Prefixed to the payload before the panel signs it, so a signature made with
     * the same key for anything else is never a webmail login. Identical to
     * shcp-base RoundcubeSsoService::SIGNATURE_CONTEXT.
     */
    private const SIGNATURE_CONTEXT = 'shcp-webmail-sso-v1.';

    /**
     * In-request marker that this request passed SSO token validation.
     *
     * The first storage_connect fires inside login(), before the session write
     * is durable, so the session flag alone cannot gate that first connection.
     * This instance flag covers the login request; subsequent requests (the
     * 'mail' task reconnect) rely on $_SESSION['shcp_sso_active'].
     */
    private bool $sso_active = false;

    private ?string $dav_ticket = null;

    private ?string $login_client = null;
    private ?string $login_account = null;
    private bool $login_blocked = false;

    /**
     * Initialize the plugin.
     *
     * No $task restriction: the injection hooks must run on EVERY task. After
     * the SSO redirect the 'mail' task reconnects to IMAP/SMTP with the empty
     * session password, so the master credential has to be re-injected on each
     * request. Declaring $task = 'login' (the previous behaviour) makes
     * rcube_plugin_api::filter() skip this plugin on 'mail', so storage_connect
     * never fires there and the reconnect fails with "Empty password".
     */
    public function init(): void
    {
        if (!$this->require_plugin('shcp_editor_clean')) {
            // TinyMCE 5.10.9 is not safe without the cleaner: no HTML editor at all.
            $this->add_hook('html_editor', static fn(array $args): array => ['abort' => true] + $args);
        }
        $this->add_hook('storage_connect', [$this, 'inject_imap_auth']);
        $this->add_hook('smtp_connect', [$this, 'inject_smtp_auth']);
        // ManageSieve (Settings -> Filters) opens its own connection using the
        // session password, which is empty for an SSO session; proxy-auth it the
        // same way. The managesieve plugin is enabled in the shipped config.
        $this->add_hook('managesieve_connect', [$this, 'inject_sieve_auth']);
        // Every failed login must leave a countable trace (see mark_login_failed).
        $this->add_hook('login_failed', [$this, 'mark_login_failed']);
        // First, and it breaks the hook chain: no later handler (the limiter
        // included) runs for a password sign-in.
        $this->add_hook('authenticate', [$this, 'refuse_password_login']);
        $this->add_hook('authenticate', [$this, 'limit_login']);
        $this->add_hook('login_after', [$this, 'mark_login_success']);

        // On every task: a browser that still holds a session gets task 'mail' for
        // the same hand-off POST, and that hand-off has to replace the session.
        $this->add_hook('startup', [$this, 'check_sso_token']);
        if (rcmail::get_instance()->task !== 'login') {
            // SC-webmail-sso-session-credential-bound: an SSO session reconnects as the master user, so a
            // mailbox password change never ends it on its own; ask the panel instead.
            $this->add_hook('startup', [$this, 'check_sso_session']);
        }
        // index.php runs this just before it would send the login page.
        $this->add_hook('unauthenticated', [$this, 'send_to_sign_in']);
        $this->add_hook('logout_after', [$this, 'redirect_after_logout']);
    }

    /**
     * Roundcube's own form is off: webmail opens only through the mailbox portal's
     * signed hand-off, so the mailbox's two-step sign-in cannot be walked around.
     * Every password sign-in is refused here, before Roundcube checks the password,
     * whatever the output mode (page, framed or AJAX). The SSO login calls
     * rcmail::login() itself and never runs this hook.
     *
     * exec_hook() stops only on 'break', not 'abort': without it every later
     * authenticate handler would still run and could hand back valid = true.
     */
    public function refuse_password_login(array $args): array
    {
        return ['valid' => false, 'abort' => true, 'break' => true, 'pass' => ''] + $args;
    }

    /**
     * Instead of the login page: the mail sign-in. index.php runs this hook only
     * when no user is signed in and it is about to send the form; AJAX and framed
     * requests have already left with Roundcube's session_error, whose script
     * reloads the top window here. There is no way back to the form.
     *
     * A logout clicked in a tab whose Roundcube session had already expired
     * arrives here too (set_task() forces 'login' with no user), never through
     * logout_after. The person asked to sign out, so it ends the sign-in's
     * session as well (see redirect_after_logout).
     */
    public function send_to_sign_in(array $args): array
    {
        $target = rcube_utils::get_input_string('_task', rcube_utils::INPUT_GET) === 'logout'
            ? $this->signed_out_url()
            : ($this->landing_url() ?? '/');
        $this->send_to($target);
    }

    /**
     * Roundcube's logout ends the sign-in's session too (plan AD10): the browser
     * is sent to its signed-out page, which invalidates it, so the next person at
     * the browser is not walked back into a live session.
     */
    public function redirect_after_logout(array $args): array
    {
        $this->send_to($this->signed_out_url());
    }

    /**
     * On the landing when one is configured, else on the host that served
     * webmail: the mailbox portal's /mail-account/... on that mail host.
     */
    private function signed_out_url(): string
    {
        return ($this->landing_url() ?? '/mail-account') . '/webmail-signed-out';
    }

    /**
     * A path is sent as is: Roundcube sits behind a proxy that rewrites the Host,
     * so it cannot name the host the browser used, and rcmail::url() would turn
     * the path into a Roundcube action. The browser resolves it against the host
     * it asked.
     */
    private function send_to(string $url): never
    {
        $output = rcmail::get_instance()->output;
        if (str_starts_with($url, 'https://')) {
            $output->redirect($url, 0, true);
        }
        http_response_code(302);
        $output->header('Location: ' . $url);
        exit;
    }

    /**
     * The configured landing, or null when unset. A value that is not a bare
     * https URL (no query, no fragment, no userinfo) is logged and treated as
     * unset, rather than sending every visitor to a mistyped or non-TLS place.
     */
    private function landing_url(): ?string
    {
        $url = rcmail::get_instance()->config->get('shcp_landing_url');
        if ($url === null || $url === '') {
            return null;
        }
        if (!is_string($url) || !preg_match('#^https://[a-z0-9]([a-z0-9.-]*[a-z0-9])?(?::[0-9]{1,5})?(?:/[A-Za-z0-9._~/-]*)?\z#', $url)) {
            rcube::raise_error([
                'code' => 500,
                'message' => 'SSO: shcp_landing_url is not a plain https URL; using the mail sign-in on this host',
            ], true, false);
            return null;
        }

        return rtrim($url, '/');
    }

    /**
     * Answer every failed login with HTTP 401, whatever the output mode.
     *
     * The host's webmail brute-force ban counts POSTs to Roundcube answered 401
     * (it reads the web server's own log; it cannot see Roundcube's). Roundcube
     * sends 401 for a failed login only on the plain page path: a login sent with
     * _framed=1 or _remote=1 is still password-checked, but that output path
     * exits with 200 before the 401 is set, so those guesses were never counted.
     * The login_failed hook fires on every failed login, before any output, so
     * setting the status here makes all of them count the same way.
     *
     * Only the status changes; the response body is Roundcube's own.
     */
    public function mark_login_failed(array $args): array
    {
        if (!headers_sent()) {
            http_response_code(401);
        }

        if ($this->login_client !== null && !$this->login_blocked) {
            $account = (string) ($args['user'] ?? '');
            if (!$this->login_limiter()->failed($this->login_client, $account)) {
                rcube::write_log('errors', 'Webmail login limiter could not record failure from ' . $this->login_client);
            }
        }

        return $args;
    }

    public function limit_login(array $args): array
    {
        if (empty($args['valid']) || empty($args['user'])) {
            return $args;
        }

        $config = rcmail::get_instance()->config;
        $limiter = $this->login_limiter();
        $this->login_client = $limiter->client(
            $_SERVER,
            (array) $config->get('shcp_login_trusted_proxies', []),
            (string) $config->get('shcp_login_proxy_secret', '')
        );
        $this->login_account = (string) $args['user'];
        if (!$limiter->allowed($this->login_client, (string) $args['user'])) {
            $this->login_blocked = true;
            $args['abort'] = true;
            $args['error'] = 'Too many login attempts. Please try again in five minutes.';
            rcube::write_log('errors', 'Webmail login throttled from ' . $this->login_client);
        } else {
            $secret = (string) $config->get('shcp_login_proxy_secret', '');
            $recent = $limiter->recentSuccess(
                (string) ($_COOKIE['shcp_login_success'] ?? ''),
                $this->login_client,
                $this->login_account,
                $secret
            );
            $delay = $limiter->delay($this->login_client, $this->login_account, $recent);
            if ($delay > 0) {
                rcube::write_log('errors', 'Webmail account login delayed from ' . $this->login_client);
                sleep($delay);
            }
        }

        return $args;
    }

    public function mark_login_success(array $args): array
    {
        if ($this->login_client === null || $this->login_account === null || headers_sent()) {
            return $args;
        }

        $secret = (string) rcmail::get_instance()->config->get('shcp_login_proxy_secret', '');
        $cookie = $this->login_limiter()->successCookie($this->login_client, $this->login_account, $secret);
        if ($cookie !== '') {
            $path = rtrim(dirname((string) ($_SERVER['SCRIPT_NAME'] ?? '/index.php')), '/') . '/';
            setcookie('shcp_login_success', $cookie, [
                'expires' => time() + 86400,
                'path' => $path,
                'secure' => true,
                'httponly' => true,
                'samesite' => 'Lax',
            ]);
        }

        return $args;
    }

    private function login_limiter(): ShcpLoginLimiter
    {
        $dir = rcmail::get_instance()->config->get('temp_dir');
        return new ShcpLoginLimiter(rtrim((string) $dir, '/') . '/shcp-login-attempts.sqlite');
    }

    /**
     * Check for an SSO token in the request and authenticate if it is valid.
     */
    public function check_sso_token(array $args): array
    {
        $rcmail = rcmail::get_instance();

        // The token is read from the POST body ONLY, never the query string
        // (installer#929). A request URI is copied into logs this plugin cannot
        // scrub: the edge Apache access log records the request line, and
        // rcube::raise_error() appends REQUEST_URI to every error it logs,
        // including the ones below. A token rejected before its nonce is
        // reserved (e.g. a database error in reserve_nonce()) stays valid until
        // it expires, so a logged copy is a replayable login. Neither log
        // records a POST body. Do not widen this to INPUT_GET/INPUT_GP.
        // Roundcube's own request-token check (request_security_check()) runs in
        // index.php after this startup hook, so the POST needs no Roundcube
        // form token; the Ed25519 signature and single-use nonce authenticate the
        // token, and request_is_same_origin() stands in for the CSRF check
        // Roundcube never gets to run.
        // get_input_string, not get_input_value: an array-valued _sso_token[]
        // must read as '' rather than reach validate_token(string) as an array.
        $token = rcube_utils::get_input_string('_sso_token', rcube_utils::INPUT_POST);

        if (empty($token)) {
            return $args;
        }

        // SC-682: refuse a token the browser did not submit from the
        // panel's own origin, and do it BEFORE validate_token(), so a refused
        // submission never reserves (burns) the nonce. See request_is_same_origin().
        // A browser too old to say (no Sec-Fetch-Site) gets a click-through
        // instead of a dead end; see handoff_verdict().
        $verdict = $this->handoff_verdict();
        if ($verdict === 'confirm') {
            $pending = $this->validate_token($token, reserve: false);
            if ($pending !== null) {
                $this->end_session();
                $this->show_click_through($token, $pending);
            }
        }
        if ($verdict !== 'accept') {
            rcube::raise_error([
                'code' => 403,
                'message' => 'SSO: token submission rejected, request is not same-origin',
            ], true, false);
            // A token the panel did sign: someone asked for a mailbox, so the one
            // left open is not what they get. Only a sibling host of this domain
            // gets here with the session's cookies (they are SameSite=Lax), and
            // with a token of its own it can force this sign-out, nothing more; a
            // made-up token ends nothing. A POST from any other site arrives
            // without the cookies and finds no session.
            return $verdict === 'refuse' && $this->signed_in() && $this->validate_token($token, reserve: false) !== null
                ? $this->sign_in_again($args)
                : $args;
        }

        // The hand-off page sent again (reload, a second click): this session is its answer.
        if ($this->signed_in() && is_string($_SESSION['shcp_sso_token'] ?? null)
            && hash_equals($_SESSION['shcp_sso_token'], $token)) {
            $rcmail->output->redirect(['_task' => 'mail'], 0, true);
            exit;
        }

        // Validate the token (single-use nonce enforced in reserve_nonce()).
        $email = $this->validate_token($token);
        if ($email === null) {
            rcube::raise_error([
                'code' => 403,
                'message' => 'SSO: Invalid or expired token',
            ], true, false);
            return $this->sign_in_again($args);
        }

        // Asked before anything opens: the panel session that made this token may have
        // ended since (signed out, left the account). An unstamped token comes from a
        // panel older than the question.
        if ($this->token_stamped && ($status = $this->ask_session_status($token)) !== 200) {
            rcube::raise_error([
                'code' => 403,
                'message' => 'SSO: the panel did not confirm the hand-off (status ' . $status . ')',
            ], true, false);
            return $this->sign_in_again($args);
        }

        // The same mailbox again: the session goes on, so a message being written in
        // another tab is not lost, and from now on it ends with the newer hand-off.
        // check_auth(): index.php makes that check only after this hook, and a session
        // it would refuse is no session to go on with; that one is replaced.
        if ($this->signed_in() && !empty($_SESSION['shcp_sso_active'])
            && ($_SESSION['username'] ?? null) === $email && $rcmail->session->check_auth()) {
            $this->remember_token($token);
            // With the newer contacts ticket, so contacts that were unavailable come back.
            $rcmail->plugins->exec_hook('shcp_sso_authenticated', ['email' => $email, 'dav_ticket' => $this->dav_ticket]);
            $this->dav_ticket = null;
            $rcmail->output->redirect(['_task' => 'mail'], 0, true);
            exit;
        }

        // Any other mailbox replaces the one that is open.
        $this->end_session();

        // Only a validated token reaches this point. Arm both flags BEFORE
        // login(), because the first storage_connect fires inside login().
        $this->sso_active = true;
        $_SESSION['shcp_sso_active'] = true;

        // Roundcube 1.6 exposes the IMAP host as 'imap_host'. 'default_host'
        // does not exist in 1.6 and returns null.
        $host = $rcmail->config->get('imap_host');
        if (is_array($host)) {
            $host = array_key_first($host);
        }

        // Authenticate. The password is empty; the storage_connect hook injects
        // the master credential (SASL PLAIN, authzid = $email).
        if ($rcmail->login($email, '', $host)) {
            // Mirror the post-login sequence of Roundcube's own login paths
            // (index.php, program/actions/login/oauth.php), in the same order
            // and only AFTER login() succeeded: drop the pre-auth 'temp' marker,
            // rotate the session id, and set the roundcube_sessauth cookie.
            // Two reasons, both load-bearing:
            //   - Session fixation: a planted anonymous roundcube_sessid must
            //     not survive the move to an authenticated session. Rotating
            //     before login() would leave the id that becomes authenticated
            //     unrotated.
            //   - Without set_auth_cookie() the redirected 'mail' request has no
            //     roundcube_sessauth cookie, so rcube_session::check_auth()
            //     fails, kill_session() fires, and the user is bounced to login.
            $rcmail->session->remove('temp');
            $rcmail->session->regenerate_id(false);
            $rcmail->session->set_auth_cookie();

            // SC-webmail-sso-session-credential-bound: the token is the session's proof for check_sso_session().
            $this->remember_token($token);

            // Record the login in the userlogins log (log_logins) like a form
            // login, so SSO sessions are not invisible to the operator.
            $rcmail->log_login();

            // Only a signature-verified, nonce-consumed parent handoff and successful mail login reach this hook.
            $rcmail->plugins->exec_hook('shcp_sso_authenticated', ['email'=>$email, 'dav_ticket'=>$this->dav_ticket]);
            $this->dav_ticket = null;

            // Let plugins adjust the post-login target (e.g. password's
            // forced-change redirect), exactly as index.php/oauth.php do.
            $redir = $rcmail->plugins->exec_hook('login_after', ['_task' => 'mail']);
            unset($redir['abort'], $redir['_err']);

            $rcmail->output->redirect($redir, 0, true);
            exit;
        }

        // Login failed: disarm so no later hook in this request injects into a
        // non-SSO context.
        $this->sso_active = false;
        unset($_SESSION['shcp_sso_active'], $_SESSION['shcp_sso_token']);

        rcube::raise_error([
            'code' => 403,
            'message' => 'SSO: Authentication failed for ' . $email,
        ], true, false);

        return $args;
    }

    private function signed_in(): bool
    {
        return !empty($_SESSION['user_id']) || !empty(rcmail::get_instance()->user->ID);
    }

    private function remember_token(string $token): void
    {
        $_SESSION['shcp_sso_token'] = $token;
        $_SESSION['shcp_sso_checked_at'] = time();
        $_SESSION['shcp_sso_misses'] = 0;
        $_SESSION['shcp_sso_stamped'] = $this->token_stamped;
    }

    /**
     * End whatever session this browser holds, on the server, and leave nothing of
     * it to the next mailbox in this request: login() reads the configuration (a new
     * user's language, folder names), which still holds the old user's preferences.
     */
    private function end_session(): void
    {
        if (!$this->signed_in()) {
            return;
        }
        $rcmail = rcmail::get_instance();
        $prefs = array_keys((array) $rcmail->user->get_prefs());
        if (is_object($rcmail->storage ?? null)) {
            $rcmail->storage->close();
        }
        $this->sso_active = false;
        $rcmail->kill_session();
        unset($_SESSION['language']);
        if ($prefs !== []) {
            $defaults = $this->default_config();
            foreach ($prefs as $name) {
                $rcmail->config->set($name, $defaults->get($name));
            }
        }
    }

    protected function default_config(): rcube_config
    {
        return new rcube_config();
    }

    /**
     * A hand-off that opened nothing leaves nothing open either: the person asked for
     * another mailbox, so the old one must not be what the next click shows. With no
     * session, index.php runs send_to_sign_in().
     */
    private function sign_in_again(array $args): array
    {
        $this->end_session();
        $args['task'] = 'login';
        $args['action'] = '';

        return $args;
    }

    /**
     * How often an SSO session asks the panel whether it may go on: this is how long a
     * session outlives the panel's sign-out, and it folds one page's burst of requests
     * into one question.
     */
    private const SESSION_CHECK_INTERVAL = 5;

    /** The same after a check with no answer, and for a panel older than the check: a panel restart is not a sign-out. */
    private const SESSION_RETRY_INTERVAL = 60;

    /** Checks in a row with no answer before the session ends anyway: fail closed, not open. */
    private const SESSION_CHECK_MAX_MISSES = 3;

    /** Whether the token validate_token() last accepted carries the panel's credential stamp (`st`). */
    private bool $token_stamped = false;

    private const SESSION_CHECK_ENDPOINT = 'https://127.0.0.1:4650/api/internal/mail/sso-session';
    private const INTERNAL_TOKEN_FILE = '/etc/shcp-roundcube/internal-token';

    /**
     * startup hook on every task but login (SC-webmail-sso-session-credential-bound). An SSO session presents
     * its own login token to the panel, at most every SESSION_CHECK_INTERVAL seconds. 410 (password changed, owner
     * moved, mailbox suspended or gone, or the panel session that opened it ended) ends the session at once; no
     * answer ends it after SESSION_CHECK_MAX_MISSES checks a minute apart.
     * A session that did not come through SSO is never checked.
     */
    public function check_sso_session(array $args): array
    {
        if (empty($_SESSION['shcp_sso_active'])) {
            return $args;
        }
        $token = $_SESSION['shcp_sso_token'] ?? null;
        $now = time();
        if (is_string($token) && $token !== ''
            && $now - (int) ($_SESSION['shcp_sso_checked_at'] ?? 0) < $this->session_check_interval()) {
            return $args;
        }

        // A session from before this check existed has no token: it is ended, once, at the next request.
        $status = (is_string($token) && $token !== '') ? $this->ask_session_status($token) : 410;
        $_SESSION['shcp_sso_checked_at'] = $now;
        // 404 passes only a session whose token predates the check: its panel never stamped it, so it has no
        // endpoint to ask (the plugin can update before the panel). A stamped token came from a panel that
        // has the endpoint, so a 404 there (a routing regression, a proxy rule) is no answer: a miss.
        if ($status === 200 || ($status === 404 && empty($_SESSION['shcp_sso_stamped']))) {
            $_SESSION['shcp_sso_misses'] = 0;

            return $args;
        }
        if ($status !== 410) {
            $_SESSION['shcp_sso_misses'] = (int) ($_SESSION['shcp_sso_misses'] ?? 0) + 1;
            if ($_SESSION['shcp_sso_misses'] < self::SESSION_CHECK_MAX_MISSES) {
                return $args;
            }
        }

        rcube::write_log('errors', 'SSO: webmail session ended: ' . ($status === 410 ? 'the panel session that opened it ended, the mailbox credential changed or the mailbox is unavailable' : 'the panel did not confirm the session'));
        $rcmail = rcmail::get_instance();
        $this->sso_active = false;
        $rcmail->kill_session();
        $args['task'] = 'login';
        $args['action'] = '';

        return $args;
    }

    private function session_check_interval(): int
    {
        return !empty($_SESSION['shcp_sso_misses']) || empty($_SESSION['shcp_sso_stamped'])
            ? self::SESSION_RETRY_INTERVAL
            : self::SESSION_CHECK_INTERVAL;
    }

    /** The HTTP status of the panel's answer, or 0 for none. One loopback request, bounded in time and size. */
    protected function ask_session_status(string $token): int
    {
        $rcmail = rcmail::get_instance();
        $secret = @file_get_contents((string) $rcmail->config->get('shcp_password_token_file', self::INTERNAL_TOKEN_FILE));
        $secret = is_string($secret) ? trim($secret) : '';
        if (!preg_match('/\A[\x21-\x7e]{16,512}\z/', $secret)) {
            return 0;
        }
        $url = parse_url((string) $rcmail->config->get('shcp_sso_session_endpoint', self::SESSION_CHECK_ENDPOINT));
        if (!is_array($url) || ($url['scheme'] ?? '') !== 'https' || empty($url['host'])
            || preg_match('/[^A-Za-z0-9._:\[\]-]/', $url['host']) || preg_match('/[^\x21-\x7e]/', $url['path'] ?? '/')) {
            return 0;
        }
        // The password driver's TLS rules, not a copy of them: the pinned anchor once the installer
        // writes it, the unverified loopback call only until then (SC-904).
        if (!class_exists('rcube_shcp_password', false)) {
            $driver = __DIR__ . '/../shcp_password/shcp.php';
            if (!is_readable($driver)) {
                return 0;
            }
            require_once $driver;
        }
        $tls = rcube_shcp_password::tls_options($rcmail->config->get('shcp_password_cafile'),
            $rcmail->config->get('shcp_password_peer_name'), $url['host'], 'ssl');
        if ($tls === null) {
            return 0;
        }

        $body = json_encode(['token' => $token], JSON_UNESCAPED_SLASHES);
        $fp = @stream_socket_client('ssl://' . $url['host'] . ':' . ($url['port'] ?? 443), $errno, $errstr, 3,
            STREAM_CLIENT_CONNECT, stream_context_create(['ssl' => $tls]));
        if (!is_resource($fp)) {
            return 0;
        }
        stream_set_timeout($fp, 3);
        fwrite($fp, 'POST ' . ($url['path'] ?? '/') . " HTTP/1.0\r\n"
            . 'Host: ' . $url['host'] . "\r\n"
            . "Content-Type: application/json\r\n"
            . 'Content-Length: ' . strlen((string) $body) . "\r\n"
            . 'X-Internal-Token: ' . $secret . "\r\n"
            . "Connection: close\r\n\r\n" . $body);
        $line = fgets($fp, 256);
        fclose($fp);

        return (is_string($line) && preg_match('#\AHTTP/1\.[01] (\d{3}) #', $line, $m)) ? (int) $m[1] : 0;
    }

    /**
     * 'accept', 'refuse', or 'confirm' (show the click-through).
     *
     * A browser that sends no Sec-Fetch-Site (Safari before 16.4) cannot show
     * that a hand-off from the mailbox portal on its mail host is same-origin, and
     * its Origin is neither the panel's nor a listed panel host. Rather than a
     * dead end it gets a click-through, as the panel does for a GET it did not
     * send (shcp-base #7811): a page naming the mailbox, whose button re-posts
     * the token with Roundcube's own session-bound request token. Another site
     * can neither read that token nor press the button, so the login-CSRF this
     * check exists for still needs the person to choose to open that mailbox.
     * A browser that sends Sec-Fetch-Site never gets here.
     */
    private function handoff_verdict(): string
    {
        if ($this->request_is_same_origin()) {
            return 'accept';
        }
        $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
        if (is_string($site) && $site !== '') {
            return 'refuse';
        }
        if (rcube_utils::get_input_string('_shcp_continue', rcube_utils::INPUT_POST) === '1'
            && rcmail::get_instance()->check_request(rcube_utils::INPUT_POST)) {
            return 'accept';
        }

        return 'confirm';
    }

    private function show_click_through(string $token, string $email): never
    {
        // Not framable (no clickjacked press), not cached (it carries the token).
        header('Content-Type: text/html; charset=UTF-8');
        header('Cache-Control: no-store');
        header('X-Frame-Options: DENY');
        header("Content-Security-Policy: default-src 'none'; style-src 'unsafe-inline'; form-action 'self'; frame-ancestors 'none'");
        header('Referrer-Policy: no-referrer');
        echo $this->click_through_page($token, $email);
        exit;
    }

    /** The button posts back to the URL that was asked (action=""), with Roundcube's request token. */
    private function click_through_page(string $token, string $email): string
    {
        $rcmail = rcmail::get_instance();
        $h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $product = $h((string) ($rcmail->config->get('product_name') ?: 'Webmail'));

        return '<!DOCTYPE html><html><head><meta charset="utf-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1"><title>' . $product . '</title>'
            . '<style>body{font-family:sans-serif;max-width:28rem;margin:4rem auto;padding:0 1rem}button{padding:.6rem 1.4rem}</style>'
            . '</head><body><h1>' . $product . '</h1>'
            . '<p>' . $h($rcmail->gettext('email')) . ': <strong>' . $h($email) . '</strong></p>'
            . '<form method="post" action="">'
            . '<input type="hidden" name="_sso_token" value="' . $h($token) . '">'
            . '<input type="hidden" name="_token" value="' . $h($rcmail->get_request_token()) . '">'
            . '<input type="hidden" name="_shcp_continue" value="1">'
            . '<button type="submit">' . $h($rcmail->gettext('continue')) . '</button>'
            . '</form></body></html>';
    }

    /**
     * SC-682: true only when the browser says this POST came from the
     * panel's own origin.
     *
     * This startup hook runs before Roundcube's request_security_check(), so
     * Roundcube's CSRF token never covers it. Without this check a page on any
     * other site can auto-submit a token the attacker minted for THEIR OWN
     * mailbox, and the victim's browser ends up logged into the attacker's
     * mailbox (login CSRF): whatever the victim writes or files there, the
     * attacker reads. The signature and the nonce cannot tell the two apart; they
     * prove the token is genuine, not who submitted it.
     *
     *   1. Sec-Fetch-Site present: it must be "same-origin". Every current
     *      browser sends it, and page script cannot set or forge it.
     *   2. Sec-Fetch-Site absent (older browsers): Origin must be https on the
     *      default port, with a host the panel vhost answers to. The panel sends
     *      Referrer-Policy strict-origin-when-cross-origin, and a browser sends
     *      Origin on every POST under that policy.
     *   3. Neither header: reject. A browser always sends one of them on a form
     *      POST, so a request with neither is not the panel's hand-off form.
     *
     * The host cannot be read off this request. Roundcube is two proxies deep
     * (Apache :443, then shcpd on loopback), and shcpd rewrites Host and
     * X-Forwarded-Host to its own loopback listener before PHP sees them. So the
     * installer writes the panel's names into $config['shcp_sso_panel_hosts'].
     *
     * After the tool-host cutover webmail has its own host, so no panel POST is
     * same-origin any more. The installer then writes the panel's exact origin
     * into $config['shcp_sso_panel_origin'] and request_is_from_panel() decides
     * instead. Set but malformed, it refuses everything rather than fall back.
     */
    private function request_is_same_origin(): bool
    {
        $panel = rcmail::get_instance()->config->get('shcp_sso_panel_origin');
        if ($panel !== null) {
            return $this->request_is_from_panel($panel);
        }

        $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
        if (is_string($site) && $site !== '') {
            return $site === 'same-origin';
        }

        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if (!is_string($origin) || $origin === '') {
            return false;
        }

        // A serialized origin is scheme://host[:port] and nothing else. "null"
        // (opaque origin) has no scheme and fails here.
        $parts = parse_url($origin);
        if (!is_array($parts)
            || strtolower($parts['scheme'] ?? '') !== 'https'
            || !isset($parts['host']) || $parts['host'] === ''
            || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['path']) || isset($parts['query']) || isset($parts['fragment'])
            || (isset($parts['port']) && $parts['port'] !== 443)) {
            return false;
        }

        // parse_url() keeps the brackets on an IPv6 literal, matching how the
        // installer writes one.
        $host = strtolower($parts['host']);
        $allowed = rcmail::get_instance()->config->get('shcp_sso_panel_hosts');
        if (!is_array($allowed)) {
            return false;
        }

        foreach ($allowed as $name) {
            if (is_string($name) && $name !== '' && strtolower($name) === $host) {
                return true;
            }
        }

        return false;
    }

    /**
     * SC-682 after the cutover: Sec-Fetch-Site, when sent, must be same-origin
     * or same-site, and Origin must be exactly the panel origin. A tenant site
     * on a sibling host is same-site too, so the Origin match is what refuses
     * it. A missing Origin and the opaque "null" a cross-origin redirect leaves
     * are refused. Every browser sends Origin on a cross-origin POST.
     *
     * The other sender is the mailbox portal on the same mail host (mail.<domain>
     * or the webmail tool host): same-origin with an https Origin, which only a
     * page on that origin can earn (the host itself cannot be compared here).
     */
    private function request_is_from_panel(mixed $panel): bool
    {
        if (!is_string($panel) || !preg_match('#\Ahttps://[a-z0-9.\-]+(:[0-9]{1,5})?\z#D', $panel)) {
            return false;
        }

        $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? null;
        $origin = $_SERVER['HTTP_ORIGIN'] ?? null;
        if ($site === 'same-origin' && is_string($origin) && preg_match('#\Ahttps://[a-z0-9.\-]+(:[0-9]{1,5})?\z#D', $origin)) {
            return true;
        }
        if (is_string($site) && $site !== '' && $site !== 'same-origin' && $site !== 'same-site') {
            return false;
        }

        return is_string($origin) && $origin === $panel;
    }

    /**
     * storage_connect hook: inject the Dovecot master credential for a
     * validated SSO session so IMAP authenticates as authzid = the mailbox user.
     */
    public function inject_imap_auth(array $args): array
    {
        if (!$this->sso_session_active()) {
            return $args;
        }

        $cred = $this->read_master_credential();
        if ($cred === null) {
            return $args;
        }

        [$master_user, $master_pass] = $cred;

        // auth_type = PLAIN is load-bearing: only the PLAIN branch of
        // rcube_imap_generic::authenticate() carries the authzid. LOGIN and the
        // auto-selected CRAM-MD5 drop it. auth_cid/auth_pw become the master
        // identity; 'user' stays the mailbox user (the authzid). 'pass' is
        // overridden too, or rcube_imap_generic::connect() rejects the empty
        // session password before authentication ("Empty password").
        $args['auth_type'] = 'PLAIN';
        $args['auth_cid']  = $master_user;
        $args['auth_pw']   = $master_pass;
        $args['pass']      = $master_pass;

        return $args;
    }

    /**
     * smtp_connect hook: inject the master credential for a validated SSO
     * session so submission authenticates as authzid = the mailbox user.
     */
    public function inject_smtp_auth(array $args): array
    {
        if (!$this->sso_session_active()) {
            return $args;
        }

        $cred = $this->read_master_credential();
        if ($cred === null) {
            return $args;
        }

        [$master_user, $master_pass] = $cred;

        // smtp_user stays '%u' (rcube_smtp resolves it to the session user and
        // uses it as the authzid); auth_cid/auth_pw are the master. PLAIN again:
        // Net_SMTP only carries the authzid on PLAIN.
        $args['smtp_auth_type'] = 'PLAIN';
        $args['smtp_auth_cid']  = $master_user;
        $args['smtp_auth_pw']   = $master_pass;

        return $args;
    }

    /**
     * managesieve_connect hook: inject the master credential for a validated
     * SSO session so Settings -> Filters authenticates as authzid = the mailbox
     * user. rcube_sieve swaps username<->auth_cid and uses auth_pw in place of
     * the (empty) session password; PLAIN is what carries the authzid.
     */
    public function inject_sieve_auth(array $args): array
    {
        if (!$this->sso_session_active()) {
            return $args;
        }

        $cred = $this->read_master_credential();
        if ($cred === null) {
            return $args;
        }

        [$master_user, $master_pass] = $cred;

        $args['auth_type'] = 'PLAIN';
        $args['auth_cid']  = $master_user;
        $args['auth_pw']   = $master_pass;

        return $args;
    }

    /**
     * True only when the current request or session passed SSO validation.
     */
    private function sso_session_active(): bool
    {
        return $this->sso_active || !empty($_SESSION['shcp_sso_active']);
    }

    /**
     * Read the SSO master user and password from the root-owned sidecar named
     * by $config['shcp_sso_master_file'] (two lines: user, then password).
     *
     * The master password is never stored in the session or in config.inc.php;
     * it is read from the sidecar at request time. Any failure returns null and
     * injects nothing, so a missing credential fails the SSO login closed
     * rather than silently connecting without proxy auth.
     *
     * @return array{0: string, 1: string}|null
     */
    private function read_master_credential(): ?array
    {
        $rcmail = rcmail::get_instance();
        $file = $rcmail->config->get('shcp_sso_master_file');

        if (empty($file) || !is_readable($file)) {
            rcube::raise_error([
                'code' => 500,
                'message' => 'SSO: master credential sidecar unavailable',
            ], true, false);
            return null;
        }

        $raw = file_get_contents($file);
        if ($raw === false) {
            rcube::raise_error([
                'code' => 500,
                'message' => 'SSO: master credential sidecar unreadable',
            ], true, false);
            return null;
        }

        $lines = explode("\n", trim($raw));
        $user = isset($lines[0]) ? trim($lines[0]) : '';
        $pass = isset($lines[1]) ? trim($lines[1]) : '';

        if ($user === '' || $pass === '') {
            rcube::raise_error([
                'code' => 500,
                'message' => 'SSO: master credential sidecar malformed',
            ], true, false);
            return null;
        }

        return [$user, $pass];
    }

    /**
     * Validate SSO token and return email address if valid.
     *
     * Token format: base64(json_payload) "." hex(ed25519_signature), where the
     * signature covers SIGNATURE_CONTEXT . base64(json_payload).
     *
     * installer#914: this plugin holds only the panel's PUBLIC key and can only
     * verify. There is deliberately no other way in: no shared secret, no HMAC
     * fallback. Anyone who reads this config can check a token but never make one.
     */
    private function validate_token(string $token, bool $reserve = true): ?string
    {
        $rcmail = rcmail::get_instance();

        if (!function_exists('sodium_crypto_sign_verify_detached')) {
            rcube::raise_error([
                'code' => 500,
                'message' => 'SSO: PHP sodium extension not loaded, cannot verify tokens',
            ], true, false);
            return null;
        }

        $configured = @file_get_contents(self::PUBLIC_KEY_FILE);
        if (!is_string($configured) || !preg_match('/\A[A-Za-z0-9+\/]{43}=\n?\z/D', $configured)) {
            $configured = false;
        }
        $public_key = is_string($configured) ? base64_decode(rtrim($configured, "\n"), true) : false;
        if ($public_key === false || strlen($public_key) !== SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES) {
            rcube::raise_error([
                'code' => 500,
                'message' => 'SSO: public-key file missing or malformed',
            ], true, false);
            return null;
        }

        // Split token into payload and signature
        $parts = explode('.', $token, 2);
        if (count($parts) !== 2) {
            return null;
        }

        [$encoded_payload, $signature] = $parts;

        // Exactly one 64-byte signature in lowercase hex, checked before hex2bin
        // and sodium see it: both throw on malformed input, and a thrown error
        // here would be a 500, not a rejection.
        $valid = false;
        if ($encoded_payload !== '' && preg_match('/\A[0-9a-f]{128}\z/', $signature) === 1) {
            try {
                $valid = sodium_crypto_sign_verify_detached(
                    (string) hex2bin($signature),
                    self::SIGNATURE_CONTEXT . $encoded_payload,
                    $public_key
                );
            } catch (SodiumException $e) {
                $valid = false;
            }
        }
        if (!$valid) {
            rcube::raise_error([
                'code' => 403,
                'message' => 'SSO: Invalid token signature',
            ], true, false);
            return null;
        }

        // Decode payload
        $payload = base64_decode($encoded_payload, true);
        if ($payload === false) {
            return null;
        }

        // Parse JSON payload
        $data = json_decode($payload, true);
        if (!is_array($data)) {
            return null;
        }

        // Validate required fields
        if (empty($data['email']) || empty($data['exp']) || empty($data['nonce'])) {
            return null;
        }

        // Validate nonce format (32 hex characters = 16 random bytes)
        if (!preg_match('/^[a-f0-9]{32}$/', $data['nonce'])) {
            return null;
        }

        // Check expiration
        if ($data['exp'] < time()) {
            rcube::raise_error([
                'code' => 403,
                'message' => 'SSO: Token expired',
            ], true, false);
            return null;
        }

        // Validate email format
        $email = $data['email'];
        if (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        // SC-241/SC-569: reserve the nonce with one database INSERT. Roundcube's
        // non-indexed cache defers set() until shutdown, so get()+set() — even under
        // flock — lets two PHP processes accept the same token before either cache
        // record reaches cache_shared. The table's cache_key primary key is the lock:
        // exactly one concurrent INSERT can affect a row.
        // Without $reserve (the click-through): checked, not spent, so its button can still use it.
        if (!$reserve) {
            return $email;
        }
        if (!$this->reserve_nonce($data['nonce'], (int) $data['exp'])) {
            return null;
        }
        // Only a panel that has the session check stamps its tokens (shcp-base#7509).
        $this->token_stamped = is_string($data['st'] ?? null) && $data['st'] !== '';

        // Optional child capability is independently verified/redeemed by the panel; never read it from POST directly.
        $this->dav_ticket = isset($data['dav_ticket']) && is_string($data['dav_ticket']) && strlen($data['dav_ticket']) <= 8192 ? $data['dav_ticket'] : null;
        return $email;
    }

    /**
     * Atomically reserve a token nonce in Roundcube's shared-cache table.
     *
     * Any database/configuration failure rejects authentication. A replay guard
     * cannot safely degrade to accepting the token it failed to record.
     */
    private function reserve_nonce(string $nonce, int $expires): bool
    {
        $rcmail = rcmail::get_instance();
        $db = $rcmail->get_dbh();

        if (!$db) {
            rcube::raise_error([
                'code' => 500,
                'message' => 'SSO: nonce reservation database unavailable',
            ], true, false);
            return false;
        }

        $table = $db->table_name('cache_shared', true);
        $provider = $db->db_provider ?? '';

        // Roundcube supports several SQL drivers. Each statement has identical
        // insert-if-absent semantics and leaves affected_rows() at zero when the
        // cache_key primary key already exists.
        if ($provider === 'sqlite') {
            $sql = "INSERT OR IGNORE INTO {$table} (`cache_key`, `expires`, `data`) VALUES (?, ?, ?)";
        } elseif ($provider === 'mysql') {
            $sql = "INSERT IGNORE INTO {$table} (`cache_key`, `expires`, `data`) VALUES (?, ?, ?)";
        } elseif ($provider === 'postgres') {
            // Emit native PostgreSQL identifiers here. Do not depend on a test
            // adapter (or a future DB wrapper) rewriting MySQL-style backticks.
            $sql = "INSERT INTO {$table} (\"cache_key\", \"expires\", \"data\") VALUES (?, ?, ?) ON CONFLICT (\"cache_key\") DO NOTHING";
        } else {
            rcube::raise_error([
                'code' => 500,
                'message' => 'SSO: nonce reservation unsupported database provider',
            ], true, false);
            return false;
        }

        $nonce_key = 'shcp_sso.n_' . $nonce;
        $encoded = $db->encode(true, true);
        // SQLite/MySQL store a timezone-less datetime and compare it with their
        // own UTC/current-time expressions. PostgreSQL's cache_shared.expires is
        // timestamptz: give it an explicit offset so a non-UTC database session
        // cannot reinterpret the nonce deadline and garbage-collect it early.
        $expires_at = $provider === 'postgres'
            ? gmdate('Y-m-d H:i:s+00:00', $expires)
            : gmdate('Y-m-d H:i:s', $expires);
        $result = $db->query($sql, $nonce_key, $expires_at, $encoded);

        if ($result === false || $db->is_error($result)) {
            rcube::raise_error([
                'code' => 500,
                'message' => 'SSO: nonce reservation database write failed',
            ], true, false);
            return false;
        }

        if ($db->affected_rows($result) !== 1) {
            rcube::raise_error([
                'code' => 403,
                'message' => 'SSO: token replay rejected (nonce already used)',
            ], true, false);
            return false;
        }

        return true;
    }
}
