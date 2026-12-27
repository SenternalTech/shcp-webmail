# webmail-1.6.22-shcp.5 source lock — review notes

AWAITING REVIEW. Four entries have an empty `review`: our own four plugins. The other 78 entries are
identical to the `webmail-1.6.22-shcp.4` lock, which the release authority (owner) approved on
2026-12-26.

This release is webmail-1.6.22-shcp.4 plus the compose editor plugin from #44 and #46. No upstream component
changes.

## The four entries to approve

| Component | Licence | Source | What changes |
|---|---|---|---|
| shcp/shcp_editor_clean@1 | MIT | this repository | **New.** Our own code. It cleans HTML that enters the compose editor in the browser. Its licence file is the text of our other plugins, with its own name. |
| shcp/shcp_sso@1 | MIT | this repository | Now loads shcp_editor_clean, and turns the HTML editor off if it cannot. |
| shcp/shcp_dav@1 | MIT | this repository | Nothing. Only the source commit moves. |
| shcp/shcp_password@1 | MIT | this repository | Nothing. Only the source commit moves. |

At the cut, all four point at the release commit. Until then `shcp_editor_clean` points at
`1a7b3c9048fda1df300db94e9ec7a0c7353f7b53`, and the other three at the shcp.4 release commit.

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
