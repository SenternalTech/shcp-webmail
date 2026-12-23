#!/usr/bin/env bash
# SPDX-License-Identifier: MIT
# shcp_sso's hand-off nonce is reserved atomically and fails closed (SC-241, SC-569):
# two PHP processes validating one token at once give exactly one acceptance; a
# replay, an expired or a forged token is refused without reserving a row; the
# postgres provider's ON CONFLICT path keeps an explicit UTC expiry; a failed
# write refuses the login. Run on the real Roundcube cache_shared schema in SQLite.
# Moved from shcp-installer tests/unit/test_shcp_sso_atomic_nonce.sh
# (shcp-master#5390 B3), which tested a stale samples/ copy of this plugin.

set -uo pipefail

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PROJECT_ROOT="$(cd "${SCRIPT_DIR}/../.." && pwd)"
PLUGIN="${PROJECT_ROOT}/plugins/shcp_sso/shcp_sso.php"
WORKER="${SCRIPT_DIR}/nonce-worker.php"
fails=0
pass() { echo "PASS: $*"; }
fail() { echo "FAIL: $*" >&2; fails=$((fails + 1)); }
print_results() { [[ "${fails}" -eq 0 ]] && echo "Passed" || echo "${fails} failure(s)" >&2; }


TMP_ROOT="$(mktemp -d -t shcp-sso-nonce.XXXXXX)"
trap 'rm -rf -- "${TMP_ROOT}"' EXIT
DB="${TMP_ROOT}/roundcube.sqlite"
# installer#914: base64 32-byte Ed25519 seed; the plugin gets its public key.
SEED='YXRvbWljLW5vbmNlLXRlc3Qtc2VlZC03NDEtMDAwMDA='
export SSO_SEED="${SEED}"
SSO_PUBLIC_KEY_FILE="${TMP_ROOT}/sso-public-key"
export SSO_PUBLIC_KEY_FILE
printf '%s' "${SEED}" | php -r '
    $seed = base64_decode(trim((string) stream_get_contents(STDIN)), true);
    echo base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_seed_keypair($seed)));
' >"${SSO_PUBLIC_KEY_FILE}"

run_worker() { php "${WORKER}" "$@"; }

if ! php -r 'exit(extension_loaded("pdo_sqlite") ? 0 : 1);'; then
    fail 'pdo_sqlite is required for the real Roundcube SQLite schema test'
    print_results
    exit 1
fi

run_worker init "${DB}"

schema="$(run_worker schema "${DB}")"
if [[ "${schema}" == *'PRIMARY KEY (cache_key)'* ]]; then
    pass 'fixture carries Roundcube cache_shared uniqueness constraint'
else
    fail 'fixture does not carry Roundcube cache_shared primary key'
fi

expires="$(( $(date +%s) + 60 ))"
nonce='0123456789abcdef0123456789abcdef'
token="$(run_worker mint "${DB}" 'user@example.com' "${expires}" "${nonce}")"

# Two independent PHP processes wait at a barrier, then validate the same token.
start="${TMP_ROOT}/start"
ready_a="${TMP_ROOT}/ready-a"
ready_b="${TMP_ROOT}/ready-b"
SSO_READY="${ready_a}" SSO_START="${start}" run_worker validate "${DB}" "${token}" "${PLUGIN}" >"${TMP_ROOT}/a.out" 2>"${TMP_ROOT}/a.err" &
pid_a=$!
SSO_READY="${ready_b}" SSO_START="${start}" run_worker validate "${DB}" "${token}" "${PLUGIN}" >"${TMP_ROOT}/b.out" 2>"${TMP_ROOT}/b.err" &
pid_b=$!

for _ in $(seq 1 1000); do
    [[ -e "${ready_a}" && -e "${ready_b}" ]] && break
    sleep 0.01
done
if [[ -e "${ready_a}" && -e "${ready_b}" ]]; then
    touch "${start}"
else
    fail 'two-process barrier did not arm'
    touch "${start}"
