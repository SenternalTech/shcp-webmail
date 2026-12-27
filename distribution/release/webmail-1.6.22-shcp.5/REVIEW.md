# webmail-1.6.22-shcp.5 source lock — review notes

REVIEWED. The release authority (owner) approved our own four plugins on 2026-12-27. They point at the
`webmail-1.6.22-shcp.5` release commit `82f1af5868e4f03d27417090662afb2ce36f0e30`. The other 78 entries
are identical to the `webmail-1.6.22-shcp.4` lock, which the owner approved on 2026-12-26.

This release is webmail-1.6.22-shcp.4 plus the compose editor plugin from #44 and #46. No upstream component
changes.

## The four entries approved on 2026-12-27

| Component | Licence | Source | What changes |
|---|---|---|---|
| shcp/shcp_editor_clean@1 | MIT | this repository | **New.** Our own code. It cleans HTML that enters the compose editor in the browser. Its licence file is the text of our other plugins, with its own name. |
| shcp/shcp_sso@1 | MIT | this repository | Now loads shcp_editor_clean, and turns the HTML editor off if it cannot. |
| shcp/shcp_dav@1 | MIT | this repository | Nothing. Only the source commit moves. |
| shcp/shcp_password@1 | MIT | this repository | Nothing. Only the source commit moves. |

The notes on every other component, the parts left out and the accepted gap in OpenPGP.js are in
`../webmail-1.6.22-shcp.4/REVIEW.md` and apply unchanged.

## Checked when drafted (2026-12-27)

PHP 8.5.14, on this branch.

- `source_date_epoch` is 2026-12-27 00:00 UTC.
- The same inputs give the approved shcp.4 payload again at `2ce08be3`: payload manifest sha256
  `119885e0172736bb61499639e6f4cb90483680fdebf67c9985551873eaa62122`.
- Against that payload, `plugins/shcp_editor_clean` (three files) is new, and `shcp_sso.php` and
  `SHCP-CHANGES.md` changed. Nothing else. 3152 files instead of 3149.
- `source-audit.php --inventory` finds 82 components, and the lock has exactly those.
- All 154 source and notice files match their sha256.
- With placeholder reviews in a scratch copy, the source audit accepts the lock (rc 0). The committed
  lock is refused (rc 1). So is a copy where any single one of the four reviews is empty.
- `php distribution/test-distribution.php`: rc 0 (119 PASS, 0 FAIL).

## At the cut (2026-12-27, build host)

- All four plugins moved to the release commit (source archive, its sha256 and the notice URLs). They
  share one archive now, so there are 153 source and notice files.
- All 153 matched their sha256, and `source-audit.php PAYLOAD LOCK SOURCES OUT` accepts all 82
  components with this lock (rc 0). With the four reviews empty it refused.
- Payload manifest sha256 `72ddb592b74339f9688f9f826ec403e81bb72dbbd613747ac7ec7471d32f01df`.
- Not done yet: the payload signature, the packages, the release set and its signature.
