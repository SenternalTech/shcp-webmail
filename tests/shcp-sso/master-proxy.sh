#!/usr/bin/env bash
# SPDX-License-Identifier: MIT
# Moved from shcp-installer tests/unit/test_shcp_sso_master_proxy.sh (shcp-master#5390 B3),
# which tested a stale samples/ copy of this plugin.
# shcp-master#1635: the SSO plugin must proxy-auth into Dovecot with a dedicated
# master credential (SASL PLAIN authzid), injected per connection and ONLY for a
# request that passed SSO token validation — never globally.
# SC-676.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
PLUGIN="${PROJECT_ROOT}/plugins/shcp_sso/shcp_sso.php"
WORKER="${SCRIPT_DIR}/master-proxy-worker.php"
fails=0
pass() { echo "PASS: $*"; }
fail() { echo "FAIL: $*" >&2; fails=$((fails + 1)); }
print_results() { [[ "${fails}" -eq 0 ]] && echo "Passed" || echo "${fails} failure(s)" >&2; }

if ! php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);'; then
    fail 'pdo_sqlite is required'
    print_results
    exit 1
fi

TMP_ROOT="$(mktemp -d -t shcp-sso-proxy.XXXXXX)"
trap 'rm -rf -- "${TMP_ROOT}"' EXIT

# installer#914: base64 32-byte Ed25519 seed; the plugin gets its public key.
SEED='bWFzdGVyLXByb3h5LXRlc3Qtc2VlZC0xNjM1LTAwMDA='
export SSO_SEED="${SEED}"

# Sidecar fixture. Assertions compare against THESE values (read back from the
# fixture), never a literal hardcoded in the test.
MASTER_USER='shcp_sso_master'
MASTER_PASS='Zx9MasterProxyPw2026'
SIDECAR="${TMP_ROOT}/sso-master"
printf '%s\n%s\n' "${MASTER_USER}" "${MASTER_PASS}" >"${SIDECAR}"
sc_user="$(sed -n '1p' "${SIDECAR}")"
sc_pass="$(sed -n '2p' "${SIDECAR}")"

run() { php "${WORKER}" "$@"; }

# --- 1. no SSO flag -> the hooks inject nothing ----------------------------
off="$(run inject "${PLUGIN}" "${SIDECAR}" off)"
imap_off="$(grep '^IMAP' <<<"${off}")"
smtp_off="$(grep '^SMTP' <<<"${off}")"
sieve_off="$(grep '^SIEVE' <<<"${off}")"
if [[ "${imap_off}" == 'IMAP|auth_type=LOGIN|auth_cid=|auth_pw=|pass=|user=bob@example.com' \
    && "${smtp_off}" == 'SMTP|smtp_auth_type=LOGIN|smtp_auth_cid=|smtp_auth_pw=|smtp_user=%u' \
    && "${sieve_off}" == 'SIEVE|auth_type=|auth_cid=|auth_pw=|user=bob@example.com' ]]; then
    pass 'no SSO flag: storage_connect, smtp_connect and managesieve_connect inject nothing'
else
    fail "no SSO flag leaked injection: ${imap_off} / ${smtp_off} / ${sieve_off}"
fi

# --- 2. SSO flag on -> inject the sidecar credential with PLAIN --------------
on="$(run inject "${PLUGIN}" "${SIDECAR}" on)"
imap_on="$(grep '^IMAP' <<<"${on}")"
smtp_on="$(grep '^SMTP' <<<"${on}")"
if [[ "${imap_on}" == "IMAP|auth_type=PLAIN|auth_cid=${sc_user}|auth_pw=${sc_pass}|pass=${sc_pass}|user=bob@example.com" ]]; then
    pass 'storage_connect injects sidecar auth_cid/auth_pw with auth_type=PLAIN and keeps the mailbox user as authzid'
else
    fail "storage_connect injection wrong: ${imap_on} (want cid=${sc_user} pw=${sc_pass})"
fi
if [[ "${smtp_on}" == "SMTP|smtp_auth_type=PLAIN|smtp_auth_cid=${sc_user}|smtp_auth_pw=${sc_pass}|smtp_user=%u" ]]; then
    pass 'smtp_connect injects sidecar auth_cid/auth_pw with auth_type=PLAIN and keeps %u as authzid'
else
    fail "smtp_connect injection wrong: ${smtp_on} (want cid=${sc_user} pw=${sc_pass})"
fi
sieve_on="$(grep '^SIEVE' <<<"${on}")"
if [[ "${sieve_on}" == "SIEVE|auth_type=PLAIN|auth_cid=${sc_user}|auth_pw=${sc_pass}|user=bob@example.com" ]]; then
    pass 'managesieve_connect injects sidecar auth_cid/auth_pw with auth_type=PLAIN and keeps the mailbox user'
else
    fail "managesieve_connect injection wrong: ${sieve_on} (want cid=${sc_user} pw=${sc_pass})"
fi

# SC-676: after all three hooks injected, the session holds no copy of the master password
# (the plugin reads the sidecar per connection, never into $_SESSION).
if grep -qx 'SESSION_HOLDS_MASTER=0' <<<"${on}"; then
    pass 'the injected master password is never stored in $_SESSION (SC-676)'
else
    fail "the master password reached \$_SESSION: $(grep '^SESSION_HOLDS_MASTER' <<<"${on}")"
