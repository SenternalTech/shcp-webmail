#!/usr/bin/env bash
# SPDX-License-Identifier: MIT
# TinyMCE 5.10.9's XSS advisories (GHSA-vg35-5wq7-3x7w, GHSA-q742-qvgc-gc2f,
# GHSA-w9jx-4g6g-rp7x) in a real browser: the payload's TinyMCE and editor.js, with and
# without plugins/shcp_editor_clean. With it every row must be clean; without it every
# advisory must have a row that fails, or the rows prove nothing.
# usage: run.sh PAYLOAD_DIR   (CHROME may name the browser binary)

set -euo pipefail

PAYLOAD="$(cd "${1:?usage: run.sh PAYLOAD_DIR}" && pwd)"
HERE="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
CHROME="${CHROME:-$(command -v google-chrome || command -v chromium || command -v chromium-browser || true)}"
[[ -x "${CHROME}" ]] || { echo "FAIL: no Chrome/Chromium (set CHROME)" >&2; exit 1; }
W="$(mktemp -d -t shcp-editor-browser.XXXXXX)"
trap 'rm -rf -- "${W}"' EXIT

page() { # $1 = name, $2 = cleaner script tag or nothing
    cat >"${W}/$1.html" <<HTML
<!DOCTYPE html>
<html><head><meta charset="utf-8">
<script src="file://${PAYLOAD}/program/js/jquery.min.js"></script>
<script src="file://${PAYLOAD}/program/js/common.js"></script>
<script>
var rcmail = new rcube_event_engine();
rcmail.env = {task: 'settings', action: 'shcp-editor-test', request_token: 't'};
rcmail.assets_path = function (p) { return p; };
</script>
$2
<script src="file://${HERE}/rows.js"></script>
<script src="file://${PAYLOAD}/program/js/tinymce/tinymce.min.js"></script>
<script src="file://${PAYLOAD}/program/js/editor.js"></script>
</head><body>
<textarea id="body" class="mce_editor"></textarea>
<pre id="result">pending</pre>
<script>
rcmail.addEventListener('editor-load', function (e) {
  shcp_editor_rows(e.ref.editor).then(function (r) {
    document.getElementById('result').textContent = 'RESULT ' + btoa(unescape(encodeURIComponent(JSON.stringify(r))));
  }, function (err) {
    document.getElementById('result').textContent = 'ERROR ' + err;
  });
});
new rcube_text_editor({}, 'body');
</script>
</body></html>
HTML
    "${CHROME}" --headless=new --no-sandbox --disable-gpu --allow-file-access-from-files \
        --user-data-dir="${W}/profile-$1" --virtual-time-budget=600000 --dump-dom \
        "file://${W}/$1.html" 2>"${W}/$1.log" >"${W}/$1.dom" || { cat "${W}/$1.log" >&2; exit 1; }
    local line
    line="$(grep -o '<pre id="result">RESULT [A-Za-z0-9+/=]*' "${W}/$1.dom" || true)"
    [[ -n "${line}" ]] || { echo "FAIL: $1 page did not finish:" >&2; grep -o '<pre id="result">[^<]*' "${W}/$1.dom" >&2 || tail -20 "${W}/$1.log" >&2; exit 1; }
    base64 -d <<<"${line#*RESULT }" >"${W}/$1.json"
}

page fixed "<script src=\"file://${HERE}/../../plugins/shcp_editor_clean/shcp_editor_clean.js\"></script>"
page unfixed ''

jq -e '.cleaner == true' "${W}/fixed.json" >/dev/null || { echo "FAIL: the cleaner did not load" >&2; exit 1; }
jq -e '.cleaner == false' "${W}/unfixed.json" >/dev/null || { echo "FAIL: control page loaded the cleaner" >&2; exit 1; }

status=0
echo "== with shcp_editor_clean"
jq -r '.results[] | select(.advisory != "keep") | "\(if (.problems | length) == 0 then "ok  " else "FAIL" end) \(.advisory) \(.row) via \(.path)\(if (.problems | length) > 0 then ": " + (.problems | join("; ")) else "" end)"' "${W}/fixed.json"
jq -e '[.results[] | select(.advisory != "keep" and (.problems | length) > 0)] | length == 0' "${W}/fixed.json" >/dev/null || status=1

echo "== ordinary mail: as it leaves the editor without the cleaner"
while IFS=$'\t' read -r row path; do
    a="$(jq -r --arg r "$row" --arg p "$path" '.results[] | select(.advisory == "keep" and .row == $r and .path == $p) | .content' "${W}/fixed.json")"
    b="$(jq -r --arg r "$row" --arg p "$path" '.results[] | select(.advisory == "keep" and .row == $r and .path == $p) | .content' "${W}/unfixed.json")"
    if [[ "$a" == "$b" && -n "$a" && "$a" != null ]]; then
        echo "ok   ${row} via ${path}"
    else
        echo "FAIL ${row} via ${path}: with the cleaner <<${a}>> without <<${b}>>"
        status=1
    fi
done < <(jq -r '.results[] | select(.advisory == "keep") | [.row, .path] | @tsv' "${W}/fixed.json")

echo "== without it (each advisory must fail somewhere)"
echo "scripts that ran: $(jq '[.results[].problems[] | select(startswith("script ran"))] | length' "${W}/unfixed.json")"
for a in vg35 q742 w9jx; do
    n="$(jq --arg a "$a" '[.results[] | select(.advisory == $a and (.problems | length) > 0)] | length' "${W}/unfixed.json")"
    echo "${a}: ${n} failing row/path pairs"
    jq -r --arg a "$a" '[.results[] | select(.advisory == $a and (.problems | length) > 0)][0:2][] | "  e.g. \(.row) via \(.path): \(.problems[0])"' "${W}/unfixed.json"
    [[ "${n}" -gt 0 ]] || { echo "FAIL: no ${a} row fails without the cleaner: the rows have no teeth" >&2; status=1; }
done
exit "${status}"
