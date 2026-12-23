<?php

declare(strict_types=1);

use Hei\ScarlettPlayer\Data\MediaSource;
use Hei\ScarlettPlayer\Tests\TestCase;
use Illuminate\Foundation\Http\Events\RequestHandled;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\URL;
use Pest\Browser\Drivers\LaravelHttpServer;
use Pest\Browser\ServerManager;
use Symfony\Component\Process\Process;

/*
 * The two-origin beacon test: the real analytics plugin from the
 * pinned @scarlett-player/embed 1.28.3 bundle, in Chromium, beaconing cross-origin to
 * this package's ingest over HTTPS, with beacons.key set and apiKey configured in
 * every case.
 *
 * Origins. The page is served by the browser plugin's in-process server (Pest's
 * visit() always rewrites onto it), http://127.0.0.1:<port>. The page gives the
 * plugin beaconUrl https://127.0.0.1:<free port>, the TLS proxy (support/tls-proxy.mjs),
 * which forwards to that same in-process app. A different scheme and port is a
 * different origin, so every beacon is cross-origin and preflights, and the plugin
 * sees an https beaconUrl, the only kind it sends its key to (helpers.ts
 * isHttpsUrl(), no localhost exception). Serving the ingest in-process means each
 * case sets its own CORS config and reads the store directly; the proxy is
 * transparent (TlsProxySmokeTest proves it), so the browser sees the ingest's own
 * CORS headers.
 *
 * Assertions: (1) in-session beacons arrive with X-API-Key; (2) with the credentialed
 * recipe the unload viewEnd arrives with the key from ?api_key= and is stored;
 * (3) with supports_credentials false the unload viewEnd never arrives while (1)
 * still holds; (4) the analytics addon, loaded after the bundle the way the package's
 * own views order them, is the copy that serves the beacons: it registered through
 * ScarlettPlayer.use('analytics') and the 1.28.3 deprecation notice for the bundled
 * copy never appears; (5) without the addon the Full bundle's own analytics still
 * beacons and the notice does appear; (6) the real Blade component starts the Audio
 * build with data-type="audio" and beacons through the addon.
 *
 * The 1.28.3 Full build still bundles the analytics plugin but deprecates it: a
 * player that uses the bundled copy warns once per page (create-embed.ts
 * noticeDeprecatedBundled, "is bundled in this build until 2.0.0", a string in the
 * published bundle bytes). Loading the addon replaces the bundled creator silently
 * (create-embed.ts use(): a deprecated-bundled name is replaced and recorded, so the
 * notice stays quiet). The page records every use() call and every console.warn on
 * window.__scarlett in an inline script between the bundle and the addon, so the
 * test reads both after the player has been created.
 *
 * The unload is fired as the plugin's own `pagehide` handler on the LIVE page, then
 * the page navigates away. Navigating first was flaky, for a reason outside this
 * package: the unload beacon is a Blob typed application/json, so it preflights, and
 * when a same-site navigation tears the document down while that preflight is in
 * flight, Chromium (HeadlessChrome 153) sometimes drops the POST after a successful
 * preflight (7 of 20 runs; 1 of 20 cross-site; 0 of 20 on a live page, all through
 * the same proxy, 2026-09-27). That is a real-world delivery loss the player owns
 * (README Beacons); here it only made the CORS assertion depend on teardown timing.
 * On a live page the beacon still goes out through navigator.sendBeacon with
 * credentials include and ?api_key=, and its preflight gets the same CORS verdict, so
 * both cases prove the recipe and nothing else: case 3's absence can only be CORS.
 */

const CORS_VIDEO = 'video-browser';
const CORS_AUDIO = 'audio-browser';

/**
 * The plan's config/cors.php block for an ingest on the default prefix.
 *
 * @return array<string, mixed>
 */
function corsBrowserRecipe(string $pageOrigin, bool $credentials): array
{
    return [
        'paths' => ['api/scarlett/beacons'],
        'allowed_methods' => ['POST', 'OPTIONS'],
        'allowed_origins' => [$pageOrigin],
        'allowed_origins_patterns' => [],
        'allowed_headers' => ['Content-Type', 'X-API-Key'],
        'exposed_headers' => ['Retry-After'],
        'max_age' => 0,
        'supports_credentials' => $credentials,
    ];
}