fi

# --- 3. the plugin loads on the mail task -----------------------------------
tf="$(run task-filter "${PLUGIN}")"
if grep -qx 'TASK=NULL' <<<"${tf}" && grep -qx 'LOADS_MAIL=1' <<<"${tf}"; then
    pass 'plugin declares no $task restriction, so it loads on the mail task'
else
    fail "plugin \$task excludes the mail task: ${tf}"
fi

# --- 4. init() registers injection hooks on every task, token logic on login -
h_login="$(run init-hooks "${PLUGIN}" login | sed -n 's/^HOOKS=//p')"
h_mail="$(run init-hooks "${PLUGIN}" mail | sed -n 's/^HOOKS=//p')"
# The form-off hooks (refuse_password_login, the limiter, the sign-in redirects) are
# tests/shcp-landing.php's and tests/shcp-login-limit.php's; here only the task split.
common='authenticate:limit_login,authenticate:refuse_password_login,login_after:mark_login_success,login_failed:mark_login_failed,logout_after:redirect_after_logout,managesieve_connect:inject_sieve_auth,smtp_connect:inject_smtp_auth'
if [[ "${h_login}" == "${common},startup:check_sso_token,storage_connect:inject_imap_auth,unauthenticated:send_to_sign_in" ]]; then
    pass 'login task registers the injection hooks and the token-consuming startup hook, not the session re-check'
else
    fail "login-task hooks wrong: ${h_login}"
fi
if [[ "${h_mail}" == "${common},startup:check_sso_session,startup:check_sso_token,storage_connect:inject_imap_auth,unauthenticated:send_to_sign_in" ]]; then
    pass 'mail task registers the injection hooks, the session re-check and the hand-off that may replace the session'
else
    fail "mail-task hooks wrong: ${h_mail}"
fi

# --- 4b. every failed login is answered 401 (SC-697) -
# Roundcube's framed (_framed=1) and remote (_remote=1) login paths password-check
# and then exit with 200 before its own 401, so the host's POST-401 ban never saw
# them. The login_failed hook fires for every failed login before any output.
lf="$(run login-failed "${PLUGIN}")"
if grep -qx 'AFTER=401' <<<"${lf}" && ! grep -qx 'BEFORE=401' <<<"${lf}" && grep -qx 'ARGS=same' <<<"${lf}"; then
    pass 'login_failed sets HTTP 401 and returns the hook args unchanged'
else
    fail "login_failed did not set 401 cleanly: $(tr '\n' ' ' <<<"${lf}")"
fi

# --- 5. valid token: flag set, redirect to mail, host from imap_host, inject -
run db-init "${TMP_ROOT}/rc.sqlite"
IMAP_HOST='imap.example.net'
nonce='0123456789abcdef0123456789abcdef'
exp="$(( $(date +%s) + 60 ))"
token="$(run mint 'alice@example.com' "${exp}" "${nonce}")"
flow="$(run flow "${PLUGIN}" "${TMP_ROOT}/rc.sqlite" "${SIDECAR}" "${token}" ok "${IMAP_HOST}")"
imap_flow="$(grep '^IMAP' <<<"${flow}")"
if grep -qx 'FLAG=1' <<<"${flow}" \
    && grep -qx 'REDIRECT=mail' <<<"${flow}" \
    && grep -qx "LOGIN_USER=alice@example.com" <<<"${flow}" \
    && grep -qx 'LOGIN_PASS=' <<<"${flow}" \
    && grep -qx "LOGIN_HOST=${IMAP_HOST}" <<<"${flow}"; then
    pass 'valid token: arms the SSO flag, logs in with empty password, redirects to mail'
else
    fail "valid-token flow wrong: ${flow}"
fi
# feature2 L1 on shcp-master#4871: only a stamped token marks the session as one whose 404 is a miss.
stamped="$(SSO_MINT_ST="$(printf 'a%.0s' {1..64})" run mint 'alice@example.com' "${exp}" 'fedcba9876543210fedcba9876543210')"
stamped_flow="$(run flow "${PLUGIN}" "${TMP_ROOT}/rc.sqlite" "${SIDECAR}" "${stamped}" ok "${IMAP_HOST}")"
if grep -qx 'STAMPED=0' <<<"${flow}" && grep -qx 'FLAG=1' <<<"${stamped_flow}" && grep -qx 'STAMPED=1' <<<"${stamped_flow}"; then
    pass 'a stamped token marks its session; an unstamped one does not'
else
    fail "stamp not recorded: unstamped=$(grep '^STAMPED' <<<"${flow}") stamped=$(grep -E '^(FLAG|STAMPED)' <<<"${stamped_flow}" | tr '\n' ' ')"
fi
# A stamped hand-off is confirmed by the panel before anything opens; any other answer opens nothing.
for answer in 410 404 503 0; do
    nonce="$(printf 'ab%030d' "${answer}")"
    asked="$(SSO_PANEL_STATUS="${answer}" run flow "${PLUGIN}" "${TMP_ROOT}/rc.sqlite" "${SIDECAR}" \
        "$(SSO_MINT_ST="$(printf 'a%.0s' {1..64})" run mint 'alice@example.com' "${exp}" "${nonce}")" ok "${IMAP_HOST}")"
    if grep -qx 'FLAG=0' <<<"${asked}" && grep -qx 'CALLS=' <<<"${asked}"; then
        pass "a stamped hand-off the panel answers ${answer} opens nothing"
    else
        fail "a stamped hand-off answered ${answer} went on: $(grep -E '^(FLAG|CALLS)=' <<<"${asked}" | tr '\n' ' ')"
    fi
