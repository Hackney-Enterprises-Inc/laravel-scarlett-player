# Embed attribute reference: provenance

The embed bundle's README is the only source of `data-*` attribute names. The Blade
component in embed mode, and the builder's `toDataAttributes()`, may emit only names it
documents; the tests check every emitted name against this copy.

| File | Player | Source | State |
|---|---|---|---|
| `1.28.3/README.md` | 1.28.3 | `package/README.md` from `npm pack @scarlett-player/embed@1.28.3` (tarball sha256 `65045830f6aa8c654a0a26349b9d78e56f3485eea44005ed65b028074188fd1e`), 2026-12-23 | verbatim, sha256 `71f19010d681812d6c408d1f2d0c5dcb1ea64fcf1f5ee7c7fd551ce94a4acce8` |

Re-take it from the published package when the player pin moves.

History: the 1.17.0 copy (sha256 `bbc0b223870a68f9abb62b5f921309a2b3e2b40a933fa181e33b03bd84a033c1`) was removed on the repin to 1.19.1. The two document the same set of `data-*` names.

Repin to 1.22.0 (2026-10-06): the published 1.22.0 README documents exactly the union of
the names in the 1.19.1 copy (sha256 `88209b66...bcdfc4a`) and the source-derived
`signals-candidate/README.md` (the 1.20.0 privacy and batch attributes, copied from the
player working tree on 2026-09-30, source sha256 `53cc5e9f...d4bf00`). Both were removed:
the published README supersedes the candidate, and no test needs the older set.

Repin to 1.24.0 (2026-10-13): the published 1.24.0 README has the same set of 45 `data-*` names as
the 1.22.0 copy (sha256 `e9c2b95e...ec553`, removed). Its differences are the `data-keyboard`
description, a `keyboard` line in the iframe URL parameters, and the keyboard shortcuts section
(video only, `?`, `C` and `0`-`9` bullets added). None of these changes an attribute name the
builder writes.

Repin to 1.25.0 (2026-10-13): the published 1.25.0 README is byte-identical to the 1.24.0 copy
(same sha256), so the directory was renamed and the file kept.

Repin to 1.26.0 (2026-11-02): the published 1.26.0 README is byte-identical to the 1.25.0 copy
(same sha256), so the directory was renamed and the file kept.

Repin to 1.27.0 (2026-11-02): the published 1.27.0 README is byte-identical to the 1.26.0 copy
(same sha256), so the directory was renamed and the file kept.

Repin to 1.27.1 (2026-11-09): the published 1.27.1 README is byte-identical to the 1.27.0 copy
(same sha256), so the directory was renamed and the file kept.

Repin to 1.28.1 (2026-12-01): the published 1.28.1 README keeps every `data-*` name of the 1.27.1
copy and adds the `data-captions-*` style attributes (which the package does not emit); the
analytics attributes heading now says they apply to the Full build or any build with the
analytics addon; it also adds playlist controls and addon migration table headings. The 1.27.1
copy (sha256 `89db9921...d121`) was removed.

Repin to 1.28.3 (2026-12-23): verified against npm 1.28.3 and the CDN `v1.28.3/` files,
byte-identical (the `.js`/`.cjs` files; the README ships in the npm tarball). The published 1.28.3
README keeps every `data-*` name of the 1.28.1 copy; the only differences are two prose additions
about captions. The 1.28.1 copy (sha256 `fadaf252...4c66`) was removed.
