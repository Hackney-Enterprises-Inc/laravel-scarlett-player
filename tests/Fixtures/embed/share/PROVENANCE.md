# Share-built iframe fixtures: provenance

| File | Player | Source | State |
|---|---|---|---|
| `1.28.3/iframes.json` | 1.28.3 | `buildEmbedSnippet()` verified against `@scarlett-player/share@1.28.3` `dist/index.js` (npm, sha256 `a627c63915605934903ecf6505830f13630cef187e5ca931f0a8fb88a9ea5bdc`; tarball sha256 `43e72d86e37abca9578ec35b19dcb265f0077731b849a59c81aad2be76608d0a`), 2026-12-23 | the 1.28.1 file with only the version in `_about` and `playerVersion` changed, its cases checked against a `build-iframes.mjs` run; not a browser capture (the capture harness has no share scenario) |

The shipped function is the transport here: it is the code that appends `startTime`
(floored, VOD only) and `shareUrl` with `URL.searchParams` to the embed base URL. What a
browser adds on top is only `window.location.href` as the base for a relative
`embedBaseUrl`, and `embedUrl()` is always absolute.

The fixture's `embedBaseUrl` is `embedUrl('paid-1')` with `embed.signed_ttl` null (no
expiry), so its signature is deterministic under the TestCase app key; the test pins that
setting. Expiring signatures are covered by `EmbedPageTest`.

History: first built from `@scarlett-player/share@1.16.2` (`dist/index.js` sha256
`f9855fb1b98955c0c1c92962e12bc1f5266c237585499f965dbff0de5db92056`). Rebuilt for 1.17.0:
`buildEmbedSnippet()` is byte-identical to the 1.16.2 function and the generated iframes are
identical case for case; the 1.16.2 copy was removed.

Rebuilt for 1.19.1: `buildEmbedSnippet()` is byte-identical to the 1.17.0 function (`dist/index.js`
sha256 `a6c714b6d2698f5e5261986a0c5b05bc69688b8f141a114282808200b22d11b6`) and the generated
iframes are identical case for case; only `_about` and `playerVersion` in the file changed,
and the 1.17.0 copy was removed.

Rebuilt for 1.22.0: `buildEmbedSnippet()` was first compared as text with the 1.19.1
function (byte-identical) before `build-iframes.mjs` ran it, and the generated iframes are
identical case for case; only `_about` and `playerVersion` in the file changed, and the
1.19.1 copy (built from `dist/index.js` sha256 `ae3385fe...0650dc7`) was removed.

Rebuilt for 1.24.0: `buildEmbedSnippet()` is byte-identical to the 1.22.0 function (`dist/index.js`
sha256 `f91d182d...c2ab7`, compared as text), and `build-iframes.mjs` regenerated the two cases
identical to the 1.22.0 ones; only `_about` and `playerVersion` in the file changed, and the 1.22.0
copy was removed.

Rebuilt for 1.25.0: `buildEmbedSnippet()` is byte-identical to the 1.24.0 function (`dist/index.js`
sha256 `6b429af3...fe296d8`, compared as text), and `build-iframes.mjs` regenerated the two cases
identical to the 1.24.0 ones; only `_about` and `playerVersion` in the file changed, and the 1.24.0
copy was removed.

Rebuilt for 1.26.0: `buildEmbedSnippet()` is byte-identical to the 1.25.0 function (`dist/index.js`
sha256 `db222fee...117f1`, compared as text), and `build-iframes.mjs` regenerated the two cases
identical to the 1.25.0 ones; only `_about` and `playerVersion` in the file changed, and the 1.25.0
copy was removed.

Rebuilt for 1.27.0: `buildEmbedSnippet()` is byte-identical to the 1.26.0 function (`dist/index.js`
sha256 `e03d200c...6f868`, compared as text), and `build-iframes.mjs` regenerated the two cases
identical to the 1.26.0 ones; only `_about` and `playerVersion` in the file changed, and the 1.26.0
copy was removed.

Rebuilt for 1.27.1 (2026-11-09): `buildEmbedSnippet()` is byte-identical to the 1.27.0 function
(compared as text; the share `dist/index.js` differs from 1.27.0 only in its `PKG_VERSION` line). The two cases are identical to the 1.27.0 ones; only `_about` and `playerVersion`
in the file changed (edited by hand, the generated iframes being identical), and the 1.27.0 copy was removed.

Rebuilt for 1.28.1 (2026-12-01): `buildEmbedSnippet()` is textually identical to the 1.27.1
function (`dist/index.js` sha256 `10d49b7b...7b44`), so the 1.27.1 JSON was edited by hand (only
`_about` and `playerVersion`) instead of rerunning the build script, and the 1.27.1 copy was removed.

Rebuilt for 1.28.3 (2026-12-23): the share `dist/index.js` differs from 1.28.1 only in its
`PKG_VERSION` line. `build-iframes.mjs`, run on the 1.28.3 build, printed two cases identical to
the 1.28.1 ones; only `_about` and `playerVersion` in the file changed, and the 1.28.1 copy was
removed.