done
# SC-webmail-sso-session-credential-bound: the session keeps the token that opened it, for the re-check.
grep -qx 'TOKEN_KEPT=1' <<<"${flow}" && pass 'an SSO login keeps its token in the session for the panel re-check' \
    || fail "the session does not hold its login token: $(grep '^TOKEN_KEPT' <<<"${flow}")"
if grep -qx 'READ_IMAP_HOST=1' <<<"${flow}" && grep -qx 'READ_DEFAULT_HOST=0' <<<"${flow}"; then
    pass 'host is read from imap_host, never default_host'
else
    fail "host source wrong: $(grep '^READ_' <<<"${flow}")"
fi
if [[ "${imap_flow}" == "IMAP|auth_type=PLAIN|auth_cid=${sc_user}|auth_pw=${sc_pass}|pass=${sc_pass}|user=bob@example.com" ]]; then
    pass 'after a valid token, storage_connect injects the sidecar master credential'
else
    fail "post-validation injection wrong: ${imap_flow}"
fi
# Session fixation + functional break: after login() the plugin must drop the
# 'temp' marker, rotate the session id, and set the auth cookie (mirrors
# index.php / oauth.php). Without these the redirected mail request fails
# check_auth() and a planted anonymous sessid survives into the authed session.
if grep -qx 'SESSION_REMOVE_TEMP=1' <<<"${flow}" \
    && grep -qx 'SESSION_REGEN=1' <<<"${flow}" \
    && grep -qx 'SESSION_AUTHCOOKIE=1' <<<"${flow}" \
    && grep -qx 'SESSID_CHANGED=1' <<<"${flow}"; then
    pass 'a successful SSO login rotates the session id and sets the auth cookie (no fixation, no bounce)'
else
    fail "session not regenerated after login: $(grep -E '^SESSION|^SESSID' <<<"${flow}")"
fi
# ORDER, not mere presence: the hardening must run only AFTER login() succeeded
# and BEFORE the redirect, followed by log_login() and the login_after hook,
# exactly as index.php / oauth.php sequence it. Rotating the id before login()
# would leave the id that becomes authenticated unrotated (fixation survives).
calls_flow="$(sed -n 's/^CALLS=//p' <<<"${flow}")"
if [[ "${calls_flow}" == 'login:ok,remove:temp,regenerate_id,set_auth_cookie,log_login,hook:shcp_sso_authenticated,hook:login_after,redirect' ]]; then
    pass 'post-login order: login -> remove(temp) -> regenerate_id -> set_auth_cookie -> log_login -> shcp_sso_authenticated -> login_after -> redirect'
else
    fail "post-login call order wrong: ${calls_flow}"
fi

# --- 6. invalid token: flag stays down, nothing injected --------------------
bad_token="${token%%.*}.$(printf '0%.0s' $(seq 1 64))"
badflow="$(run flow "${PLUGIN}" "${TMP_ROOT}/rc.sqlite" "${SIDECAR}" "${bad_token}" ok "${IMAP_HOST}")"
imap_bad="$(grep '^IMAP' <<<"${badflow}")"
if grep -qx 'FLAG=0' <<<"${badflow}" && grep -qx 'REDIRECT=NONE' <<<"${badflow}" \
    && [[ "${imap_bad}" == 'IMAP|auth_type=LOGIN|auth_cid=|auth_pw=|pass=|user=bob@example.com' ]]; then
    pass 'invalid token: SSO flag never arms and the hooks inject nothing'
else
    fail "invalid token armed injection: ${badflow}"
fi

# --- 7. replayed token: second use rejected, flag down ----------------------
nonce2='11111111111111111111111111111111'
token2="$(run mint 'alice@example.com' "${exp}" "${nonce2}")"
first="$(run flow "${PLUGIN}" "${TMP_ROOT}/rc.sqlite" "${SIDECAR}" "${token2}" ok "${IMAP_HOST}")"
second="$(run flow "${PLUGIN}" "${TMP_ROOT}/rc.sqlite" "${SIDECAR}" "${token2}" ok "${IMAP_HOST}")"
if grep -qx 'FLAG=1' <<<"${first}" && grep -qx 'FLAG=0' <<<"${second}" \
    && grep -qx 'REDIRECT=NONE' <<<"${second}"; then
    pass 'replayed token: the second use is rejected and never arms the flag'
else
    fail "replay not rejected: first=$(grep '^FLAG' <<<"${first}") second=$(grep '^FLAG' <<<"${second}")"
fi

# --- 8. failed login disarms the flag ---------------------------------------
nonce3='22222222222222222222222222222222'
token3="$(run mint 'alice@example.com' "${exp}" "${nonce3}")"
failflow="$(run flow "${PLUGIN}" "${TMP_ROOT}/rc.sqlite" "${SIDECAR}" "${token3}" fail "${IMAP_HOST}")"
imap_fail="$(grep '^IMAP' <<<"${failflow}")"
if grep -qx 'FLAG=0' <<<"${failflow}" && grep -qx 'REDIRECT=NONE' <<<"${failflow}" \
    && [[ "${imap_fail}" == 'IMAP|auth_type=LOGIN|auth_cid=|auth_pw=|pass=|user=bob@example.com' ]]; then
    pass 'failed login disarms the SSO flag so no later hook injects'
