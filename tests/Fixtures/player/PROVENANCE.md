# Pinned player bundles

The browser group runs the published `@scarlett-player/embed` 1.28.3 UMD bundles, the
package's default `player.player_version`: the Full build, the Audio build, and the
analytics addon the tests load after the bundle, the order the package's own views
print. Historically, the player repository's `packages/embed/dist` holds whatever was
last built there, which is not necessarily the version this package pins, so the files
are always taken from npm.

| Field | Value |
|---|---|
| Package | `@scarlett-player/embed` |
| Version | `1.28.3` |
| Obtained | `npm pack @scarlett-player/embed@1.28.3`, 2026-12-23 |
| Tarball | `scarlett-player-embed-1.28.3.tgz`, sha256 `65045830f6aa8c654a0a26349b9d78e56f3485eea44005ed65b028074188fd1e` |
| Tarball integrity (npm) | `sha512-QsjRYbm9bxc0kqwQ2hbJMs/RJD7CCzD4t7wLJxHgmyKjlzfF9HiB0O7Tsk9O9V4qbmQ2ABmzNxQ+u9kCaNqJPg==` |
| Tarball shasum (npm, sha1) | `849c53f1a9780eaa1928a15181b47f4efb1a315f` |

| File | From the tarball | sha256 |
|---|---|---|
| `1.28.3/embed.umd.cjs` | `package/dist/embed.umd.cjs` (the Full build: video, audio, analytics, playlist, media session, sharing), 864685 bytes | `4176c53a2c97efaffd6175186eb1d4207e72dcaee21f39bcceb531ce83ad8948` |
| `1.28.3/embed.audio.umd.cjs` | `package/dist/embed.audio.umd.cjs` (the Audio build: audio UIs, playlist, media session; no analytics), 487708 bytes | `7515fb69455af2e4a90a21485d62017d3312903cb7caf3ba57db39f74d282586` |
| `1.28.3/embed.addon.analytics.umd.cjs` | `package/dist/embed.addon.analytics.umd.cjs` (the analytics addon, loaded after a bundle of the same version through `ScarlettPlayer.use('analytics')`), 41936 bytes | `16fd5b94e17d95439dfab165a27c8898bdbbb7c248ec76e204b1cfedf209b4c2` |
| `1.28.3/LICENSE` | `package/LICENSE` (MIT) | `193d8279cea28ab478f59f07dda1c308e8b63de46e17b0ae1888a6840b4ebb47` |

The UMD builds are self-contained: they load no chunk at runtime, so no other file from
the tarball is needed for an mp4 or WebM source. Their analytics copy reports
`playerVersion` `1.28.3`. Verified against npm 1.28.3 and the CDN `v1.28.3/` files,
byte-identical: all 24 `.js`/`.cjs` files of the tarball (compared with `cmp`, 2026-12-23).

The 1.28.3 Full build still bundles the analytics plugin but deprecates it: a player
that uses the bundled copy warns once per page ("is bundled in this build until 2.0.0"),
and the addon loaded after the bundle replaces the bundled copy silently, which keeps
the notice quiet. The Audio build carries no analytics at all; the addon is the only
way it beacons.

Each of the two bundles contains em dashes on one line, in the player's own playback
stall messages. The analytics addon has none. The bundles are kept byte for byte, so
the CI em-dash gate excludes files named `embed.umd.cjs` and `embed.audio.umd.cjs`;
nothing written for this package may use either name.

The 1.16.2 copy (sha256 `1339eb0c...85c4c8`, npm integrity
`sha512-yM4D+06b...UsLpw==`) was removed on the repin to 1.17.0, and the 1.17.0 copy
(sha256 `32e64076...a30093`, npm integrity `sha512-9L5FBBca...Aclo4QA==`) on the repin to
1.19.1, and the 1.19.1 copy (sha256 `c27bfa8c...71f898d`, npm integrity
`sha512-jXmb96Pk...WWjQQ==`) on the repin to 1.22.0, and the 1.22.0 copy (sha256 `ec985a3e...5b6bd58`,
npm integrity `sha512-9C7z2qs4...`) on the repin to 1.24.0, and the 1.24.0 copy (sha256 `3a998a09...2edd5cfc`,
npm integrity `sha512-aR1Xwd/Q...`) on the repin to 1.25.0, and the 1.25.0 copy (sha256 `7d931ea1...577e337`,
tarball sha256 `a63c1312...b64d3`) on the repin to 1.26.0, and the 1.26.0 copy (sha256 `3a266f2f...cd5cd3`, tarball sha256 `3e69054e...566c9`) on the repin to 1.27.0, and the 1.27.0 copy (sha256 `8027bebf...b66b8`, tarball sha256 `e33355c3...7813b`) on the repin to 1.27.1, and the 1.27.1 copy (sha256 `fde3f32a...0bc6`, tarball sha256 `233895e6...6d82`) on the repin to 1.28.1, and the 1.28.1 copy (sha256 `cace128e...23d7`, tarball sha256 `7c3ea810...c7b8`) on the repin to 1.28.3; nothing referenced any of them.

`blank.webm` is not from the player. It is the media the test page gives the player, so the
native provider loads without an error (an error beacon would end the view before the
unload path runs). VP9 in WebM, because headless Chromium has no H.264 and player 1.17.0 and later
refuses an mp4 it cannot play with a fatal `SOURCE_LOAD_FAILED` (the 1.16.2 era `blank.mp4`,
H.264, was removed for that reason). Generated with ffmpeg 6.1.6:

```bash
ffmpeg -f lavfi -i "testsrc=duration=2:size=160x90:rate=10" \
    -c:v libvpx-vp9 -b:v 50k -an blank.webm
```

sha256 `0fd70b500dfe39882456c07e121de14f9a57723487796f839b9ea54c1be9fed2`, 8091 bytes.

To repin: `npm pack @scarlett-player/embed@<version>`, copy `package/dist/embed.umd.cjs`,
`package/dist/embed.audio.umd.cjs` and `package/dist/embed.addon.analytics.umd.cjs` into
`<version>/`, update this file, and point the browser tests at the new directory.
