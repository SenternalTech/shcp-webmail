#!/usr/bin/env bash
# SPDX-License-Identifier: MIT
# The hand-off against the real Roundcube of an assembled payload, over HTTP with a browser's
# cookie jar: another mailbox replaces the one that is open, and a session ends with the panel
# session that opened it (SC-webmail-sso-session-credential-bound). Beside it run a small IMAP
# server and a TLS stand-in for the panel's session question.
# usage: replace-session.sh PAYLOAD_DIR  (distribution/assemble.php's payload; copied, not changed)

set -uo pipefail

HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PAYLOAD="${1:?usage: replace-session.sh PAYLOAD_DIR}"
export SSO_SEED='bWFzdGVyLXByb3h5LXRlc3Qtc2VlZC0xNjM1LTAwMDA='
export SSO_MINT_ST; SSO_MINT_ST="$(printf 'a%.0s' {1..64})"
fails=0
pass() { echo "PASS: $*"; }
fail() { echo "FAIL: $*" >&2; fails=$((fails + 1)); }

W="$(mktemp -d -t shcp-replace.XXXXXX)"
pids=()
trap 'kill "${pids[@]}" 2>/dev/null; wait 2>/dev/null; rm -rf -- "${W}"' EXIT
cp -a "${PAYLOAD}" "${W}/rc"
mkdir -p "${W}/panel" "${W}/tmp" "${W}/logs"
printf 'shcp_sso_master\nMasterPw\n' >"${W}/sso-master"
printf 'abcdefghijklmnopqrstuvwxyz012345' >"${W}/gate"
php "${HERE}/master-proxy-worker.php" public-key >"${W}/public-key"
# The trust root is a fixed path on purpose; only this copy points elsewhere. The plugin under
# test is the checkout's, whatever payload it is laid into.
cp "${HERE}/../../plugins/shcp_sso/"*.php "${W}/rc/plugins/shcp_sso/"
sed -i "s#'/etc/shcp-roundcube/sso-public-key'#'${W}/public-key'#" "${W}/rc/plugins/shcp_sso/shcp_sso.php"
openssl req -x509 -newkey rsa:2048 -nodes -keyout "${W}/k.pem" -out "${W}/c.pem" -days 1 -subj /CN=127.0.0.1 \
    -addext subjectAltName=IP:127.0.0.1 >/dev/null 2>&1
base=$((20000 + RANDOM % 20000))
cat >"${W}/rc/config/config.inc.php" <<PHP
<?php
\$config['db_dsnw'] = 'sqlite:///${W}/rc.db?mode=0640';
\$config['log_driver'] = 'file';
\$config['log_dir'] = '${W}/logs';
\$config['temp_dir'] = '${W}/tmp';
\$config['imap_host'] = '127.0.0.1:$((base + 1))';
\$config['smtp_host'] = '127.0.0.1:$((base + 9))';
\$config['des_key'] = 'abcdefghijklmnopqrstuvwx';
\$config['session_samesite'] = 'Lax';
\$config['plugins'] = ['shcp_sso', 'ticket_log'];
\$config['shcp_sso_master_file'] = '${W}/sso-master';
\$config['shcp_sso_session_endpoint'] = 'https://127.0.0.1:$((base + 2))/api/internal/mail/sso-session';
\$config['shcp_password_token_file'] = '${W}/gate';
\$config['shcp_password_cafile'] = '${W}/c.pem';
PHP
# What the contacts plugin is told: every ticket shcp_sso passes on.
mkdir "${W}/rc/plugins/ticket_log"
cat >"${W}/rc/plugins/ticket_log/ticket_log.php" <<PHP
<?php
class ticket_log extends rcube_plugin
{
    public function init(): void
    {
        \$this->add_hook('shcp_sso_authenticated', static function (array \$args): array {
            file_put_contents('${W}/tickets', \$args['email'] . ' ' . (\$args['dav_ticket'] ?? '-') . "\\n", FILE_APPEND);
            return \$args;
        });
    }
}
PHP
php "${HERE}/fake-imap.php" "$((base + 1))" "${W}/imap.log" & pids+=($!)
php "${HERE}/panel-server.php" "$((base + 2))" "${W}/c.pem" "${W}/k.pem" "${W}/panel" & pids+=($!)
php -S "127.0.0.1:${base}" -t "${W}/rc" >"${W}/logs/server" 2>&1 & pids+=($!)
URL="http://127.0.0.1:${base}/"
for _ in $(seq 100); do
    [[ -f "${W}/imap.log" && -f "${W}/panel/asked" ]] && curl -s -o /dev/null "${URL}" && break
    sleep 0.1
done

