#!/usr/bin/env bash
# SPDX-License-Identifier: MIT
# plugins/jqueryui names a script the payload omits (inputs.json "omit"). A page that starts
# jQuery UI must not ask for it, and every script and stylesheet the page asks for must ship.
# usage: jqueryui-page.sh PAYLOAD_DIR  (distribution/assemble.php's payload; copied, not changed)

set -euo pipefail

PAYLOAD="${1:?usage: jqueryui-page.sh PAYLOAD_DIR}"
W="$(mktemp -d -t shcp-jqueryui.XXXXXX)"
pid=''
trap '[[ -z "${pid}" ]] || kill "${pid}" 2>/dev/null; wait 2>/dev/null; rm -rf -- "${W}"' EXIT
fail() { echo "FAIL: $*" >&2; exit 1; }

cp -a "${PAYLOAD}" "${W}/rc"
mkdir "${W}/tmp" "${W}/logs"
cat >"${W}/rc/config/config.inc.php" <<PHP
<?php
\$config['db_dsnw'] = 'sqlite:///${W}/rc.db?mode=0640';
\$config['log_driver'] = 'file';
\$config['log_dir'] = '${W}/logs';
\$config['temp_dir'] = '${W}/tmp';
\$config['des_key'] = 'abcdefghijklmnopqrstuvwx';
\$config['plugins'] = ['jqueryui'];
PHP
URL="http://127.0.0.1:$((20000 + RANDOM % 20000))/"
php -S "${URL:7:-1}" -t "${W}/rc" >"${W}/logs/server" 2>&1 & pid=$!
for _ in $(seq 100); do curl -s -o /dev/null "${URL}" && break; sleep 0.1; done
curl -fsS -o "${W}/page" "${URL}"

grep -q 'plugins/jqueryui/js/jquery-ui\.min\.js' "${W}/page" || fail 'control: the page does not start jQuery UI'
omitted="$(jq -r '.omit[].path' "$(dirname "${BASH_SOURCE[0]}")/../distribution/inputs.json")"
[[ -n "${omitted}" ]] || fail 'control: inputs.json omits nothing'
while read -r path; do
    ! grep -qF "${path}" "${W}/page" || fail "the page asks for the omitted ${path}"
done <<<"${omitted}"

assets="$(grep -oE '(src|href)="[^"]+\.(js|css)[^"]*"' "${W}/page" | sed -E 's/^[a-z]+="//; s/"$//; s/\?.*//' | sort -u)"
[[ -n "${assets}" ]] || fail 'control: the page asks for no script'
while read -r asset; do
    [[ -f "${W}/rc/${asset}" ]] || fail "the page asks for ${asset}, which does not ship"
done <<<"${assets}"
echo "PASS: $(wc -l <<<"${assets}") scripts and stylesheets, all shipped, none omitted"
