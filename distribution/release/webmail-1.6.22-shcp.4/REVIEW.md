# webmail-1.6.22-shcp.4 source lock — review notes

NOT REVIEWED YET. Six entries have an empty `review`, and the source audit refuses the lock until
the release authority (owner) has decided on each. The other 45 entries were already approved.

This release is webmail-1.6.22-shcp.3 plus the licence notices from #41:

- the payload carries `SHCP-CHANGES.md`, which lists every change made to the upstream code;
- each file the contacts plugin patch changes says so in the file;
- three scripts that Roundcube carries inside its `jqueryui` plugin are now listed as components of
  their own. They shipped before too, but only as an unnamed part of Roundcube.

shcp.3 was never published as a package. No version of any upstream component changes.

## For the owner: the six entries to review

| Component | Licence | Source | Why it is safe to ship |
|---|---|---|---|
| asset/jqueryui@1.13.2 | MIT AND GPL-3.0-or-later | jquery/jquery-ui, commit `d6c028cc` (tag 1.13.2) | Both licences fit in GPL-3.0 Roundcube, and the source of both parts ships (see below). |
| asset/minicolors@2.3.4 | MIT | claviska/jquery-minicolors, commit `864e5991` (tag 2.3.4) | The shipped script is byte-identical to the one in the upstream tag, next to its readable source. |
| asset/tagedit@roundcube-1.6.22 | MIT as declared, **one open question** | roundcube/roundcubemail, commit `309b1e82`, the file itself | The file is readable source and states the MIT licence for all its code. One helper in it has no licence of its own (see below). |
| shcp/shcp_dav@1 | MIT | this repository at the release commit | Our own code, unchanged since shcp.3. Only the source commit moves. |
| shcp/shcp_password@1 | MIT | this repository at the release commit | Same. |
| shcp/shcp_sso@1 | MIT | this repository at the release commit | Same. |

None of the three scripts offers a choice of licences.

### jQuery UI: two parts, two licences

`plugins/jqueryui/js/jquery-ui.min.js` is two scripts in one file:

1. **jQuery UI 1.13.2, MIT, minified.** Its header lists 48 modules and the stylesheet's header lists
   20. All of them are in the pinned source. After both are run through the same minifier, this part is
   identical to the official 1.13.2 build on code.jquery.com.
2. **Roundcube's accessible date picker, GPL-3.0-or-later.** Roundcube appends it to the file with its
   own licence header. It is not minified. It matches `jquery-ui-accessible-datepicker.js`, which ships
   beside it and is in the approved Roundcube source.

`inputs.json` declares MIT, which is what jQuery UI's own header says, so `declared_licenses` stays
MIT. `license_expression` records both. The GPL-3.0 text ships as Roundcube's notice.

The source archive also holds test libraries under `external/`, with their own licence files. They are
not in the payload. The 75 date picker translations in the payload are byte-identical to the source.

### Tagedit: one open question

Upstream is webworka/Tagedit, MIT. Its latest version says 1.2.1. Roundcube's copy says 1.5.2 and adds
keyboard, focus and screen reader support, a full MIT notice and a second copyright line. That version
is not in the upstream repository, so Roundcube's file is itself the source.

The end of the file is a 60-line helper, `autoGrowInput`, taken from an answer on Stack Overflow
(question 931207). Upstream Tagedit kept it as a separate file; Roundcube appended it. The file's MIT
notice says it covers all the code in the file, but no licence from the helper's own author was found.
Stack Overflow publishes answers under CC BY-SA, which is not the same as MIT.

Nothing in the payload calls Tagedit. Only plugins that SHCP does not ship use it. The owner can:

- accept the file's own MIT statement, as Roundcube does; or
- leave the file out of the payload. That needs a small change to the assembler and removes this entry.

## At the cut: still to do

- The three `shcp/*` entries still point at the shcp.3 commit `cb71af06`, because the release commit
  does not exist yet. The source file name, URL and sha256 and the notice URL move to it. The three
  licence texts are unchanged, so the notice sha256 values stay.
- The owner's `review` text for the six entries.
- The payload signature, the packages, the release set and its signature.

## Checked when drafted (2026-12-26)

PHP 8.5.14, on this branch.

- `source_date_epoch` is 2026-12-26 00:00 UTC. Earlier bumps also used midnight UTC of a preparation
  day.
- The four `inputs.json` inputs were downloaded, and `assemble.php` verified them and succeeded.
- Against main at `db604fcb` (shcp.3 plus #41), all 3240 payload files are identical in content and
  mode. In the payload manifest only `release_id` differs.
- `source-audit.php --inventory` finds 51 components: the 48 of shcp.3 and the three scripts. The lock
  has exactly those.
- The 45 approved entries are byte-identical to the shcp.3 lock.
- All 100 source and notice files match their sha256. kolab/net_ldap3 came from the release source
  cache, as in earlier releases (see `../webmail-1.6.19-shcp.1/REVIEW.md`).
- With placeholder reviews in a scratch copy, the source audit accepts all 51 components (rc 0).
- The committed lock is refused (rc 1). So is a copy where any single one of the six reviews is empty.
- `php distribution/test-distribution.php`: rc 0 (77 PASS, 0 FAIL).
