# Laravel Scarlett Player

The server side of [Scarlett Player](https://www.npmjs.com/org/scarlett-player) for Laravel.
One package, modules toggled in config:

- **Beacons:** receives the analytics plugin's beacons, on both transports, and aggregates them into views.
- **Clips:** accepts clip requests from the clips plugin and renders them on a queue.
- **Player and embed:** builds the player configuration for a host model, ships a Blade component, and serves the embed page and oEmbed endpoint.

All three share one media contract: the host tells the package, once, what a player `mediaId` means.

> Status: in development. The scaffold, config, facade, fake and `scarlett:doctor` are in place; the module sections below fill in as each module lands.

## Requirements

- PHP 8.3, 8.4 or 8.5
- Laravel 12 or 13

## Install

```bash
composer require hei/laravel-scarlett-player
php artisan vendor:publish --tag=scarlett-config
```

The service provider and the `ScarlettPlayer` facade alias are auto-discovered.

Set the beacon key the analytics plugin sends:

```dotenv
SCARLETT_BEACON_KEY=
```

Then check the installation:

```bash
php artisan scarlett:doctor
```

### Upgrading from 0.1

- **Server-side context columns.** A `scarlett_views` table migrated by 0.1.0 needs two
  nullable json columns, `server` and `server_stamps`, before you set `beacons.context`
  (see [Server-side context](#server-side-context); the `beacon context` doctor check fails
  until they exist). Without a resolver nothing reads or writes them, so a host that does
  not use the hook needs no migration.
- **`scarlett:clips:reconcile` can exit non-zero.** A clip visibility write that fails (a
  `false` from a disk configured `throw => false`, or a disk that throws) is now reported and
  fails the run instead of counting as re-synced. A scheduler or monitor that alerts on
  failed commands will see it; the clip stays in the pass's window and is retried on the next
  run.
- **One new event key for redacted beacons.** The raw log's `event_key` now hashes the
  beacon as the browser sent it. A beacon that a `beacons.pipeline` step redacts therefore
  gets a new key once across the upgrade: a v0.1.0 delivery and its v0.2.0 retry are stored
  as two raw rows. Beacons no step changes keep their v0.1.0 key.

### Upgrading from 0.2

**Add the raw-log order column.** Fresh installs get nullable `seq` and its composite
index from the package's create migration. If you already published and ran the 0.2
migration, add these two schema lines in a new, host-owned migration:

```php
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

Schema::table('scarlett_beacon_events', function (Blueprint $table): void {
    $table->unsignedInteger('seq')->nullable();
    $table->index(['view_id', 'occurred_at', 'seq']);
});
```

Keep the existing `view_id` index. The 0.3 raw-order change has no package upgrade
migration. Do not republish the full migration folder on an existing installation:
Laravel normally assigns new timestamps and can create duplicate create migrations. The signals
release adds a separate migration described in [Signals and upgrading from 0.3](#signals-and-upgrading-from-03).
The store tolerates a missing `seq` column and continues ingesting, but cannot write the
dedicated order key until you add it. `scarlett:doctor` warns under `beacon seq column`
when raw-event storage is on and the column is missing; it passes when the column exists
or `beacons.store_raw_events` is off. Restart long-running queue workers after migrating,
since the column check is cached per store instance.

**Two keys stop being custom dimensions.** Numeric `beaconSeq` and string `seekSource`
are now known fields. The player sends `beaconSeq` on every beacon and `seekSource`
(`player` or `element`) on `seeking`, from 1.19.3. Neither adds a view-row metric;
`beaconSeq` supplies raw `seq`, and both remain in the raw payload. Wrong types still
fall back to `custom`, and null is absent. If you deployed player 1.19.3 first, ignore
any old `beaconSeq` / `seekSource` keys already in `scarlett_views.custom`: this upgrade
does not remove them or backfill or reorder old raw rows. The view-row merge is unchanged.

**Deduplication stays compatible with 0.2.1.** Promoting these two keys does not change
the normalized browser-payload basis used for `bodyHash` and `event_key`. For hashing,
they retain their original interleaving with custom keys under the 0.2.1 classification,
independently of their new known-field classification for storage. Existing queued
payloads retain their stored hashes. Replaying the same request accepted by 0.2.1 must
not create a second raw row or error row, or repeat `PlaybackErrorReported`, solely
because these keys became known. This is not a new sorted-key or raw-JSON-byte hash.

The portable SQL `seq` range is **0 through 2147483647**, even on engines that could
store larger integers. Overflow omits the SQL key rather than rejecting the beacon or
clamping to the maximum; the finite original value stays in the raw payload and view
aggregation continues. See [Reading the raw log](#reading-the-raw-log) for rounding
and NULL behavior. This bound requires no migration change beyond the column/index
recipe above.

**Deploy the ingest first.** For tsp-web (and other existing hosts): run
`composer update hei/laravel-scarlett-player` to 0.3.0, add the column and index, deploy
the ingest, then move the host's `@scarlett-player/*` packages to 1.19.3. In 0.3.0 the
package's `player.player_version` remained **1.19.1** (0.5.0 moves it to **1.22.0**; see
[Player 1.22](#player-122-and-upgrading-from-04)). Signals support uses the additional
migration below. See
[Compatibility](#compatibility) for the count changes to expect from player 1.19.3.

### Publish tags

| Tag | What |
|---|---|
| `scarlett-config` | `config/scarlett-player.php` |
| `scarlett-migrations` | All package migrations, for fresh installations only |
| `scarlett-migrations-signals` | Only the additive signals migration, for upgrades from 0.3 |
| `scarlett-migrations-reconnects` | Only the additive player 1.22 migration (reconnects, element seeks, DVR time, error context), for upgrades from 0.4 |
| `scarlett-migrations-gauges` | Only the additive canonical gauges migration (`completion_ratio`, `rebuffer_fraction` with stamps), for upgrades from 0.5 |
| `scarlett-migrations-diagnostics` | Only the additive diagnostics migration (`decoded_frames_total`, `dropped_frames_total`, indexed `viewer_ref`), for upgrades from 0.7 |
| `scarlett-migrations-clock` | Only the additive clock-skew migration (`clock_offset_ms`, `clock_source`, `client_occurred_at`), for upgrades from 0.8 |
| `scarlett-migrations-startstate` | Only the additive start state migration (`scarlett_views.start_state`, `scarlett_view_errors.stalled`), for upgrades from 0.9 |
| `scarlett-migrations-partners` | Only the partners table migration (`scarlett_partners`), for upgrades from 0.10; see [Partner embeds](#partner-embeds) |
| `scarlett-migrations-partner-ref` | Only the additive partner attribution migration (`scarlett_views.partner_ref`, indexed), for upgrades from 0.10 |
| `scarlett-views` | The embed page and Blade component views, to `resources/views/vendor/scarlett` |
| `scarlett-js` | The JS initialiser, to `resources/js/vendor/scarlett-player/init.js` |

### Upgrade migrations

A fresh installation publishes **only** `scarlett-migrations`: from 0.4.0 that folder
contains the signals upgrade, from 0.5.0 the player 1.22 upgrade, from 0.6.0 the
canonical gauges upgrade, from 0.8.0 the diagnostics upgrade, from 0.9.0 the clock-skew
upgrade, from 0.10.0 the start state upgrade and from 0.11.0 the partners table and the
partner attribution upgrade, in order. The upgrade tags are for hosts that installed
before that upgrade existed. Each publishes
one migration, dated at publish time, so it sorts after create migrations published
earlier and a fresh `migrate` (a new environment, a test database) creates the tables
before altering them. Dating does not guarantee that order on its own: Laravel restarts
its clock for every `vendor:publish`, so an upgrade tag published in the same second as
the full folder gets the same timestamp and sorts first. An upgrade that runs before its
tables exist stops with `UpgradeMigrationOrderException`, naming the file, before it
changes anything: delete that copy if the full folder already contains the upgrade, or
rename it to sort after the `create_scarlett_*` migrations. Dating needs
`database.migrations.update_date_on_publish` on, which is the Laravel 11+ default. An
application whose `config/database.php` still says `'migrations' => 'migrations'` (the
older string form) has it off and gets the file under its `0001_01_01_...` name: set
`'migrations' => ['table' => 'migrations', 'update_date_on_publish' => true]` before
publishing, or write your own dated migration (below).

All seven upgrade migrations are idempotent (the first three from 0.6.0, the diagnostics,
clock, start state and partner attribution ones from their first release). A column or
index that already exists is left alone, so publishing a tag twice (each publish adds
another dated copy), a database that already ran an earlier copy, or a host that added the
columns itself all migrate as a no-op. The two partner migrations are idempotent and
resumable in the same way: the partners table migration creates the table only when it is
absent and re-adds either missing UNIQUE index on a rerun, and the partner attribution
migration skips an existing column and index. The signals migration adds `qoe_version`
first, on its own, and marks existing
scores as QoE v1 straight after, so the backfill runs in the run that adds the column.
MySQL schema changes are not transactional; if a run stops partway, migrate again: a
rerun that finds `qoe_version` as the only signals column cannot tell whether the
backfill finished, so it marks scored rows still without a version as v1 again. Rows that
already carry a version are never changed. Rolling a copy back drops its columns (or, for
the partners table migration, the table) only when no other copy of the
same upgrade (a migration whose name ends `_add_signals_to_scarlett_tables`,
`_add_reconnects_to_scarlett_tables`, `_add_gauges_to_scarlett_tables`,
`_add_diagnostics_to_scarlett_tables`, `_add_clock_correction_to_scarlett_tables`,
`_add_start_state_and_stalled_to_scarlett_tables`, `_add_partner_ref_to_scarlett_views_table`
or `_create_scarlett_partners_table`) is still recorded as run.

**Published with 0.4.x or 0.5.0?** Those tags wrote the fixed names
`0001_01_01_000005_add_signals_to_scarlett_tables.php` and
`0001_01_01_000006_add_reconnects_to_scarlett_tables.php`. Next to dated create
migrations they sort first: the database that ran them is correct, but a fresh
`migrate` fails with "no such table". The `beacon upgrade migration order` doctor
check warns about it, and about any copy (fixed or dated, in `database/migrations` or
any registered migration path) that sorts before the create migrations it needs. To repair, delete the fixed-name file and publish its tag again
(the publish skips while that file exists), then migrate; the dated copy runs as a
no-op on the existing database and in order on a new one:

```bash
rm database/migrations/0001_01_01_000005_add_signals_to_scarlett_tables.php
rm database/migrations/0001_01_01_000006_add_reconnects_to_scarlett_tables.php
php artisan vendor:publish --tag=scarlett-migrations-signals
php artisan vendor:publish --tag=scarlett-migrations-reconnects
php artisan migrate
```

Remove only the files you have. The old rows stay in the `migrations` table; they are
harmless, and they keep a rollback of the dated copies from dropping the columns. If
your create migrations kept their `0001_01_01_...` names too, nothing sorts out of
order and there is nothing to repair.

**Owning the schema instead.** A host that writes its own dated migrations can copy the
column lists from the upgrade sections below (every column nullable; `*_at` columns are
`dateTime` with precision 3) and the `scarlett_partners` table from
[Partner embeds](#partner-embeds), and skip the tags. Name the file with the package's
suffix
(`..._add_signals_to_scarlett_tables.php`, `..._add_reconnects_to_scarlett_tables.php`,
`..._add_gauges_to_scarlett_tables.php`, `..._add_diagnostics_to_scarlett_tables.php`, `..._add_clock_correction_to_scarlett_tables.php`, `..._add_start_state_and_stalled_to_scarlett_tables.php`, `..._add_partner_ref_to_scarlett_views_table.php` or `..._create_scarlett_partners_table.php`) if a published copy may also run, so a rollback of that copy keeps your columns (or, for the partners table, your table).

### Routes

Each module's routes load only when its switch is on, and each has its own middleware list,
so a host overrides one without touching the others:

```php
'routes' => [
    'prefix' => env('SCARLETT_ROUTE_PREFIX', 'api/scarlett'),
    'middleware' => [
        'beacons' => ['api', 'throttle:scarlett-beacons'],
        'clips' => ['web', 'auth', 'throttle:scarlett-clips'],
        'embed' => ['web'],
        'oembed' => ['api'],
    ],
    'beacons' => true,
    'clips' => true,
    'embed' => true,   // the embed page and the oEmbed endpoint
],
```

Route names are `scarlett.<module>.<action>`. The embed page lives at `embed.route`
(`/v/{uuid}` by default), outside the prefix. The `scarlett-beacons` and `scarlett-clips`
rate limiters read `beacons.throttle` and `clips.throttle` (`"attempts,minutes"`).

## Media contract

Every module asks the same question: what is this `mediaId`? The answer is a
`Hei\ScarlettPlayer\Data\MediaSource`, and the host supplies it one of three ways.

1. **The model implements `ScarlettMedia`** (preferred). Add the `HasScarlettClips` trait
   for the clip relation and a `scarlettMediaId()` default, and write one method:

   ```php
   use Hei\ScarlettPlayer\Concerns\HasScarlettClips;
   use Hei\ScarlettPlayer\Contracts\ScarlettMedia;
   use Hei\ScarlettPlayer\Data\MediaSource;

   class Video extends Model implements ScarlettMedia
   {
       use HasScarlettClips;

       public function toScarlettMediaSource(): MediaSource
       {
           return new MediaSource(
               id: $this->uuid,
               playbackUrl: $this->hls_url,
               isLive: $this->is_live,
               isProtected: $this->is_ppv,
               duration: $this->duration_seconds,
               title: $this->title,
               poster: $this->poster_url,
               model: $this,
           );
       }
   }
   ```

   Point `media.model` at the class and `media.key` at the column the player's `mediaId`
   holds.

2. **A complete attribute map in config**, for hosts that cannot touch the model:

   ```php
   'media' => [
       'model' => App\Models\Video::class,
       'key' => 'uuid',
       'attributes' => [
           'playback_url' => 'hls_url',       // required
           'is_live' => 'is_live',            // required
           'is_protected' => 'is_ppv',        // required
           'duration' => 'duration_seconds',
           'source_disk' => 'disk:mezzanine', // a column, or a literal disk name
           'source_path' => 'mezzanine_path',
           'title' => 'title',
           'poster' => 'poster_url',
       ],
   ],
   ```

3. **Your own resolver** for anything non-trivial (signed URLs, entitlement, multi-tenant):
   a class implementing `Hei\ScarlettPlayer\Contracts\ResolvesMedia`, named in
   `media.resolver`. Return `null` for an unknown id.

`isLive` and `isProtected` have no defaults, and **protection fails closed**: a mapping
without `is_protected` throws `IncompleteMediaMappingException` rather than assuming the
media is free. `scarlett:doctor` reports an incomplete mapping at install time.

How the default resolver (`Hei\ScarlettPlayer\Media\ConfigModelResolver`) behaves:

- It loads `media.model` where `media.key` equals the `mediaId`. A null `media.key` uses
  the model's route key. No matching record returns `null`, which the package answers
  with a 404.
- A model implementing `ScarlettMedia` always resolves through `toScarlettMediaSource()`;
  any attribute map is then ignored.
- The mapping is checked before the lookup, so an incomplete map throws even for an
  unknown id. The exception's `missing` property lists the config keys to fill in.
- Values fail closed as well as mappings: if a record's `is_protected` or `is_live` column
  is null or not a readable boolean (`1`, `0`, `true`, `false`, `yes`, `no`, `on`, `off`),
  or its `playback_url` column is empty, it throws rather than guessing.
- `source_disk` prefixed with `disk:` is a literal disk name; anything else is a column.
- `HasScarlettClips::scarlettMediaId()` returns the model's route key. Override it (or
  `getRouteKeyName()`) when the player is given a different id.

Resolve a media id yourself through the facade:

```php
use Hei\ScarlettPlayer\Facades\ScarlettPlayer;

$source = ScarlettPlayer::resolve($mediaId);   // throws MediaNotFoundException for an unknown id
$builder = ScarlettPlayer::for($video);        // a model or a mediaId
```

## Beacons

The analytics ingest for `@scarlett-player/analytics`: one route, `POST {prefix}/beacons`
(`scarlett.beacons.store`), that answers `204` before any aggregation and queues a
`ProcessBeacon` job on `beacons.connection` / `beacons.queue`. The player ignores the
response, so a slow or failing store costs the host, never the viewer;
`scarlett:beacon:test` and `scarlett:doctor` are how you find out.

### Wiring the player

```js
createAnalyticsPlugin({
  beaconUrl: 'https://app.example.com/api/scarlett/beacons', // must be https
  apiKey: '...',                                              // SCARLETT_BEACON_KEY
  videoId: 'the mediaId',
  heartbeatInterval: 10000,                                   // optional, ms; player.heartbeat_interval (seconds) sets it
  customDimensions: { plan: 'ppv' },                          // optional, stored in custom
});
```

The plugin sends its key only when `beaconUrl` is `https:`; there is no localhost
exception. On fetch (every in-session beacon) it sends `X-API-Key`. On page unload it
uses `navigator.sendBeacon`, which cannot carry a header, so it appends `?api_key=`
instead. The route accepts either, compared with `hash_equals`, and refuses everything
while `beacons.key` is unset.

**The key lands in access logs.** `?api_key=` is part of the URL, so nginx, a load
balancer or any proxy in front of the app records it. It is a low-privilege ingest key
that can only post beacons; never reuse a real API token for it. To keep it out of nginx
logs, log `$uri` rather than `$request` for this location:

```nginx
log_format scarlett '$remote_addr [$time_local] "$request_method $uri" $status';
location /api/scarlett/beacons { access_log /var/log/nginx/access.log scarlett; }
```

Do the same wherever else a full URL is recorded: turn off query-string logging for the
beacon path at a load balancer or CDN, and add `api_key` to the scrubbed parameters of any
error tracker or request inspector (Sentry, Telescope, Flare) that captures request URLs.
If the key does leak, rotate it: set a new `SCARLETT_BEACON_KEY` and ship the same value in
the player's `apiKey`.

The route is stateless by necessity: the unload beacon cannot carry a CSRF token either,
so it runs in the `api` group with the `scarlett-beacons` rate limiter
(`beacons.throttle`, default `600,1` per IP; heartbeats are frequent).

**The 1.28.2+ player protects a throttled ingest on its side.** On a 429, a 5xx or a
network error the beacon is dropped, not retried, and sending backs off. The transport
keeps a token bucket (burst 15, refill 1 per 500 ms) and a 50-event drop-oldest queue.
On a 429 it honours `Retry-After`, clamped to 1 s to 300 s. Without a readable
`Retry-After` (a cross-origin response that does not expose it; see the recipe below),
failures 1 to 4 back off half to all of 1, 2, 4 and 8 s, and the 5th consecutive failure
stops all sending for 300 s: the queue is cleared and every new beacon is discarded,
including the unload `viewEnd`. Hosts behind one NAT IP share the default
`beacons.throttle` of `600,1`, so many viewers behind one IP can trip the limiter
together and open each player's circuit.

### CORS: the complete recipe

An embed iframe on `embed.example.com` beaconing to `app.example.com` is cross-origin. A
`Blob` of type `application/json` is not a CORS-safelisted content type, so both transports
preflight. The two transports then diverge:

| Transport | Credentials mode | Response the browser requires |
|---|---|---|
| `fetch` (in-session, and the unload fallback) | `same-origin` (default) | `Access-Control-Allow-Origin: *` is enough |
| `navigator.sendBeacon` (unload) | `include` | `Access-Control-Allow-Origin: <exact origin>` **and** `Access-Control-Allow-Credentials: true`; a `*` origin fails the request with no error visible anywhere |

So an ingest that "works" in the network tab can still be losing every unload beacon, the
one carrying the session totals. The package does not write `config/cors.php` for you; it
is host-owned config. Use this block:

```php
'paths' => ['api/scarlett/beacons'],          // the configured prefix + /beacons
'allowed_methods' => ['POST', 'OPTIONS'],
'allowed_origins' => ['https://embed.example.com'],   // explicit; never '*' when supports_credentials is true
'allowed_origins_patterns' => [],
'allowed_headers' => ['Content-Type', 'X-API-Key'],
'exposed_headers' => ['Retry-After'],
'max_age' => 600,
'supports_credentials' => true,
```

On player 1.28.2 and later `exposed_headers` must list `Retry-After`: the browser hides
response headers the page cannot read, so without it the player never sees the 429's
`Retry-After`, falls back to exponential backoff, and after 5 consecutive failures stops
sending for 300 s, discarding every beacon meanwhile, including the unload `viewEnd`.

**Upgrading from a package release before v0.12.1.** If you followed the older recipe
(`'exposed_headers' => []`), change that line in your `config/cors.php` to
`'exposed_headers' => ['Retry-After'],`. Module-mode hosts move their
`@scarlett-player/*` packages to 1.28.3 too at the default pin: the emitted config says
`playerVersion` 1.28.3. `scarlett:doctor` does not warn about a missing `Retry-After` in
`exposed_headers` yet.

**Recovery after a stop.** 300 s after the 5th consecutive failure the next normal beacon
is the probe: any answer that is not a 429 or 5xx, including a 401 or 422 reject,
re-enables sending, including the unload `viewEnd`; a 429, 5xx or network error restarts
the 300 s. Separately, an ordinary unbatched unload (batching off, this package's
contract) discards queued and earlier not-yet-dispatched beacons and sends only the
final `viewEnd`.

- **Preflight is unauthenticated.** Laravel's `HandleCors` answers `OPTIONS` as global
  middleware, before the route. `ScarlettApiKey` also lets `OPTIONS` through, so a host
  that reorders middleware still cannot 401 a preflight.
- `scarlett:doctor` warns when beacons are enabled and the beacon path is absent from
  `cors.paths`, `supports_credentials` is false, `allowed_origins` contains `*` alongside
  `supports_credentials`, or `X-API-Key` is missing from `allowed_headers`.
- `scarlett:beacon:test` cannot prove any of this; only a browser enforces CORS. The
  package's browser test does: the real plugin, cross-origin over HTTPS, receives the
  unload `viewEnd` with the recipe and loses it with `supports_credentials` false.
- **Even with the recipe, Chromium can lose an unload beacon.** Because the unload
  beacon preflights, a same-site navigation that tears the page down while the
  preflight is in flight can make Chromium drop the POST after a successful preflight
  (about 1 in 3 in the package's headless Chromium 153 runs; much rarer cross-site).
  The ingest treats a missing unload `viewEnd` as normal (the heartbeats carry the
  running totals), but session totals from same-site navigations are best effort.

### What is accepted

One JSON object per request (a batched array is refused by name). The only things that
can refuse a beacon are the `event`, the four ids (`viewId`, `sessionId`, `viewerId`,
`videoId`) and the `timestamp` being missing or malformed (`422`), or the body exceeding
`beacons.max_body_bytes` (`413`, default 64 KiB). Everything else is accepted:

- **Unknown keys are stored, never rejected**, in the view's `custom` column. A newer
  player's keys and your `customDimensions` both land there.
- A known key carrying another type is treated as a custom dimension of that name (the
  player spreads `customDimensions` among its own keys, so a dimension called
  `duration` arrives under a known name).
- A key sent as `null` is treated as absent, except `qoeScore`: explicit null clears
  the score so access-denied views are excluded from averages. So player 1.22's null
  `avgBitrate`, `maxBitrate` and (live) `completionRate` never overwrite a known value.
  Long strings are truncated to their column.

### What is stored

`EloquentBeaconStore` (the default, `beacons.store = eloquent`) keeps three tables.
Publish and run the migrations:

```bash
php artisan vendor:publish --tag=scarlett-migrations
php artisan migrate
```

| Table | Rows | Pruned by |
|---|---|---|
| `scarlett_views` | one per `viewId`, merged from every beacon of that view | `retention.views` days since its last update |
| `scarlett_beacon_events` | every beacon as received, while `store_raw_events` is on (about 90% heartbeats), except the event names in `raw_events_except` | `retention.events` days since received |
| `scarlett_view_errors` | one per `error` beacon, with its `video_id` | with its view |

#### Clock-skew correction (0.9.0)

Viewers' clocks are wrong by seconds to minutes, so a beacon's `timestamp` cannot be
compared with the server's. Player 1.25 sends `sentAt`, the time the transport dispatched
the body on the viewer's clock. 0.9.0 stamps the moment the request arrives, takes the
difference as that beacon's offset (the clock error plus network time, usually a few
tens of milliseconds), and adds it to the beacon's own `timestamp`. Every `*_at` column
(`started_at`, `first_frame_at`, `ended_at`, `last_event_at`, every `*_at` stamp, and
`occurred_at` on events and errors) is stored on the server clock. `received_at` is the
request time, no longer the time the queued job ran.

- The correction is made per beacon from that beacon alone, so delivery order, retries and
  queue wait do not change it, and two beacons of one view can carry different offsets.
- A beacon without a numeric `sentAt` (a player before 1.25, a custom transport) or one
  queued by 0.8.0 is stored as received, unchanged. A `sentAt` more than
  `beacons.max_clock_offset` seconds (default 86400, null or 0 turns the correction off)
  from the receipt time is not trusted either: stored as received, tagged `rejected`.
- What was changed is kept: `client_occurred_at` (the viewer's own time) and
  `clock_offset_ms` on `scarlett_beacon_events` and `scarlett_view_errors`, and
  `clock_offset_ms` plus `clock_source` (`sentAt`, `none` or `rejected`) on
  `scarlett_views`, written once by the beacon that creates the row.
- The event key, the per-key custom and server stamps and the deduplication hash stay on
  the viewer's raw clock: they identify a beacon, they are not times.
- Existing rows are not rewritten (`sentAt` was never stored). A view in flight when you
  upgrade has raw stamps from before and corrected ones after.
- Until the migration runs, ingest keeps correcting the stamps and skips the new columns,
  and `scarlett:doctor` warns.

Beacons arrive duplicated and out of order by design (keepalive fetch and `sendBeacon`
guarantee no order, a bfcache restore re-sends, a queue redelivers), so the view row is
merged per field, never per event:

| Class | Columns | Rule |
|---|---|---|
| Set-once | identity and environment except `is_live`, `started_at`, `first_frame_at`, `ended_at`, `exit_type`; `viewer_ref` (0.8.0, from the server context) | the first beacon to arrive with a value keeps it; a second `viewEnd` cannot move `ended_at` |
| True wins | `is_live` | any beacon with `isLive: true` sets it and nothing clears it; `false` only fills an empty column. A live `viewStart` fires before the player has read the playlist and says `false` (from player 1.18 it sends `null`, treated as absent), and a live stream that becomes a replay in the same session stays live |
| Monotonic | `watch_ms`, `play_ms`, `rebuffer_ms`, `rebuffer_count`, `seek_count`, `pause_count`, `quality_changes`, `error_count`, `max_bitrate`, `startup_ms`, `warning_count`, `element_seek_count`, `reconnect_count`, `reconnect_ms`, `dvr_ms`, `pause_ms`, `decoded_frames_total`, `dropped_frames_total` | the larger value wins, whatever the order |
| Latest by timestamp | `qoe_score`, `avg_bitrate`, `rebuffer_ratio`, `completion_rate`, `current_position`, `media_duration`, the live latency summary | written when the beacon is at least as new as the one that wrote that column (a `*_at` stamp per column); `metrics_at` is the newest |
| Canonical gauges | `completion_ratio`, `rebuffer_fraction` (0.6.0) | the normalized 0..1 measurement of `completionRate` / `rebufferRatio`, each with its own stamp: written when the stamp is absent or the beacon is at least as new as the stamp, even when the stored value is null (a processed unavailable measurement is never refilled by an older numeric). Once `is_live` is true, `completion_ratio` stays null whatever arrives |
| Fill if absent | every column | a key absent from the beacon, or null, never touches its column: a null `avgBitrate` leaves the last known one |

Two `viewEnd` beacons for one view (the player can send both) merge. Before player 1.22
the unload variant was a subset and the other filled what it lacked; from 1.22 both
carry the same fields, and the first to arrive keeps `ended_at` and `exit_type`. Counters are never incremented from the event
stream; they are the player's own running totals. `custom` merges key by key, with a
stamp per key (`custom_stamps`): each key keeps the value from the newest beacon that
sent that key, so an older beacon delivered late still wins a key no newer beacon
wrote. A nested value is replaced whole, the same on every engine (the player itself
sends only flat scalars); `custom_at` is the newest stamp.

The same beacon delivered twice has the effect of once: raw events and errors are unique
on an `event_key`, the view row's rules are idempotent, and the transition events fire on
observed transitions only. The merge is three statements in one transaction (an
insert-or-ignore that decides `ViewStarted`, a guarded `ended_at` update that decides
`ViewEnded`, and one conditional update for the merge classes), each atomic on its row and
identical on SQLite, MySQL and Postgres. The view is linked to your model
(`viewable_type`, `viewable_id`) through `ResolvesMedia` after the transaction commits,
best effort; a beacons-only install with no `media.model` is never asked.
`viewable_id` is a string column so integer and uuid keys both fit; the package defines no
relation on it. A `morphMany` from your model to `scarlett_views` must use a string local
key on Postgres, which refuses to compare `varchar` with `integer`.

#### Signals and upgrading from 0.3

In 0.4.0 the default player pin remained **1.19.1**; signals support targeted 1.20.0.
Package 0.5.0 pins **1.22.0**, which carries the signals contract.

For an existing 0.3 installation that has not run the signals migration, publish
**only** the additive migration with the dedicated tag below. It adds columns to
views and errors and marks existing non-null scores as QoE v1. The copy is dated at
publish time and is a no-op where the columns exist (see
[Upgrade migrations](#upgrade-migrations), which also covers a fixed-name
`0001_01_01_000005_...` copy published by 0.4.x or 0.5.0). Fresh installations use
`scarlett-migrations` once for all migrations. Do not republish that full folder on
an existing host: Laravel's default timestamp rewriting can duplicate previously run
create migrations, even without `--force`. The separate host-owned raw `seq` upgrade
below is still needed before 0.3.

```bash
php artisan vendor:publish --tag=scarlett-migrations-signals
php artisan migrate
php artisan queue:restart
php artisan scarlett:doctor
```

The migration adds, all nullable: on `scarlett_views`, `qoe_version` and
`warning_count` (unsigned integer), `fatal_error_category` (string), `anonymous`
(boolean), `page_url` and `referrer_origin` (text), `page_load_to_init_ms` and
`player_init_ms` (double), and for each of `segment_count`, `segment_bytes`,
`segment_load_avg_ms`, `segment_load_max_ms`, `segment_errors`,
`segment_throughput_bps`, `decoded_frames` and `dropped_frames` a double plus a
`<name>_at` `dateTime` with precision 3; on `scarlett_view_errors`, `category` and
`severity` (string), `http_status`, `media_error_code` and `attempts` (unsigned
integer), `retries_exhausted`, `reconnect_exhausted` and `timed_out` (boolean). A
host-owned migration also runs the backfill once, when it adds `qoe_version`:
`update scarlett_views set qoe_version = 1 where qoe_score is not null`.

The `beacon signals columns` doctor check warns about missing columns. Ingest
continues against older or partially upgraded schemas, skipping unavailable signal
columns. Legacy v1 scores still aggregate. Until `qoe_version` exists, v2 and
unknown-version scores aggregate as null to avoid contaminating the v1 series or
migration backfill; their original values remain in the optional raw log. Column
availability is cached per store instance: restart workers after migrating. Skipped
measurements are not automatically replayed into the new columns.

Deploy ingest and migrate first, then move the player (1.20.0 or later; 0.5.0 pins
1.22.0). Update `player.player_version` and module npm dependencies together, and
republish `scarlett-js` if the host uses the initialiser. Package defaults do not
replace a host's published config or JavaScript.

The recognized signal fields remain at the top level in the raw payload. Unknown
keys and known names carrying wrong types still go to `custom`. Existing custom
keys are not removed or backfilled. Field promotion preserves legacy event hashes
and queued hashes, so an upgrade alone does not duplicate raw events or errors.

| Signal | Persistence and merge |
|---|---|
| `qoeScore`, `qoeVersion` | `qoe_score` and `qoe_version` are one latest-by-timestamp measurement using `qoe_score_at`. Scores with no version key are v1; a present unusable version (including null or a string) has null `qoe_version` and is excluded from versioned averages. Explicit null clears the score and wins same-millisecond score ties; omission leaves it unchanged, including unload beacons |
| `warningCount` | `warning_count`, monotonic running total; never counted from sampled error beacons |
| `fatalErrorCategory` | `fatal_error_category`, first non-null value |
| `errorCategory`, `errorSeverity` | `scarlett_view_errors.category` and `.severity`, retained even when raw storage is off |
| `httpStatus`, `mediaErrorCode`, `attempts`, `retriesExhausted`, `reconnectExhausted`, `timedOut` | Corresponding snake_case columns on `scarlett_view_errors`; absent details stay null |
| `segmentCount`, `segmentBytes`, `segmentLoadAvgMs`, `segmentLoadMaxMs`, `segmentErrors`, `segmentThroughputBps` | One latest interval, guarded by `segment_count_at`. A valid `segmentCount` replaces the group; missing members become null, including omitted throughput in audio-only intervals. Without a valid count the group stays unchanged |
| `decodedFrames`, `droppedFrames` | Latest reported frame values, with individual timestamps; received intervals also remain in the optional raw log |
| `pageUrl`, `referrerOrigin`, `pageLoadToInitMs`, `playerInitMs` | Corresponding snake_case view columns, set once when present |
| `anonymous` | Boolean view column, true wins; absence stays null |

Segment and frame values are **intervals**, not cumulative view counters. Never
merge them with MAX or sum the latest view rows as if they were lifetime totals.
A missing native-HLS/MP4 segment measurement is unknown, not zero. Raw exclusions,
privacy suppression and transport loss can leave gaps in interval history.

Access-denied fatal views report `qoeScore: null`; retain SQL NULL rather than
zero or a previous heartbeat's score. Average each scoring version separately:

```php
$averages = DB::table('scarlett_views')
    ->selectRaw('qoe_version, AVG(qoe_score) AS average_qoe, COUNT(qoe_score) AS scored_views')
    ->whereNotNull('qoe_version')
    ->groupBy('qoe_version')
    ->get();
```

SQL AVG excludes null scores and includes a real zero. Do not coalesce null scores
to zero or use a truthiness filter that removes zeroes. A group with only access
denials has a null average. Compare QoE v1, v2 and v3 as separate series. v3 (player 1.27.0) scores a view that never showed a
first frame by cause: 0 when it asked to play and got none, null when it never asked or is
still waiting for a tap. Zero-scored views pull a v3 average below a v2 average for the same
traffic; null-scored ones drop out of it, and it is null when every view in the group is null.

Reading rebuffering and QoE honestly (HEI-LSP-13):

- Read `rebuffer_fraction` (0..1), not the legacy `rebuffer_ratio`. The player divides
  rebuffer time by watch time and caps the percentage at 100, and the canonical column
  clamps to 1; `rebuffer_ratio` still holds out-of-range values sent by player 1.22.
- Count playback only where there was playback: filter `play_ms > 0` for averages of
  play-based figures, and use `start_state` (below) to size the views that never played.
  Player 1.26 and earlier (QoE v1 and v2) scored a view that never showed a frame near
  100, so an unfiltered `AVG(qoe_score)` over those versions flatters the player by the
  share of never-played views. Player 1.27 (QoE v3) scores such a view 0 or null, so a v3
  average no longer carries that inflation, but it still mixes in views that never played;
  filter `play_ms > 0` (or group by `start_state`) when you want playback quality alone.
- Never average `qoe_score` across `qoe_version` values: group by version, as above.

#### Player 1.22 and upgrading from 0.4

Package 0.5.0 ingests everything `@scarlett-player/analytics` 1.22.0 sends and moves
the default `player.player_version` to **1.22.0** (from 1.19.1). Verified against the
published npm packages and the CDN's `v1.22.0/` directory (see
[Compatibility](#compatibility)).

Upgrade order: update the package, publish and run the migration below, restart
workers, deploy the ingest, then move the player:

- **Embed mode** follows `player.player_version`: with the default (no
  `SCARLETT_PLAYER_VERSION`, no published config overriding it) the embed page and
  component load `v1.22.0/embed.js` and its addons as soon as the package deploys. A
  host that published the config or sets the env var keeps its own version until it
  changes it.
- **Module mode** uses the host's own npm dependencies: move every `@scarlett-player/*`
  package to 1.22.0 together, and set `SCARLETT_PLAYER_VERSION=1.22.0` if you pin it.
  The `scarlett-js` initialiser did not change in 0.5.0.
- From the 1.20.0 gate the builder writes the privacy flags explicitly: module mode's
  analytics config gains `anonymous: false` and `respectDoNotTrack: false`, and embed
  mode emits `data-analytics-anonymous="false"` and `data-analytics-respect-dnt="false"`
  (the 1.22.0 embed treats any value other than `"false"` as on). Nothing turns
  privacy on unless you configure it.

For an existing installation (signals migration already run), publish **only** the
additive 1.22 migration. Like the signals tag, the copy is dated at publish time and
is a no-op where the columns exist (see [Upgrade migrations](#upgrade-migrations),
which also covers a fixed-name `0001_01_01_000006_...` copy published by 0.5.0).
Fresh installations use `scarlett-migrations` once.

```bash
php artisan vendor:publish --tag=scarlett-migrations-reconnects
php artisan migrate
php artisan queue:restart
php artisan scarlett:doctor
```

Until the migration runs, ingest continues and skips the new columns (the optional
raw log keeps the values); the `beacon reconnect columns` doctor check warns. The
migration adds, all nullable: on `scarlett_views`, `element_seek_count` and
`reconnect_count` (unsigned integer), `reconnect_ms`, `dvr_ms` and `pause_ms`
(unsigned big integer), `media_duration` (double) and `media_duration_at` (`dateTime`,
precision 3); on `scarlett_view_errors`, `network_state` and `ready_state` (unsigned
integer), `online` (boolean), `source_host` (string) and `reconnecting` (boolean). It
rewrites no existing rows. Column availability is cached per store instance, so
restart workers after migrating.

| Field | Persistence and merge |
|---|---|
| `elementSeekCount` | `element_seek_count`, monotonic. Every element seek that was not a player seek's echo, uncoalesced |
| `reconnectCount` | `reconnect_count`, monotonic. Outages, not attempts; also carried by `reconnecting` and `recovered` |
| `reconnectDuration` | `reconnect_ms`, monotonic, an open outage included. After the first frame an outage is also a rebuffer, so it overlaps `rebuffer_ms`: do not add the two |
| `dvrTime` | `dvr_ms`, monotonic, live views only (NULL on VOD): play time behind the live edge after a seek |
| `pauseDuration` | `pause_ms`, monotonic: time paused, a pause still open included. Sent on heartbeats and both `viewEnd`s from 1.22 (only the ended `viewEnd` before), so it was a known field already; it simply had no column |
| `duration` (heartbeat) | `media_duration`, seconds, latest by timestamp under `media_duration_at`. Taken **only from `heartbeat`**: `recovered` and `rebufferEnd` reuse `duration` for milliseconds and never touch it. Only a finite value above 0 on a beacon not saying `isLive: true` is stored, so a `load()` (which zeroes it) or a live source (0, `Infinity` sent as `null`, or a sliding window) never overwrites a known length. **Meaningful only where `is_live` is not true**: the guard is per beacon, and a live view's heartbeats before classification carry the initial `NaN` or a reset 0 (both unusable), because providers classify live before they write the window-length duration. A host that forces `isLive: false` on a live source, or a provider that reports a finite duration before classifying, can still leave a window length here |
| `networkState`, `readyState`, `online`, `sourceHost`, `reconnecting` | Corresponding snake_case columns on `scarlett_view_errors`; absent values stay null. `sourceHost` is a host name only |
| `attempt`, `delayMs`, `elapsedMs`, `longOutage` | Raw log only (`reconnecting` and `recovered` events) |

What changes for queries and listeners:

- **Errors and reconnects.** A fatal error the provider reconnects from arrives with
  `fatal: true`, `errorSeverity: 'warning'` and `reconnecting: true`, and the view
  stays open. `scarlett_view_errors.fatal` now records whether the error ended its
  view: `errorSeverity` decides when present (players before 1.20 fall back to
  `fatal`), and a reconnecting error is never fatal. The wire value stays in the raw
  log. Count failures with `fatal = true` or `severity = 'fatal'`, and in listeners
  use `PlaybackErrorReported::isFatal()`, not `$payload->get('fatal')`.
  From player 1.27.1 a **non-fatal** error can also carry `reconnecting: true`: on
  native HLS (iOS Safari, in-app browsers) only the first failed reload of an outage is
  sent, with `attempts`. `media_error_code = 4` with `reconnecting = true` is a reload
  that failed mid-view, not an unsupported format; a dashboard that counts code 4 as
  "source not supported" should split on `reconnecting`.
  `errorCategory` can now be `network`, `media` or `source` from an element
  MediaError code alone.
- **New events.** `reconnecting` (once per outage, plus once at the first long-outage
  repeat) and `recovered` (`duration` is the outage in ms, unlike the heartbeat's
  `duration` in seconds) are stored in the raw log and merge their `reconnectCount`.
  They are not errors, write no `scarlett_view_errors` row, and never end a view.
- **`seek_count`** now counts player seeks plus coalesced element seek bursts (element
  seeks within 2 s of each other count once); `element_seek_count` has every one.
- **Exit types.** `exit_type` gains `liveEnded`: the element ended on a live view.
  It is stored as a plain string like the others (`completed`, `abandoned`, `error`,
  `background`); queries that read `completed` as "watched to the end" should treat
  live views and `liveEnded` separately. Live views now report `completion_rate`
  NULL; it is not set from any other beacon.
- **Bitrates.** `avg_bitrate` and `max_bitrate` stay NULL until the player knows a
  bitrate (native HLS, MP4 and WHEP often never do). Rows written by earlier players
  hold **0 for an unknown bitrate**; the migration does not rewrite them, because a
  stored 0 cannot be told apart from a measured one. Exclude 0 as well as NULL when
  averaging bitrate across player versions.
- **Unload `viewEnd`.** It now carries the same fields as the ended `viewEnd`
  (counters, `rebufferRatio`, `qoeScore`, `qoeVersion`, `completionRate`).
- **Percent watched.** `completion_rate` is the player's own figure on the final
  `viewEnd`: on 1.22.0, the audited version, a percentage, null on live and otherwise
  unbounded (an unknown duration falls back to the last known duration and position, or sends 0,
  and a position past the duration exceeds 100); other versions are unaudited. For unit-safe queries use the canonical
  `completion_ratio` (0..1) instead (see
  [Canonical gauges](#canonical-gauges-and-upgrading-from-05)); the legacy column
  keeps the received wire value. For a figure from the view row at any point, divide position or play
  time by `media_duration`: `current_position / media_duration * 100` (where the
  viewer is) or `play_ms / 1000 / media_duration * 100` (how much was played, which
  exceeds 100 on rewatching). Both are NULL when no heartbeat reported a usable
  duration (live, or a view shorter than one heartbeat). Keep only views whose
  `is_live` is not true, NULL included (`where(fn ($q) => $q->whereNull('is_live')
  ->orWhere('is_live', false))`; a plain `whereNot` drops NULL), never divide by
  zero, and do not coalesce it to 0. Rows written before the migration have no `media_duration`.
- **Live latency** summaries exclude readings before the first frame and while
  behind the edge, and can be absent on a live view.
- **Idle views.** A view idle for 30 minutes ends with `abandoned`; later playback
  arrives under a new `viewId`, a new row. Nothing is sent for a view after its
  `viewEnd`. `browser` can be `Instagram`, `Facebook`, `Google App`, `LinkedIn` or
  `TikTok`.
- **Custom stores.** The `BeaconStore` contract and `BeaconPayload` keep their shape.
  The fields above moved from `$payload->custom` to the known fields
  (`$payload->get('reconnectCount')`); a driver that read them from `custom` must
  switch. Deduplication hashes are unchanged. A queued job serialized before the
  upgrade keeps its old classification; read promoted fields with
  `$payload->knownValue('reconnectCount')` to get the same value from such a job as
  from a fresh one, and decide whether an error ended its view with
  `$payload->isFatalError()`.

#### Player 1.23 and 1.24

Package 0.7.0 moves the default `player.player_version` to **1.24.0** (from 1.22.0).
There is no migration and no schema change, and 0.7.0 adds no known field: a host on
0.6.0 keeps its tables and ingest code. Verified against the published npm 1.24.0
packages (`@scarlett-player/embed`, `chapters`, `share`, `captions` and `core`) and the
CDN's `v1.24.0/embed.umd.cjs`, which is byte-identical to the npm build (see
[Compatibility](#compatibility)).

Upgrade order is the same as for 1.22: update the package, then move the player. Embed
mode follows `player.player_version`, so the embed page and component load
`v1.24.0/embed.js` and its addons as soon as the package deploys, unless the host's
published config or `SCARLETT_PLAYER_VERSION` pins another version. Module mode uses the
host's own npm dependencies: move every `@scarlett-player/*` package to 1.24.0 together,
and set `SCARLETT_PLAYER_VERSION=1.24.0` if you pin it. The embed `data-*` names the
builder writes are unchanged.

What changes on the wire, and what it means for readers:

- **Gauges can be null (1.23.0 and later).** `completionRate` is sent as null when the
  duration is unknown (earlier players sent 0), and `rebufferRatio` is null when its
  watch and rebuffer inputs are unusable (a watch time of 0 still sends 0). Both stay
  bounded to 0..100. In the canonical columns a null is a stamped unavailable
  measurement: `completion_ratio` is null and `completion_ratio_at` is set, so averages
  leave it out. The legacy `completion_rate` and `rebuffer_ratio` columns skip a null and
  keep the last value they received, which is why these gauges should be read from
  `completion_ratio` and `rebuffer_fraction` (see [Canonical gauges](#canonical-gauges-and-upgrading-from-05)).
- **Seeks coalesce (1.23.0 and later).** Player-requested seeks send at most one `seeking`
  beacon per second per view; element seeks are unchanged. `seek_count` still counts every seek request, so it stays exact,
  but there are fewer raw `seeking` rows than `seek_count`. A seek still held when the
  view ends can go out through the unload transport.
- **More views that never played (1.24.0).** Loading a different source after a view has
  ended starts a new view at once: a new `viewId`, `isLive` sent as null, and the same
  `video_id` unless the host called `setVideo()`. A source that fails before it plays
  reports `viewStart`, a fatal `error` and `viewEnd` (`exit_type` `error`) with no
  `playRequest` or `videoStart`. A view that never played has no `startup_ms` and a
  `play_ms` of 0, and there are more such rows for the same playback. Count plays with a
  filter such as `play_ms > 0` rather than counting rows.
- **Retried media errors (1.24.0).** hls.js `mux` errors are retried, and on a live
  source the player reconnects from them. Expect more warning-severity errors and more
  `reconnecting` and `recovered` beacons. The wire `errorCode` stays
  `MEDIA_DECODE_ERROR`, and `detail.type` is not sent. Decide whether an error ended its
  view with `PlaybackErrorReported::isFatal()`, as before.

Diagnostics snapshots (1.23) and the core teardown bound (1.24) are not on the wire, so
they change nothing in the stored data.

#### Why a view never played, and upgrading from 0.9

Package 0.10.0 ingests three things player 1.27.0 sends, and moves the default
`player.player_version` to **1.27.0** (from 1.26.0), so embed mode loads the CDN's `v1.27.0/`
bundle as soon as the package deploys; set `SCARLETT_PLAYER_VERSION=1.26.0` to stay on the old
bundle. A host that published `config/scarlett-player.php` keeps the old default inside its own
copy (`env('SCARLETT_PLAYER_VERSION', '1.26.0')`), so the package update alone leaves embed mode
on the 1.26.0 bundle: set `SCARLETT_PLAYER_VERSION=1.27.0` or edit that line, then rebuild the
config cache (`php artisan config:cache`). Ingest works with any player: the fields simply stay
empty until it sends them):

- `viewEnd.startState` is stored in `scarlett_views.start_state`, set once. It says how a
  view started: `played` (a first frame was shown), `awaitingTap` (the browser refused
  autoplay and the viewer never tapped), `failed` (the view ended in an error, or logged
  one, before any frame) and `never` (no frame and nothing explains it). Count never-played
  views with `start_state` instead of inferring them from a missing `startupTime`.
- A `playBlocked` beacon (`reason: 'autoplay'`, optional `errorName`, `readyState`) is a
  raw event like any other: stored in `scarlett_beacon_events` unless it is in
  `beacons.raw_events_except`, with `reason` and `errorName` as custom dimensions. It needs
  no column. The browser's own `pause` event follows the play request on a blocked play,
  so a `pause` beacon right after `playRequest` is not a viewer action: ignore it when
  counting pauses.
- `error.stalled` is stored in `scarlett_view_errors.stalled` beside `reconnect_exhausted`.
  It is true only on the terminal error of the player's stall ceiling (`stallTimeoutMs`),
  which always has `reconnect_exhausted` true too, so a stall is told apart from a
  reconnect window that ran out.

```bash
php artisan vendor:publish --tag=scarlett-migrations-startstate
php artisan migrate
php artisan queue:restart
```

Fresh installs publish only `scarlett-migrations`. Until the migration runs, ingest keeps
working and skips the two columns, and `scarlett:doctor` warns (`beacon start state
columns`). Both are known fields, not custom dimensions, so meanwhile they survive only in the
raw event log (`beacons.store_raw_events` on, event not in `beacons.raw_events_except`). Existing
rows are not rewritten. A job queued by 0.9.x still fills the new columns after the
upgrade, and a beacon redelivered across it keeps its event key.

#### Player 1.26

Package 0.9.1 moves the default `player.player_version` to **1.26.0** (from 1.25.0). It
changes no ingest behaviour: 1.26.0 adds one beacon key, `queuedForMs`, on an event
tracked before the analytics plugin initialised (the time it waited in the queue, ms).
It is not a known field, so it is stored as a custom dimension in the view's `custom` map
and in the raw log, and it is part of the deduplication hash as any custom key is. The
embed `data-*` names, the `Chapter`/`CaptionSource` shapes and the share snippet are
unchanged from 1.25. The player also stops reporting the `Media source not supported`
element error raised when a page tears the media element down, so an iOS view that left
mid-load should no longer carry that warning (not yet confirmed on a device). Set `SCARLETT_PLAYER_VERSION=1.25.0` to stay on
the old bundle.

#### Player 1.25

Package 0.8.0 moves the default `player.player_version` to **1.25.0** (from 1.24.0) and
adds one additive migration, the diagnostics upgrade (frame totals and `viewer_ref`, see
[Finding a viewer's views](#finding-a-viewers-views)). Verified against the published npm 1.25.0
packages (`@scarlett-player/embed`, `chapters`, `share`, `captions` and `core`) and the
CDN's `v1.25.0/` files (`embed.js`, `embed.umd.cjs`, both addons and `hls.1.25.0.js`),
which are byte-identical to the npm build. The embed `data-*` names, the
`Chapter`/`CaptionSource` shapes and the share snippet are unchanged from 1.24.

What changes on the wire, and what it means for readers:

- **`sentAt` on every beacon.** The built-in transport appends the time it sent the body
  (epoch ms), stamped per attempt. 0.8.0 knows the field: it is kept in the raw event log
  but is not a custom dimension, so it no longer lands in the view's `custom` map, and it
  is left out of the deduplication hash, so two deliveries of one beacon with different
  dispatch times still store once. Comparing it with `received_at` in the raw log tells
  you whether a viewer's clock was wrong. A `sentAt` that is not a number (a host's own
  dimension) stays a custom dimension and hashes as before. A custom transport sends none.
- **Frame totals.** Heartbeats and both viewEnds carry `decodedFramesTotal` and
  `droppedFramesTotal`, the view's running totals beside the per-interval
  `decodedFrames`/`droppedFrames`. 0.8.0 stores them in the monotonic view columns
  `decoded_frames_total` and `dropped_frames_total` (the larger value wins), not in
  `custom`; their deduplication hash is the one 0.7.0 computed when it kept them as custom
  dimensions. A high dropped share with no rebuffering points to the device's decoder
  rather than the network:

  ```sql
  SELECT view_id, viewer_ref, dropped_frames_total, decoded_frames_total
  FROM scarlett_views
  WHERE decoded_frames_total > 0
    AND dropped_frames_total > decoded_frames_total * 0.05
    AND COALESCE(rebuffer_count, 0) = 0;
  ```
- **Live seek window.** A `seeking` beacon on a live view carries `seekableStart` and
  `seekableEnd` (seconds), kept as custom dimensions and in the raw log.
- **Startup and rebuffers read higher, mostly on iOS Safari.** `videoStart` now waits
  for a frame to be shown, and a picture that freezes without the browser reporting
  buffering counts as a rebuffer, so `startup_ms`, `rebuffer_count` and `rebuffer_ms`
  rise against 1.24 for the same playback. Compare like with like across the upgrade.
- **Load timeouts reconnect.** A load that hits `loadTimeoutMs` hands off to
  auto-reconnect, even before the stream is known to be live, so expect more
  `reconnecting` and `recovered` beacons and errors with `timedOut` set.

Batching stays unsupported: the batch envelope's `sentAt` changes nothing here.

Upgrade order for an existing host: update the package, publish only the diagnostics
upgrade, migrate, restart queue workers, then move the player. Until the migration runs,
ingest skips the new columns (the raw log keeps the values) and the
`beacon diagnostic columns` doctor check warns.

```bash
php artisan vendor:publish --tag=scarlett-migrations-diagnostics
php artisan migrate
php artisan queue:restart
```

Columns, all nullable on `scarlett_views`: `decoded_frames_total` and
`dropped_frames_total` (unsigned big integer), `viewer_ref` (string, 191) with the index
`scarlett_views_viewer_ref_index`. Existing rows are not rewritten.

#### Canonical gauges and upgrading from 0.5

The viewEnd gauges `completionRate` and `rebufferRatio` reached the legacy columns
`completion_rate` and `rebuffer_ratio` exactly as sent. Scarlett 1.22.0, the audited
version, sends **percentages**: completion is null on live, otherwise unbounded (an
unknown duration falls back to the last known duration and position, or sends 0; a
position past the duration exceeds 100), and rebuffer exceeds 100 when rebuffering outlasts watch time (0
with no watch time). Older versions are not audited and must not be assumed to match.
Stored alongside values of unknown provenance, an average over either column is
meaningless: 0.5 can be 0.5% or 50%, and a value's magnitude never proves its units.
0.6.0 therefore adds canonical **ratio** columns and never changes the legacy ones:

| Column | Meaning |
|---|---|
| `completion_ratio`, `completion_ratio_at` | The completion as a 0..1 ratio, and the timestamp of the measurement that wrote it |
| `rebuffer_fraction`, `rebuffer_fraction_at` | The rebuffer share of watch time as a 0..1 fraction, stamped the same way |

Each gauge is normalized after the host pipeline, from the beacon's own units:

- A beacon may declare its units with `gaugeScale` (`percent` or `ratio`), kept as a
  custom dimension. A recognized marker wins; a present but unrecognized marker,
  including `gaugeScale: null`, is never second-guessed from the value or the registry.
- Without a marker, only the source-audited producer registry decides. Initially
  `scarlett-player` **1.22.0** is proven percent from an audit of its analytics source
  (it sends no marker); other producers and versions stay unknown until audited.
  Scarlett Player 1.23.0 and later send `gaugeScale: 'percent'` on viewEnd (finite percentages
  bounded to 0..100, null for unavailable measurements), so it is decided by its marker
  and needs no registry entry; 1.22.0 does neither, so its out-of-range values clamp
  here and its unknown-duration 0 is stored as 0.
  The view row's set-once `player_version` is not evidence for a later beacon.
- Unknown or ambiguous units write **null with the measurement's stamp**: a processed
  unavailable measurement, never a fabricated zero and never a stale average. An older
  beacon cannot refill it. Live rows keep `completion_ratio` null regardless of
  arrival order; `rebuffer_fraction` is unaffected by the live rule.
- Finite inputs clamp to 0..1 with the out-of-range condition recorded; percent
  divides by 100 even below one. Legacy columns keep the received values unchanged,
  and omitting a gauge still leaves both columns alone.

Until the migration runs, ingest continues and skips the canonical columns (the raw
log keeps everything); the `beacon gauge columns` doctor check warns. Upgrade order:
publish, migrate, restart workers, review the dry-run backfill, then point readers at
the new columns:

```bash
php artisan vendor:publish --tag=scarlett-migrations-gauges
php artisan migrate
php artisan queue:restart
php artisan scarlett:doctor
php artisan scarlett:views:backfill-gauges          # dry run, writes nothing
php artisan scarlett:views:backfill-gauges --apply  # after reviewing the report
```

The backfill command fills the canonical columns for historical rows, preserving the
legacy ones, in bounded keyset batches. It is a **dry run unless `--apply`** is
passed. For each measurement it seeks that gauge's own retained raw evidence (the
post-pipeline payload matching the legacy stamp and value) and decides the scale only
from the evidence's marker and producer identity, the inputs ingest reads: proven
percent and proven ratio are normalized, tied conflicting evidence stays ambiguous,
and missing raw retention leaves the value unavailable. The raw log keeps an explicit
`gaugeScale: null` (from 0.6.0 on), so it stays an invalid marker as at ingest; raw
logs written by earlier versions dropped it, and Scarlett 1.22.0 never sends one. The
raw log also lays the server context over the browser's keys, while ingest reads the
marker and producer only from the browser's. The view's server map is merged across
beacons, so ownership of `gaugeScale`, `playerName` and `playerVersion` is decided per
event from `server_stamps`: evidence from the event that last wrote one of them is
ambiguous, evidence newer than every such writer is the browser's, and evidence older
than a writer is left unprocessed (no stamp, reported as server ownership unknown) so a
later rerun can still recover it. Ambiguous or missing-evidence measurements with a
trustworthy legacy stamp get a canonical null plus that stamp once, so a rerun resumes
without dividing twice; rows whose legacy stamp is missing are reported and left
untouched. Writes are compare-and-swap against the observed legacy value/stamp and the
canonical stamp, so live ingest wins a race and a canonical stamp (from ingest or an
earlier run) is never overwritten. The report summarizes proven percent, proven ratio,
clamped, invalid marker, ambiguous, missing raw evidence, server ownership unknown,
live, already processed, changed concurrently, insufficient provenance and unmeasured
rows; it prints no payload data. Historical rows without raw retention, and producers outside the
registry, remain unavailable by design.

**Reader transition.** Dashboards and queries must move their averages and filters to
the canonical columns; adding the columns does not repair queries that still read the
legacy ones. Average `completion_ratio` / `rebuffer_fraction` where the stamp is not
null (a null value with a stamp is a processed unavailable measurement: count it as
excluded, not zero), keep live views out of completion averages as before, and keep
reading the legacy columns only for the raw wire values. A canonical null without a
stamp means the gauge was never measured (or its scale could not be proven and the
backfill has not run yet).

### Player privacy options

`player.analytics_anonymous` (`SCARLETT_ANALYTICS_ANONYMOUS`) and
`player.analytics_respect_do_not_track` (`SCARLETT_ANALYTICS_RESPECT_DO_NOT_TRACK`)
default to false. Boolean values and environment strings `1`/`on`/`yes` or
`0`/`off`/`no` are accepted; invalid values fail configuration validation. They apply in
module mode and the Full embed build from player 1.20.0, including the package's embed page.
On the Video and Audio embed builds they come through the analytics addon, so they need a
plain `major.minor.patch` pin of at least 1.28.0. Enabling either flag on an older pin, or on
a Video or Audio build with a pin below 1.28.0 or a pin that is not a plain version, raises an
exception. They do not turn analytics on by themselves.
Override them per player:

```php
ScarlettPlayer::for($video)->withAnalytics()->analyticsPrivacy(
    anonymous: true,
    respectDoNotTrack: true,
);
```

```blade
<x-scarlett-player :media="$video" analytics anonymous respect-do-not-track />
<x-scarlett-player :media="$video" mode="embed" analytics anonymous respect-do-not-track />
```

Use bound booleans (`:anonymous="false"`) for false overrides. Embed mode emits
`data-analytics-anonymous` and `data-analytics-respect-dnt`. Requesting privacy on
a pin that cannot carry it fails rather than silently ignoring it.
Anonymous mode makes ephemeral per-view browser IDs without browser storage;
it does not disable server IP recording or a host's server context resolver.
DNT/GPC suppression happens in the player before transmission.

Function options belong in JavaScript, not serialized Blade JSON. Module mode
continues forwarding page options including `beforeSend` and `playerInitTime`:

```js
window.scarlettPlayerOptions = {
  analytics: {
    anonymous: true,
    respectDoNotTrack: true,
    beforeSend: (payload) => payload, // return null to discard
    playerInitTime: Date.now(),
  },
};
```

Set these synchronously in the importing entry module, before any await.
The HTML embed has no `beforeSend` attribute. For direct JavaScript embed
creation use the player's `ScarlettPlayer.create({ analytics: { beforeSend } })`
API. Keep `batch` off with this package's endpoint.

### Reading the raw log

Order a view's events by `occurred_at, seq, id`, never by `id` alone. The id records
insertion by the queue worker, not playback order; keepalive requests can arrive in the
opposite order, even when the player's timestamps share a millisecond.

```sql
SELECT * FROM scarlett_beacon_events
WHERE view_id = ? ORDER BY occurred_at, seq, id;
```

`seq` is the player's per-view `beaconSeq` (1.19.3+), starting at 1 on each `viewStart`.
Sampling does not consume numbers. A gap means a beacon never reached the stored log
(for example, lost in transport or dropped by a pipeline), or an event was excluded by
`beacons.raw_events_except`. With `['heartbeat']` excluded, gaps at heartbeat positions
are expected and do not mean the view totals are missing those heartbeats. On player
1.28.2 and later, expect `beaconSeq` gaps and late arrivals from the transport's loss
rules as well: a 429, 5xx or network error drops the beacon without a retry, backoff
delays what follows, and an unbatched unload discards queued and earlier not-yet-dispatched
beacons (see the Beacons section).

Rows from players before 1.19.3 have `seq` NULL and order by time only; `id` is just a
deterministic tie-breaker and cannot recover their true order within one millisecond.
For a finite numeric `beaconSeq`, storage rounds to the nearest integer, with halves
away from zero, then clamps negative results to zero. The supported SQL range is
**0 through 2147483647**, portable across SQLite, MySQL and PostgreSQL. A rounded
value above 2147483647 omits `seq` from the SQL insert instead of binding an oversized
integer or clamping to the maximum. For example, 2147483647.4 stores 2147483647,
while 2147483647.5 leaves SQL `seq` NULL. The original finite `beaconSeq` stays in
the raw payload and aggregation continues unchanged.

An absent, null, wrong-typed or out-of-range value leaves `seq` NULL on the package
schema. Thus NULL does not necessarily mean an old player: it can also mean an unusable
order key, which cannot break timestamp ties. Non-finite numbers likewise must not be
bound to SQL `seq`; this does not add support for non-finite JSON values or change the
existing JSON encoding limitation. `seekSource` stays in the raw `payload` on `seeking`,
not in a new view column. Neither field changes the view-row aggregation rules above.

### Playlists

From player 1.19 every playlist track is its own view: a track change (and `setVideo()`
with another id, or a replay after `ended`) closes the current view with `exitType`
`abandoned` and starts a new `viewId`, so each track gets its own `scarlett_views` row.
From 1.19.1 a track's beacons carry that track's own `videoId` (or the plugin's configured
one), never the playlist's internal item id, so for a view to link to your model each
track's `videoId` must be a media id your `ResolvesMedia` maps. The package does not emit
the embed's `data-playlist` attribute.

### Server-side context

Everything in a beacon comes from the browser, and anything the package does not know
lands in `custom`, so a browser can send a custom dimension called `user_id` with any
value. `custom` is what the browser sent; never trust it for who the viewer is. For the
fields only your server knows (the signed-in user, the tenant), name a resolver in
`beacons.context`:

```php
use Hei\ScarlettPlayer\Contracts\ResolvesBeaconContext;
use Hei\ScarlettPlayer\Data\BeaconPayload;
use Illuminate\Http\Request;

final class BeaconContext implements ResolvesBeaconContext
{
    public function resolve(Request $request, BeaconPayload $payload): array
    {
        return ['user_id' => $request->user('web')?->getAuthIdentifier()];
    }
}
```

```php
// config/scarlett-player.php
'beacons' => [
    'context' => App\Analytics\BeaconContext::class,
],
```

Three rules:

- **It runs at request time**, in the beacon route, after validation and before the
  beacon is queued, because the queued job has no request. It runs for every beacon,
  heartbeats included, so keep it cheap. The route has no `auth` middleware (guests
  beacon too), so it must not throw for a guest. It is not wrapped: an exception is
  reported by your handler, the beacon is answered `500` and lost, and so is every
  beacon while it keeps throwing. `scarlett:beacon:test` posts through the route and
  runs it.
- **Every key it returns is server-owned on that beacon.** The key is removed from the
  browser's custom dimensions, whatever the browser sent, and the value is stored under
  `scarlett_views.server`. A name the player also uses (`duration`) is allowed, but it
  lands only in `server` and the raw log, never in that name's own column. The six
  identity keys (`event`, `timestamp`, `viewId`, `sessionId`, `viewerId`, `videoId`) are
  refused with `InvalidBeaconContextException`.
- **Null strips.** A key returned as `null` stores nothing but still removes the
  browser's copy, so `['user_id' => $request->user()?->id]` means a guest's view has no
  `user_id` from anywhere. A value stored by an earlier beacon of the view is never
  deleted by a later null.

`scarlett_views.server` is a JSON map beside `custom`, merged the same way: key by key,
each key keeping the value from the newest beacon that sent it (`server_stamps`). Query it
with Laravel's JSON paths; bind the value with the type your resolver returned:

```php
DB::table('scarlett_views')->where('server->tenant_id', 7)->get();
```

The raw log, `BeaconReceived`, `ViewStarted` and the fake's ledger see the server value
under its name, after the browser's keys. The raw log's `event_key` hashes only what the
browser sent, so the server context never makes two deliveries of one beacon look like
two beacons. For an indexed column (a `tenant_id` you filter on), add it in your own
migration and fill it from `ViewStarted`.

A `ProcessesBeacon` step can add server context too, with `$payload->withServer()`, for
anything that does not need the request.

**Migrated with 0.1?** Add two nullable json columns, `server` and `server_stamps`, to
`scarlett_views` before setting `beacons.context` (the `beacon context` doctor check fails
until you do; without a resolver nothing touches them).

#### Recipe: tenant from the request

No middleware needed: the host, or a header your edge sets, is on every request.

```php
public function resolve(Request $request, BeaconPayload $payload): array
{
    return ['tenant_id' => Tenant::idForHost($request->getHost())];
}
```

#### Recipe: the signed-in user, from the session

The beacon route runs in the `api` group, which has no session. Append the cookie and
session middleware to the beacon group, then read the `web` guard:

```php
'routes' => [
    'middleware' => [
        'beacons' => [
            'api',
            'throttle:scarlett-beacons',
            \Illuminate\Cookie\Middleware\EncryptCookies::class,
            \Illuminate\Session\Middleware\StartSession::class,
        ],
    ],
],
```

```php
return ['user_id' => $request->user('web')?->getAuthIdentifier()];
```

Never add `auth` (guests beacon too, and a `401` loses the view) or the CSRF middleware
(the unload `sendBeacon` cannot send a token).

**Same origin only.** The plugin sends every beacon except the unload `viewEnd` with
`fetch`, and sets no `credentials` option, so the browser attaches cookies only when the
ingest is on the page's own origin. With the page and the ingest on one origin, every
beacon carries the session. With the ingest on another origin (another subdomain
included, whatever the cookie's domain), in-session beacons arrive as guests; only the
unload `sendBeacon`, which always sends credentials, carries the session cookie, so a
view gets its `user_id` from that one beacon, or never when it is lost. For an ingest on
another origin, use the token recipe below.

#### Recipe: Sanctum SPA

```php
'beacons' => [
    'api',
    \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
    'throttle:scarlett-beacons',
],
```

```php
return ['user_id' => $request->user('sanctum')?->getAuthIdentifier()];
```

The session rides the cookie, so this too is same origin only, for the reason above.
`EnsureFrontendRequestsAreStateful` adds Laravel's CSRF check to every request from a
stateful domain, and neither beacon transport sends a token, so beacons from your SPA are
answered `419` (Laravel 13 lets a same-origin request through on `Sec-Fetch-Site`; a
cross-origin ingest, and Laravel 12, do not). Exempt the beacon path, in
`bootstrap/app.php`:

```php
->withMiddleware(function (Middleware $middleware): void {
    $middleware->validateCsrfTokens(except: ['api/scarlett/beacons']);
})
```

#### Recipe: a token, for an ingest on another origin

Keep the default beacon middleware and read the `sanctum` guard, which accepts a Bearer
token with no session or stateful middleware:

```php
return ['user_id' => $request->user('sanctum')?->getAuthIdentifier()];
```

Give the page a token and pass it through the plugin's `headers` option (merged over
`Content-Type` and `X-API-Key` on every fetch beacon), and add `Authorization` to
`allowed_headers` in `config/cors.php`:

```js
window.scarlettPlayerOptions = {
  analytics: { headers: { Authorization: `Bearer ${token}` } },
};
```

The token is readable by any script on the page, so issue one that is short-lived and
limited to this purpose (`$user->createToken('beacons', ['beacons'], now()->addHours(2))`).
The unload `viewEnd` goes out through `sendBeacon`, which carries no headers, so it is
always a guest; a guest beacon's `null` never deletes the `user_id` the view already has.

#### Finding a viewer's views

Support hears "my stream broke last night", not a view id. Tag every view with your own
id for the viewer in the server context (the recipes above), and 0.8.0 copies it into
the indexed `scarlett_views.viewer_ref` column:

```php
// config/scarlett-player.php
'beacons' => [
    'context' => App\Analytics\ScarlettBeaconContext::class,
    // The context key copied into viewer_ref; null turns it off.
    'viewer_ref_key' => env('SCARLETT_BEACON_VIEWER_REF_KEY', 'user_id'),
],
```

A published config from before 0.8.0 has no `viewer_ref_key` (Laravel merges the
`beacons` array one level deep), and a missing key means the default `user_id`; set it
to `null` explicitly to turn it off.

`viewer_ref` is set once per view, from the first beacon whose server context carries a
non-empty string or an integer under that key (trimmed, cut to 191 characters). A guest
beacon leaves it alone, so a view that starts signed out picks it up from the first
signed-in beacon. A browser custom dimension of the same name is never used. Return your
own id, never a token or an email you would not want in an analytics table. It needs the
diagnostics upgrade (`--tag=scarlett-migrations-diagnostics`); without it the value stays
in the `server` column only.

Then look a customer up:

```bash
php artisan scarlett:views:inspect --ref=4182 --since=24h
php artisan scarlett:views:inspect 1791915129315-900kizszm   # one view by id
php artisan scarlett:views:inspect --viewer=<viewerId> --video=<videoId> --json
```

Each matching view (newest first, `--limit`, default 5) prints its fields (player, device,
startup, rebuffers, reconnects, dropped frames, gauges, the server and custom maps), its
errors (severity, category, code, HTTP status, source host, message) and its raw beacon
timeline (`--events`, the newest 100 by default). For player 1.25 and later the timeline
shows each beacon's stored time minus its `sentAt`, with the median per view: network time
plus how far the viewer's clock is off. A non-null `clock_offset_ms` on the raw event means
0.9.0 corrected that beacon; `clock_source` describes only the beacon that created the view.
With the correction off or the offset rejected, the stamps are unshifted. A beacon without a controller receipt time (queued by 0.8.0, or stored
before 0.9.0) includes the beacons queue wait as well, because its `received_at` is the time
the queued job ran. The timeline needs `beacons.store_raw_events`; the
command names any events `beacons.raw_events_except` leaves out (leaving out `heartbeat`
removes most of a view's timeline). `--since` takes `30m`, `24h`, `7d` or a date and
filters on when the view was last updated. Read only, and for the Eloquent store only.

### Your own store

`beacons.store` takes `eloquent`, `null` (accept and discard), or the class name of your
own `Hei\ScarlettPlayer\Contracts\BeaconStore`:

```php
interface BeaconStore
{
    public function record(BeaconPayload $payload): void;
}
```

A driver inherits the route, the key, the validation and `BeaconPayload`, and must honour
the same contract: idempotent, order-independent, merged per field with these classes,
and transitions (not receipts) for the events. `Contracts\BeaconStore` spells it out.

### Privacy and retention

The player's `viewerId` is a persistent anonymous id when you do not supply one:
persistent, therefore not automatically anonymous.

- `beacons.store_ip` (default `false`): no address is stored, and the migration creates no
  `ip_address` column. Turn it on **before** migrating; turned on later, addresses are
  skipped and `scarlett:doctor` fails the `beacon ip column` check.
- `beacons.anonymize_ip` (default `true`): the address is truncated (IPv4 last octet, IPv6
  last 64 bits) before the job is queued, so a full address never reaches the queue.
- `beacons.pipeline`: classes implementing `Contracts\ProcessesBeacon`, run in order
  before storage. A step can redact (`$payload->withCustom()`, `->withIp()`), replace the
  server context (`->withServer()`, see Server-side context) or return `null` to drop the
  beacon. What a step returns is what the raw log, the store and
  `BeaconReceived` see.

```php
final class DropEmail implements ProcessesBeacon
{
    public function handle(BeaconPayload $payload, Closure $next): ?BeaconPayload
    {
        return $next($payload->withCustom(Arr::except($payload->custom, ['email'])));
    }
}
```

- `beacons.raw_events_except` (default `[]`): event names never written to
  `scarlett_beacon_events`. `['heartbeat']` cuts the raw log to about a tenth and loses
  only the per-heartbeat trail: every beacon still merges into its `scarlett_views` row,
  and an excluded `error` still reaches `scarlett_view_errors`.
- `beacons.retention`: days per table, `['events' => 90, 'views' => 365]`; `null` keeps
  a table forever. `scarlett:views:prune` applies it and runs daily from your scheduler
  while `beacons.schedule_prune` is on. `scarlett_view_errors` follows `retention.views`.
  The daily run needs Laravel's scheduler running (`php artisan schedule:run` from cron
  every minute, or `schedule:work`); with `schedule_prune` off, run the command yourself.

### Events

| Event | Fires |
|---|---|
| `BeaconReceived` | once per delivery, after the pipeline, with the payload the steps let through; a dropped beacon fires nothing. Not deduplicated: a redelivered job fires it again |
| `ViewStarted` | once, when a view is first stored (by whichever beacon arrives first) |
| `ViewEnded` | once, when a view first gains an end |
| `PlaybackErrorReported` | once per error beacon actually stored, warnings and reconnecting errors included. Use `$event->isFatal()` (severity fatal, not reconnecting) to decide playback failed, never the payload's `fatal`; `$event->isReconnecting()` marks a player 1.22 reconnect |

The last three come from `EloquentBeaconStore`; a host store fires its own.

### Commands

```bash
php artisan scarlett:beacon:test [--url=https://app.example.com/api/scarlett/beacons]
php artisan scarlett:views:prune [--days=30]      # --days overrides retention.events
php artisan scarlett:views:inspect [view] [--ref=] [--viewer=] [--video=] [--since=] [--limit=5] [--events=100] [--json]
```

`scarlett:views:inspect` prints a viewer's views with their errors and beacon timeline,
for support (see [Finding a viewer's views](#finding-a-viewers-views)).

`scarlett:beacon:test` posts a synthetic view (`viewStart`, `heartbeat`, `reconnecting`,
`recovered`, `viewEnd`, in the player 1.25 shape with null bitrates, `sentAt` on every beacon, frame totals and `gaugeScale: 'percent'` on both viewEnds) through the header
path (a VOD view ending `abandoned`) and again through the query-string path (a live
view ending `liveEnded`), and fails unless every one is answered `204`. The beacons are real (queued and stored under a view id starting
`scarlett-beacon-test-`). It proves the route, the key and the body; it does not prove
browser CORS.

`scarlett:doctor` adds, for beacons: the key, the store binding, the route, the CORS
recipe, the beacon queue (warns when it shares a queue with clips), the IP column,
server-side context, the raw-log `seq` column, the signals, player 1.22
(`beacon reconnect columns`), canonical gauges (`beacon gauge columns`) and diagnostics
(`beacon diagnostic columns`), clock (`beacon clock columns`) and start state
(`beacon start state columns`) upgrade columns, and any upgrade migration copy, in any
registered migration path, that sorts before the create migrations it needs
(`beacon upgrade migration order`, see [Upgrade migrations](#upgrade-migrations)).

### Testing against beacons

`ScarlettPlayer::fake()` swaps in a `Testing\FakeBeaconStore` that also fills the fake's
beacon ledger, so beacons posted through the route (with a `sync` queue) can be asserted:

```php
$fake = ScarlettPlayer::fake();

$this->postJson('/api/scarlett/beacons?api_key='.config('scarlett-player.beacons.key'), $body)
    ->assertNoContent();

$fake->assertBeaconRecorded(fn (array $beacon) => $beacon['event'] === 'viewEnd');
```

Bind `FakeBeaconStore` yourself for `assertRecorded()`, `assertRecordedCount()` and
`assertNothingRecorded()` on `BeaconPayload` objects. The player's wire fixtures for
1.19.1 are under `tests/Fixtures/wire/1.19.1/`, captured from the real transports by the
player repo's harness: every beacon event per transport, the three `viewEnd` variants, a
live session and a clip create and retry. They stay as the captured replay for players
still on 1.19.x. Additive 1.19.3 request envelopes under `tests/Fixtures/wire/1.19.3/`
cover `viewStart` with `beaconSeq` and both `seeking` sources, and
`tests/Fixtures/wire/1.22.0-derived/` covers the 1.22.0 additions (reconnect outage,
reconnecting-marked error, `liveEnded`, full unload `viewEnd`). Both are **derived
(recapture owed)** from the player source, not captured transports.

## Clips

A clip is a free, publicly watchable video, even when its source is paid. So a clip is
always a separately rendered, separately stored asset with its own URL, and
`clips.max_duration` is a rights control: it decides how much of a paid event a viewer
may republish, and it is checked on the rendered file as well as the request.

Add the relation to your media model with the `HasScarlettClips` trait (see Media
contract). Migrations are publish-only:

```bash
php artisan vendor:publish --tag=scarlett-migrations
php artisan migrate
```

The `scarlett_clips` migration stores `clippable_id` as a string, so integer, uuid and
ulid media keys all fit. `user_id` is an integer: if your users use uuid or ulid keys,
edit that column after publishing.

### Endpoints

| Method | Route name | Path | What it does |
|---|---|---|---|
| `POST` | `scarlett.clips.store` | `{prefix}/clips` | Validates, stores the clip as `pending`, queues the render, answers `202` |
| `GET` | `scarlett.clips.show` | `{prefix}/clips/{uuid}` | Status, with `playbackUrl` or `previewUrl` when the viewer may have one |
| `GET` | `scarlett.clips.play` | `{prefix}/clips/{uuid}/play` | Redirects to the asset once the clip is `ready` and `public`, else 404 |
| `GET` | `scarlett.clips.preview` | `{prefix}/clips/{uuid}/preview` | Temporary signed; re-checks the `preview` ability, then redirects |

Point the clips plugin's `endpoint.url` at `route('scarlett.clips.store')`. The plugin
posts its `ClipRange` verbatim (camelCase) and gives up after 15 seconds, so the create
endpoint never renders inline. A retry with the same `clientRequestId` returns the first
clip, and queues its render again only if that dispatch never happened. Both the first
request and a retry answer:

```json
{
  "uuid": "9b2c...", "status": "pending", "visibility": "pending_review",
  "mediaId": "abc123", "title": "The knockout",
  "startTime": 120.5, "endTime": 150.5, "duration": 30,
  "failureReason": null,
  "statusUrl": "https://app.test/api/scarlett/clips/9b2c...",
  "playbackUrl": null, "previewUrl": null
}
```

Validation messages are written for viewers, because the plugin shows the `message` of a
422 in its overlay: "Clips can be at most 60 seconds.", "Clips from live streams aren't
available yet.". The bounds come from `clips.min_duration` and `clips.max_duration`, and
the duration is re-derived from `endTime - startTime`; the client's `duration` is
ignored. Live clips are refused in v1: `isLive` must be `false`, every live field
(`seekableStart`, `seekableEnd`, `startDate`, `endDate`) must be null, and the resolved
media must not be live. An unknown `mediaId` is a 404.

Every clip route answers JSON, including auth and validation failures, even though the
plugin sends no `Accept` header.

### Authentication recipes

`routes.middleware.clips` guards **creating** a clip. The status, play and preview routes
run the same list **without its `auth` / `auth:<guard>` entries and the
`throttle:scarlett-clips` entry**, and authorize themselves: status through
`ClipPolicy::view` (guests only when `clips.allow_guests` is on, and then only for clips
that are ready and public; the viewer is resolved through the guards your `auth:` entry
names), play publicly once the clip is
ready and public, and preview through its signature plus `ClipPolicy::preview`. Keep
this in mind when you read the configured list: it is not what the read routes enforce.

**Default: same-origin Blade or Inertia app.** Nothing to change:

```php
'clips' => ['web', 'auth', 'throttle:scarlett-clips'],
```

The `web` group starts the session and checks CSRF. The plugin's default
`credentials: 'same-origin'` sends the session cookie, and the initialiser's `headers()`
reads `X-CSRF-TOKEN` from the page's `csrf-token` meta tag on every request. No session
is a JSON 401; a missing or wrong token is a 419.

**Sanctum SPA (another origin, cookie auth):**

```php
'clips' => [
    'api',
    \Laravel\Sanctum\Http\Middleware\EnsureFrontendRequestsAreStateful::class,
    'auth:sanctum',
    'throttle:scarlett-clips',
],
```

Add the SPA's host to `sanctum.stateful` and set `supports_credentials` in
`config/cors.php`. `EnsureFrontendRequestsAreStateful` turns on CSRF protection, and a page
on another origin has no `csrf-token` meta tag, so the SPA does the Sanctum handshake
instead: request `GET /sanctum/csrf-cookie` once (with credentials), then send the
`XSRF-TOKEN` cookie's value back as the `X-XSRF-TOKEN` header on every clip request.
Without that header the create request is a 419. Sending cookies and a CSRF header from
the browser does nothing unless the server side is configured this way.

Pass the plugin options through the initialiser by setting `window.scarlettPlayerOptions`
in your entry point; the Blade component's players pick them up. Set it **synchronously,
before any `await`**: a top-level `await` pauses your entry module, and the players can
start during the pause without the options. Do the handshake inside the headers function
instead, which the plugin resolves on every request:

```js
function xsrfToken() {
  const match = document.cookie.match(/(?:^|;\s*)XSRF-TOKEN=([^;]*)/);
  return match ? decodeURIComponent(match[1]) : '';
}

// Started now, awaited per request: never awaited at the top level.
const csrfReady = fetch('https://app.example.com/sanctum/csrf-cookie', { credentials: 'include' });

window.scarlettPlayerOptions = {
  clips: {
    endpoint: {
      credentials: 'include',
      headers: async () => {
        await csrfReady;
        return { 'X-XSRF-TOKEN': xsrfToken() };
      },
    },
  },
};
```

If the SPA page also renders a `csrf-token` meta tag, Laravel reads that stale
`X-CSRF-TOKEN` before your `X-XSRF-TOKEN` and answers 419; return
`'X-CSRF-TOKEN': null` from the headers function to drop it (see
[JS initialiser (module mode)](#js-initialiser-module-mode)).

**Sanctum token:**

```php
'clips' => ['api', 'auth:sanctum'],
```

and send the token through the same options; no CSRF is involved:

```js
window.scarlettPlayerOptions = {
  clips: { endpoint: { headers: () => ({ Authorization: `Bearer ${token}` }) } },
};
```

The status route authenticates the same token through the `sanctum` guard.

All three are tested in `tests/Feature/Clips/MiddlewareRecipesTest.php`.

### Policy: protected media fails closed

The package registers `Hei\ScarlettPlayer\Policies\ClipPolicy` for the `Clip` model
unless you register your own. Its `create` lets signed-in viewers clip unprotected media
only, and denies every protected source (`MediaSource::$isProtected`). Nobody moderates
by default.

Turning paid media into public files must be your explicit decision, and writing a
`create()` is that decision. Extend the default and override what you need:

```php
use Hei\ScarlettPlayer\Data\MediaSource;
use Hei\ScarlettPlayer\Models\Clip;
use Hei\ScarlettPlayer\Policies\ClipPolicy;
use Illuminate\Contracts\Auth\Authenticatable;

class AppClipPolicy extends ClipPolicy
{
    public function create(?Authenticatable $user, MediaSource $media): bool
    {
        return $user !== null && (! $media->isProtected || $user->can('clip-paid-events'));
    }

    public function moderate(?Authenticatable $user, ?Clip $clip = null): bool
    {
        return $user?->is_moderator === true;
    }
}

// In a service provider's boot():
Gate::policy(Clip::class, AppClipPolicy::class);
```

A registered policy that inherits the default `create()` still denies protected media.
`ClipPolicy::hostPolicyPublished($gate)` answers whether you have written one, and the
player config builder's `withClips()` asks the same question.

The abilities are `create` (with the `MediaSource`), `view`, `preview` and `moderate`.

### Visibility, moderation and delivery

New clips start at `clips.visibility` (`pending_review`). Moderate on the model:

```php
$clip->approve($moderator);   // visibility public, fires ClipApproved
$clip->reject($moderator);    // visibility hidden, fires ClipRejected
```

There is no admin UI. Both are conditional on the clip's current state in the database,
so a moderator acting on a stale model never undoes a render or a rejection: approving a
clip that was rejected or failed meanwhile throws `ClipStateException`. Rejecting a clip
that has not rendered yet stops its render; one rejected mid-render has its file deleted
by the job. `scarlett:clips:reconcile` deletes a rejected clip's asset after
`clips.delete_rejected_after` days (null keeps it), after which the clip can no longer be
approved.

Assets are written **private**, always, at `{clips.path}/{uuid}.mp4` on `clips.disk`.
`Clips\ClipUrlIssuer` is the only class that produces a clip URL:

- `ready` + `public`: a playback URL. With `clips.public_delivery = signed-redirect`
  (default) it is the `/play` route, which answers a 302 to a temporary object URL valid
  for `clips.play_ttl` seconds, so the object stays private and you can front `/play` with
  a CDN. With `disk-public`, `approve()` makes the object public (or, for a clip approved
  before it rendered, the render does) and the URL is the object URL; `reject()` makes it
  private again. A CDN in front of a `disk-public` bucket may keep serving its cached copy
  after a reject until that copy expires; use `signed-redirect` if a reject must take
  effect at once. Moderation and the object's visibility change together under a per-clip
  cache lock (`clips.lock_wait` seconds of waiting), so use a cache store with locks
  (redis, database, file); a moderation that cannot get the lock throws
  `LockTimeoutException` and can be retried. A visibility write the disk refuses throws
  `ClipStorageException`, including a `false` from a disk configured `throw => false`:
  `reject()` then leaves the row untouched, and `scarlett:clips:reconcile` reports the
  clip and exits with a failure code until a retry lands (a disk that throws counts the same;
  a clip locked by a moderation in flight does not). A clip approved before it rendered still
  announces `ClipReady` when its public write is refused (the object stays private), but not
  when a reject landed mid-render and the write hiding the object is refused.
- `ready` and not public: no playback URL. The status response carries a `previewUrl`
  (a temporary signed route, valid for `clips.preview_ttl` seconds) for viewers who pass
  `preview`: the submitter while the clip waits for review, or a moderator.
- anything else: nothing.

Signed-redirect delivery and previews need a disk that issues temporary URLs (S3 and
compatible disks do); `scarlett:doctor` checks it.

### Rendering

Renders run on the queue in `Jobs\RenderClip`, which carries only the clip id. The
`local-ffmpeg` generator ships, so one box with `ffmpeg` and `ffprobe` works. Add your
own with `app(ClipGeneratorManager::class)->extend('fleet', fn ($app, array $config) => ...)`
and a `clips.generators.<name>` entry with `'driver' => 'fleet'`.

The `local-ffmpeg` generator reads three keys under `clips.generators.local-ffmpeg`:

| Key | Default | What it is |
|---|---|---|
| `binary` | `FFMPEG_BINARY`, `ffmpeg` | The ffmpeg executable, a name on `PATH` or an absolute path |
| `ffprobe` | `FFPROBE_BINARY`, `ffprobe` | The ffprobe executable; `ClipVerifier` uses it for every driver |
| `timeout` | `300` | Render budget in seconds; `RenderClip::$timeout` is this plus 30 |

`clips.accuracy` chooses how an unprotected source is cut:

- `keyframe` (default): seek on the input and stream copy. Fast, but the copy can start
  up to one GOP before the in point.
- `exact`: decode, seek on the output, re-encode. Frame accurate, slower.

**Protected sources always render `exact`**, whatever the config says.

Every render, from any driver, passes `Clips\ClipVerifier` before it can become ready.
It reads the video packet timestamps with ffprobe and refuses a file whose packets start
more than `clips.duration_tolerance` before the container start, or whose packet span
(not the container's nominal duration, which hides pre-roll) exceeds the requested
interval plus the tolerance, or, for a protected source, `clips.max_duration` plus the
tolerance. A refused file is deleted, the clip is marked `failed` with
`render_exceeds_bounds`, and `ClipFailed` fires; nothing reaches the clip disk.

**A keyframe miss falls back to exact.** When a keyframe render of an unprotected source
fails verification (common on sources with a GOP longer than the tolerance), the job
re-renders it `exact` once, in the same attempt, and logs the miss at info level
("Scarlett clip keyframe render exceeded bounds; re-rendering exact."). That costs a
second render; if your sources have long GOPs, set `accuracy` to `exact`.

### Workers and recovery

Run clip workers on their own queue, with a timeout that covers the render:

```bash
php artisan queue:work --queue=scarlett-clips --timeout=330
```

`RenderClip::$timeout` is `clips.generators.<driver>.timeout + 30` (330 by default).
The worker's `--timeout` must be at least that, and the connection's `retry_after` (or
Horizon's `timeout`) must be larger, or Laravel re-delivers a job that is still
rendering. The job is `ShouldBeUniqueUntilProcessing` per clip, so however long the
queue backlog, a retry or the reconciler never queues a second render; once a worker
starts it, a second delivery exits unless the first render is older than the job timeout
plus 60 seconds (its worker died).

A render is idempotent: a job that finds its clip `ready`, `failed` or `rejected` exits,
every transition is a conditional update, and a retry that finds the asset already
written re-verifies it and finishes without rendering again. Attempts are counted on the
clip; after `clips.max_attempts` it is `failed`.

`scarlett:clips:reconcile` runs every minute through the scheduler
(`clips.schedule_reconcile`, on by default). It queues pending clips whose dispatch
failed or went stale (`clips.redispatch_after`), retries renders stuck in `processing`
past the job timeout, and deletes rejected assets past their retention. Under
`disk-public` it also sets each clip's object visibility to what its row wants, which
heals a storage write that failed between a moderation and its object. That pass looks
only at clips changed in the last day, because every object write is a billable storage
call; if you suspect older drift, run `php artisan scarlett:clips:reconcile --resync-all`
once. Keep the scheduler running.

`scarlett:doctor` checks that `ffmpeg` and `ffprobe` run and that the clip disk keeps a
private write private and issues temporary URLs.

### Events

`ClipRequested` (a new clip, not a retry), `ClipProcessing`, `ClipReady`,
`ClipFailed` (with a `reason`: `render_exceeds_bounds`, `render_error`,
`attempts_exhausted`, `media_not_found`, `live_source`), `ClipApproved` and
`ClipRejected` (with the moderator as `by`). Each carries the clip, never a URL; ask
`ClipUrlIssuer` for one.

### Testing

`ScarlettPlayer::fake()` records every clip the endpoint accepts:

```php
$fake = ScarlettPlayer::fake()->withMedia($source);

$this->actingAs($user)->postJson(route('scarlett.clips.store'), $range)->assertStatus(202);

$fake->assertClipRequested(fn (array $clip) => $clip['mediaId'] === 'abc123');
```

Each record has `uuid`, `mediaId`, `clientRequestId`, `startTime`, `endTime`, `duration`,
`title` and `userId`.

## Player and embed

### Two modes, one config

`createPlayer()` takes plugin objects with `init()` and `destroy()`, which PHP cannot produce,
so the package emits a **host config** (a versioned JSON schema, `scarlettConfigVersion: 1`)
and pairs it with one of two front ends:

- **`module`** (default): the host bundles `@scarlett-player/*` and the package's JS
  initialiser, which turns the host config into plugins.
- **`embed`**: `data-*` attributes read by the pinned `@scarlett-player/embed` bundle from
  `player.cdn_url`. Nothing to bundle, fewer features.

Pick one globally with `player.mode`, or per call with `->mode()` or the component's `mode`
attribute. What each mode can carry:

<!-- feature-matrix:start -->
| Feature | `module` (host bundles `@scarlett-player/*` + the initialiser) | `embed` (`data-*` attributes + the `@scarlett-player/embed` bundle) |
|---|---|---|
| src, poster, autoplay, muted, loop, start time | yes | yes |
| brand colour / brand text colour | yes | yes; `data-brand-color`, `data-brand-text-color` |
| analytics (beaconUrl, videoId, apiKey) | yes; plus `headers()` in the initialiser | yes; `data-analytics-*`, no extra headers; the Full build bundles the analytics plugin, and the Video and Audio builds load the `embed.addon.analytics` addon from player 1.28.0 |
| analytics anonymous IDs and DNT/GPC | yes, from player 1.20.0; `anonymous`, `respectDoNotTrack`; `beforeSend` through JavaScript options | yes, from player 1.20.0; `data-analytics-anonymous`, `data-analytics-respect-dnt`; the Full build, or the Video and Audio builds from 1.28.0 with the `embed.addon.analytics` addon |
| analytics live flag (isLive from the MediaSource) | yes; the initialiser passes it to the analytics plugin, so viewStart is right before the playlist loads | **no**; the embed has no attribute for it; from player 1.18 viewStart carries null before the playlist loads, which the ingest treats as absent, so the view is marked live by a later beacon: late, never wrong |
| analytics heartbeat interval (`player.heartbeat_interval`) | yes | **no**; no `data-analytics-heartbeat-interval` attribute; the player default applies |
| share URL + embed base URL | yes | yes; `data-share-url`, `data-embed-base-url`; the Full and Video builds load the `embed.addon.share` addon from player 1.28.0; the Audio build has no share UI |
| clips (endpoint, CSRF header) | yes | yes, from player 1.17.0; `data-clips-endpoint`, `data-clips-csrf="meta"`, `data-clips-media-id`, `data-clips-min-duration`, `data-clips-max-duration`, with the `embed.addon.clips` addon; Full and Video builds only; the host page needs its `csrf-token` meta tag |
| chapters | yes | yes, from player 1.17.0; `data-chapters` (JSON or a WebVTT URL), with the `embed.addon.chapters` addon; Full and Video builds only |
| captions | yes | yes, from player 1.17.0; `data-captions`, no addon; Full and Video builds only |
<!-- feature-matrix:end -->

This table is generated from `Hei\ScarlettPlayer\Player\FeatureMatrix`, the same table the
builder enforces (`FeatureMatrix::toMarkdown()`; a test fails if the two differ). A cell
reading "from player X" is checked against `player.player_version`: below it, asking for that
feature in embed mode throws `UnsupportedInEmbedMode`, which names the module-mode
alternative. On the default 1.28.3 (from 1.17.0), embed mode carries clips, chapters and captions; chapters
and clips need the embed's addon files, which the component loads for you.

**Analytics beacons start at the new default pin.** With `player.player_version` at its
default 1.28.3, Video and Audio build embeds (a component with `data-type="audio"` or
`"audio-mini"`) that already have `analytics` enabled and a beacon URL configured start
sending analytics beacons with no config edit, on a pin of 1.28.0 or later (those builds
ignored analytics on 1.27.1).
The package embed page (`/v/{uuid}`) sends the same beacons as before whenever beacons are
configured, on the Full build: there they move from the bundle's own bundled analytics to
the addon. On a Video `player.embed_bundle` the embed page starts beaconing from a
pin of 1.28.0 or later (when beacons are configured), because that build ignored analytics
on 1.27.1 (an Audio bundle still fails to start the page at all: see the known limit below).
Hosts that do not want beacons yet can keep `player_version` at 1.27.1 to keep Video
and Audio build embeds beacon-free, or remove the component's `analytics` attribute or the
builder's `withAnalytics()` call; a 1.27.1 pin refuses the privacy flags on Video and Audio
builds. To stop the package embed page there is no pin or component switch on the Full
build: it follows `EmbedController::beaconsConfigured()`, the three settings `beacons.enabled`,
`routes.beacons` and `beacons.key`, so stopping the page means turning one of those off. On a
Video or Audio `player.embed_bundle`, keeping `player_version` at 1.27.1 stops the page
beaconing (the addon is not loaded), without turning off ingest for other clients. The wider switches still apply: with `beacons.enabled` off
`BeaconController` answers and discards valid posts from every client; turning off
`routes.beacons` removes the endpoint; clearing `beacons.key` makes `ScarlettApiKey` refuse
every beacon POST; and `PlayerConfigBuilder::withAnalytics()` requires the named beacon route
even when a custom beacon URL is set. DNT/GPC suppression happens only when the browser signals
it, and anonymous mode changes the browser identifiers (see
[Player privacy options](#player-privacy-options)).

### Config builder

```php
use Hei\ScarlettPlayer\Facades\ScarlettPlayer;

$config = ScarlettPlayer::for($video)          // ScarlettMedia model, media id, or MediaSource
    ->mode('module')
    ->autoplay()->muted()
    ->brandColor($tenant->brand_color)
    ->withAnalytics()                           // beaconUrl, videoId and apiKey from the package route and config
    ->heartbeatInterval(5)                      // seconds; overrides player.heartbeat_interval (module mode only)
    ->withClips()                               // endpoint from the package route; csrf: true
    ->withChapters($video->chapters)            // [['time' => 0, 'label' => 'Intro', 'endTime' => 95], ...] or a WebVTT URL
    ->withCaptions($video->captionTracks)       // [['language' => 'en', 'label' => 'English', 'src' => '...'], ...]
    ->withShare(route('videos.show', $video))   // share button; the embed snippet uses embedUrl()
    ->toArray();                                // the host config, version 1
```

Chapters use the player's own field names: `time` and `label` (required), `endTime`,
`subtitle` and `thumbnail` (optional; `end` is accepted as an alias for `endTime`). A chapter
with an `endTime` stops there, so sparse chapters leave gaps unpainted; a chapter without one
runs until the next chapter starts. Caption tracks take `language`, `label` and `src`, plus
optional `kind` (`subtitles` or `captions`) and `default`.

`beaconUrl`, the clips endpoint and `mediaId` always come from the package's own routes and
your `MediaSource`. `withAnalytics()` also passes `MediaSource::$isLive` to the analytics plugin,
because the player's own `viewStart` reports `isLive: false` until the playlist has loaded;
the embed bundle has no attribute for it (see the matrix). `withAnalytics()` and `withClips()` throw if their routes are switched off.

The heartbeat interval is `player.heartbeat_interval` (`SCARLETT_HEARTBEAT_INTERVAL`), in
seconds; `heartbeatInterval()` overrides it for one player, and null goes back to the config
value. The analytics block then carries `heartbeatInterval` in milliseconds, which is what the
plugin takes (`2.5` becomes `2500`). Unset, nothing is emitted and the player's own 10 s
applies. The value must be from 0.001 to 2147483.647 seconds (the longest delay browsers honour
in `setInterval()`; a longer one fires almost at once); anything else throws
`InvalidPlayerConfigException`. On player 1.28.2 and later the player floors the
heartbeat interval at 1000 ms, so a smaller value has no effect on those pins; the
package still accepts smaller values for older pins. The
embed bundle has no attribute for it: in embed mode a configured interval is left out and the
page still renders, while calling `heartbeatInterval()` throws `UnsupportedInEmbedMode`.
`withClips()` also refuses protected media until you register your own policy for
`Hei\ScarlettPlayer\Models\Clip`, and that policy must declare its own `create()`. The
package's default policy does not count, and neither does a subclass that inherits its
`create()`.

### JS initialiser (module mode)

```bash
php artisan vendor:publish --tag=scarlett-js
npm install @scarlett-player/core @scarlett-player/hls @scarlett-player/native @scarlett-player/ui \
    @scarlett-player/analytics @scarlett-player/clips @scarlett-player/chapters @scarlett-player/captions \
    @scarlett-player/share
```

Import it once from your Vite entry point:

```js
import './vendor/scarlett-player/init.js';
```

It exposes `initScarlettPlayer(container, config, options)`, `initAll(root, options)` and
`buildPlugins(config, options)`, and sets `window.ScarlettPlayerHost`. Every import in it is
static, so every package listed above must be installed.

**Importing it starts nothing.** The Blade component's inline script starts its player,
through `initAll(document, window.scarlettPlayerOptions)` if the initialiser has loaded, or
by leaving a flag the initialiser picks up once your bundle has finished running. So set
page-wide options in your entry point, after the import, and every component player gets
them:

```js
import './vendor/scarlett-player/init.js';

window.scarlettPlayerOptions = {
    // Sanctum SPA: send the session cookie cross-origin.
    clips: { endpoint: { credentials: 'include' } },
    // Token recipe instead: clips: { endpoint: { headers: () => ({ Authorization: `Bearer ${token()}` }) } },
    // Extra beacon headers, resolved per beacon (in-session beacons only; see Beacons).
    analytics: { headers: () => ({ 'X-Tenant': tenantId }) },
};
```

Set it synchronously, before any `await` in your entry module: a top-level `await` yields,
and the players can then start while the options are still undefined.

`options.clips.endpoint` and `options.analytics` are merged into the plugin configs. With
`csrf: true` (what `withClips()` emits), `X-CSRF-TOKEN` from `<meta name="csrf-token">` is
sent on every clip request, and your endpoint `headers` are added to it, never swapped for
it. A header you set to `null` is removed, `X-CSRF-TOKEN` included. On a Sanctum SPA page
that matters: Laravel checks `X-CSRF-TOKEN` before `X-XSRF-TOKEN`, so a stale
`csrf-token` meta tag answers 419 however fresh the XSRF cookie is. Drop the meta tag, or
send `{ 'X-CSRF-TOKEN': null }`. The clips endpoint is emitted as a path, so the session cookie goes with it from any host
that serves the page. The full server-side recipes are under Clips.

For one player that needs its own options, render it with `manual`
(`<x-scarlett-player :media="$video" manual player-id="hero" />`): the container carries
`data-scarlett-manual`, no start call is emitted, and you call
`initScarlettPlayer('#hero', config, options)` yourself, with the config from
`document.getElementById('hero-config')`.

### Blade component

```blade
<x-scarlett-player :media="$video" autoplay muted class="aspect-video" />
<x-scarlett-player :media="$video" mode="embed" brand-color="#e50914" />
<x-scarlett-player :media="$video" analytics clips :chapters="$video->chapters" share-url="{{ url()->current() }}" />
```

Attributes: `media` (required), `mode`, `autoplay`, `muted`, `loop`, `controls`, `start-time`,
`poster`, `title`, `brand-color`, `brand-text-color`, `analytics`, `heartbeat-interval`
(seconds, module mode), `clips`, `chapters`, `captions`, `share-url`, `share-embed`, `player-id`, `manual` and `nonce` (for a CSP). Any other
attribute, such as `class`, goes on the container.

- **Module mode** renders the container, the host config in a `<script type="application/json">`
  and a one-line call into the initialiser.
- **Embed mode** renders the container with the embed bundle's documented `data-*` attributes
  (no invented names) and a `<script>` for the bundle. Its URL is `player.embed_bundle`, a
  template defaulting to `{cdn_url}/v{player_version}/embed.js`, the player CDN's layout: set
  `SCARLETT_CDN_URL` to the CDN origin plus its package prefix, with no version
  (`https://assets.thestreamplatform.com/scarlett-player`), and the pinned version fills in
  the rest. `embed.js` is an ES module, so it is loaded with `type="module"`; a template
  ending in `.cjs` (the UMD build) is loaded as a classic script. For a floating version set
  `SCARLETT_EMBED_BUNDLE='{cdn_url}/latest/embed.js'`, once the CDN serves `/latest/` (it
  serves versioned directories only today).
- **Embed builds.** Clips, chapters and captions need the Full (`embed.js`) or Video
  (`embed.video.*`) build. With `player.embed_bundle` on the Audio build (`embed.audio.*`),
  asking for them throws `UnsupportedInEmbedMode`, naming the build.
- **Embed addons.** With `:chapters` or `clips`, the component also loads
  `embed.addon.chapters.js` and `embed.addon.clips.js` after the bundle. They come from the
  bundle's own directory, in its flavour (`.umd.cjs` beside a `.cjs` bundle), and each is
  loaded once per page. `embedAddonUrls()` on the builder lists them if you write the tags
  yourself. Keep the addons in the same version directory as the bundle: an addon refuses
  an embed of another version. Captions need no addon.
- **Embed addons from player 1.28.0.** Player 1.28.0 also ships analytics, sharing and the
  media session as addon files. What a loaded addon does depends on the build: the Full
  build (`embed.js`) has all of them bundled, and a loaded addon replaces its copy; the
  Video build replaces its bundled share and adds analytics and the media session, which
  it never carried; the Audio build keeps its bundled media session (the player refuses the
  addon), has no video share UI, and only gains analytics. So the package skips the share
  and media-session addons on an Audio bundle, and skips share when controls are off. When `player.player_version` is 1.28.0 or later, the component and the embed page load,
  after chapters and clips and in this order, `embed.addon.analytics` when analytics is on,
  `embed.addon.share` when a share URL is set and `embed.addon.media-session` when the
  player has a title, by the same directory, flavour and once-per-page rules.
  `PlayerConfigBuilder::hasSplitAddons()` is the gate (`SPLIT_ADDONS_SINCE`): the pin must be
  plain `major.minor.patch` and is compared as numbers. A pin below 1.28.0, including the
  previous default 1.27.1, loads only chapters and clips as before, because those directories have
  no other addon file. So does a pin that is not a version (`latest`, `dev`, a `v` prefix,
  a pre-release suffix): the package cannot tell what that directory holds. The gate reads
  the pin, not the bundle URL, so keep `player.player_version` equal to the version
  `player.embed_bundle` really serves.

  Upgrade note for Video and Audio build hosts: those builds ignore analytics on 1.27.1
  (the player warns `data-analytics-beacon-url ignored`). On a 1.28.0 or later pin the
  analytics addon loads, so views and beacons start arriving. A Video build also gains a
  media session on titled media.
- **Embed clips** post to the clips route with the page's cookies and `X-CSRF-TOKEN` from
  the page's `<meta name="csrf-token">` (the component emits `data-clips-csrf="meta"`, the
  opt-in the embed requires). So they work on your own pages, under the same recipes as
  module mode (see Clips), with the meta tag present. They cannot work on the package's
  embed page, which runs cross-origin in someone else's iframe with no session, so that
  page never enables clips.

`<x-scarlett::player>` is the same component.

### Embed page

`GET /v/{uuid}` (`embed.route`, route `scarlett.embed.show`) serves the media full-window in
the embed bundle, with `noindex` (meta and `X-Robots-Tag`), Open Graph tags, the brand colour
and a `Content-Security-Policy: frame-ancestors` built from `embed.allowed_domains` (`*` when
empty; each domain also allows its subdomains). The brand colour comes from
`MediaSource::$meta['brand_color']` and `['brand_text_color']`. When beacons are on, their
route is registered and `beacons.key` is set, the page also beacons through the analytics
plugin (`data-analytics-*`): an embed iframe beaconing cross-origin is exactly the case the
CORS recipe under Beacons exists for. It never enables clips: in someone else's iframe there
is no session and no CSRF meta tag of yours to send. It carries no chapters or captions either,
since the `MediaSource` has no field for them. The page has no separate beacon switch: it
beacons exactly when `EmbedController::beaconsConfigured()` holds, but on a Video build that
alone is not enough: it starts beaconing when analytics is enabled and a beacon URL is
configured, on a pin of 1.28.0 or later, and on a 1.27.1 pin a Video build sends no beacons
from the page, as before (an Audio bundle does not start this page at all, see the known
limit below, so it sends nothing). On the Full build its beacons are the
same ones it already sent: they come from the analytics addon on a pin of
1.28.0 or later, and from the bundle's own bundled analytics below that (see "Analytics beacons start at the new default pin"
above). Publish the view with `--tag=scarlett-views`.

What the page loads: the embed bundle, then the addon files `embedAddonUrls()` lists for the
page's own config, with the same rules as the component (same directory and flavour,
`type="module"` beside an ES module bundle). On a pin below 1.28.0, which includes the previous
default 1.27.1, that list is empty and the page loads the bundle alone, as before: analytics, sharing
and the media session come from inside the Full bundle. On a pin of 1.28.0 or later it loads
`embed.addon.analytics` when the page beacons, `embed.addon.share` when a valid `shareUrl`
was given (never on a partner page, which has no share sheet) and `embed.addon.media-session`
when the media has a title, in that order. A pin that is not a plain `major.minor.patch`
version loads none of them (see "Embed addons from player 1.28.0" above). A view published
before this release has no addon loop: republish it, or add the loop from the package's
`embed.blade.php`, before pinning 1.28.0 or later.

**Known limit: an Audio bundle on this page.** `/v/{uuid}`, including the partner, facade and
oEmbed iframe URLs that render it, supplies no `data-type`, and the embed bundle's player tags
default to video and throw for an unsupported type, so a media whose `player.embed_bundle` is
the Audio build fails to start on this page. Fixing that is deferred to a follow-up.

`embed.allowed_domains` takes bare host names (`example.com`, which also allows its
subdomains). A scheme, port, path or leading `*.` is stripped, and anything that is still not
a host name throws `InvalidEmbedConfigException`.

The page honours `autoplay`, `muted`, `startTime` and `shareUrl` from the query string.
`embed.route` must contain exactly one parameter, the media id.

```php
ScarlettPlayer::embedUrl($video);                 // a URL: give it to the share plugin as embedBaseUrl
ScarlettPlayer::embedUrl($video, now()->addDay()); // signed, expiring
ScarlettPlayer::embedCode($video);                // the <iframe> snippet: give it to a CMS paste field
```

**Signing.** `embedUrl()` signs when the media is protected, when `embed.always_sign` is on,
or when an expiry is given. A signature minted without an explicit expiry lasts
`embed.signed_ttl` seconds (one day by default), because the URL is printed into every page
that shows the media (the share button's embed base) and would otherwise be a permanent
link to paid content; set it to null to sign without expiry. The page then requires a valid signature, and any signature that
is present is always checked. The share plugin appends `startTime` and `shareUrl` to
whatever base URL it is given, so `ValidateEmbedSignature` leaves `embed.unsigned_params`
(`startTime`, `shareUrl`, `autoplay`, `muted` by default) out of the check. The signature
covers the media id and the expiry: `expires` and `signature` are always signed, even if
listed in `unsigned_params`. The presentation parameters are validated separately:
`startTime` must be plain seconds (`42` or `42.5`), and `shareUrl` must be an absolute
http(s) URL with no userinfo, backslash, whitespace or control character, whose host is
plain ASCII (no `%` escapes, no non-ASCII characters), on an allowed domain when
`embed.allowed_domains` is set. A parameter that fails is dropped and
never echoed. A tampered id answers 403.

### oEmbed

`GET {prefix}/oembed?url=<embed page URL>` (route `scarlett.oembed.show`) answers with an
oEmbed `video` response whose `html` is `embedCode()`. It honours `maxwidth` and `maxheight`,
answers 404 for a URL that is not this app's embed page, and 501 for a format other than
`json`. For media that must be signed, the URL has to carry a valid signature (401
otherwise), and the snippet keeps that URL's expiry, so a lookup never mints a longer-lived
link. A URL carrying `scp_key` follows the partner rules under [Partner embeds](#partner-embeds).

### Partner embeds

A **partner** is a site you let embed your media in an iframe, locked to its own domain. Each
is a row in `scarlett_partners`: a `ref` (lowercase slug, the analytics identity, never
renamed), a random `key_id`, a name, a strict origin list, an optional `expires_at` (contract
end) and `revoked_at`. The snippet is an ordinary `/v/{uuid}` iframe URL with one extra signed
query parameter, `scp_key=<key_id>`. The page answers 403 unless the signature is valid and the
row exists, is not revoked and has not expired, and its `Content-Security-Policy:
frame-ancestors` lists **only that partner's origins** (`'none'` when none is valid, never the
global list, never `*`). The origins are validated again at render time, so a damaged row
frames nobody instead of everybody.

Origins are CSP source expressions: `https://partner.example`, `https://partner.example:8443`
or `https://*.partner.example` (`http` only for `localhost` and `127.0.0.1`). No bare `*`, path,
query, userinfo or whitespace. `https://*.partner.example` excludes the apex
`partner.example`: a partner on both needs both entries.

```bash
php artisan scarlett:partners:create acme --name="Acme" --origin=https://acme.example --origin=https://*.acme.example [--expires=2027-06-30]
php artisan scarlett:partners:update acme [--name=] [--origin=* (replaces the list)] [--expires=] [--clear-expires]
php artisan scarlett:partners:snippet acme <media id> [--width=] [--height=] [--url] [--expires=] [--root=https://video.example]
php artisan scarlett:partners:list
php artisan scarlett:partners:revoke acme [--restore]
php artisan scarlett:partners:rotate acme
```

`snippet` prints the iframe (`--url` the bare URL); `ScarlettPlayer::partnerEmbedUrl()` and
`partnerEmbedCode()` do the same from code. The signature is over the relative URL, so it
does not depend on the host that minted it: `--root` (default `app.url`) only prefixes the
origin, and a wrong `APP_URL` cannot invalidate a snippet. A snippet has **no expiry** by
default: control is on the server, checked on every page load. `--expires` (a date or a number
of days) makes a temporary URL for one-off promotions, at most 90 days away; it is **required
for protected media**, and a protected-media partner URL without a bounded `expires` is
refused at mint, at load and by oEmbed. `snippet` also refuses an unknown, revoked or expired
partner, `embed.always_sign` off, and a media id outside `[A-Za-z0-9._-]`.

**Requirements.** Both are per deployment, not per media.

- `embed.always_sign` must be `true`. Without it, removing `scp_key` and the signature from a
  snippet leaves an unlocked plain page for unprotected media. `scarlett:doctor` **fails**
  without it. Every non-partner embed on the host must then be signed too.
- `embed.allowed_domains` must not be empty. The lock is not per media: with the global list
  empty, ordinary signed embed URLs of the same media (share plugin output, `embedCode()`)
  are still framed by `*`, so a site you meant to exclude can embed the media with one of those.
  The doctor warns and `snippet` prints a warning.

**Revoking and rotating.** `revoke` takes effect on the next page load (403). `revoke --restore`
un-revokes **and rotates** the key, so the snippets the revoke killed stay dead; hand the
partner a new one. `rotate` regenerates the key only. Deleting a row by hand and recreating
the ref also yields a new key, so no old snippet of that ref works. A page that is already
loaded keeps its beacon proof (below), so revoking does not stop attribution for up to 24 hours.

**Attribution.** The page beacons through a signed beacon URL carrying the partner ref, the
media id and a 24-hour expiry. The beacon route verifies it without reading the database and
sets the payload's own partner ref (recorded in the raw log under `scarlett_partner`, not in
the server context), and the store writes it once to the indexed
`scarlett_views.partner_ref`. The partner id therefore comes only from a verified signature,
never from the browser. A page left open for more than 24 hours starts unattributed views
(they are still ingested). Whoever holds the global beacon key plus a copied proof URL can
forge attribution for that one media for up to 24 hours. Attribution needs the analytics
plugin: the Full build's bundled copy (the default `embed_bundle`), or the analytics addon on
a Full or Video build from a plain 1.28.0 or later pin. A slim bundle without the analytics
plugin drops it, and `embed bundle` does not detect that. An Audio build partner page does not
start at all (see the embed page limit above).

`scarlett_partner` is **reserved** for this. A host `ResolvesBeaconContext` that already
returns that key now throws `InvalidBeaconContextException` (upgrade: rename the key); a host
must not feed the partner through `beacons.context`. The name is also reserved on the wire: a
`scarlett_partner` key in a browser's beacon body is dropped, never kept as a custom
dimension, so only a verified proof ever yields it in the raw log. A host custom dimension
named `partner` is not touched.

**Embedding pages, headers and caches.**

- Partner pages send `Cache-Control: no-store, private`, and no share embed target (a viewer
  is not handed the partner's no-expiry URL; the snippet is still readable in the partner's own
  HTML source). The 403 comes from the framework handler, so the package cannot header it:
  a CDN or page cache must **not cache `/v/`** (nor non-2xx responses for it), or a revoked
  partner keeps getting a cached 200.
- A host middleware adding `X-Frame-Options: SAMEORIGIN`, or a second `Content-Security-Policy`
  header with `frame-ancestors`, **intersects** with the page's and breaks every partner. The
  doctor cannot detect this.
- Redact `signature` and `api_key` in access logs and error tooling: they travel in URLs.

**oEmbed.** For a URL with `scp_key` the lookup always requires a valid signature (401
otherwise), then the same checks as the page (403 for an unknown, revoked or expired partner,
a malformed key or protected media without a bounded expiry). The `html` carries the verified
URL itself, rebuilt, with the presentation parameters dropped: a lookup can neither add nor
extend an expiry.

**APP_KEY rotation.** Signatures use the app key. While the old key is kept in
`APP_PREVIOUS_KEYS` every pasted snippet keeps working; once it is dropped **all pasted
snippets die together**. Re-mint every snippet first and keep `APP_PREVIOUS_KEYS` until the
partners have pasted the new ones.

**What this cannot do.**

1. `frame-ancestors` is enforced by the **browser**. `curl`, a server-side fetch or a scraper
   loads the page and reads the playback URL out of it.
2. Expiry gates the page, not the media: the page prints the playback URL, and only a host
   resolver returning short-lived signed URLs makes it non-public.
3. Unprotected media, with `always_sign` off, stays reachable at the plain `/v/{uuid}`. That is
   why partners require `always_sign`.
4. It binds the whole ancestor chain: a partner page inside another iframe, an AMP page or a
   proxy on a different origin will not render.
5. A snippet is a replayable capability: it works wherever the CSP allows, and anyone viewing
   the partner's source sees it. Revoke or rotate it.
6. No `Referer` or `Sec-Fetch-Dest` check is added: weaker (stripped, client-asserted). The
   controls are CSP plus revocation.
7. Partner media ids are limited to `[A-Za-z0-9._-]`, and the key is attached to the beacon
   only on https hosts.

**Known limits.** On SQLite, a `UNIQUE (partner_ref)` declared in the original `CREATE TABLE` of
`scarlett_views` (a rebuilt table) cannot be dropped by `DROP INDEX`, so rolling back the
partner ref migration stops there; PostgreSQL and MySQL are handled. Follow-up card HEI-LSP-25.
Rolling back the partners migration deletes the partner rows, including revocation state;
rolling back the partner ref migration keeps them. The partner ref migration refuses a unique
index (or UNIQUE constraint) on exactly `scarlett_views.partner_ref`, because one partner has
many views: it throws `PartnerRefIndexException` without changing anything, so drop that index
and run `php artisan migrate` again.

**Manual check before tagging a release.** The browser tests run on one Chromium: exact
origin, other port, other host, nested ancestors and empty origins. They cannot express
Safari, public wildcard hosts, or apex versus `*.subdomain` origins (asserted at header level
only): open a partner page from each in a real browser first.

**Upgrading from 0.10.** Update the package, then
`php artisan vendor:publish --tag=scarlett-migrations-partners --tag=scarlett-migrations-partner-ref`,
`php artisan migrate` and `php artisan queue:restart`. Fresh installs publish only
`scarlett-migrations`. Until the second migration runs, ingest keeps working without
attribution and `scarlett:doctor` warns. Hosts with no partners see no change.

## Queues and workers

Beacons and clips use separate queues and, optionally, separate connections, so a
five-minute render never sits in front of ten thousand heartbeats:

| Key | Default |
|---|---|
| `beacons.connection` | `SCARLETT_BEACON_QUEUE_CONNECTION`, null for the app default |
| `beacons.queue` | `SCARLETT_BEACON_QUEUE`, `scarlett-beacons` |
| `clips.connection` | `SCARLETT_CLIP_QUEUE_CONNECTION`, null for the app default |
| `clips.queue` | `SCARLETT_CLIP_QUEUE`, `scarlett-clips` |

A queue name selects nothing about asynchrony. `scarlett:doctor` warns when either
resolved connection is `sync` outside the `local` environment, and notes that `database`
writes each job row synchronously (one insert per heartbeat: acceptable, but a database
write all the same).

### The two jobs

| Job | Queue | Carries | Timeout | Tries |
|---|---|---|---|---|
| `ProcessBeacon` | `beacons.queue` | the beacon payload | 30 s | 5, backoff 5 s, 30 s, 120 s |
| `RenderClip` | `clips.queue` | the clip id only | generator timeout + 30 s | `clips.max_attempts` (3) |

Beacon jobs are small and plentiful: the analytics plugin sends a heartbeat every
`player.heartbeat_interval` seconds per viewer, 10 by default. Each player sends 60 / interval
heartbeats a minute against the `scarlett-beacons` limit (`beacons.throttle`, `600,1` per IP):
a 2 s interval is 30 a minute per player, so a page with several players, or many viewers
behind one NAT, needs a higher limit. Clip jobs are few, CPU-heavy and slow.

On player 1.28.2 and later the loss rules matter when a page trips that limit: the
player drops a beacon on a 429, 5xx or network error instead of retrying it, keeps a
50-event drop-oldest queue, and stops all sending for 300 s after 5 consecutive
failures, discarding every new beacon in the meantime, including the unload
`viewEnd`. Hosts behind one NAT IP share the `600,1` limit, so a page with many viewers
behind one IP can trip it for all of them; see the Beacons section for the full rules
and the recovery probe.

### Timeouts: the 330-second arithmetic

`RenderClip::$timeout` is `clips.generators.<driver>.timeout + 30`. With the default
`local-ffmpeg` timeout of 300 s, that is **330 s**. The unique lock
(`ShouldBeUniqueUntilProcessing`, an hour) covers the wait in the queue; once a worker starts,
a second delivery cannot claim the clip until the render is older than the timeout plus 60
seconds.

Two settings outside the package must agree with it, or Laravel hands a still-rendering
job to a second worker:

1. The clips worker runs with `--timeout` of at least 330.
2. The clips connection's `retry_after` (or Horizon's supervisor `timeout`, plus the
   connection's `retry_after`) is **greater** than 330. 360 leaves room.

Raise the generator timeout and all three move together: timeout T gives a job timeout of
T + 30, a worker `--timeout` of at least T + 30, and a `retry_after` above T + 30.

A dedicated clips connection is the clean way to give clips a long `retry_after` without
slowing redelivery for everything else:

```php
// config/queue.php
'connections' => [
    'redis' => [/* your app default, retry_after 90 */],
    'redis-clips' => [
        'driver' => 'redis',
        'connection' => 'default',
        'queue' => 'scarlett-clips',
        'retry_after' => 360,
        'block_for' => null,
    ],
],
```

```dotenv
SCARLETT_CLIP_QUEUE_CONNECTION=redis-clips
```

### Worker allocation

```bash
# Beacons: several cheap workers.
php artisan queue:work --queue=scarlett-beacons --timeout=60

# Clips: few workers, one per CPU-heavy slot, on the clips connection.
php artisan queue:work redis-clips --queue=scarlett-clips --timeout=330
```

Do not put both queues on one worker: a render then blocks every heartbeat behind it.
`scarlett:doctor` warns when beacons and clips share one queue on one connection.

Clip workers need the `pcntl` extension: without it a queue worker cannot enforce
`RenderClip`'s timeout, a hung render is never killed, and the clip is only recovered when
`scarlett:clips:reconcile` finds it stuck. `scarlett:doctor` warns when clips are on and
`pcntl` is missing.

### Horizon

```php
// config/horizon.php
'environments' => [
    'production' => [
        'scarlett-beacons' => [
            'connection' => 'redis',
            'queue' => ['scarlett-beacons'],
            'balance' => 'auto',
            'minProcesses' => 2,
            'maxProcesses' => 10,
            'timeout' => 60,
            'tries' => 5,
        ],
        'scarlett-clips' => [
            'connection' => 'redis-clips',
            'queue' => ['scarlett-clips'],
            'balance' => 'simple',
            'processes' => 2,         // one per CPU-heavy slot
            'timeout' => 330,         // at least RenderClip::$timeout
            'tries' => 3,             // clips.max_attempts
        ],
    ],
],
```

Horizon's supervisor `timeout` must stay below the connection's `retry_after` (here 330
under 360), as Horizon itself requires.

## Diagnostics

```bash
php artisan scarlett:doctor
```

Prints one row per check and exits non-zero when any check fails (warnings alone pass):

| Check | Fails or warns when |
|---|---|
| media mapping | `media.model` is unset, not a model, or neither implements `ScarlettMedia` nor maps `playback_url`, `is_live` and `is_protected`. A custom resolver passes with a note |
| queue connections | a module's connection is not defined in `queue.connections` (fail), or is `sync` outside `local` (warn) |
| beacon key | beacons are on and `beacons.key` is empty or has surrounding whitespace |
| beacon store | the `BeaconStore` binding does not resolve (fail), or the null store is bound while beacons are on (warn) |
| embed bundle | `player.mode` is `embed` and the bundle URL cannot be built (fail), or only the embed page would need it (warn) |
| embed domains | an `embed.allowed_domains` entry is not a host name (fail; otherwise every embed page request fails) |
| beacon ip column | `beacons.store_ip` is on but `scarlett_views.ip_address` does not exist, because it is created only when `store_ip` was on at migrate time (fail); the table is missing or cannot be inspected (warn) |
| beacon signals columns | missing signal columns on views/errors (warn); passes with the complete schema or a custom store; use the signals-only upgrade tag and restart workers |
| beacon clock columns | missing `clock_offset_ms` or `clock_source` on views, or `client_occurred_at` or `clock_offset_ms` on events or errors (warn); passes with the complete schema or a custom store; publish `--tag=scarlett-migrations-clock`, migrate and restart workers |
| beacon start state columns | missing `start_state` on views or `stalled` on errors (warn); passes with the complete schema or a custom store; publish `--tag=scarlett-migrations-startstate`, migrate and restart workers |
| partner embeds | partners exist and `embed.always_sign` is off, or a partner has no origins or an invalid stored origin (fail: the page frames nobody, or the lock is bypassable); partners exist and `embed.allowed_domains` is empty (warn: ordinary signed embed URLs are still framed by `*`); passes with no partners or no `scarlett_partners` table |
| beacon partner columns | partners exist but `scarlett_views.partner_ref` is missing (warn: beacons ingest without attribution); passes with no partners, no partner table, the column, or a custom store; publish `--tag=scarlett-migrations-partner-ref`, migrate and restart workers |
| beacon diagnostic columns | missing `decoded_frames_total`, `dropped_frames_total` or `viewer_ref` on views (warn); passes with the complete schema or a custom store; publish `--tag=scarlett-migrations-diagnostics`, migrate and restart workers |
| beacon seq column | raw-event storage is on but `scarlett_beacon_events.seq` is missing, or the table cannot be inspected (warn); passes when the column exists or `beacons.store_raw_events` is off |
| beacon context | `beacons.context` is set but is not a class implementing `ResolvesBeaconContext`, or `scarlett_views.server` does not exist, on a table migrated by 0.1 (fail); the table is missing or cannot be inspected (warn) |
| beacon route | `routes.beacons` is on but `scarlett.beacons.store` is not registered, e.g. a stale route cache (fail); the route is registered while `beacons.enabled` is off (warn) |
| beacon cors | beacons are on and the CORS config would lose the unload beacon: the path is missing, `supports_credentials` is off, `*` origins with credentials, or `X-API-Key` not allowed (warn) |
| beacon queue | beacons and clips share one queue on one connection (warn) |
| Clip toolchain (ffmpeg, ffprobe) | the configured binaries are not runnable (fail) |
| Clip disk | `clips.disk` is not a configured disk, cannot be written, does not keep a private write private, or cannot issue the temporary URLs previews need (fail) |
| Clip worker timeout (pcntl) | clips are on and the `pcntl` extension is missing, so a worker cannot enforce `RenderClip`'s timeout (warn) |

## Testing with the fake

`ScarlettPlayer::fake()` swaps the facade root for `Hei\ScarlettPlayer\Testing\FakeScarlett`,
which records what your app resolved and the beacons and clip requests it saw:

```php
use Hei\ScarlettPlayer\Data\MediaSource;
use Hei\ScarlettPlayer\Facades\ScarlettPlayer;

$fake = ScarlettPlayer::fake()->withMedia(new MediaSource(
    id: 'video-1',
    playbackUrl: 'https://cdn.example.test/video-1.m3u8',
    isLive: false,
    isProtected: false,
    duration: 120.0,
));

// ... exercise your app ...

$fake->assertResolved('video-1');     // or assertNothingResolved()
$fake->assertBeaconRecorded(fn (array $beacon): bool => $beacon['event'] === 'viewStart');
$fake->assertClipRequested();
```

Media registered with `withMedia()` answers without touching the database; any other id
falls through to the bound resolver.

## Compatibility

| Package | Player wire contracts (`@scarlett-player/*`) | Wire fixture set | Notes |
|---|---|---|---|
| `v0.1.0` | 1.17.x, pinned at 1.17.0 (`player.player_version`) | `tests/Fixtures/wire/1.17.0/`, captured | Captured by the player repo's harness against the `v1.17.0` checkout (21 fixtures, a 34-beacon session sequence, 12 harness assertions passing); the browser test runs the npm 1.17.0 embed bundle |
| `v0.2.0` | 1.17.x, pinned at 1.17.0 (`player.player_version`) | the 1.17.0 set, captured (removed in `v0.2.1`) | The same captured fixture set as `v0.1.0`, unchanged. Embed mode now carries chapters, captions and clips on 1.17.0, with the `embed.addon.chapters` and `embed.addon.clips` addon files beside the bundle |
| `v0.2.1` | 1.19.x, pinned at 1.19.1 (`player.player_version`) | `tests/Fixtures/wire/1.19.1/`, captured | Recaptured by the player repo's harness against the `v1.19.1` checkout (21 fixtures, a 26-beacon session sequence, 14 harness assertions passing); the same keys, events and exit types as 1.17.0, and the harness has no video-change scenario, so the 1.19 new-view boundary is not in the set. Embed mode carries chapters, captions and clips (from player 1.17.0), with the `embed.addon.chapters` and `embed.addon.clips` addon files beside the bundle; the browser test runs the npm 1.19.1 embed bundle |
| `v0.3.0` | Still pinned at 1.19.1; additive ingest support for the 1.19.3 source contract | 1.19.1 captured set retained; `tests/Fixtures/wire/1.19.3/` derived (recapture owed) | Knows `beaconSeq` and `seekSource`; nullable raw `seq` orders timestamp ties. On upgrading the player to 1.19.3, `rebuffer_count` drops sharply, mostly on Safari: `waiting` under the default 250 ms `rebufferGraceMs` no longer counts; `rebufferStart` is sent about 250 ms after the stall began, while `rebuffer_ms` still counts from the first `waiting`. `seek_count` and `seeking` rows rise because progress-bar, keyboard, replay and native-control seeks were not sent before 1.19.3. Both are breaks in continuity across the player upgrade, not ingest bugs. No player repin in this package release |
| `v0.4.0` | Default pin 1.19.1; prepared for 1.20.0 signals and QoE v1/v2 ingest | `tests/Fixtures/wire/signals-candidate/`, real browser captures from the local signals source, still labeled 1.19.3 by its package metadata | Structured errors, nullable scores, interval metrics, page context and privacy options. Published 1.20.0 artifact verification and recapture remain pending; npm returned 404 during preparation. Batching remains off and unsupported |
| `v0.5.0` | 1.22.x, pinned at 1.22.0 (`player.player_version`, was 1.19.1) | `tests/Fixtures/wire/1.22.0-derived/`, derived (recapture owed); the captured 1.19.1 set retained | Verified against the published npm 1.22.0 analytics, embed, chapters, share and captions packages and the CDN `v1.22.0/` files (byte-identical to npm); the browser test runs the npm 1.22.0 embed bundle. The player harness could not capture 1.22.0: three of its own assertions still expect the pre-1.22 unload subset. Heartbeat and unload `viewEnd` carry every counter; `elementSeekCount`, `reconnectCount`, `reconnectDuration`, `dvrTime`; `reconnecting` and `recovered` events; error `networkState`, `readyState`, `online`, `sourceHost`, `reconnecting`; `pause_ms` and heartbeat-only `media_duration`; `liveEnded`; null bitrates and live `completionRate`. Needs the additive `scarlett-migrations-reconnects` migration. `scarlett_view_errors.fatal` now follows severity. `seek_count` coalesces element seek bursts from 1.22. Embed attributes, `Chapter`/`CaptionSource` shapes, addon files and the share snippet are unchanged from 1.19.1 |
| `v0.6.0` | 1.22.x and 1.23.x, pinned at 1.22.0; ingests the `gaugeScale: 'percent'` marker 1.23.0 adds to viewEnd (kept as a custom dimension) | Unchanged from `v0.5.0` | Additive canonical gauges: `completion_ratio` / `rebuffer_fraction` with independent stamps, normalized to 0..1 from an explicit marker or the source-audited producer registry (scarlett-player 1.22.0 proven percent; magnitude never decides units). Unknown scale, invalid marker and live completion write a stamped null; legacy `completion_rate` / `rebuffer_ratio` keep the received wire values. Needs the additive `scarlett-migrations-gauges` migration on existing hosts; `beacon gauge columns` doctor check; dry-run-first `scarlett:views:backfill-gauges`. Readers must move averages and filters to the canonical columns (see [Canonical gauges](#canonical-gauges-and-upgrading-from-05)) Also carries the never-released 0.5.1 migration fix: the `scarlett-migrations-signals` and `scarlett-migrations-reconnects` copies are dated at publish time, both upgrade migrations are idempotent and resumable, and a copy that sorts before its tables stops with a named error (see [Upgrade migrations](#upgrade-migrations)) |
| `v0.7.0` | 1.22.x, 1.23.x and 1.24.x, pinned at 1.24.0 (`player.player_version`, was 1.22.0) | `tests/Fixtures/wire/1.24.0/` (captured by the player harness at 1.24.0) and `tests/Fixtures/wire/1.24.0-derived/` (derived, recapture owed) | Verified against the published npm 1.24.0 embed, chapters, share, captions and core packages and the CDN `v1.24.0/` embed bundle (byte-identical to npm); the browser test runs the npm 1.24.0 embed bundle. Nulls for unknown `completionRate` and unusable `rebufferRatio` (1.23), coalesced `seeking` beacons (1.23), a new view on a new source after a view ended, including views that never played (1.24), and retried hls.js `mux` errors with live reconnects (1.24). No migration and no schema change. The embed attribute names, the `Chapter`/`CaptionSource` shapes, the addon file names and the share snippet are unchanged from 1.22.0 |
| `v0.8.0` | 1.22.x through 1.25.x, pinned at 1.25.0 (`player.player_version`, was 1.24.0) | `tests/Fixtures/wire/1.25.0/` (captured by the player harness at 1.25.0) | Verified against the published npm 1.25.0 embed, chapters, share, captions and core packages and the CDN `v1.25.0/` files (byte-identical to npm); the browser test runs the npm 1.25.0 embed bundle. `sentAt` is a known field, kept in the raw log and left out of `custom` and the deduplication hash; the live seek window is a custom dimension. Startup and rebuffer readings rise against 1.24 (frame-based `videoStart`, frozen-picture rebuffers), and load timeouts reconnect. Additive diagnostics migration (`scarlett-migrations-diagnostics`): monotonic `decoded_frames_total` / `dropped_frames_total` and the indexed `viewer_ref`, copied from the server context (`beacons.viewer_ref_key`); `scarlett:views:inspect` for support lookups. The embed attribute names, the `Chapter`/`CaptionSource` shapes, the addon file names and the share snippet are unchanged from 1.24.0 |
| `v0.9.0` | Still pinned at 1.25.0 (`player.player_version`); built for player 1.26.0 | 1.25.0 set retained | Clock-skew correction at ingest: every `*_at` column is the beacon's `timestamp` shifted by (request time minus `sentAt`), `received_at` is the request time, and the viewer's own time and the shift are kept. Additive clock migration (`scarlett-migrations-clock`); `beacons.max_clock_offset`; `beacon clock columns` doctor check. Player 1.26.0 adds `queuedForMs` (a custom dimension) and nothing else the ingest must know. The pin moves once 1.26.0 is on the CDN |
| `v0.9.1` | 1.22.x through 1.26.x, pinned at 1.26.0 (`player.player_version`, was 1.25.0) | `tests/Fixtures/wire/1.26.0/` (captured by the player harness at 1.26.0; the 1.25.0 set is retained) | Verified against the published npm 1.26.0 embed, chapters, share, captions and core packages: the embed attribute README, `normaliseChapters()`, `buildEmbedSnippet()`, `Chapter` and `CaptionSource` are byte-identical to 1.25.0, and the browser test runs the npm 1.26.0 embed bundle. 1.26.0 adds `queuedForMs` (a custom dimension, stored in `custom` and the raw log) on events tracked before the analytics plugin initialised, and the player now ignores the page-teardown `Media source not supported` element error, so fewer warnings are reported by iOS views. No migration, no config change except the new default pin |
| `v0.10.0` | 1.22.x through 1.27.x, pinned at 1.27.0 (`player.player_version`, was 1.26.0) | `tests/Fixtures/wire/1.27.0/` (captured by the player harness at 1.27.0; the 1.26.0 set is retained) | Verified against the published npm 1.27.0 embed, chapters, share, captions and core packages and the CDN `v1.27.0/` files (all 14, byte-identical to npm): the embed attribute README, `normaliseChapters()`, `buildEmbedSnippet()`, `Chapter` and `CaptionSource` are byte-identical to 1.26.0, and the browser test runs the npm 1.27.0 embed bundle. `startState` on `viewEnd` (`scarlett_views.start_state`, set once), the `playBlocked` raw event, and `stalled` on the terminal error of the player's stall ceiling (`scarlett_view_errors.stalled`). Player 1.27.0 scores QoE v3: a view that never showed a first frame is 0 (it asked to play) or null (it never asked, or awaits a tap), so a v3 average can be lower than a v2 one (zero-scored views) and is null when every view is null. Additive start state migration (`scarlett-migrations-startstate`); `beacon start state columns` doctor check; `Player127Test` replays the real capture |
| `v0.10.1` | 1.22.x through 1.27.x, pinned at 1.27.1 (`player.player_version`, was 1.27.0) | `tests/Fixtures/wire/1.27.1/` (captured by the player harness at 1.27.1; the 1.27.0 set is retained), plus a derived native-reload error in `Player1271Test` (`recapture owed`: the harness runs MSE and cannot take the native reload path) | Verified against the published npm 1.27.1 embed, chapters, share, captions and core packages and the CDN `v1.27.1/` files (all 14 `.js`/`.cjs`, byte-identical to npm): the embed attribute README, `normaliseChapters()`, `buildEmbedSnippet()`, `Chapter` and `CaptionSource` are unchanged from 1.27.0, and the browser test runs the npm 1.27.1 embed bundle. No new wire field, event or column and no migration: a pin and fixtures. A frequency and combination change only: on native HLS the first failed reload of an outage arrives as a non-fatal `error` with `reconnecting: true` and `attempts` (never ends the view); fewer false `stalled` errors on iOS; a native live view can report `isLive: false` after its playlist ends (`is_live` stays true-wins). `player.player_version` now defaults to null and follows the package, so hosts that published the config edit that line once to `env('SCARLETT_PLAYER_VERSION')` (dropping any hard-coded fallback), remove `SCARLETT_PLAYER_VERSION` from `.env` unless they mean to pin, and rebuild the config cache; later upgrades then move the pin by themselves |
| `v0.11.0` | 1.22.x through 1.27.x, pinned at 1.27.1 (`player.player_version`) | `tests/Fixtures/wire/1.27.1/` retained | Partner embeds: a named partner frames a media on its own domain, with server-side revocation and per-partner attribution (a signed beacon proof sets `scarlett_views.partner_ref`); no player change, the pin stays 1.27.1. Two migrations (`scarlett-migrations-partners`, `scarlett-migrations-partner-ref`); the full `scarlett-migrations` folder holds 12 files (was 10) |
| `v0.12.0` | 1.22.x through 1.28.x, pinned at 1.28.1 (`player.player_version`, was 1.27.1) | `tests/Fixtures/wire/1.28.1/` (captured from the `v1.28.1` player source by the capture harness on 2026-12-01, 35 files; the 1.27.1 set is retained) | Verified against the published npm 1.28.1 embed, chapters and share packages: the embed attribute README keeps every `data-*` name of 1.27.1, `normaliseChapters()` and `buildEmbedSnippet()` are textually unchanged from 1.27.1, and the published bundles are in `tests/Fixtures/player/1.28.1/`. Addon activation: on a plain pin of 1.28.0 or later the component and the embed page load `embed.addon.analytics`, `embed.addon.share` and `embed.addon.media-session` as configured, so at the new default the Video and Audio builds start sending beacons with no config edit, the package embed page moves its beacons on the Full build from the bundled analytics to the addon (the same beacons on the Full build only) and on a Video `embed_bundle` starts beaconing when analytics is enabled and a beacon URL is configured, on a pin of 1.28.0 or later (an Audio bundle does not start the page at all), and the privacy flags carry on the Video and Audio builds from 1.28.0. Zero migrations. 1.28.1 changes no key and no event on the wire (three metrics vary only in integer versus decimal representation, and the destroy manifest drops one `seeking` entry); the capture runs headless Chromium on MSE with a native MP4 scenario only, so native iOS HLS deferred load, pause release, stall nudge and failed reload still need device captures |
| `v0.12.1` | 1.22.x through 1.28.x, pinned at 1.28.3 (`player.player_version`, was 1.28.1) | `tests/Fixtures/wire/1.28.3/` (captured from the `v1.28.3` player source by the capture harness on 2026-12-23; the 1.28.1 set is retained) | Verified against the published npm 1.28.3 embed, chapters and share packages and the CDN `v1.28.3/` files (byte-identical). Zero migrations, no new setting. Player changes the package documents: the hide heartbeat fires at most once per 5 s; the terminal stall error's `attempts` now counts stall reconnects; and the 1.28.2 caption fixes (a long native HLS pause keeps the caption choice; players sharing a saved style key no longer overwrite each other). The 1.28.2+ analytics transport drops beacons on a 429, 5xx or network error and stops sending for 300 s after 5 consecutive failures, so the CORS recipe must expose `Retry-After` (see the recipe above) |

Player 1.19.3's `rebufferGraceMs: 0` restores immediate rebuffer counting. Its
`rebufferStart.timestamp` is the send time, not backdated to the first `waiting`;
confirmed stall durations include the grace. This is player behaviour, not a new PHP
config key or embed `data-*` attribute.

Two contract rules keep the package and the player from drifting:

- **Additive tolerance.** Unknown top-level beacon keys are stored in `custom`, never
  rejected, so upgrading the player ahead of the package never breaks ingest.
- **Batching remains unsupported.** Keep the player's `batch` option (from 1.20.0) disabled. Both an array
  body and `{ batch: 1, sentAt, events }` receive 422. This release does not emit
  `data-analytics-batch` or enable batching. A batch-capable ingest must be implemented
  and tested before opting in; accepting both shapes is a separately versioned contract.

The 1.19.1 wire fixture set is fully captured and kept as the replay for 1.19.x players.
The 1.19.3 and `1.22.0-derived` beacon fixtures are derived from the analytics source
and explicitly marked `derived (recapture owed)`; they do not claim a captured transport
(the 1.22.0 set was re-verified against the published source). The share-built embed
iframe fixture is also derived: the capture harness has no share scenario, so its JSON was
edited by hand to the 1.28.3 version fields (`_about` and `playerVersion`), and the share
plugin's snippet template was checked to match the published 1.28.3 share plugin
(`buildEmbedSnippet()` in its `dist/index.js`, textually identical to the 1.28.1 function).

The embed bundle location follows `player.embed_bundle`, a template defaulting to
`{cdn_url}/v{player_version}/embed.js`: the player CDN serves one directory per release
(for example, `v1.28.3/`) and no `/latest/` alias yet, so the embed bundle is always the pinned version.

## Development

```bash
composer install
vendor/bin/pest                                  # all groups; browser and integration skip without their tools
vendor/bin/pest --parallel                       # the same, one process per core
SCARLETT_BROWSER=1 vendor/bin/pest --group=browser
vendor/bin/pest --group=integration              # needs ffmpeg and ffprobe on PATH
composer lint                                    # pint --test
composer analyse                                 # phpstan level 8
```

The suite runs on in-memory SQLite. The `database` group (the beacon store and the clips
relation) also runs on MySQL and Postgres in CI, because the merge SQL is dialect-specific.
To run it locally, point the `DB_*` variables at a server and pass `--parallel`: each worker
then creates and uses its own database, `DB_DATABASE` suffixed with its worker number.
The worker databases are kept between runs and reused, so two runs at the same time against
one server need different `DB_DATABASE` values.

```bash
DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3306 DB_DATABASE=scarlett DB_USERNAME=root DB_PASSWORD=secret \
    vendor/bin/pest --parallel --group=database
```

### Browser tests

The `browser` group needs Node 20 or later, `openssl` and Playwright's Chromium (`npm install`, then
`npm run browser:install`). It serves the page on `127.0.0.1:8001`, the ingest on `127.0.0.1:8002`
and a TLS proxy for the beacon origin on `127.0.0.1:8443`. See [`tests/Browser/README.md`](tests/Browser/README.md)
for what each origin is for and how to run the proxy by hand.

## License

MIT. See [LICENSE](LICENSE).