n=0
mint() { # <mailbox> <ws>: sets TOKEN
    n=$((n + 1))
    TOKEN="$(SSO_MINT_WS="$2" php "${HERE}/master-proxy-worker.php" mint "$1" "$(($(date +%s) + 60))" "$(printf '%032x' "${n}")")"
}
hand_off() { # <jar> <token> [curl args]: the status and Location of the POST; the browser's jar is updated
    local jar="$1" token="$2"; shift 2
    # The default is the panel's own page; a caller's header replaces it.
    [[ $# -gt 0 ]] || set -- -H 'Sec-Fetch-Site: same-origin'
    curl -s -o "${W}/body" -w '%{http_code} %{redirect_url}' -b "${W}/${jar}" -c "${W}/${jar}" "$@" \
        --data-urlencode "_sso_token=${token}" "${URL}"
}
mail() { # <jar>: the mail page, as a click on Mail loads it
    curl -s -b "${W}/$1" -c "${W}/$1" "${URL}?_task=mail" >"${W}/page"
}
shows() { # <jar> <mailbox or nobody>
    mail "$1"
    case "$2" in
        nobody) ! grep -qE '(alice|bob)@example\.com' "${W}/page" ;;
        alice) grep -q 'alice@example\.com' "${W}/page" && ! grep -q 'bob@example\.com' "${W}/page" ;;
        bob) grep -q 'bob@example\.com' "${W}/page" && ! grep -q 'alice@example\.com' "${W}/page" ;;
    esac
}
expect() { # <label> <jar> <who>
    if shows "$2" "$3"; then pass "$1"; else fail "$1: the page shows $(grep -oE '(alice|bob)@example\.com' "${W}/page" | sort | uniq -c | tr '\n' ' ')"; fi
}
sessions() { php -r '$d = new PDO("sqlite:" . $argv[1]); foreach ($d->query("SELECT vars FROM session") as $r) { if (str_contains((string) base64_decode($r[0]), $argv[2])) { echo "x"; } }' "${W}/rc.db" "$1" | wc -c; }
clock() { # <seconds>: every session last asked that long ago
    php -r '$d = new PDO("sqlite:" . $argv[1]); foreach ($d->query("SELECT sess_id, vars FROM session")->fetchAll() as $r) { $v = preg_replace_callback("/shcp_sso_checked_at\|i:(\d+);/", static fn ($m) => "shcp_sso_checked_at|i:" . ($m[1] - (int) $argv[2]) . ";", (string) base64_decode($r[1])); $d->prepare("UPDATE session SET vars = ? WHERE sess_id = ?")->execute([base64_encode($v), $r[0]]); }' "${W}/rc.db" "$1"
}

# --- 1. another mailbox replaces the open one -------------------------------
mint alice@example.com ws-a; hand_off one "${TOKEN}" >/dev/null
expect 'the first hand-off opens its mailbox' one alice
php -r '$d = new PDO("sqlite:" . $argv[1]); $d->exec("UPDATE users SET language = '"'de_DE'"', preferences = '"'"'" . serialize(["drafts_mbox" => "Entwuerfe"]) . "'"'"'");' "${W}/rc.db"
cp "${W}/one" "${W}/old-cookies"
mint bob@example.com ws-b; got="$(hand_off one "${TOKEN}")"
[[ "${got}" == "302 ${URL}?_task=mail"* ]] && pass 'the second hand-off is answered with the mail page, not an error' \
    || fail "the second hand-off answered ${got}: $(grep -oiE 'request check failed|csrf' "${W}/body" | head -1)"
expect 'and it is the second mailbox that is open' one bob
expect 'the cookies of the replaced session open nothing' old-cookies nobody
[[ "$(sessions 'alice@example.com')" -eq 0 ]] && pass 'the replaced session is gone from the server' || fail 'the replaced session is still stored'
lang="$(php -r '$d = new PDO("sqlite:" . $argv[1]); echo $d->query("SELECT language || preferences FROM users WHERE username = '"'bob@example.com'"'")->fetchColumn();' "${W}/rc.db")"
[[ "${lang}" != *de_DE* && "${lang}" != *Entwuerfe* ]] && pass 'nothing of the first user reaches the second' || fail "the second user starts with the first one's settings: ${lang}"

# --- 2. a second browser is another session --------------------------------
mint bob@example.com ws-b2; hand_off two "${TOKEN}" >/dev/null
mint alice@example.com ws-a2; hand_off one "${TOKEN}" >/dev/null
expect 'the first browser moved on' one alice
expect 'the second browser stays signed in' two bob

# --- 3. the same mailbox again keeps the session ---------------------------
before="$(grep roundcube_sessid "${W}/one" | awk '{print $NF}')"
mint alice@example.com ws-a3; hand_off one "${TOKEN}" >/dev/null
[[ "$(grep roundcube_sessid "${W}/one" | awk '{print $NF}')" == "${before}" ]] && pass 'the same mailbox keeps its session: a draft in another tab survives' \
    || fail 'the same mailbox lost its session'
