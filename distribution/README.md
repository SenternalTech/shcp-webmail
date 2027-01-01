# SHCP webmail distribution

This downstream retains Roundcube's upstream license and history. The SHCP
integration plugins have their own MIT grants. The panel is a separate service;
its proprietary source and deployment secrets are not part of this repository.

Build preparation uses PHP and Bash. It needs PHP 8.5 with Phar and the runtime
extensions in the payload manifest, Git, jq, GNU coreutils, and the selected
native packager (`dpkg-deb` or `rpmbuild`). Run builds as an unprivileged user.

1. Obtain the public archives identified in `inputs.json`, retaining their exact
   filenames. Verify upstream authenticity as part of release preparation.
2. Run `php distribution/assemble.php INPUT_DIRECTORY ABSOLUTE_OUTPUT_DIRECTORY`.
   This checks archive digests, applies the reviewed patch series,
   installs the MIT plugins and protected external-config loaders, and emits a
   complete payload file manifest. Roundcube 1.6 routing is retained; its optional
   alternate `public_html` symlink tree and browser installer are omitted.
   Licence adjustments are declared in `inputs.json`, each with its reason,
   upstream reference and removal condition: `net_socket` substitutes the
   BSD-2-Clause Net_Socket for the PHP-licensed code upstream's `v1.2.2` tag
   installs, and `omit` removes components that cannot be conveyed under this
   distribution's licence (GPL-2.0-only rtf-html-php, unlicensed TinyMCE
   language packs) or that it does not use (Tagedit, two plugins, one
   password driver). An `omit` path is one exact directory or file, and assembly
   stops if it is not in the input. `bundled` lists third-party parts that neither
   Composer nor `jsdeps.json` records, such as fonts and libraries inside a
   minified script, with the sha256 of each file; a missing or changed one fails
   the audit. Assembly and the source audit both refuse a payload where
   an omitted component survives. A security substitution works the same way:
   `html5` replaces the masterminds/html5 2.7.6 upstream vendors (advisories
   PKSA-hwqc-tm2g-7g35 and PKSA-cnsr-z4mf-dxg5; `rcube_washtml` parses received
   HTML mail with it) with 2.15.1. `guzzle` and `psr7` update the HTTP client in
   Roundcube's `vendor/`; `carddav_guzzle`, `carddav_psr7` and `carddav_promises`
   bring rcmcarddav's own `vendor/` to the same releases. Each substitution also
   updates Composer's `installed.json` and `installed.php` records in the tree it
   applies to, and assembly refuses one whose upstream version moved.
   `patches/series` lists `TARGET PATCH` pairs, `TARGET` being the payload
   directory the patch applies in (`.` is the Roundcube tree). A patch outside
   `plugins/` changes Roundcube itself and is admitted only with an `inputs.json`
   `patches` entry giving its reason, upstream reference, removal condition and
   test. There are five today: `elastic-viewport-allow-zoom.patch` drops
   `maximum-scale=1.0` from the elastic viewport so phones can pinch-zoom
   (WCAG 1.4.4; roundcube/roundcubemail#8948), `washtml-long-lists.patch`
   repairs lists in one pass over the message, `utils-style-blocks.patch`
   does the same for the blocks of a style sheet,
   `washtml-attribute-limit.patch` keeps the first 200 attributes of an element,
   and `mail-body-class.patch` keeps the style rules of a message that has its
   own class or id on `<body>`.
3. Audit every observed component with `source-audit.php`. A reviewed source lock,
   preferred editable source archives and their actual notices are mandatory.
   Missing/changed sources or unknown classifications fail the build.
4. The release authority reviews the complete corresponding source and signs
   the payload manifest. Public CI cannot perform this step.
5. Run `distribution/package.sh deb|rpm ASSEMBLED SOURCE_LOCK SOURCES SIGNATURE OUTPUT`
   once for each native format.
   It checks the detached manifest signature and payload, generates notices,
   creates the deterministic complete-source archive and canonical release-set
   metadata, and builds an inert all/noarch package. Both package formats embed
   `/usr/share/shcp-webmail/corresponding-source.json` and a human-readable
   source pointer. It refuses to replace an existing output version. After both
   producer package bytes exist, run
   `php distribution/finalize-release.php OUTPUT --output OUTPUT/webmail-X.Y.Z-shcp.N-release-set.json`.
   This is the only command that creates the producer release set; it inspects
   both native package identities and binds their exact handoff bytes. The
   consumer contract is that JSON, the two named packages, and the named source
   archive. The repository release authority subsequently signs the RPM and
   emits its final repository manifest with the signed RPM digest. This
   producer release set is not represented as a detached-signed final manifest.

The source artifact is named from the complete downstream release ID (for
example `webmail-1.6.19-shcp.1-source.tar.gz`). It contains the exact patched
assembled tree, payload manifest, audited preferred source and notice inputs,
source lock and inventory, SHCP plugin source, patches, and distribution build
recipes. Its release-set metadata fixes the immutable public URL under
`https://repo.shcp.dev/sources/shcp-webmail/`; packages contain no package
digest, avoiding a self-referential hash. Publication tooling adds native
producer package records are added only by the finalizer after both formats are
built.

Only clean, Git-tracked files under `distribution/` and the three SHCP plugin
directories are admitted as reviewed build recipes/plugin sources. A dirty or
untracked file in that scope aborts source generation, preventing editor files,
credentials, or other local material from entering the archive. Generated
payload, audit inventory, source lock, and audited upstream inputs are added
through their explicit paths.

The package owns only `/usr/share/shcp-webmail/` and its documentation. It has
no activation script, service restart, database migration or runtime download.
The SHCP updater owns copying an authenticated release to the independent
release store, quiescence, migration, health checks and coherent rollback.

Host configuration belongs under `/etc/shcp-roundcube/`; credentials and
databases must never be added to this source tree. The deployment explicitly
loads `shcp_dav` before `carddav`. Calendar compatibility is not part of this
contacts release.

Removing a webmail user runs `bin/deluser.sh`, which purges that user's managed
contacts cache through the plugin's `user_delete_prepare` hook. An administrative
deletion that bypasses that script runs `php plugins/shcp_dav/purge.php
<user_id|username>` first; the database refuses the deletion otherwise. Purge is
resumable - re-run it after an interrupted run - and the account and address book
identifiers it releases are never handed to a later user.

Run the build-boundary checks with `php distribution/test-distribution.php` and
the producer/finalizer seam check with `distribution/test-release-finalization.sh`.
Recipients can extract the source archive and rebuild both formats without Git,
network access, or private material with
`distribution/rebuild-from-source.sh ORIGINAL_SOURCE_ARCHIVE EXTRACTED_RELEASE_ROOT OUTPUT`.
The rebuild verifies the archived payload signature, source audit, payload
manifest, archive identity and provenance, then uses the original archive as
the package source locator instead of recursively creating another archive.
The payload signature is checked against the SHCP release key, primary
fingerprint `53D8134D99A248002B320B24B0A2E16C763A1BFF`. An SHCP host has it at
`/usr/share/keyrings/shcp-release-keyring.gpg`; anywhere else, fetch
`https://repo.shcp.dev/shcp-release.gpg.key`, check that fingerprint, export it
to a keyring and set `SHCP_RELEASE_KEYRING` to that file:

    gpg --show-keys --with-fingerprint shcp-release.gpg.key
    gpg --no-default-keyring --keyring ./release.kbx --import shcp-release.gpg.key
    gpg --no-default-keyring --keyring ./release.kbx --export >release-keyring.gpg
    SHCP_RELEASE_KEYRING=$PWD/release-keyring.gpg distribution/rebuild-from-source.sh ...

A signature by any other key fails, whichever keyring is named.
The producer release set must also be distributed with a detached
`release-set.json.asc` signature from the release authority; signing that file
is an external release step and is intentionally not performed by these public
build recipes.
Plugin tests live under `tests/shcp-dav/` and require the pinned assembled
Roundcube/CardDAV runtime, not an unrelated globally installed version.

Release readiness is not implied by a successful assembly. Complete source
classification, recipient rebuild, both native package formats, supported
runtime tests and signed release approval must all pass before promotion.