/**
 * Start the TLS proxy in front of the in-process app, after regenerating the cert.
 */
/**
 * A free local port for this test's proxy. A fixed 8443 could be held by a proxy
 * orphaned when an earlier run was killed, or be the target of a previous run's
 * Chromium still sending heartbeats: the new proxy would then fail to bind and the
 * page's beacons would go to the stale one.
 */
function corsFreePort(): int
{
    $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);

    if ($socket === false) {
        throw new RuntimeException("No free port for the TLS proxy: {$errstr}");
    }

    $name = (string) stream_socket_get_name($socket, false);
    fclose($socket);

    return (int) substr($name, strrpos($name, ':') + 1);
}

function corsStartProxy(string $listen, int $targetPort): Process
{
    $root = dirname(__DIR__, 2);

    (new Process(['sh', __DIR__.'/support/make-cert.sh'], $root))->mustRun();

    $proxy = new Process(['node', __DIR__.'/support/tls-proxy.mjs'], $root, [
        'SCARLETT_PROXY_LISTEN' => $listen,
        'SCARLETT_PROXY_TARGET' => "http://127.0.0.1:{$targetPort}",
        // stderr only; attached to a failing assertion (corsDiagnostics()).
        'SCARLETT_PROXY_LOG' => '1',
    ]);
    $proxy->start();
    $proxy->waitUntil(fn (string $type, string $output): bool => str_contains($output, 'tls-proxy listening on'));

    // waitUntil() also returns when the process exits: a proxy that failed to bind
    // must fail the test here, by name, not as a viewStart that never arrives.
    if (! $proxy->isRunning() || ! str_contains($proxy->getOutput(), 'tls-proxy listening on')) {
        throw new RuntimeException("The TLS proxy did not start on {$listen}: ".$proxy->getErrorOutput());
    }

    return $proxy;
}

/**
 * The page: the pinned bundle, the analytics addon after it (when $addon), an mp4 the
 * native provider can load, and the analytics attributes from packages/embed/README.md.
 * The inline script between the two bundles records use() calls and console warnings,
 * so the test can tell the addon's creator from the bundled copy.
 */
function corsPage(string $proxy, bool $addon = true): string
{
    $beaconUrl = 'https://'.$proxy.'/api/scarlett/beacons';
    $key = TestCase::BEACON_KEY;
    $video = CORS_VIDEO;
    $addonScript = $addon ? '<script src="/scarlett-browser/embed.addon.analytics.umd.cjs"></script>' : '';

    return <<<HTML
        <!doctype html>
        <html>
        <head>
            <meta charset="utf-8">
            <title>Scarlett beacon origin test</title>
            <script src="/scarlett-browser/embed.umd.cjs"></script>
            <script>
                window.__scarlett = { useCalls: [], warns: [] };
                var __use = window.ScarlettPlayer.use.bind(window.ScarlettPlayer);
                window.ScarlettPlayer.use = function (name, creator) {
                    window.__scarlett.useCalls.push(name);
                    return __use(name, creator);
                };
                var __warn = console.warn;
                console.warn = function () {
                    window.__scarlett.warns.push([].slice.call(arguments).join(' '));
                    return __warn.apply(console, arguments);
                };
            </script>
            {$addonScript}
        </head>
        <body>
            <div id="player" data-scarlett-player
                data-src="/scarlett-browser/blank.webm"
                data-analytics-beacon-url="{$beaconUrl}"
                data-analytics-video-id="{$video}"
                data-analytics-api-key="{$key}"></div>
        </body>
        </html>
        HTML;
}

/**
 * The page's record of addon use() calls and console warnings. The browser plugin
 * returns the evaluated object; the JSON round trip normalises array versus object.
 *
 * @return array{useCalls: list<string>, warns: list<string>}
 */
function corsSignals(object $page): array
{
    $decoded = json_decode((string) json_encode($page->script('() => window.__scarlett'), JSON_THROW_ON_ERROR), true);

    if (! is_array($decoded)) {
        throw new RuntimeException('The page signal script returned no object: the browser plugin may not return script results.');
    }

    return $decoded;
}

