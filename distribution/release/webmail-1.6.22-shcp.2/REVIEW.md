# webmail-1.6.22-shcp.2 source lock — review notes

REVIEWED: the release authority (owner) approved the four entries below on 2026-12-18. Their
`review` reads "Approved by the release authority (owner), 2026-12-18: preferred source and notice
pinned by sha256; licence expression as recorded in REVIEW.md." The other 44 entries are
byte-identical to the approved webmail-1.6.22-shcp.1 lock (sha256 `cd0ab166…588b`), with the same source, notice,
sha256 and review.

This release is shcp-webmail#31–#36 at tag `webmail-1.6.22-shcp.2` (tag object `3806d607`, commit
`7269b4df`): Roundcube's own login form off, masterminds/html5 2.7.6 replaced by 2.13.0, the
refusal-chain fix, the plugin tests, the credential-bound SSO session, and composer records that
name the substituted versions. Roundcube itself is still 1.6.22.

## For the owner: new or changed licence entries

**No licence changed.** Every entry below declares the same licence as the entry it replaces.

| Component | Old → new | Licence (SPDX) | Licence text from |
|---|---|---|---|
| masterminds/html5 | 2.7.6 → 2.13.0 | MIT | upstream `LICENSE.txt` at `a0d4fa58`, byte-identical to 2.7.6's (sha256 `fef48d3b…96cb`); `composer.json` `license` is `MIT` |
| shcp/shcp_dav | 1 → 1 (source `5ec96283` → `7269b4df`) | MIT | `plugins/shcp_dav/LICENSE` at `7269b4df`, byte-identical |
| shcp/shcp_password | 1 → 1 (source `5ec96283` → `7269b4df`) | MIT | `plugins/shcp_password/LICENSE` at `7269b4df`, byte-identical |
| shcp/shcp_sso | 1 → 1 (source `5ec96283` → `7269b4df`) | MIT | `plugins/shcp_sso/LICENSE` at `7269b4df`, byte-identical |

Unchanged (44 entries): carried over byte for byte with their approved review.

## Entries to review

| Component | Was | Expression | Pinned commit |
|---|---|---|---|
| masterminds/html5@2.13.0 | 2.7.6 | MIT | `a0d4fa584963` |
| shcp/shcp_dav@1 | 1 | MIT | `7269b4dfb947` |
| shcp/shcp_password@1 | 1 | MIT | `7269b4dfb947` |
| shcp/shcp_sso@1 | 1 | MIT | `7269b4dfb947` |

- **masterminds/html5** is the security substitution in `inputs.json` (advisories
  PKSA-hwqc-tm2g-7g35 and PKSA-cnsr-z4mf-dxg5). The source is GitHub's archive of commit
  `a0d4fa58`, the commit the assembled `composer.lock` and `installed.json` name for 2.13.0. It is
  never a tag. Same repository and notice path as the 2.7.6 entry.
- **shcp/\*** is pinned to the release commit `7269b4df`, as `docs/webmail-release-procedure.md` §0
  requires. Since `.1`, only `plugins/shcp_sso/shcp_sso.php` and its README changed (#35, the
  credential-bound SSO session). The three LICENSE notices are byte-identical and only their URLs
  moved. The source archive is new, sha256 `d31da3dd…30cf`, because it is the whole repository at
  the release commit; it matches `git archive 7269b4df` file for file.
- **kolab/net_ldap3** is unchanged: the `git archive` described in `../webmail-1.6.20-shcp.1/REVIEW.md`,
  taken from the source cache on 411 (`/var/lib/shcp-build/webmail-sources`), digest verified.

## How it was generated (2026-12-18)

PHP 8.5.13, git 2.47.3, curl 8.14.1, jq 1.7.

1. Commit `7269b4dfb947c58495a24d2c04bfd194393e5dcc` (the `webmail-1.6.22-shcp.2` tag); ran
   `php distribution/assemble.php in assembled` with the four `inputs.json` inputs, sha256-verified.
   The payload manifest sha256 is `76a4a0d9…d039`, `release_id` `webmail-1.6.22-shcp.2`.
2. `php distribution/source-audit.php --inventory assembled/payload` found 48 components.
3. A generator script copied the `.1` lock, replaced `masterminds/html5@2.7.6` with the 2.13.0
   entry, and repointed the three `shcp/*` entries at the release commit. The four new entries get
   an empty `review`. Every digest was computed over the downloaded file (github.com archives,
   raw.githubusercontent.com notices); every carried-over source and notice was downloaded again and
   matched its locked digest.

## Checked when drafted (2026-12-18)

- The assembled inventory has 48 components, and every one is in this lock. There are none extra
  and none missing.
- With the four empty reviews stubbed, `source-audit.php PAYLOAD LOCK SOURCES OUT` accepts all 48
  (rc 0).
- Unstubbed, the audit refuses: `Preferred-source and license review absent: masterminds/html5@2.13.0`.
  With one digest altered, it refuses: `Missing or modified source: masterminds/html5@2.13.0`.
- `php distribution/test-distribution.php`: rc 0 (63 PASS, 0 FAIL).

## Checked after review (2026-12-18)

- The four review strings were filled in. Only those four `review` fields differ from the draft
  lock (`9ae5a63b…86f4`).
- With the reviewed lock, unstubbed, `source-audit.php PAYLOAD LOCK SOURCES OUT` accepts all 48
  (rc 0).
- `php distribution/test-distribution.php`: rc 0 (63 PASS, 0 FAIL).