fi
wait "${pid_a}"; rc_a=$?
wait "${pid_b}"; rc_b=$?

accepts="$(grep -hxc 'ACCEPT' "${TMP_ROOT}/a.out" "${TMP_ROOT}/b.out" | awk '{s += $1} END {print s + 0}')"
rejects="$(grep -hxc 'REJECT' "${TMP_ROOT}/a.out" "${TMP_ROOT}/b.out" | awk '{s += $1} END {print s + 0}')"
if [[ "${rc_a}" -eq 0 && "${rc_b}" -eq 0 && "${accepts}" -eq 1 && "${rejects}" -eq 1 ]]; then
    pass 'parallel replay has exactly one winner across two PHP processes'
else
    fail "parallel replay result: rc=${rc_a}/${rc_b}, accept=${accepts}, reject=${rejects}"
fi

if [[ "$(run_worker count "${DB}")" -eq 1 ]]; then
    pass 'parallel validation persisted exactly one nonce row'
else
    fail 'parallel validation did not persist exactly one nonce row'
fi

# A fresh token succeeds once, then its sequential replay is rejected.
nonce='11111111111111111111111111111111'
token="$(run_worker mint "${DB}" 'user@example.com' "${expires}" "${nonce}")"
first="$(run_worker validate "${DB}" "${token}" "${PLUGIN}" 2>/dev/null)"
second="$(run_worker validate "${DB}" "${token}" "${PLUGIN}" 2>/dev/null)"
if [[ "${first}" == 'ACCEPT' && "${second}" == 'REJECT' ]]; then
    pass 'sequential replay is rejected after one acceptance'
else
    fail "sequential replay result: first=${first}, second=${second}"
fi

# The click-through peek (reserve: false) checks a token without spending it,
# so its button can; check_sso_token's accept path is the one that spends it.
nonce='44444444444444444444444444444444'
token="$(run_worker mint "${DB}" 'user@example.com' "${expires}" "${nonce}")"
before="$(run_worker count "${DB}")"
peek="$(SSO_RESERVE=0 run_worker validate "${DB}" "${token}" "${PLUGIN}" 2>/dev/null)"
after="$(run_worker count "${DB}")"
spend="$(run_worker validate "${DB}" "${token}" "${PLUGIN}" 2>/dev/null)"
if [[ "${peek}" == 'ACCEPT' && "${before}" -eq "${after}" && "${spend}" == 'ACCEPT' ]]; then
    pass 'a reserve: false check reserves nothing and leaves the token usable once'
else
    fail "peek: peek=${peek}, rows=${before}->${after}, spend=${spend}"
fi
entry="$(awk '/function check_sso_token\(/,/^    }$/' "${PLUGIN}")"
confirm="$(awk '/=== .confirm.\) \{$/,/^        }$/' <<<"${entry}")"
# shellcheck disable=SC2016 # literal PHP source, not shell expansions
refused="$(awk '/!== .accept.\) \{$/,/^        }$/' <<<"${entry}")"
# shellcheck disable=SC2016 # literal PHP source, not shell expansions
if [[ "$(grep -cF '$this->validate_token(' <<<"${entry}")" -eq 3 ]] \
    && grep -qxF '        $email = $this->validate_token($token);' <<<"${entry}" \
    && grep -qF 'validate_token($token, reserve: false)' <<<"${confirm}" \
    && grep -qF 'validate_token($token, reserve: false)' <<<"${refused}"; then
    pass 'check_sso_token spends the nonce on accept and only peeks on the click-through and on a refusal'
else
    fail 'check_sso_token no longer spends on accept, or peeks outside the click-through and refusal branches'
fi

