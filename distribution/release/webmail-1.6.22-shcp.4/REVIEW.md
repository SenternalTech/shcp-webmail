# webmail-1.6.22-shcp.4 source lock — review notes

REVIEWED. The release authority (owner) approved the 36 new entries on 2026-12-26. The other 45 entries
were already approved. The three `shcp/*` entries point at the `webmail-1.6.22-shcp.4` release commit
`2ce08be3b79d1693e8c1b6908ab12c90e5ef1266`.

This release is webmail-1.6.22-shcp.3 plus:

- the licence notices from #41: `SHCP-CHANGES.md` lists every change made to the upstream code, and
  each file the contacts plugin patch changes says so in the file;
- 33 third-party parts that Roundcube carries without listing them are now components of their own.
  They shipped before too, but unnamed. Six are files of their own; 27 are inside Bootstrap, TinyMCE or
  OpenPGP.js;
- four unused parts are left out (see "Left out").

shcp.3 was never published as a package. No version of any upstream component changes.

## The 36 entries approved on 2026-12-26

### Nine parts with files of their own

| Component | Licence | Source | Why it is safe to ship |
|---|---|---|---|
| asset/composer-runtime@2.8.7 | MIT | composer/composer, commit `fc06c099` (tag 2.8.7) | The small loader Composer writes next to the PHP libraries. It ships as readable source with its licence. The entry covers more than one 2.x version, see below. |
| asset/elastic-skin@1.6.22 | CC-BY-SA-3.0 | the approved Roundcube source | Roundcube's own skin, under its own licence. It ships as readable source with its credits. See the note below. |
| asset/fontawesome@5.9.0 | OFL-1.1 AND MIT | Font Awesome's 5.9.0 web release | The four icon fonts and the icon list are byte-identical to the official release. |
| asset/jqueryui@1.13.2 | MIT AND GPL-3.0-or-later | jquery/jquery-ui, commit `d6c028cc` (tag 1.13.2) | Both licences fit in GPL-3.0 Roundcube, and the source of both parts ships. |
| asset/minicolors@2.3.4 | MIT | claviska/jquery-minicolors, commit `864e5991` (tag 2.3.4) | The shipped script is byte-identical to the one in the upstream tag, next to its readable source. |
| asset/roboto@2.137 | Apache-2.0 | googlefonts/roboto-2, commit `78764ede` | Google's web version of the font. Every letter shape is unchanged. |
| shcp/shcp_dav@1 | MIT | this repository at the release commit | Our own code, unchanged since shcp.3. Only the source commit moves. |
| shcp/shcp_password@1 | MIT | this repository at the release commit | Same. |
| shcp/shcp_sso@1 | MIT | this repository at the release commit | Same. |

### 27 libraries inside Bootstrap, TinyMCE and OpenPGP.js

The approved upstream files already contain these libraries. Their licences ask for a notice, and
neither the shipped files nor our notices had it. The entries add the notices. No shipped byte changes.

