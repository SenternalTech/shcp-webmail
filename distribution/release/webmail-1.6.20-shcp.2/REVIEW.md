# webmail-1.6.20-shcp.2 source lock — review notes

`source-lock.json` is byte-identical to webmail-1.6.20-shcp.1's reviewed lock:
sha256 `6e2d7114658b7309e11361653b3e8d422c243466871d78ffdc7996f719d5efe3` (shcp-webmail#26).
Every entry's review therefore carries over unchanged; see
`../webmail-1.6.20-shcp.1/REVIEW.md` and, for the entries it carried over,
`../webmail-1.6.19-shcp.1/REVIEW.md`.

## Why revision 2

Revision 2 is the same payload as revision 1 under a new release id. The 1.0 release set must be
built from a commit with a recorded review verdict, and the commit that reproduces revision 1 has
none. A name-version-release may carry only one payload, so the reviewed commit builds a new
revision rather than a second `shcp.1`.

The only change from revision 1 is `distribution/inputs.json`: `release_id` is
`webmail-1.6.20-shcp.2` and `revision` is 2. Roundcube, plugins, patches and `source_date_epoch`
are unchanged. In the assembled tree only `payload-manifest.json` differs (its `release_id`); the
source archive name and locator follow the release id.