echo ws-a2 >>"${W}/panel/ended"; clock 10
expect 'and it goes by the newer hand-off' one alice
SSO_MINT_DAV=newer-ticket mint alice@example.com ws-a3; hand_off one "${TOKEN}" >/dev/null
[[ "$(tail -n 1 "${W}/tickets")" == 'alice@example.com newer-ticket' ]] && pass 'the newer contacts ticket is passed on' \
    || fail "contacts were told: $(tail -n 1 "${W}/tickets")"
sed -i 's/\(roundcube_sessauth\t\).*/\1stale/' "${W}/one"
mint alice@example.com ws-a3; hand_off one "${TOKEN}" >/dev/null
expect 'a session whose own cookie check fails is replaced, not gone on with' one alice

# --- 4. the panel session ended --------------------------------------------
echo ws-a3 >>"${W}/panel/ended"; clock 3
expect 'control: the panel is asked at most every five seconds' one alice
clock 5
expect 'once the panel session has ended the next click shows nobody' one nobody
[[ "$(sessions 'alice@example.com')" -eq 0 ]] && pass 'its session is gone from the server' || fail 'its session is still stored'
expect 'the other browser is not affected' two bob
mint alice@example.com ws-late; echo ws-late >>"${W}/panel/ended"; signins="$(wc -l <"${W}/imap.log")"
hand_off one "${TOKEN}" >/dev/null
expect 'a hand-off used after its panel session ended opens nothing' one nobody
[[ "$(wc -l <"${W}/imap.log")" -eq "${signins}" ]] && pass 'and never signs in to the mail server' || fail 'it signed in to the mail server'

# --- 5. a hand-off that fails leaves no old mailbox behind ------------------
mint alice@example.com ws-c; spent="${TOKEN}"; hand_off three "${spent}" >/dev/null
got="$(hand_off three "${spent}")"
[[ "${got}" == "302 ${URL}?_task=mail"* ]] && pass 'the same hand-off sent again (reload) goes to the mailbox it opened' || fail "a reload answered ${got}"
expect 'which is still open' three alice
hand_off two "${spent}" >"${W}/got"
grep -q '^302 ' "${W}/got" && ! grep -qi 'request check failed' "${W}/body" && pass 'a spent hand-off is sent to the sign-in, not to an error page' || fail "a spent hand-off answered $(cat "${W}/got")"
expect 'and the mailbox that was open is not what the next click shows' two nobody
mint bob@example.com ws-d; echo 503 >"${W}/panel/status"; hand_off three "${TOKEN}" >/dev/null; : >"${W}/panel/status"
expect 'a hand-off the panel does not confirm opens nothing and leaves nothing open' three nobody

# --- 6. a sibling host's POST -----------------------------------------------
# The cookies are SameSite=Lax: only a host of the same site has them sent along.
mint alice@example.com ws-e; hand_off four "${TOKEN}" >/dev/null
hand_off four 'bm90LWEtdG9rZW4=.00' -H 'Sec-Fetch-Site: same-site' >/dev/null
expect 'a made-up token from a sibling host ends nothing' four alice
mint bob@example.com ws-f; hand_off four "${TOKEN}" -H 'Sec-Fetch-Site: same-site' >/dev/null
expect 'a real one from a sibling host opens nothing, and the open mailbox is closed' four nobody

# --- 7. a browser without Sec-Fetch-Site: the page that asks ----------------
mint alice@example.com ws-g; hand_off five "${TOKEN}" >/dev/null
mint bob@example.com ws-h
hand_off five "${TOKEN}" -H 'X-None: 1' >/dev/null
grep -q '_shcp_continue' "${W}/body" && grep -q 'bob@example.com' "${W}/body" && pass 'it names the mailbox and asks' || fail 'no click-through page'
request="$(sed -n 's/.*name="_token" value="\([^"]*\)".*/\1/p' "${W}/body")"
expect 'the open mailbox is closed before the button is pressed' five nobody
got="$(hand_off five "${TOKEN}" --data-urlencode "_token=${request}" --data-urlencode '_shcp_continue=1')"
expect 'the button opens the mailbox it named' five bob

# --- 8. a panel restart is not a sign-out -----------------------------------
echo 503 >"${W}/panel/status"; clock 10
expect 'one check with no answer ends nothing' five bob
: >"${W}/panel/asked"; clock 30; mail five
[[ ! -s "${W}/panel/asked" ]] && pass 'after no answer the panel is asked again a minute later' || fail 'the panel was asked again within the minute'
clock 40; mail five; clock 61
expect 'the third in a row ends it' five nobody

[[ "${fails}" -eq 0 ]] && echo Passed || { echo "${fails} failure(s)" >&2; for f in "${W}/logs/"*; do echo "== ${f}"; tail -n 12 "${f}"; done >&2; exit 1; }