| Component | Licence | Source |
|---|---|---|
| **In Bootstrap** | | |
| asset/popper@1.16.1 | MIT | floating-ui/floating-ui, commit `696f521e` (tag v1.16.1) |
| **In TinyMCE** | | |
| asset/dompurify@2.3.8 | MPL-2.0, chosen from "Apache-2.0 or MPL-2.0" | cure53/DOMPurify, commit `dc6db2c3` (tag 2.3.8) |
| asset/emojilib@2.4.0 | MIT | npm package emojilib 2.4.0 |
| asset/prism@1.29.0 | MIT | PrismJS/prism, commit `59e5a347` (tag v1.29.0) |
| asset/promise-polyfill@6.0.2 | MIT | taylorhakes/promise-polyfill, commit `3591c457` (tag 6.0.2) |
| asset/sizzle@tinymce-5.10.9 | MIT | the approved TinyMCE source, which holds TinyMCE's changed copy |
| asset/yui-wordbreak@tinymce-5.10.9 | BSD-3-Clause | the approved TinyMCE source, which holds TinyMCE's changed copy |
| **In OpenPGP.js** | | |
| asset/asmcrypto.js@2.3.2 | MIT | openpgpjs/asmcrypto.js, commit `62f09780` |
| asset/bn.js@4.11.8 | MIT | npm package bn.js 4.11.8 |
| asset/brorand@1.1.0 | MIT | npm package brorand 1.1.0 |
| asset/elliptic@6.5.1 | MIT | npm package @openpgp/elliptic 6.5.1 |
| asset/email-addresses@3.1.0 | MIT | npm package email-addresses 3.1.0 |
| asset/hash.js@1.1.3 | MIT | npm package hash.js 1.1.3 |
| asset/hmac-drbg@1.0.1 | MIT | npm package hmac-drbg 1.0.1 |
| asset/inherits@2.0.3 | ISC | npm package inherits 2.0.3 |
| asset/jbzip2-crc32@seek-bzip-1.0.5-git | MIT | the seek-bzip package below, `lib/crc32.js` |
| asset/miller-rabin@4.0.1 | MIT | the approved OpenPGP.js source, `src/crypto/public_key/prime.js` |
| asset/minimalistic-assert@1.0.0 | ISC | npm package minimalistic-assert 1.0.0 |
| asset/minimalistic-crypto-utils@1.0.1 | MIT | npm package minimalistic-crypto-utils 1.0.1 |
| asset/openpgp-base64@5.0.0 | own permissive licence | the approved OpenPGP.js source, `src/encoding/base64.js` |
| asset/openpgp-cfb@5.0.0 | own permissive licence | the approved OpenPGP.js source, `src/crypto/mode/cfb.js` |
| asset/openpgp-md5@5.0.0 | own permissive licence | the approved OpenPGP.js source, `src/crypto/hash/md5.js` |
| asset/pako@1.0.12 | MIT AND Zlib | npm package @openpgp/pako 1.0.12 |
| asset/seek-bzip@1.0.5-git | MIT | npm package @openpgp/seek-bzip 1.0.5-git |
| asset/web-stream-tools@0.0.6 | MIT | npm package @openpgp/web-stream-tools 0.0.6 |
| asset/web-streams-adapter@0.1.0 | MIT | MattiasBuelens/web-streams-adapter, commit `4441a8bc` (tag v0.1.0) |
| asset/web-streams-polyfill@3.0.3 | MIT | MattiasBuelens/web-streams-polyfill, commit `69422f7b` (tag v3.0.3) |

- **DOMPurify is the only component with a choice of licences.** MPL-2.0 was chosen because it allows
  use together with both TinyMCE's LGPL-2.1 and Roundcube's GPL-3.0. The notice holds the full MPL-2.0
  text.
- **How the OpenPGP.js list was made.** The shipped script is byte-identical to the official 5.0.0
  build under Roundcube's header. That build's source map lists every file in it, and each library file
  is identical to the one in the npm package named above. asmcrypto.js and the two web-streams packages
  are compiled from TypeScript, so for them the source is the repository.
- **Prism and promise-polyfill** come through TinyMCE's own wrapper packages, which rewrite a line or
  two. 6.0.2 is the closest promise-polyfill release. The wrappers are Apache-2.0 by TinyMCE's
  publisher.
- **yui-wordbreak** is Yahoo's word-break code. TinyMCE's source does not name it; the character tables
  are the same as in YUI 3 except for four that TinyMCE extended.
- **The three "own permissive licence" entries** allow use, change and distribution as long as the
  notice goes along. The notice is the source file itself, because the terms are only in its header.
- **minimalistic-assert** 1.0.0 names ISC but has no licence file. The notice is from 1.0.1, whose code
  is the same.
- **seek-bzip** moved from LGPL-2.1 to MIT in 2015. Two of its file headers still say
  LGPL-2.1-or-later.
