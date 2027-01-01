# webmail-1.6.22-shcp.6 source lock — review notes

REVIEWED. The release authority (owner) approved three updated libraries and our own four plugins on
2027-01-01. The plugins point at the `webmail-1.6.22-shcp.6` release commit
`239a46c6f5c25afce31c62c77a410701bfb7c29d`. The other 72 entries are identical to the
`webmail-1.6.22-shcp.5` lock, which the owner approved earlier.

This release is webmail-1.6.22-shcp.5 plus:

- the library updates from #49;
- three small changes to Roundcube for long HTML mails from #50;
- one small change to Roundcube from #52: a mail whose `<body>` has a class or id keeps its styles;
- the password page's messages in the reader's language from #48;
- the password page from #53: one definition of our driver, and the rules the control panel really has.

## The seven entries approved on 2027-01-01

| Component | Licence | Source | What it is | What changes since shcp.5 |
|---|---|---|---|---|
| masterminds/html5@2.15.1 | MIT | Masterminds/html5-php, commit `22508b6c` (tag 2.15.1) | Reads the HTML of a mail before it is shown. | Was 2.13.0. Same licence text. |
| guzzlehttp/guzzle@7.19.1 | MIT | guzzle/guzzle, commit `b6386135` (tag 7.19.1) | Makes web requests, for example to a contacts server. | Was 7.17.0 in Roundcube and 7.16.1 in the contacts plugin. Now both use the same version. Same licence text. |
| guzzlehttp/psr7@2.13.8 | MIT | guzzle/psr7, commit `18359f9b` (tag 2.13.8) | Part of Guzzle: requests and answers. | Was 2.13.6 in Roundcube and 2.13.2 in the contacts plugin. Now both use the same version. Same licence text. |
| shcp/shcp_password@1 | MIT | this repository | Our password page driver. | Its messages follow the reader's language: English, German, Spanish or French. It leaves the length and the strength of a new password to the control panel. Roundcube's `drivers/shcp.php` loads it and is no longer a copy. |
| shcp/shcp_dav@1 | MIT | this repository | Our contacts connection. | Nothing. Only the source commit moves. |
| shcp/shcp_editor_clean@1 | MIT | this repository | Cleans HTML that enters the compose editor. | Nothing. Only the source commit moves. |
| shcp/shcp_sso@1 | MIT | this repository | Sign-in from the control panel. | Nothing. Only the source commit moves. |

**No longer in the payload:** guzzle 7.16.1 and 7.17.0, psr7 2.13.2 and 2.13.6, promises 2.6.0 and
html5 2.13.0. `guzzlehttp/promises@2.6.2` was already approved for Roundcube. The contacts plugin now uses
it too, so its entry does not change. That makes 79 entries instead of 82.

The notes on every other component, the parts left out and the accepted gap in OpenPGP.js are in
`../webmail-1.6.22-shcp.4/REVIEW.md` and apply unchanged.

## Our patches on the upstream code

`SHCP-CHANGES.md` in the payload lists them with their reasons.

| Patch | Changes | Since |
|---|---|---|
| `elastic-viewport-allow-zoom.patch` | Roundcube's skin: phones can zoom with two fingers. | earlier |
| `rcmcarddav-5.1.5-shcp.patch` | The contacts plugin: each mailbox sees only its own contacts account. | earlier |
| `washtml-long-lists.patch` | Roundcube: repairs lists in one pass over the message. | **new** |
| `utils-style-blocks.patch` | Roundcube: rewrites the blocks of a style sheet in one pass. | **new** |
| `washtml-attribute-limit.patch` | Roundcube: an HTML element keeps its first 200 attributes. | **new** |
| `mail-body-class.patch` | Roundcube: a mail whose `<body>` has its own class or id keeps its styles. | **new** |

## Checked when drafted (2026-12-31)

PHP 8.5.14, on this branch.

- `source_date_epoch` is 2027-01-01 00:00 UTC.
- The shcp.5 release commit still gives the approved shcp.5 payload: payload manifest sha256
  `72ddb592b74339f9688f9f826ec403e81bb72dbbd613747ac7ec7471d32f01df`.
- Two assemblies of this branch give the same payload: payload manifest sha256
  `c84623a389766b5b5877d253f9c384d0bec49efdc47feaad0c308f080fab459b`.
- Against the shcp.5 payload, 71 files changed. None was added or removed; both have 3152 files.
  - 59 belong to the libraries: html5 9; guzzle 16, psr7 3 in Roundcube; guzzle 17, psr7 8, promises 6 in
    the contacts plugin.
  - 6 are Composer's records of them: `composer.json`, `composer.lock`, and `installed.json` and
    `installed.php` in both `vendor/composer` directories.
  - 2 are the password driver and the file in Roundcube's password plugin that loads it.
  - 3 are the patched `rcube_washtml.php`, `rcube_utils.php` and `program/actions/mail/index.php`.
  - 1 is `SHCP-CHANGES.md`.
- `source-audit.php --inventory` finds 79 components, and the lock has exactly those.
- All 147 source and notice files match their sha256. kolab/net_ldap3 was built again with the
  `git archive` command in `../webmail-1.6.20-shcp.1/REVIEW.md`. The three new source archives are the
  same files the payload is assembled from.
- With placeholder reviews in a scratch copy, the source audit accepts the lock (rc 0). The committed
  lock is refused (rc 1). So is a copy where any single one of the seven reviews is empty.
- `php distribution/test-distribution.php`: rc 0 (129 PASS, 0 FAIL).
- Every step of the `distribution`, `shcp-dav` and `shcp-password` workflows passes.

## At the cut (2027-01-01, build host)

- Our four plugins moved to the release commit (source archive, its sha256 and the notice URLs).
- All 147 source and notice files matched their sha256, and `source-audit.php PAYLOAD LOCK SOURCES OUT`
  accepts all 79 components with this lock (rc 0). With the seven reviews empty it refused.
- Payload manifest sha256 `c84623a389766b5b5877d253f9c384d0bec49efdc47feaad0c308f080fab459b`, signed by the
  release authority with the SHCP release key on the same day.
- Not done yet: the packages, the release set and its signature.