else
    fail "failed login left the flag armed: ${failflow}"
fi
calls_fail="$(sed -n 's/^CALLS=//p' <<<"${failflow}")"
if [[ "${calls_fail}" == 'login:fail' ]]; then
    pass 'failed login: no session rotation, auth cookie, login log or redirect'
else
    fail "failed login ran post-login steps: ${calls_fail}"
fi

# --- 9. installer#929: no token in the error log, and no token from a URI ---
# rcube::raise_error() logs "(<METHOD> <REQUEST_URI>)" after every message, and
# the edge Apache access log records the request line. A token rejected BEFORE
# its nonce is reserved stays valid for its whole lifetime, so a copy in either
# log is a replayable login. The token must therefore arrive in the POST body,
# and a ?_sso_token= in the URI must never be read.
#
# Leak check: the raw token, its urlencoded form (what REQUEST_URI carries)
# and the HMAC half alone (hex, identical under urlencoding) must all be absent.
leaks_token() { # <log lines> <token>
    local lines="$1" tok="$2" enc sig
    enc="$(php -r 'echo urlencode($argv[1]);' -- "${tok}")"
    sig="${tok##*.}"
    grep -qF -e "${tok}" -e "${enc}" -e "${sig}" <<<"${lines}"
}

# 9a. POST delivery, database broken during reserve_nonce(): the rejection IS
# logged (so the leak check below is not vacuous) and carries no token.
nonce9='99999999999999999999999999999999'
token9="$(run mint 'alice@example.com' "${exp}" "${nonce9}")"
BROKEN_DB="${TMP_ROOT}/no-cache-table.sqlite"   # never db-init: INSERT fails
postfail="$(run flow "${PLUGIN}" "${BROKEN_DB}" "${SIDECAR}" "${token9}" ok "${IMAP_HOST}" post)"
errlog_post="$(sed -n 's/^ERRLOG=//p' <<<"${postfail}")"
if grep -qF 'SSO: nonce reservation database write failed (POST /webmail/)' <<<"${errlog_post}" \
    && grep -qx 'FLAG=0' <<<"${postfail}" && grep -qx 'REDIRECT=NONE' <<<"${postfail}"; then
    pass 'POST token + DB error in reserve_nonce: rejected, and the failure is logged'
else
    fail "POST token + DB error not rejected/logged as expected: ${postfail}"
fi
if [[ -n "${errlog_post}" ]] && ! leaks_token "${errlog_post}" "${token9}"; then
    pass 'the reserve_nonce failure log line contains no part of the token'
else
    fail "error log leaks the SSO token (or logged nothing): ${errlog_post}"
fi

# 9b. The same unconsumed token delivered in the query string, same broken DB:
# the plugin must not read it, so no error names the request URI that holds it.
getfail="$(run flow "${PLUGIN}" "${BROKEN_DB}" "${SIDECAR}" "${token9}" ok "${IMAP_HOST}" get)"
errlog_get="$(sed -n 's/^ERRLOG=//p' <<<"${getfail}")"
if ! leaks_token "${errlog_get}" "${token9}" \
    && grep -qx 'FLAG=0' <<<"${getfail}" && grep -qx 'REDIRECT=NONE' <<<"${getfail}" \
    && grep -qx 'CALLS=' <<<"${getfail}"; then
    pass 'a query-string token is ignored: never validated, never logged with its URI'
else
    fail "query-string token was read (its URI reached the error log): ${errlog_get}"
fi

# 9c. A query-string token is not burned either: on a healthy DB the GET is a
# no-op and the very same token still logs in when POSTed afterwards.
nonce9c='9c9c9c9c9c9c9c9c9c9c9c9c9c9c9c9c'
token9c="$(run mint 'alice@example.com' "${exp}" "${nonce9c}")"
getok="$(run flow "${PLUGIN}" "${TMP_ROOT}/rc.sqlite" "${SIDECAR}" "${token9c}" ok "${IMAP_HOST}" get)"
postok="$(run flow "${PLUGIN}" "${TMP_ROOT}/rc.sqlite" "${SIDECAR}" "${token9c}" ok "${IMAP_HOST}" post)"
if grep -qx 'FLAG=0' <<<"${getok}" && grep -qx 'REDIRECT=NONE' <<<"${getok}" \
    && grep -qx 'FLAG=1' <<<"${postok}" && grep -qx 'REDIRECT=mail' <<<"${postok}"; then
    pass 'a GET token neither logs in nor consumes the nonce; the POSTed token then succeeds'
else
    fail "GET/POST transport split wrong: get=$(grep -E '^(FLAG|REDIRECT)' <<<"${getok}" | tr '\n' ' ') post=$(grep -E '^(FLAG|REDIRECT)' <<<"${postok}" | tr '\n' ' ')"
fi

