# Scarlett Player 1.28.1 wire fixtures

Captured from the player source checkout at tag `v1.28.1` (commit `7e579ee`) by the player
capture harness, run in the Scarlett Player checkout on 2026-12-01. Command:
`node scripts/capture-wire-fixtures.mjs`. The harness bundles the player from that source
checkout; it is not a run of the published npm artifacts. Every harness check passed
(26 assertions), including that every unbatched beacon carries a dispatch `sentAt` within 1s
of its event timestamp (169 beacons across 13 views).

The file set is the 1.27.1 capture's (35 captured files, plus this one), scenario for
scenario: `full-session`, `unload`, `destroy`, `error`, `clip`, `live`, `live-recovery`,
`live-ended`, `privacy`, `native`, `autoplay-blocked` and `stall-ceiling`.

| File | State |
| --- | --- |
| `clip.create.json` | captured |
| `clip.retry.json` | captured |
| `custom-wireCustom.fetch.json` | captured |
| `custom-wirePrivacy.fetch.anonymous.json` | captured |
| `error.fetch.json` | captured |
| `error.fetch.reconnecting.json` | captured |
| `error.fetch.stalled.json` | captured |
| `heartbeat.fetch.json` | captured |
| `heartbeat.fetch.live.json` | captured |
| `heartbeat.fetch.native.json` | captured |
| `pause.fetch.json` | captured |
| `playBlocked.fetch.json` | captured |
| `playRequest.fetch.json` | captured |
| `preflight.options.json` | captured |
| `qualityChange.fetch.json` | captured |
| `rebufferEnd.fetch.json` | captured |
| `rebufferStart.fetch.json` | captured |
| `reconnecting.fetch.json` | captured |
| `recovered.fetch.json` | captured |
| `seeking.fetch.json` | captured |
| `videoStart.fetch.json` | captured |
| `viewEnd.fetch.awaiting-tap.json` | captured |
| `viewEnd.fetch.destroy.json` | captured |
| `viewEnd.fetch.ended.json` | captured |
| `viewEnd.fetch.error.json` | captured |
| `viewEnd.fetch.live-ended.json` | captured |
| `viewEnd.fetch.recovered.json` | captured |
| `viewEnd.fetch.stalled.json` | captured |
| `viewEnd.sendBeacon.live-unload.json` | captured |
| `viewEnd.sendBeacon.unload.json` | captured |
| `viewStart.fetch.anonymous.json` | captured |
| `viewStart.fetch.json` | captured |
| `viewStart.fetch.live.json` | captured |
| `_session.sequence.json` | captured |
| `manifest.json` | captured |

The harness manifest (`manifest.json`) records every captured file, the selected scenarios
and each assertion. The capture run reported all 12 scenarios and 26 assertions passing.

The lead compared this set with 1.27.1: across the 35 matching files, nested request fields
and types agree, including clips, preflight, nulls, error flags, severity and `isLive`;
three metrics vary only in integer versus decimal representation; all 27 full-session events
and sequence numbers match; the destroy manifest drops one `seeking` entry. No ingest or
schema change was needed.

**Coverage gaps, by design:** the harness runs headless Chromium on MSE (hls.js), and the
native scenario is MP4 only. Native iOS HLS deferred load, pause release, stall nudge and
failed reload still need device captures. The other gaps of 1.27.1 that still hold here:
the headless `playBlocked` reports `readyState` 0, no live `seeking` beacon, no batch
envelope (the package refuses batches), no load timeout handed to auto-reconnect, no new
source after an ended view, no `rebufferRatio: null`, and the `never` start state is not
captured.
