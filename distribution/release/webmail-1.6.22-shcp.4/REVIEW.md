# webmail-1.6.22-shcp.4 source lock — review notes

NOT REVIEWED YET. Nine entries have an empty `review`, and the source audit refuses the lock until
the release authority (owner) has decided on each. The other 45 entries were already approved.

This release is webmail-1.6.22-shcp.3 plus:

- the licence notices from #41: `SHCP-CHANGES.md` lists every change made to the upstream code, and
  each file the contacts plugin patch changes says so in the file;
- six third-party parts that Roundcube carries without listing them are now components of their own.
  They shipped before too, but unnamed;
- `plugins/jqueryui/js/jquery.tagedit.js` is left out, because nothing that ships uses it.

shcp.3 was never published as a package. No version of any upstream component changes.

## For the owner: the nine entries to review

| Component | Licence | Source | Why it is safe to ship |
|---|---|---|---|
| asset/composer-runtime@2.8.7 | MIT | composer/composer, commit `fc06c099` (tag 2.8.7) | The small loader Composer writes next to the PHP libraries. It ships as readable source with its licence. |
| asset/elastic-skin@1.6.22 | CC-BY-SA-3.0 | the approved Roundcube source | Roundcube's own skin, under its own licence. It ships as readable source with its credits. **See the note below.** |
| asset/fontawesome@5.9.0 | OFL-1.1 AND MIT | Font Awesome's 5.9.0 web release | The four icon fonts and the icon list are byte-identical to the official release. |
| asset/jqueryui@1.13.2 | MIT AND GPL-3.0-or-later | jquery/jquery-ui, commit `d6c028cc` (tag 1.13.2) | Both licences fit in GPL-3.0 Roundcube, and the source of both parts ships. |
| asset/minicolors@2.3.4 | MIT | claviska/jquery-minicolors, commit `864e5991` (tag 2.3.4) | The shipped script is byte-identical to the one in the upstream tag, next to its readable source. |
| asset/roboto@2.137 | Apache-2.0 | googlefonts/roboto-2, commit `78764ede` | Google's web version of the font. Every letter shape is unchanged. |
| shcp/shcp_dav@1 | MIT | this repository at the release commit | Our own code, unchanged since shcp.3. Only the source commit moves. |
| shcp/shcp_password@1 | MIT | this repository at the release commit | Same. |
| shcp/shcp_sso@1 | MIT | this repository at the release commit | Same. |

No component offers a choice of licences.

### Elastic skin

The skin's README and the headers of its scripts and styles state Creative Commons
Attribution-ShareAlike 3.0, not GPL. Roundcube's licence has an exception that lets skins do this. The
licence asks for credit, a link to the licence and a note of changes: the README has the first two, and
`SHCP-CHANGES.md` has our one change (`meta.json`). `inputs.json` pins the README, which holds the
licence statement, not every file of the skin.

### Fonts

- **Font Awesome 5.9.0.** The version comes from the font files' own name tables, which carry no
  licence field. The licence is the one in the release: OFL-1.1 for fonts, MIT for code
  (`fontawesome.less`). That release only links to the licence texts, so the pinned notice is the
  `LICENSE.txt` of release 6.7.2 from the same publisher, which has the full texts. The release holds
  the drawings as SVG. Font Awesome does not publish its font build tool.
- **Roboto 2.137.** "v29" is Google Fonts' number for its web files. The files' name tables say version
  2.137 and Apache-2.0. They are a conversion and a subset: 1004 of the 1294 glyphs in Google Fonts'
  2.137 files. All 896 characters are there, with the same outlines and widths. Upstream has no 2.137
  tag. The pinned commit is the one that sets that version.

### jQuery UI: two parts, two licences

`plugins/jqueryui/js/jquery-ui.min.js` is two scripts in one file:

1. **jQuery UI 1.13.2, MIT, minified.** Its header lists 48 modules and the stylesheet's header lists
   20. All of them are in the pinned source. After both are run through the same minifier, this part is
   identical to the official 1.13.2 build on code.jquery.com.
2. **Roundcube's accessible date picker, GPL-3.0-or-later.** Roundcube appends it to the file with its
   own licence header. It is not minified. It matches `jquery-ui-accessible-datepicker.js`, which ships
   beside it and is in the approved Roundcube source.

`inputs.json` and the lock name both licences. The GPL-3.0 text ships as Roundcube's notice. The source
archive also holds test libraries under `external/`, with their own licence files. They are not in the
payload. The 75 date picker translations in the payload are byte-identical to the source.

### Composer runtime

The main copy is byte-identical in Composer 2.8.7 to 2.11.4. In the contacts plugin's copy,
`InstalledVersions.php` matches no release exactly. It is readable MIT source and ships as such.

## Open: two small items that are not in the lock

Both are part of the approved Roundcube source, and neither has a standard licence of its own:

- `plugins/newmail_notifier/sound.mp3` and `sound.wav`: the MP3's own tag says it can be used for
  commercial and personal applications with credit to its author, and that the same applies to the WAV.
  It says nothing about changing or passing on the files.
- `plugins/http_authentication/logout.html`: about ten lines of its script are marked "as seen on" a
  Stack Overflow answer.

They can stay as Roundcube ships them, or be left out like Tagedit.

## At the cut: still to do

- The three `shcp/*` entries still point at the shcp.3 commit `cb71af06`, because the release commit
  does not exist yet. The source file name, URL and sha256 and the notice URL move to it. The three
  licence texts are unchanged, so the notice sha256 values stay.
- The owner's `review` text for the nine entries.
- The payload signature, the packages, the release set and its signature.

## Checked when drafted (2026-12-26)

PHP 8.5.14, on this branch.

- `source_date_epoch` is 2026-12-26 00:00 UTC. Earlier bumps also used midnight UTC of a preparation
  day.
- The four `inputs.json` inputs were downloaded, and `assemble.php` verified them and succeeded.
- Against main at `db604fcb` (shcp.3 plus #41), the payload has 3239 files instead of 3240. Only
  `jquery.tagedit.js` is gone and only `SHCP-CHANGES.md` changed, by the paragraph that names it. In
  the rest of the payload manifest only `release_id` differs.
- `source-audit.php --inventory` finds 54 components: the 48 of shcp.3 and the six new ones. The lock
  has exactly those.
- The 45 approved entries are identical to the shcp.3 lock.
- All 105 source and notice files match their sha256. kolab/net_ldap3 came from the release source
  cache, as in earlier releases (see `../webmail-1.6.19-shcp.1/REVIEW.md`).
- With placeholder reviews in a scratch copy, the source audit accepts all 54 components (rc 0).
- The committed lock is refused (rc 1). So is a copy where any single one of the nine reviews is empty.
- A payload with a changed or missing font file is refused.
- `php distribution/test-distribution.php`: rc 0 (89 PASS, 0 FAIL).
- `tests/jqueryui-page.sh`: a page that starts jQuery UI asks for 10 scripts and stylesheets. All of
  them ship, and Tagedit is not among them. With a call to Tagedit added in a scratch copy, it fails.