# --- 10. SC-682: only the panel's own origin may submit a token ----
# The startup hook runs before Roundcube's CSRF check, so without this an
# attacker page auto-POSTs a token for the ATTACKER's mailbox and logs the
# victim's browser into it. Every refusal must happen BEFORE validate_token():
# the nonce stays unreserved (NONCE_ROWS=0) and the very same token still logs
# in afterwards from the panel's form. Without that second half a rejection that
# burned the nonce would pass the first half.
PANEL_HOSTS='panel.example.com,203.0.113.10,[2001:db8::10]'
csrf_flow() { # <token> [VAR=value...] -> flow output
    local tok="$1"; shift
    env "$@" SSO_PANEL_HOSTS="${PANEL_HOSTS}" \
        php "${WORKER}" flow "${PLUGIN}" "${TMP_ROOT}/rc.sqlite" "${SIDECAR}" "${tok}" ok "${IMAP_HOST}" post
}
# Refused, nothing reserved, and then accepted from the panel's own form.
assert_refused_then_usable() { # <label> <token> [VAR=value...]
    local label="$1" tok="$2"; shift 2
    local refused retry
    refused="$(csrf_flow "${tok}" "$@")"
    retry="$(csrf_flow "${tok}" SSO_SEC_FETCH_SITE=same-origin)"
    if grep -qx 'FLAG=0' <<<"${refused}" && grep -qx 'REDIRECT=NONE' <<<"${refused}" \
        && grep -qx 'CALLS=' <<<"${refused}" && grep -qx 'NONCE_ROWS=0' <<<"${refused}" \
        && grep -qF 'SSO: token submission rejected, request is not same-origin' <<<"${refused}"; then
        pass "${label}: rejected before validation, nonce not reserved"
    else
        fail "${label}: not rejected before validation: $(grep -E '^(FLAG|REDIRECT|CALLS|NONCE_ROWS|ERRLOG)=' <<<"${refused}" | tr '\n' ' ')"
    fi
    if grep -qx 'FLAG=1' <<<"${retry}" && grep -qx 'REDIRECT=mail' <<<"${retry}"; then
        pass "${label}: the refused token is still usable from the panel form"
    else
        fail "${label}: the refused submission burned the token: $(grep -E '^(FLAG|REDIRECT|NONCE_ROWS|ERRLOG)=' <<<"${retry}" | tr '\n' ' ')"
    fi
}
mint_csrf() { run mint 'alice@example.com' "${exp}" "$1"; }
# A browser that sends no Sec-Fetch-Site is not refused: it gets the click-through
# page (show_click_through() exits; the page is tests/shcp-click-through.php's).
# What this pins: no login, and the token was not spent, so the button still works.
assert_not_logged_in_then_usable() { # <label> <token> [VAR=value...]
    local label="$1" tok="$2"; shift 2
    local held retry
    held="$(csrf_flow "${tok}" "$@")"
    retry="$(csrf_flow "${tok}" SSO_SEC_FETCH_SITE=same-origin)"
    if grep -qF '<input type="hidden" name="_shcp_continue" value="1">' <<<"${held}" \
        && grep -qF "<input type=\"hidden\" name=\"_sso_token\" value=\"${tok}\">" <<<"${held}" \
        && ! grep -qx 'FLAG=1' <<<"${held}" && ! grep -q '^CALLS=login' <<<"${held}" \
        && grep -qx 'FLAG=1' <<<"${retry}" && grep -qx 'REDIRECT=mail' <<<"${retry}"; then
        pass "${label}: the click-through page re-posts the token, no login, and the token is still usable"
    else
        fail "${label}: held=$(grep -E '^(FLAG|CALLS)=' <<<"${held}" | tr '\n' ' ') retry=$(grep -E '^(FLAG|REDIRECT)=' <<<"${retry}" | tr '\n' ' ')"
    fi
}

# 10a. Sec-Fetch-Site: same-origin (the panel's hand-off form) is accepted.
t10a="$(mint_csrf 'a0a0a0a0a0a0a0a0a0a0a0a0a0a0a0a0')"
out="$(csrf_flow "${t10a}" SSO_SEC_FETCH_SITE=same-origin)"
if grep -qx 'FLAG=1' <<<"${out}" && grep -qx 'REDIRECT=mail' <<<"${out}" && grep -qx 'NONCE_ROWS=1' <<<"${out}"; then
    pass 'Sec-Fetch-Site: same-origin is accepted and consumes the nonce'
else
    fail "same-origin submission refused: $(grep -E '^(FLAG|REDIRECT|NONCE_ROWS|ERRLOG)=' <<<"${out}" | tr '\n' ' ')"
fi

# 10b. Sec-Fetch-Site: cross-site is refused even with a panel Origin beside it:
# the browser's own signal wins, an Origin cannot talk it round.
assert_refused_then_usable 'Sec-Fetch-Site: cross-site' "$(mint_csrf 'b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0b0')" \
    SSO_SEC_FETCH_SITE=cross-site SSO_ORIGIN=https://panel.example.com
assert_refused_then_usable 'Sec-Fetch-Site: same-site' "$(mint_csrf 'b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1')" \
    SSO_SEC_FETCH_SITE=same-site

# 10c. No Sec-Fetch-Site, an Origin that is not the panel's: the click-through.
assert_not_logged_in_then_usable 'foreign Origin' "$(mint_csrf 'c0c0c0c0c0c0c0c0c0c0c0c0c0c0c0c0')" \
    SSO_SEC_FETCH_SITE= SSO_ORIGIN=https://evil.example
