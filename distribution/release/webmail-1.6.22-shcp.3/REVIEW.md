# webmail-1.6.22-shcp.3 source lock — review notes

PARTLY REVIEWED, nothing new to approve upstream: every upstream entry in this lock is an entry the
release authority (owner) already approved. The three `shcp/*` entries keep an empty `review` until
they are repointed at the `webmail-1.6.22-shcp.3` tag commit (see "Before the cut"), so
`source-audit.php` refuses this lock until then.

This release is webmail-1.6.22-shcp.2 (Roundcube's own login form off, masterminds/html5 2.13.0, the
credential-bound SSO session) plus rcmcarddav 5.1.5. That bump was first prepared as
webmail-1.6.22-shcp.2 on shcp-webmail#30. Main released that id from #36 with rcmcarddav 5.1.3,
so the bump moves to `.3`. The upstream entries and the owner's 2026-12-12 approval are the same.

rcmcarddav 5.1.5 is a security release (shcp-build#1198 triage; shcp-master#3341):

- Photos referenced by URI in a vCard are no longer downloaded unless the global pref
  `download_photos` is set. Before, anyone who could place a vCard in an address book could make the
  webmail server fetch an arbitrary URL and read the response back as the contact photo. SHCP's
  carddav config sets only `$prefs['_GLOBAL']['fixed']` (SC-webmail-carddav-custom-account-ssrf,
  shcp-installer#3724), never `download_photos`, so the download stays off. `AdminSettings.php`
  l.242 accepts only a literal `true`.
- carddavclient 1.5.1 sends account credentials only to the address book's own origin, and HTTP
  response bodies are no longer shown in error messages.
- A downloaded photo is accepted only if PHP recognises it as an image.

`_GLOBAL.fixed` still forbids custom accounts in 5.1.5: `AdminSettings.php` l.240 reads it into
`forbidCustomAddressbooks`, and `UI.php` l.268 then never registers `plugin.carddav.AccAdd`.

## For the owner: what changed against the approved webmail-1.6.22-shcp.2 lock

**No licence changed.** 39 entries are byte-identical to the shcp.2 lock (sha256 `fc9ebdfc…37e0a672` of
`../webmail-1.6.22-shcp.2/source-lock.json` at main `49dd40a0`), with the same source, notice,
sha256 and review. Six entries are swapped for rcmcarddav 5.1.5's vendor tree, each carrying the
review it already has:

| Out (shcp.2) | In (shcp.3) | Licence | Review carried |
|---|---|---|---|
| mstilkerich/rcmcarddav@5.1.3 | mstilkerich/rcmcarddav@5.1.5 | GPL-2.0-or-later | owner, 2026-12-12 (#30) |
| mstilkerich/carddavclient@v1.4.2 | mstilkerich/carddavclient@v1.5.1 | MIT | owner, 2026-12-12 (#30) |
| guzzlehttp/guzzle@7.10.0 | guzzlehttp/guzzle@7.16.1 | MIT | owner, 2026-12-12 (#30) |
| sabre/vobject@4.5.8 | sabre/vobject@4.6.1 | BSD-3-Clause | owner, 2026-12-12 (#30) |
| guzzlehttp/promises@2.3.0 | guzzlehttp/promises@2.6.0 | MIT | owner, 2026-11-27 (webmail-1.6.20-shcp.2 lock) |
| guzzlehttp/psr7@2.9.0 | guzzlehttp/psr7@2.13.2 | MIT | owner, 2026-11-27 (webmail-1.6.20-shcp.2 lock) |

Each swapped entry is copied byte for byte from #30's reviewed lock (`c40ed41d`), where the licence
texts were checked byte-identical to the entries they replace.

The three `shcp/*` entries are main's, with `review` emptied: they still point at the shcp.2 commit
`7269b4df` and are repointed at the shcp.3 tag commit before the cut.

## Before the cut

1. Tag the merge commit `webmail-1.6.22-shcp.3`.
2. Repoint `shcp/shcp_dav@1`, `shcp/shcp_password@1` and `shcp/shcp_sso@1` at that commit (source
   archive and notice URLs plus their sha256), as `docs/webmail-release-procedure.md` §0 requires.
   Then the owner fills the three `review` strings.
3. With the reviewed lock, `source-audit.php PAYLOAD LOCK SOURCES OUT` must accept all 48 (rc 0).

## Checked when drafted (2026-12-19, lane-2a)

PHP 8.5, at the merge commit of this branch.

- The four `inputs.json` inputs were downloaded and sha256-verified (carddav `carddav-v5.1.5.tar.gz`
  `aea05586…ad18`). `php distribution/assemble.php IN OUT` succeeded and applied
  `rcmcarddav-5.1.5-shcp.patch`. The payload manifest says `release_id` `webmail-1.6.22-shcp.3`.
- `source-audit.php --inventory` found 48 components, and the lock has exactly those 48, none extra
  or missing. Every declared licence matches.
- Every locked source and notice was downloaded and matched its digest. The exception is
  kolab/net_ldap3: as `../webmail-1.6.20-shcp.1/REVIEW.md` says, it is a `git archive` from the
  build host's source cache, not the GitHub URL bytes. Its entry is unchanged since shcp.1.
- With net_ldap3's two digests set to the downloaded bytes and the three `shcp/*` reviews stubbed,
  in a scratch copy only, `source-audit.php PAYLOAD LOCK SOURCES OUT` accepts all 48 (rc 0). On the
  committed lock it refuses at net_ldap3 without the cache copy, as shcp.2 does.
- `php distribution/test-distribution.php`: rc 0 (63 PASS, 0 FAIL).
- `php tests/shcp-dav/bindings.php` against the extracted 5.1.5 tree passes.
