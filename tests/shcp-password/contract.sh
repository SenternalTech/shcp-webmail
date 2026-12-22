#!/usr/bin/env bash
# SPDX-License-Identifier: MIT
# shcp_password's static contract: what fails only at runtime, for one user at a time.
#   - No curl_* call: the Roundcube pool disables curl_exec/curl_multi_exec, and
#     php_admin_value cannot be lifted at runtime.
#   - Roundcube builds the driver class from its file name: shcp.php holds rcube_shcp_password.
#   - The panel call is bounded (connect timeout passed to stream_socket_client, the read
#     against a deadline) and an unreachable panel is PASSWORD_CONNECT_ERROR, not a hang
#     or "wrong password".
#   - In-process in GPL Roundcube, so MIT with its grant beside it (licensing rule 2).
#   - Parses, and stays within Roundcube's PHP floor (composer.json-dist).
# Moved here from shcp-installer's test_roundcube_password_driver.sh when the installer's
# samples/ copy of the driver was deleted (shcp-master#5390 B3). The TLS pin (SC-904) is
# tls.sh; the installer pins password_driver = 'shcp' in its webmail component.
set -uo pipefail
root="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
dir="${root}/plugins/shcp_password"
drv="${dir}/shcp.php"
fails=0
ok() { echo "PASS: $1"; }
no() { echo "FAIL: $1"; fails=$((fails + 1)); }

[[ -f "${drv}" ]] || { echo "FAIL: ${drv} is missing"; exit 1; }

grep -qx 'class rcube_shcp_password' "${drv}" \
    && ok "shcp.php holds rcube_shcp_password" \
    || no "shcp.php must define 'class rcube_shcp_password' (Roundcube builds it from the file name)"

# Calls only: the header explains in prose why there are none.
hits="$(grep -oE '\bcurl_[a-z_]+[[:space:]]*\(' "${drv}" | sort -u | tr '\n' ' ')"
[[ -z "${hits}" ]] && ok "no curl_* call (the pool disables curl)" || no "driver calls curl: ${hits}"

grep -q 'stream_socket_client(' "${drv}" \
    && grep -q 'self::CONNECT_TIMEOUT,' "${drv}" \
    && ok "the socket is opened with the connect timeout" \
    || no "stream_socket_client is not given CONNECT_TIMEOUT"
grep -q 'microtime(true) + self::READ_TIMEOUT' "${drv}" \
    && ok "the response is read against a deadline" \
    || no "the response read is not bounded by a deadline"
grep -q "'code' => PASSWORD_CONNECT_ERROR" "${drv}" \
    && ok "an unreachable panel is PASSWORD_CONNECT_ERROR" \
    || no "an unreachable panel no longer maps to PASSWORD_CONNECT_ERROR"

[[ "$(head -n1 "${dir}/LICENSE" 2>/dev/null)" == "MIT License" ]] \
    && grep -q 'Permission is hereby granted, free of charge' "${dir}/LICENSE" \
    && grep -q '@license MIT' "${drv}" \
    && ok "MIT, granted beside the driver and tagged in it" \
    || no "plugins/shcp_password must carry the MIT grant (LICENSE) and @license MIT"

if php -l "${drv}" >/dev/null 2>&1; then ok "php -l"; else no "php -l: $(php -l "${drv}" 2>&1)"; fi
grep -q '"php": ">=7' "${root}/composer.json-dist" \
    || no "composer.json-dist no longer says Roundcube's floor is PHP 7.x: re-check the next pattern"
modern="$(grep -nE '\breadonly[[:space:]]+(public|private|protected|[a-z$])|\?->|^[[:space:]]*enum[[:space:]]+[A-Z]|\bmatch[[:space:]]*\(|\.\.\.[a-z_]+:|:[[:space:]]*never[[:space:]]*$' "${drv}" || true)"
[[ -z "${modern}" ]] && ok "within Roundcube's PHP floor" || no "PHP 8-only syntax: ${modern}"

(( fails == 0 )) && echo "Passed" || echo "${fails} failed"
exit $(( fails > 0 ))