assert_not_logged_in_then_usable 'panel host on a non-default port' "$(mint_csrf 'c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c1')" \
    SSO_SEC_FETCH_SITE= SSO_ORIGIN=https://panel.example.com:8443
assert_not_logged_in_then_usable 'panel host over http' "$(mint_csrf 'c2c2c2c2c2c2c2c2c2c2c2c2c2c2c2c2')" \
    SSO_SEC_FETCH_SITE= SSO_ORIGIN=http://panel.example.com
assert_not_logged_in_then_usable 'opaque Origin: null' "$(mint_csrf 'c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3c3')" \
    SSO_SEC_FETCH_SITE= SSO_ORIGIN=null

# 10d. Neither header.
assert_not_logged_in_then_usable 'no Sec-Fetch-Site and no Origin' "$(mint_csrf 'd0d0d0d0d0d0d0d0d0d0d0d0d0d0d0d0')" \
    SSO_SEC_FETCH_SITE=

# 10e. No Sec-Fetch-Site (older browser) and an Origin naming a panel host,
# matched case-insensitively, IPv6 bracketed as the installer writes it.
ok10e=1
for pair in 'e0e0e0e0e0e0e0e0e0e0e0e0e0e0e0e0 https://PANEL.example.com' \
            'e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1 https://203.0.113.10' \
            'e2e2e2e2e2e2e2e2e2e2e2e2e2e2e2e2 https://[2001:db8::10]' \
            'e3e3e3e3e3e3e3e3e3e3e3e3e3e3e3e3 https://panel.example.com:443'; do
    out="$(csrf_flow "$(mint_csrf "${pair%% *}")" SSO_SEC_FETCH_SITE= SSO_ORIGIN="${pair#* }")"
    if ! grep -qx 'FLAG=1' <<<"${out}"; then
        ok10e=0; fail "panel Origin ${pair#* } refused: $(grep -E '^(FLAG|ERRLOG)=' <<<"${out}" | tr '\n' ' ')"
    fi
done
[[ "${ok10e}" -eq 1 ]] && pass 'no Sec-Fetch-Site: an Origin naming a configured panel host is accepted'

# 10f. No Sec-Fetch-Site, panel Origin, but the host list was never configured:
# fail closed rather than accept any Origin.
t10f="$(mint_csrf 'f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0f0')"
out="$(env SSO_SEC_FETCH_SITE= SSO_ORIGIN=https://panel.example.com \
    php "${WORKER}" flow "${PLUGIN}" "${TMP_ROOT}/rc.sqlite" "${SIDECAR}" "${t10f}" ok "${IMAP_HOST}" post)"
if grep -qF 'name="_shcp_continue"' <<<"${out}" && ! grep -qx 'FLAG=1' <<<"${out}" && ! grep -q '^CALLS=login' <<<"${out}"; then
    pass 'no configured panel hosts: an Origin-only submission gets the click-through, not a login'
else
    fail "unconfigured host list accepted an Origin: $(grep -E '^(FLAG|NONCE_ROWS)=' <<<"${out}" | tr '\n' ' ')"
fi


# --- 11. installer#914: the plugin verifies Ed25519 with the public key only --
# A leaked config.inc.php must not let anyone mint a login. The plugin holds
# only the panel's public key, so every forgery below is refused BEFORE the
# nonce is reserved (NONCE_ROWS=0) and login() is never called (CALLS=).
sig_flow() { # <token> [VAR=value...] -> flow output (same-origin, so only the token decides)
    local tok="$1"; shift
    env "$@" SSO_SEC_FETCH_SITE=same-origin \
        php "${WORKER}" flow "${PLUGIN}" "${TMP_ROOT}/rc.sqlite" "${SIDECAR}" "${tok}" ok "${IMAP_HOST}" post 2>&1
}
assert_forgery_refused() { # <label> <token> [VAR=value...]
    local label="$1" tok="$2"; shift 2
    local out
    out="$(sig_flow "${tok}" "$@")"
    if grep -qx 'FLAG=0' <<<"${out}" && grep -qx 'CALLS=' <<<"${out}" \
        && grep -qx 'NONCE_ROWS=0' <<<"${out}" && ! grep -q '^PHP \(Fatal\|Warning\)' <<<"${out}"; then
        pass "${label}: refused before the nonce, no login"
    else
        fail "${label}: not refused: $(grep -E '^(FLAG|CALLS|NONCE_ROWS|ERRLOG)=' <<<"${out}" | tr '\n' ' ')"
    fi
}
PUBLIC_KEY="$(run public-key)"
FORGER_SEED="$(printf 'a-forger-holds-a-different-seed!' | base64 -w0)"
payload11() { # <nonce> -> base64 payload the forger wants accepted
    php -r 'echo base64_encode(json_encode(["email" => "alice@example.com", "exp" => (int) $argv[1], "nonce" => $argv[2]]));' -- "${exp}" "$1"
}

# 11a. Control: a genuinely signed token logs in (so the refusals are not vacuous).
out="$(sig_flow "$(run mint 'alice@example.com' "${exp}" '1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a1a')")"
if grep -qx 'FLAG=1' <<<"${out}" && grep -qx 'NONCE_ROWS=1' <<<"${out}"; then
    pass 'a token signed with the panel key is accepted'
else
    fail "a genuinely signed token was refused: $(grep -E '^(FLAG|NONCE_ROWS|ERRLOG)=' <<<"${out}" | tr '\n' ' ')"
fi

# 11b. Signed by a different Ed25519 key.
assert_forgery_refused 'token signed by another key' \
    "$(SSO_MINT_SEED="${FORGER_SEED}" run mint 'alice@example.com' "${exp}" '1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b1b')"

# 11c. Algorithm confusion: an HMAC keyed with the public key the config holds,
# 128 hex characters (sha512) so it has the signature's exact shape, over the
# payload with and without the context prefix.
for prefix in '' 'shcp-webmail-sso-v1.'; do
    assert_forgery_refused "HMAC-sha512 keyed with the public key (prefix '${prefix}')" \
        "$(SSO_MINT_HMAC=sha512 SSO_MINT_HMAC_KEY="$(printf '%s' "${PUBLIC_KEY}" | base64 -d)" SSO_MINT_HMAC_MSG_PREFIX="${prefix}" \
            run mint 'alice@example.com' "${exp}" "1c1c1c1c1c1c1c1c1c1c1c1c1c1c1c$(printf '%02x' "${#prefix}")")"
done

# 11d. The old shared-secret scheme is dead even when a secret is still
# configured beside a valid public key: an HMAC-sha256 with that secret is refused.
assert_forgery_refused 'HMAC-sha256 with a leftover shcp_sso_secret' \
    "$(SSO_MINT_HMAC=sha256 SSO_MINT_HMAC_KEY='old-shared-secret' run mint 'alice@example.com' "${exp}" '1d1d1d1d1d1d1d1d1d1d1d1d1d1d1d1d')" \
    SSO_LEGACY_SECRET='old-shared-secret'

# 11e. Malformed signatures are refused cleanly, never a PHP error: odd length,
# upper-case hex, one byte short, non-hex.
good11e="$(run mint 'alice@example.com' "${exp}" '1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e1e')"
sig11e="${good11e#*.}"
for bad in "${sig11e:1}" "${sig11e^^}" "${sig11e:0:126}" "$(printf 'z%.0s' $(seq 1 128))"; do
    assert_forgery_refused "malformed signature (${#bad} chars)" "${good11e%%.*}.${bad}"
done

# 11f. Without a usable public key the plugin fails closed, even for a genuine token.
assert_forgery_refused 'no public key configured' \
    "$(run mint 'alice@example.com' "${exp}" '1f1f1f1f1f1f1f1f1f1f1f1f1f1f1f1f')" SSO_PUBLIC_KEY=''
assert_forgery_refused 'public key that is not 32 bytes' \
    "$(run mint 'alice@example.com' "${exp}" '1f2f1f2f1f2f1f2f1f2f1f2f1f2f1f2f')" SSO_PUBLIC_KEY="$(printf 'short' | base64 -w0)"
assert_forgery_refused 'the signing seed configured where the public key belongs' \
    "$(run mint 'alice@example.com' "${exp}" '1f3f1f3f1f3f1f3f1f3f1f3f1f3f1f3f')" SSO_PUBLIC_KEY="${SEED}"

# 11g. The plugin cannot sign: it contains no signing or MAC primitive and
# names no shared secret, so a config that reaches it gives nothing to mint with.
if grep -nE 'sodium_crypto_sign_detached|sodium_crypto_sign\(|sodium_crypto_sign_secretkey|sodium_crypto_sign_seed_keypair|hash_hmac|openssl_sign|shcp_sso_secret' "${PLUGIN}"; then
    fail 'the plugin carries a signing/MAC primitive or a shared-secret key (lines above)'
else
    pass 'the plugin has no signing or MAC primitive and no shared-secret config key'
fi

# --- 12. SC-webmail-sso-session-credential-bound: an SSO session re-checks its mailbox ---
# A password change kicks Dovecot, but an SSO session reconnects as the master user, so the
# plugin itself has to ask the panel. Each line is one scenario of check_sso_session().
sc="$(run session-check "${PLUGIN}")"
while read -r want; do
    if grep -qxF "${want}" <<<"${sc}"; then
        pass "sso session: ${want}"
    else
        fail "sso session: want '${want}', got: $(grep -F "${want%% *} " <<<"${sc}")"
    fi
done <<'WANT'
direct-login asked=0 killed=0 task=mail misses=0
within-interval asked=0 killed=0 task=mail misses=0
stamped-within-interval asked=0 killed=0 task=mail misses=0
stamped-after-interval asked=1 killed=1 task=login misses=0
stamped-after-a-miss asked=0 killed=0 task=mail misses=1
unstamped-after-interval asked=0 killed=0 task=mail misses=0
current asked=1 killed=0 task=mail misses=0
gone asked=1 killed=1 task=login misses=0
no-answer-twice asked=2 killed=0 task=mail misses=2
no-answer-thrice asked=3 killed=1 task=login misses=0
answer-resets-misses asked=5 killed=0 task=mail misses=2
no-token asked=0 killed=1 task=login misses=0
older-panel asked=3 killed=0 task=mail misses=0
stamped-404-thrice asked=3 killed=1 task=login misses=0
server-error-thrice asked=3 killed=1 task=login misses=0
gate-refused-thrice asked=3 killed=1 task=login misses=0
mixed-no-answer asked=3 killed=1 task=login misses=0
checked-then-quiet asked=1 killed=0
WANT

# The client, against a real TLS listener: it sends the webmail gate token and the session's
# token as JSON, and reads only the status line.
TLS="${TMP_ROOT}/tls"
mkdir -p "${TLS}"
openssl req -x509 -newkey rsa:2048 -nodes -keyout "${TLS}/k.pem" -out "${TLS}/c.pem" -days 1 -subj /CN=127.0.0.1 \
    -addext subjectAltName=IP:127.0.0.1 >/dev/null 2>&1
openssl req -x509 -newkey rsa:2048 -nodes -keyout "${TLS}/other-k.pem" -out "${TLS}/other.pem" -days 1 -subj /CN=127.0.0.1 \
    -addext subjectAltName=IP:127.0.0.1 >/dev/null 2>&1
printf '%s' 'abcdefghijklmnopqrstuvwxyz012345' >"${TLS}/token"
ask_panel() { # <status> [<pinned cafile>]: prints STATUS=n; the request lands in ${TLS}/req
    local port=$((20000 + RANDOM % 20000)) pid i
    rm -f "${TLS}/req" "${TLS}/req.ready"
    timeout 15 php "${SCRIPT_DIR}/session-panel-stub.php" "${port}" "${TLS}/c.pem" "${TLS}/k.pem" "$1" "${TLS}/req" &
    pid=$!
    for i in $(seq 50); do [[ -f "${TLS}/req.ready" ]] && break; sleep 0.1; done
    run session-client "${PLUGIN}" "https://127.0.0.1:${port}/api/internal/mail/sso-session" "${TLS}/token" "${@:2}"
    kill "${pid}" 2>/dev/null; wait "${pid}" 2>/dev/null
}
for status in 200 410; do
    got="$(ask_panel "${status}")"
    if [[ "${got}" == "STATUS=${status}" ]] && grep -q $'^X-Internal-Token: abcdefghijklmnopqrstuvwxyz012345\r$' "${TLS}/req" \
        && grep -q $'^POST /api/internal/mail/sso-session HTTP/1.0\r$' "${TLS}/req" && grep -qF '{"token":"tok"}' "${TLS}/req"; then
        pass "sso session client: ${status} read, gate token and session token sent"
    else
        fail "sso session client: want STATUS=${status}, got '${got}'; request: $(tr '\r\n' '  ' <"${TLS}/req" 2>/dev/null)"
    fi
done
got="$(run session-client "${PLUGIN}" "https://127.0.0.1:9/api/internal/mail/sso-session" "${TLS}/token")"
[[ "${got}" == "STATUS=0" ]] && pass "sso session client: nothing listening is no answer" || fail "sso session client: nothing listening gave ${got}"
# Plain http, against a listener that records any connection: refused before connecting, not
# merely unanswered (gate Low 2 on #2885).
port=$((20000 + RANDOM % 20000)); rm -f "${TLS}/plain"
timeout 10 php -r '$s = stream_socket_server("tcp://127.0.0.1:" . $argv[1]); touch($argv[2] . ".ready"); if (@stream_socket_accept($s, 5)) { touch($argv[2]); }' "${port}" "${TLS}/plain" &
pid=$!
for i in $(seq 50); do [[ -f "${TLS}/plain.ready" ]] && break; sleep 0.1; done
got="$(run session-client "${PLUGIN}" "http://127.0.0.1:${port}/api/internal/mail/sso-session" "${TLS}/token")"
kill "${pid}" 2>/dev/null; wait "${pid}" 2>/dev/null
[[ "${got}" == "STATUS=0" && ! -e "${TLS}/plain" ]] && pass "sso session client: a plain-http endpoint is refused without connecting" \
    || fail "sso session client: http gave ${got}, connected: $([[ -e "${TLS}/plain" ]] && echo yes || echo no)"
# Pinned (gate Low 1): the password driver's anchor verifies the panel; another anchor is no answer
# and the gate token is never sent; an unreadable one sends nothing.
got="$(ask_panel 200 "${TLS}/c.pem")"
[[ "${got}" == "STATUS=200" ]] && grep -q $'^X-Internal-Token: ' "${TLS}/req" && pass "sso session client: pinned to the panel's anchor, 200 read" \
    || fail "sso session client: pinned to the right anchor gave '${got}'"
got="$(ask_panel 200 "${TLS}/other.pem")"
[[ "${got}" == "STATUS=0" && ! -s "${TLS}/req" ]] && pass "sso session client: a peer the pinned anchor does not sign gets no request" \
    || fail "sso session client: wrong anchor gave '${got}', request: $(tr '\r\n' '  ' <"${TLS}/req" 2>/dev/null)"
got="$(ask_panel 200 "${TLS}/missing.pem")"
[[ "${got}" == "STATUS=0" && ! -s "${TLS}/req" ]] && pass "sso session client: an unreadable anchor sends nothing" || fail "sso session client: unreadable anchor gave '${got}'"
got="$(run session-client "${PLUGIN}" "https://127.0.0.1:9/api/internal/mail/sso-session" "${TLS}/missing")"
[[ "${got}" == "STATUS=0" ]] && pass "sso session client: no gate token, no request" || fail "sso session client: missing token gave ${got}"

print_results
[[ "${fails}" -eq 0 ]]
