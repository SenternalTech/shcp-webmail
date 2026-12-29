#!/usr/bin/env bash
# SPDX-License-Identifier: MIT
# What the reader of the password page is told, and in which language: the driver sends
# the reader's language, shows the panel's answer, and has its own sentences in the
# panel's languages with English for any other. A PHP server on 127.0.0.1 is the panel.
set -euo pipefail
here="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
work="$(mktemp -d)"; pid=""
trap '[[ -n "${pid}" ]] && kill "${pid}" 2>/dev/null; rm -rf -- "${work}"' EXIT
port=18983
printf '%s\n' 0123456789abcdef0123456789abcdef > "${work}/token"
WORK="${work}" php -S "127.0.0.1:${port}" "${here}/panel.php" >/dev/null 2>&1 &
pid=$!
for _ in $(seq 50); do (exec 3<>"/dev/tcp/127.0.0.1/${port}") 2>/dev/null && break; sleep 0.1; done
php "${here}/messages.php" "${work}" "${port}"
