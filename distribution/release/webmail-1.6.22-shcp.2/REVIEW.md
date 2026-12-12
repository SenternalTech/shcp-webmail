# webmail-1.6.22-shcp.2 source lock — review notes

PARTLY REVIEWED: the release authority (owner) approved all seven entries below on 2026-12-12
(relayed by the coordinator, answer "Approve all 7"). The four upstream entries carry the review
"Approved by the release authority (owner), 2026-12-12: preferred source and notice pinned by sha256;
licence expression as recorded in REVIEW.md." The three `shcp/*` entries keep an empty `review` until
they are repointed at the tag commit (see "Before the cut"), so `source-audit.php` still refuses this
lock until then. The other 41 entries are byte-identical
to approved entries: 39 from the webmail-1.6.22-shcp.1 lock (sha256 `cd0ab166…588b`) and 2 from the
webmail-1.6.20-shcp.2 lock, with the same source, notice, sha256 and review.

This release takes rcmcarddav's 5.1.4 and 5.1.5 releases (shcp-master#3341). 5.1.5 is a security
release:

- Photos referenced by URI in a vCard are no longer downloaded unless the admin sets the new global
  pref `download_photos`. Before, anyone who could place a vCard in an address book could make the
  webmail server fetch an arbitrary URL, internal ones included, and read the response back as the
  contact photo (SSRF). SHCP never sets `_GLOBAL` prefs (`shcp_dav`'s `carddav_admin_settings` hook
  only adds the per-account preset), so the download stays off.
- carddavclient 1.5.1 sends account credentials only to the address book's own origin. Before, it
  also sent them to hosts sharing the last two domain labels or IP octets. HTTP response bodies are
  no longer shown in error messages.
- A downloaded photo is accepted only if PHP recognises it as an image.

5.1.4 only updates translations and makes the OAuth token-type comparison case-insensitive. Neither
release adds a database migration.

## For the owner: new or changed licence entries

**No licence changed.** Every entry below declares the same licence as the entry it replaces, and
each notice file is byte-identical to the one already approved.

| Component | Old → new | Licence (SPDX) | Licence text from |
|---|---|---|---|
| guzzlehttp/guzzle (carddav's) | 7.10.0 → 7.16.1 | MIT | upstream `LICENSE` at `81755d98`, byte-identical to 7.10.0's |
| mstilkerich/carddavclient | v1.4.2 → v1.5.1 | MIT | upstream `COPYING` at `13b4007f`, byte-identical to v1.4.2's |
| mstilkerich/rcmcarddav | 5.1.3 → 5.1.5 | GPL-2.0-or-later | upstream `LICENSE` at `125adb9e` (tag v5.1.5), byte-identical to 5.1.3's |
| sabre/vobject | 4.5.8 → 4.6.1 | BSD-3-Clause | upstream `LICENSE` at `63613f6c`, byte-identical to 4.5.8's |
| shcp/shcp_dav | 1 → 1 (source → the shcp.2 tag commit) | MIT | `plugins/shcp_dav/LICENSE`, unchanged |
| shcp/shcp_password | 1 → 1 (source → the shcp.2 tag commit) | MIT | `plugins/shcp_password/LICENSE`, unchanged |
| shcp/shcp_sso | 1 → 1 (source → the shcp.2 tag commit) | MIT | `plugins/shcp_sso/LICENSE`, unchanged |

Carried from the approved webmail-1.6.20-shcp.2 lock, byte for byte with their review:
guzzlehttp/promises@2.6.0 (`3d88c829`) and guzzlehttp/psr7@2.13.2 (`adee536f`). carddav 5.1.5's
`installed.json` pins exactly these commits, replacing promises 2.3.0 and psr7 2.9.0.

Removed: guzzlehttp/guzzle@7.10.0, guzzlehttp/promises@2.3.0, guzzlehttp/psr7@2.9.0,
mstilkerich/carddavclient@v1.4.2, mstilkerich/rcmcarddav@5.1.3, sabre/vobject@4.5.8.

## Before the cut: repoint shcp/\*

The three `shcp/*` entries still pin the shcp.1 release commit `5ec96283`. Procedure §0 requires
them to point at the `webmail-1.6.22-shcp.2` tag commit. That commit exists only once this PR
merges and the tag is cut, so repoint their source archive and LICENSE URLs then, recompute the
digests, and fill in their review.

## How it was generated (2026-12-12, lane workstation, PHP 8.4.28)

1. Ran `php distribution/assemble.php` on this branch with the three `inputs.json` inputs. The
   carddav archive's sha256 equals GitHub's asset digest for the v5.1.5 release. The payload manifest
   sha256 is `30d3d998…fa30`. Assembly applies `rcmcarddav-5.1.5-shcp.patch`.
2. `source-audit.php --inventory` found 48 components. The lock has exactly those 48, with none
   extra or missing, and every declared licence equals the inventory's.
3. Each new pin is the commit recorded in the carddav `vendor/composer/installed.json` (rcmcarddav
   itself: the v5.1.5 tag commit). Each uses the same repository and notice path as the entry it
   replaces. Digests were computed over the downloaded github.com archive and
   raw.githubusercontent.com notice. The file is written with `wm_write_json`.

## The SHCP patch on 5.1.5

`rcmcarddav-5.1.5-shcp.patch` is the 5.1.3 patch rebased with a three-way merge. Its added and
removed lines are identical, in the same order. Only hunk offsets moved, because upstream's
`Addressbook.php` constructor now passes `download_photos` to `DataConversion`. The tenant-cache
hooks (`carddav_cache_access`, `carddav_cache_namespace`, `carddav_account`,
`carddav_admin_settings`, `carddav_accounts_prepare`, `carddav_accounts_filter`) and the
`_carddav_abook_id` export provenance are unchanged.

## Checked after review (2026-12-12)

- The four upstream review strings were filled in with the same JSON encoding as `wm_write_json`.
  Only those four `review` fields differ from the draft lock (`79d6285f…ead6`).
- The three `shcp/*` reviews are filled in at the repoint, with the same approval, once the tag
  commit exists.
