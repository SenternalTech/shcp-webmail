# webmail-1.6.22-shcp.1 source lock — review notes

REVIEWED: the release authority (owner) approved the eight entries below on 2026-12-10. Their
`review` reads "Approved by the release authority (owner), 2026-12-10: preferred source and notice
pinned by sha256; licence expression as recorded in REVIEW.md." The owner's approval was relayed by
the coordinator, and the Forge typed the strings. The other 40 entries are
byte-identical to the approved webmail-1.6.20-shcp.2 lock (sha256 `6e2d7114…5efe3`), with the same
source, notice, sha256 and review. For their licence readings, see `../webmail-1.6.20-shcp.1/REVIEW.md`
and `../webmail-1.6.19-shcp.1/REVIEW.md`.

This release takes Roundcube's 1.6.21 and 1.6.22 security releases (shcp-webmail#28) at tag
`webmail-1.6.22-shcp.1` (tag object `cec05cb3`, commit `5ec96283`).

## For the owner: new or changed licence entries

**No licence changed.** Every entry below declares the same licence as the entry it replaces. Only
the pinned version or commit moved.

| Component | Old → new | Licence (SPDX) | Licence text from |
|---|---|---|---|
| guzzlehttp/guzzle | 7.16.0 → 7.17.0 | MIT | upstream `LICENSE` at `f61ba5ea`, byte-identical to 7.16.0's |
| guzzlehttp/promises | 2.6.0 → 2.6.2 | MIT | upstream `LICENSE` at `72e93ed2`, byte-identical to 2.6.0's |
| guzzlehttp/psr7 | 2.13.2 → 2.13.6 | MIT | upstream `LICENSE` at `2bd3dccf`, byte-identical to 2.13.2's |
| roundcube/plugin-installer | 0.3.11 → 0.3.12 | GPL-3.0-or-later | upstream `composer.json` `license` field at `f42b8f2b` (the repository has no LICENSE file, as for 0.3.11). The file differs from 0.3.11's in the `php` constraint only. |
| roundcube/roundcubemail | 1.6.20 → 1.6.22 | GPL-3.0-or-later | upstream `LICENSE` at `309b1e82`, byte-identical to 1.6.20's (GPLv3 text) |
| shcp/shcp_dav | 1 → 1 (source `a5f4ef26` → `5ec96283`) | MIT | `plugins/shcp_dav/LICENSE` at `5ec96283`, byte-identical |
| shcp/shcp_password | 1 → 1 (source `a5f4ef26` → `5ec96283`) | MIT | `plugins/shcp_password/LICENSE` at `5ec96283`, byte-identical |
| shcp/shcp_sso | 1 → 1 (source `a5f4ef26` → `5ec96283`) | MIT | `plugins/shcp_sso/LICENSE` at `5ec96283`, byte-identical |

Unchanged (40 entries): carried over byte for byte with their approved review.

## Entries to review

| Component | Was | Expression | Pinned commit |
|---|---|---|---|
| guzzlehttp/guzzle@7.17.0 | 7.16.0 | MIT | `f61ba5ea0a55` |
| guzzlehttp/promises@2.6.2 | 2.6.0 | MIT | `72e93ed2b1f3` |
| guzzlehttp/psr7@2.13.6 | 2.13.2 | MIT | `2bd3dccf56e9` |
| roundcube/plugin-installer@0.3.12 | 0.3.11 | GPL-3.0-or-later | `f42b8f2bf3de` |
| roundcube/roundcubemail@1.6.22 | 1.6.20 | GPL-3.0-or-later | `309b1e8283c4` |
| shcp/shcp_dav@1 | 1 | MIT | `5ec962839188` |
| shcp/shcp_password@1 | 1 | MIT | `5ec962839188` |
| shcp/shcp_sso@1 | 1 | MIT | `5ec962839188` |

- **Upstream components:** the source is GitHub's archive of the commit recorded in Composer's
  `installed.json` in the 1.6.22 payload, or in `inputs.json` `source_commit` for Roundcube. It is
  never a tag. carddav's bundled guzzle 7.10.0, promises 2.3.0 and psr7 2.9.0 are unchanged, and
  so is the 0.3.2 plugin-installer carddav bundles.
- **shcp/\*** is pinned to the release commit `5ec96283`, as `docs/webmail-release-procedure.md` §0
  requires ("its `shcp/*` sources point at the tag commit"). `plugins/shcp_*` have no changes since
  `a5f4ef26` (`git diff --stat a5f4ef26 5ec96283 -- plugins/shcp_*` is empty). The three LICENSE
  notices are byte-identical, and only their URLs moved. The source archive is new, sha256
  `c0d77d40…3143`, because it is the whole repository at the release commit, including the 1.6.22
  `inputs.json`, `jsdeps.json` and patches.
- **kolab/net_ldap3** is unchanged. It is the `git archive` described in
  `../webmail-1.6.20-shcp.1/REVIEW.md`, taken from the 1.6.20-shcp.1 source cache on 411, with
  digest verified.

## How it was generated (2026-12-10, CT 411, user `webmail-build`)

Scratch `/var/tmp/forge-webmail-lock-20261210T142755Z`; PHP 8.5.13, git 2.47.3, curl 8.14.1, jq 1.7.

1. `git clone --branch webmail-1.6.22-shcp.1 https://github.com/SenternalTech/shcp-webmail.git src`,
   which gives HEAD `5ec962839188dcd7d55374f3f628f7e72da89ace`.
2. Fetched the three `inputs.json` inputs (github.com releases and archive), then ran
   `php distribution/assemble.php in assembled` (procedure §1). The payload manifest sha256 is
   `feee4734…461b`.
3. `php distribution/source-audit.php --inventory assembled/payload` found 48 components.
4. A generator script mapped the inventory onto the 1.6.20-shcp.2 lock:
   - Identical identities are copied verbatim, and it refuses if the declared licence differs.
   - A new version is pinned to the archive and notice of the `installed.json` commit, from the
     same repository and notice path as the entry it replaces. It refuses if the repository moved,
     and it would mark a declared-licence change rather than carry an expression over.
   - `shcp/*` is pinned to the release commit.
   - Every new digest was computed over the downloaded file (github.com archives,
     raw.githubusercontent.com notices).
   - The output is written with `wm_write_json`, which reproduces the 1.6.20-shcp.2 lock byte for
     byte.

## Checked when drafted (2026-12-10)

- The assembled 1.6.22 inventory has 48 components, and every one is in this lock. There are none
  extra and none missing.
- With the eight empty reviews stubbed, `source-audit.php PAYLOAD LOCK SOURCES OUT` accepts all 48
  (rc 0).
- Unstubbed, the audit refuses (rc 1): `Preferred-source and license review absent: guzzlehttp/guzzle@7.17.0`. With one digest
  altered, it refuses (rc 1): `Missing or modified source`.
- `php distribution/test-distribution.php` returns rc 0.

## Checked after review (2026-12-10)

- The eight review strings were filled in with `wm_write_json`. Only those eight `review` fields
  differ from the draft lock (`24dba4d0…813d`).
- With the reviewed lock, unstubbed, `source-audit.php PAYLOAD LOCK SOURCES OUT` accepts all 48
  (rc 0).
- `php distribution/test-distribution.php`: rc 0 (39 PASS, 0 FAIL).