# Roundcube names its PostgreSQL provider "postgres". Exercise that exact
# branch (including ON CONFLICT), reject backtick SQL before SQLite can
# normalize it, and pin an explicit UTC offset on timestamptz.
POSTGRES_DB="${TMP_ROOT}/roundcube-postgres-contract.sqlite"
run_worker init "${POSTGRES_DB}"
nonce='aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'
token="$(run_worker mint "${POSTGRES_DB}" 'user@example.com' "${expires}" "${nonce}")"
postgres_first="$(SSO_DB_PROVIDER=postgres run_worker validate "${POSTGRES_DB}" "${token}" "${PLUGIN}" 2>/dev/null)"
postgres_second="$(SSO_DB_PROVIDER=postgres run_worker validate "${POSTGRES_DB}" "${token}" "${PLUGIN}" 2>/dev/null)"
postgres_expiry="$(run_worker expiry "${POSTGRES_DB}")"
run_worker gc "${POSTGRES_DB}"
postgres_after_gc="$(run_worker count "${POSTGRES_DB}")"
if [[ "${postgres_first}" == 'ACCEPT' && "${postgres_second}" == 'REJECT' \
    && "${postgres_expiry}" == *'+00:00' && "${postgres_after_gc}" -eq 1 ]]; then
    pass 'Roundcube postgres provider reserves once with explicit UTC expiry and survives pre-expiry GC'
else
    fail "postgres contract: first=${postgres_first}, second=${postgres_second}, expiry=${postgres_expiry}, rows-after-gc=${postgres_after_gc}"
fi

before="$(run_worker count "${DB}")"
expired="$(run_worker mint "${DB}" 'user@example.com' "$(( $(date +%s) - 1 ))" '22222222222222222222222222222222')"
expired_result="$(run_worker validate "${DB}" "${expired}" "${PLUGIN}" 2>/dev/null)"
invalid_token="${token%%.*}.0000000000000000000000000000000000000000000000000000000000000000"
invalid_result="$(run_worker validate "${DB}" "${invalid_token}" "${PLUGIN}" 2>/dev/null)"
after="$(run_worker count "${DB}")"
if [[ "${expired_result}" == 'REJECT' && "${invalid_result}" == 'REJECT' && "${before}" -eq "${after}" ]]; then
    pass 'expired and invalid tokens are rejected without reserving a nonce'
else
    fail "invalid-input result: expired=${expired_result}, invalid=${invalid_result}, rows=${before}->${after}"
fi

# Removing the real cache_shared table forces the INSERT to fail. Authentication
# must fail closed rather than treating an unavailable replay store as optional.
run_worker drop-table "${DB}"
nonce='33333333333333333333333333333333'
token="$(run_worker mint "${DB}" 'user@example.com' "${expires}" "${nonce}")"
db_result="$(run_worker validate "${DB}" "${token}" "${PLUGIN}" 2>"${TMP_ROOT}/db.err")"
if [[ "${db_result}" == 'REJECT' ]] && grep -qF 'nonce reservation database write failed' "${TMP_ROOT}/db.err"; then
    pass 'database write failure rejects authentication and records the cause'
else
    fail "database write failure did not fail closed: result=${db_result}"
fi

# Source contract: the security property must not regress to Roundcube's deferred
# non-indexed cache set(), nor to a process-local flock.
if grep -qF 'INSERT OR IGNORE' "${PLUGIN}" \
    && grep -qF "provider === 'postgres'" "${PLUGIN}" \
    && ! grep -qF "provider === 'pgsql'" "${PLUGIN}" \
    && ! grep -qF 'get_cache_shared' "${PLUGIN}" \
    && ! grep -qF 'flock(' "${PLUGIN}" \
    && grep -qF "private const PUBLIC_KEY_FILE = '/etc/shcp-roundcube/sso-public-key';" "${PLUGIN}" \
    && ! grep -qF "defined('SHCP_SSO_PUBLIC_KEY_FILE')" "${PLUGIN}"; then
    pass 'plugin uses atomic SQLite uniqueness, not deferred cache get/set or flock'
else
    fail 'plugin source no longer uses the atomic nonce reservation path'
fi

print_results
[[ "${fails}" -eq 0 ]]