- **Already covered, so no entry:** tslib in OpenPGP.js (its notice is in the shipped file), tslib in
  TinyMCE (0BSD) and tweetnacl (Unlicense), which ask for no notice, OpenPGP.js's Twofish (LGPL, like
  OpenPGP.js), TinyMCE's own helper packages (Apache-2.0, whose text ships) and its icon font (part of
  the TinyMCE source).

**Accepted by the owner as it is:** OpenPGP.js's CAST5 file says "BSD-style license that can be found in the LICENSE file", but
OpenPGP.js does not carry that file. The exact text is unknown, so there is no entry. Its DES and
Blowfish files name their authors and state no licence terms.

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

`inputs.json` and the lock name both licences. The GPL-3.0 text ships as Roundcube's notice. The
elastic theme's two stylesheets carry Roundcube's edits, and its two icon sheets are not byte-identical
to upstream's. All four are pinned with the scripts. The source archive also holds test libraries under
`external/`, with their own licence files. They are not in the payload. The 75 date picker translations
in the payload are byte-identical to the source.

### Composer runtime

The payload has two copies, and the entry covers the runtime of more than one 2.x version:

- `ClassLoader.php` is the same in both copies and identical to 2.8.7, as is the main copy's
  `InstalledVersions.php`.
- The contacts plugin's `InstalledVersions.php` is an older version that matches no release exactly.
- The main copy's `LICENSE` is the 2.8.7 text plus two blank lines. The contacts plugin's is identical.

All of it is readable MIT source.

## Left out

Nothing that ships uses any of these, and the installer turns on none of the plugins:

- `plugins/jqueryui/js/jquery.tagedit.js`
- `plugins/newmail_notifier`: its sound files have no standard licence.
- `plugins/http_authentication`: part of its logout page is marked as taken from a public answer site.
- `plugins/password/drivers/directadmin.php`: it holds a third-party class with no stated licence. SHCP
  uses only its own `shcp` driver. The plugin's README and sample configuration still describe it.

They remain in Roundcube's upstream source archive.

## At the cut (2026-12-26, build host)

- The three `shcp/*` entries moved to the release commit (source archive, its sha256 and the notice
  URLs). The three licence texts are unchanged.
- All 152 source and notice files matched their sha256, and `source-audit.php PAYLOAD LOCK SOURCES OUT`
  accepts all 81 components with this lock (rc 0). With the 36 reviews empty it refused.
- Payload manifest sha256 `119885e0172736bb61499639e6f4cb90483680fdebf67c9985551873eaa62122`, the same
  as in the reviewed draft.
- Not done yet: the packages, the release set and its signature.

## Checked when drafted (2026-12-26)

PHP 8.5.14, on this branch.

- `source_date_epoch` is 2026-12-26 00:00 UTC. Earlier bumps also used midnight UTC of a preparation
  day.
- The four `inputs.json` inputs were downloaded, and `assemble.php` verified them and succeeded.
- Against main at `db604fcb` (shcp.3 plus #41), only the four left-out parts are gone and only
  `SHCP-CHANGES.md` changed, by the lines that name them. The payload has 3149 files instead of 3240.
  In the rest of the payload manifest only `release_id` differs.
- `source-audit.php --inventory` finds 81 components: the 48 of shcp.3 and 33 new ones. The lock has
  exactly those.
- The 45 approved entries are identical to the shcp.3 lock.
- All 152 source and notice files match their sha256. kolab/net_ldap3 came from the release source
  cache, as in earlier releases (see `../webmail-1.6.19-shcp.1/REVIEW.md`).
- With placeholder reviews in a scratch copy, the source audit accepts all 81 components (rc 0).
- The committed lock is refused (rc 1). So is a copy where any single one of the 36 reviews is empty.
- A payload with a changed or missing font, or a changed jQuery UI stylesheet, is refused.
- `php distribution/test-distribution.php`: rc 0 (119 PASS, 0 FAIL).
- `tests/jqueryui-page.sh`: a page that starts jQuery UI asks for 10 scripts and stylesheets. All of
  them ship, and no left-out file is among them. With a call to Tagedit added in a scratch copy, it
  fails.