/**
 * The Audio page as the browser rendered it: every script[src] in document order,
 * plus the player div's analytics attributes. Reading the DOM, not the captured
 * response, means the assertion sees exactly what the player loaded, so it cannot
 * race the RequestHandled listener or depend on attribute order in the source.
 *
 * @return array{scripts: list<string>, beaconUrl: ?string, dataType: ?string}
 */
function corsAudioPage(object $page): array
{
    $decoded = json_decode((string) json_encode($page->script('() => {
        const player = document.querySelector("[data-scarlett-player]");
        return {
            scripts: Array.from(document.querySelectorAll("script[src]")).map((s) => s.src),
            beaconUrl: player ? player.getAttribute("data-analytics-beacon-url") : null,
            dataType: player ? player.getAttribute("data-type") : null,
        };
    }'), JSON_THROW_ON_ERROR), true);

    if (! is_array($decoded)) {
        throw new RuntimeException('The audio page script returned no object: the browser plugin may not return script results.');
    }

    return $decoded;
}

/**
 * Fire the analytics plugin's unload path on the live page: its pagehide listener
 * calls sendUnloadBeacon(), i.e. navigator.sendBeacon with ?api_key=.
 */
function corsFireUnload(object $page): void
{
    $page->script('() => { window.dispatchEvent(new PageTransitionEvent("pagehide", { persisted: false })); }');
}

/**
 * What the ingest and the proxy saw, for a failing assertion's message.
 */
function corsDiagnostics(object $test): string
{
    return 'ingest saw '.json_encode($test->seen->getArrayCopy()).'; proxy log: '.$test->proxy->getErrorOutput();
}

/**
 * Poll while the browser plugin's event loop keeps serving requests.
 */
function corsWaitFor(object $page, Closure $condition, float $seconds): bool
{
    $deadline = microtime(true) + $seconds;

    while (microtime(true) < $deadline) {
        if ($condition()) {
            return true;
        }

        $page->wait(0.2);
    }

    return $condition();
}

beforeEach(function (): void {
    $this->usesMigrations();
    config()->set('queue.default', 'sync');

    $fixtures = dirname(__DIR__).'/Fixtures/player';

    $this->proxyAddress = '127.0.0.1:'.corsFreePort();

    Route::get('/scarlett-browser/page', fn () => response(corsPage($this->proxyAddress), 200, ['Content-Type' => 'text/html; charset=utf-8']));
    Route::get('/scarlett-browser/page-no-addon', fn () => response(corsPage($this->proxyAddress, addon: false), 200, ['Content-Type' => 'text/html; charset=utf-8']));
    Route::get('/scarlett-browser/away', fn () => response('<!doctype html><title>away</title>', 200, ['Content-Type' => 'text/html']));
    Route::get('/scarlett-browser/embed.umd.cjs', fn () => response()->file($fixtures.'/1.28.3/embed.umd.cjs', ['Content-Type' => 'application/javascript']));
    Route::get('/scarlett-browser/embed.addon.analytics.umd.cjs', fn () => response()->file($fixtures.'/1.28.3/embed.addon.analytics.umd.cjs', ['Content-Type' => 'application/javascript']));
    Route::get('/scarlett-browser/embed.audio.umd.cjs', fn () => response()->file($fixtures.'/1.28.3/embed.audio.umd.cjs', ['Content-Type' => 'application/javascript']));
    // VP9/WebM, not H.264: headless Chromium has no proprietary codecs, and from 1.17.0
    // the player refuses an mp4 it cannot play with a fatal error, whose viewEnd
    // (exitType error, sent by fetch) ends the view before the unload path runs.
    Route::get('/scarlett-browser/blank.webm', fn () => response()->file($fixtures.'/blank.webm', ['Content-Type' => 'video/webm']));

    // The Audio startup case: the real Blade component in embed mode, the served Audio
    // bundle, analytics on, data-type="audio" passed through to the player div. The
    // beacon route URL is forced onto the proxy so the player sees an https beaconUrl.
    $audioProxyOrigin = 'https://'.$this->proxyAddress;
    Route::get('/scarlett-browser/audio', function () use ($audioProxyOrigin): string {
        URL::forceRootUrl($audioProxyOrigin);
        URL::forceScheme('https');

        $media = new MediaSource(
            id: CORS_AUDIO,
            playbackUrl: $this->pageOrigin.'/scarlett-browser/blank.webm',
            isLive: false,
            isProtected: false,
            duration: 1.0,
        );

        return Blade::render('<x-scarlett-player :media="$media" analytics data-type="audio" />', ['media' => $media]);
    });

    // Every beacon request as the ingest saw it: method, key transport, event, status.
    $this->seen = new ArrayObject;
    Event::listen(RequestHandled::class, function (RequestHandled $handled): void {
        if (! str_ends_with($handled->request->path(), 'scarlett/beacons')) {
            return;
        }

        $body = json_decode($handled->request->getContent(), true);

        $this->seen->append([
            'method' => $handled->request->getMethod(),
            'origin' => $handled->request->headers->get('Origin'),
            'header' => $handled->request->headers->get('X-API-Key'),
            'query' => $handled->request->query('api_key'),
            'event' => is_array($body) ? ($body['event'] ?? null) : null,
            'status' => $handled->response->getStatusCode(),
        ]);
    });

    $server = ServerManager::instance()->http();
    assert($server instanceof LaravelHttpServer);

    $this->pageOrigin = 'http://127.0.0.1:'.$server->port;
    $this->proxy = corsStartProxy($this->proxyAddress, $server->port);
});

afterEach(function (): void {
    URL::forceRootUrl(null);

    // Unset when the group skipped before beforeEach ran (tests/Pest.php).
    if (isset($this->proxy)) {
        $this->proxy->stop(5, SIGTERM);
    }
});

/**
 * Requests from this test's page only: a previous run's Chromium can still be
 * sending heartbeats for a few seconds after it ended.
 *
 * @return list<array{method: string, origin: ?string, header: ?string, query: mixed, event: mixed, status: int}>
 */
function corsSeen(object $test, string $method, ?string $event): array
{
    return array_values(array_filter(
        $test->seen->getArrayCopy(),
        fn (array $request): bool => $request['origin'] === $test->pageOrigin
            && $request['method'] === $method
            && $request['event'] === $event,
    ));
}

it('receives the unload viewEnd with the key from ?api_key= under the credentialed CORS recipe', function (): void {
    config()->set('cors', corsBrowserRecipe($this->pageOrigin, credentials: true));

    $page = visit('/scarlett-browser/page', ['ignoreHTTPSErrors' => true]);

    // (1) The in-session viewStart: fetch, key in the X-API-Key header, stored.
    expect(corsWaitFor($page, fn (): bool => corsSeen($this, 'POST', 'viewStart') !== [], 15))->toBeTrue();

    $viewStart = corsSeen($this, 'POST', 'viewStart')[0];

    expect($viewStart['header'])->toBe(TestCase::BEACON_KEY)
        ->and($viewStart['query'])->toBeNull()
        ->and($viewStart['status'])->toBe(204);

    // (4) The addon, not the bundled copy, serves the beacons: it registered through
    // use('analytics') before the player was created, and the 1.28.3 deprecation
    // notice for the bundled copy never appeared.
    $signals = corsSignals($page);

    expect($signals['useCalls'])->toContain('analytics')
        ->and(array_filter($signals['warns'], fn (string $warn): bool => str_contains($warn, 'is bundled in this build until 2.0.0')))->toBe([]);

    // (2) The plugin's unload path: sendBeacon, no header, key on the URL.
    corsFireUnload($page);

    expect(corsWaitFor($page, fn (): bool => corsSeen($this, 'POST', 'viewEnd') !== [], 15))
        ->toBeTrue('The unload viewEnd never arrived: '.corsDiagnostics($this));

    $viewEnd = corsSeen($this, 'POST', 'viewEnd')[0];

    expect($viewEnd['header'])->toBeNull()
        ->and($viewEnd['query'])->toBe(TestCase::BEACON_KEY)
        ->and($viewEnd['status'])->toBe(204);

    $view = DB::table('scarlett_views')->where('video_id', CORS_VIDEO)->sole();

    expect($view->ended_at)->not->toBeNull()
        ->and($view->exit_type)->toBe('abandoned')
        ->and($view->player_version)->toBe('1.28.3')
        ->and(DB::table('scarlett_beacon_events')->where('event', 'viewEnd')->count())->toBe(1);

    // Player 1.22.0: the unload viewEnd carries the full field set (no longer a subset),
    // and a native source that never reports a bitrate sends null, not 0.
    $raw = json_decode((string) DB::table('scarlett_beacon_events')->where('event', 'viewEnd')->value('payload'), true);
    expect($raw)->toHaveKeys(['qoeScore', 'qoeVersion', 'rebufferRatio', 'completionRate', 'pauseDuration', 'seekCount', 'elementSeekCount', 'reconnectCount', 'reconnectDuration', 'warningCount'])
        ->and($raw['qoeVersion'])->toBe(3)
        ->and($raw)->not->toHaveKeys(['avgBitrate', 'maxBitrate'])
        ->and($view->avg_bitrate)->toBeNull()
        ->and($view->max_bitrate)->toBeNull()
        ->and((int) $view->reconnect_count)->toBe(0);

    // Player 1.27.0: the unload viewEnd says why the view did or did not play. The page
    // never asks the player to play, so this is the real 'never' state, and QoE v3 gives
    // such a view no score (null), not the near-100 an older player gave it.
    expect($raw['startState'])->toBe('never')
        ->and($view->start_state)->toBe('never')
        ->and($raw['qoeScore'])->toBeNull()
        ->and($view->qoe_score)->toBeNull();

    // Player 1.23.0 and later: the unload viewEnd says its gauges are percentages, and
    // the canonical gauge columns are stamped by it.
    expect($raw['gaugeScale'])->toBe('percent')
        ->and($view->completion_ratio_at)->not->toBeNull()
        ->and($view->rebuffer_fraction_at)->not->toBeNull();

    // Then the page really leaves. The plugin's guard (session.viewEnd) sends no second
    // unload beacon, so exactly one viewEnd is ever stored.
    $page->navigate('/scarlett-browser/away');
    corsWaitFor($page, fn (): bool => count(corsSeen($this, 'POST', 'viewEnd')) > 1, 2);

    expect(corsSeen($this, 'POST', 'viewEnd'))->toHaveCount(1)
        ->and(DB::table('scarlett_beacon_events')->where('event', 'viewEnd')->count())->toBe(1);
});

it('never receives the unload viewEnd when supports_credentials is false, while in-session beacons still arrive', function (): void {
    config()->set('cors', corsBrowserRecipe($this->pageOrigin, credentials: false));

    $page = visit('/scarlett-browser/page', ['ignoreHTTPSErrors' => true]);

    // (1) still holds: fetch uses credentials same-origin, which needs no credentialed CORS.
    expect(corsWaitFor($page, fn (): bool => corsSeen($this, 'POST', 'viewStart') !== [], 15))->toBeTrue()
        ->and(corsSeen($this, 'POST', 'viewStart')[0]['header'])->toBe(TestCase::BEACON_KEY);

    corsFireUnload($page);

    // The browser tries: the unload beacon's preflight, key on the URL, reaches the
    // ingest. On a live page nothing else can stop the POST that follows it.
    $unloadPreflight = fn (): array => array_filter(
        corsSeen($this, 'OPTIONS', null),
        fn (array $request): bool => $request['query'] === TestCase::BEACON_KEY,
    );

    expect(corsWaitFor($page, fn (): bool => $unloadPreflight() !== [], 15))
        ->toBeTrue('The unload preflight never arrived: '.corsDiagnostics($this));

    // (3) sendBeacon sends with credentials include: the preflight answer lacks
    // Access-Control-Allow-Credentials, so the browser never sends the POST. The
    // positive case sees it within milliseconds of the preflight; 5 s is generous.
    corsWaitFor($page, fn (): bool => corsSeen($this, 'POST', 'viewEnd') !== [], 5);

    expect(corsSeen($this, 'POST', 'viewEnd'))->toBe([], corsDiagnostics($this))
        ->and(DB::table('scarlett_beacon_events')->where('event', 'viewEnd')->count())->toBe(0)
        ->and(DB::table('scarlett_views')->where('video_id', CORS_VIDEO)->sole()->ended_at)->toBeNull();
});

it('still beacons from the Full bundle without the addon, and the bundle says its analytics is deprecated', function (): void {
    config()->set('cors', corsBrowserRecipe($this->pageOrigin, credentials: true));

    $page = visit('/scarlett-browser/page-no-addon', ['ignoreHTTPSErrors' => true]);

    // (5) The bundled copy still sends: the fallback is not a silent loss of beacons.
    expect(corsWaitFor($page, fn (): bool => corsSeen($this, 'POST', 'viewStart') !== [], 15))
        ->toBeTrue(corsDiagnostics($this))
        ->and(corsSeen($this, 'POST', 'viewStart')[0]['header'])->toBe(TestCase::BEACON_KEY);

    $signals = corsSignals($page);

    // The 1.28.3 Full build warns once per page that its bundled analytics is on its
    // way out (create-embed.ts noticeDeprecatedBundled); the string is in the
    // published bundle bytes. No addon loaded, so nothing registered through use().
    expect(array_filter($signals['warns'], fn (string $warn): bool => str_contains($warn, 'is bundled in this build until 2.0.0')))->not->toBe([])
        ->and($signals['useCalls'])->toBe([]);
});

it('starts the Audio build from the real Blade component and beacons through the proxy', function (): void {
    config()->set('cors', corsBrowserRecipe($this->pageOrigin, credentials: true));
    config()->set('scarlett-player.player.mode', 'embed');
    config()->set('scarlett-player.player.embed_bundle', $this->pageOrigin.'/scarlett-browser/embed.audio.umd.cjs');

    $page = visit('/scarlett-browser/audio', ['ignoreHTTPSErrors' => true]);

    // (6) The component printed the Audio bundle and, after it, the analytics addon
    // from the same directory, with an https beacon URL through the proxy. The Audio
    // build carries no analytics of its own, so a beacon can only mean the addon
    // registered. Read from the browser's DOM (corsAudioPage) instead of the captured
    // response: the listener that filled $this->audioPage could still be empty when
    // visit() returned, and the served HTML may differ from the source string (nonce,
    // attribute order, host or scheme). Script srcs are compared by path suffix, not
    // the whole origin string.
    $audio = corsAudioPage($page);

    $audioBundle = array_search(true, array_map(
        fn (string $src): bool => str_ends_with($src, '/scarlett-browser/embed.audio.umd.cjs'),
        $audio['scripts'],
    ), true);
    $addon = array_search(true, array_map(
        fn (string $src): bool => str_ends_with($src, '/scarlett-browser/embed.addon.analytics.umd.cjs'),
        $audio['scripts'],
    ), true);

    expect($audioBundle)->not->toBeFalse('The Audio bundle script is missing from the DOM: '.json_encode($audio['scripts']))
        ->and($addon)->not->toBeFalse('The analytics addon script is missing from the DOM: '.json_encode($audio['scripts']))
        ->and($addon > $audioBundle)->toBeTrue('The analytics addon must load after the Audio bundle: '.json_encode($audio['scripts']))
        ->and($audio['beaconUrl'])->not->toBeNull('The player div has no data-analytics-beacon-url: '.json_encode($audio))
        ->and(str_starts_with((string) $audio['beaconUrl'], 'https://'))->toBeTrue('The beacon URL must be https: '.json_encode($audio))
        ->and(str_contains((string) $audio['beaconUrl'], $this->proxyAddress))->toBeTrue('The beacon URL must go through the proxy: '.json_encode($audio))
        ->and(str_ends_with((string) $audio['beaconUrl'], '/api/scarlett/beacons'))->toBeTrue('The beacon URL must target the ingest path: '.json_encode($audio))
        ->and($audio['dataType'])->toBe('audio');

    // The player started: its viewStart reached the ingest with the key in the header.
    expect(corsWaitFor($page, fn (): bool => corsSeen($this, 'POST', 'viewStart') !== [], 15))
        ->toBeTrue('The audio player never started: '.corsDiagnostics($this));

    $viewStart = corsSeen($this, 'POST', 'viewStart')[0];

    expect($viewStart['header'])->toBe(TestCase::BEACON_KEY)
        ->and($viewStart['status'])->toBe(204);

    $view = DB::table('scarlett_views')->where('video_id', CORS_AUDIO)->sole();

    expect($view->player_version)->toBe('1.28.3');
});
