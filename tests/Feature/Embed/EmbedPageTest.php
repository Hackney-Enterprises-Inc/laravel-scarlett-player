<?php

declare(strict_types=1);

use Hei\ScarlettPlayer\Data\MediaSource;
use Hei\ScarlettPlayer\Facades\ScarlettPlayer;
use Hei\ScarlettPlayer\Http\Middleware\ValidateEmbedSignature;
use Hei\ScarlettPlayer\Tests\Fixtures\Provider\ArrayResolver;
use Hei\ScarlettPlayer\Tests\TestCase;
use Illuminate\Support\Facades\Route;

beforeEach(function (): void {
    $this->withScarlettConfig(['media.resolver' => ArrayResolver::class]);
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');

    ScarlettPlayer::fake()->withMedia(
        ArrayResolver::source('video-1'),
        ArrayResolver::source('paid-1', isProtected: true),
        new MediaSource(
            id: 'branded',
            playbackUrl: 'https://media.example.test/branded.m3u8',
            isLive: false,
            isProtected: false,
            duration: 60.0,
            title: 'Fight night',
            poster: 'https://img.example.test/fight.jpg',
            meta: ['brand_color' => '#e50914', 'brand_text_color' => '#ffffff'],
        ),
        new MediaSource(
            id: 'live-1',
            playbackUrl: 'https://media.example.test/live.m3u8',
            isLive: true,
            isProtected: false,
            duration: null,
        ),
    );
});

it('registers the embed page at embed.route outside the prefix, with the signature middleware', function (): void {
    $route = Route::getRoutes()->getByName('scarlett.embed.show');

    expect($route)->not->toBeNull()
        ->and($route->uri())->toBe('v/{uuid}')
        ->and($route->gatherMiddleware())->toBe(['web', ValidateEmbedSignature::class]);
});

it('serves unprotected media without a signature, in the embed bundle', function (): void {
    $response = $this->get('/v/video-1');

    $response->assertOk()
        ->assertSee('data-src="https://media.example.test/video-1.m3u8"', false)
        ->assertSee('<script src="https://cdn.example.test/scarlett-player/v'.config('scarlett-player.player.player_version').'/embed.js" type="module"></script>', false)
        ->assertSee('<meta name="robots" content="noindex, nofollow">', false)
        ->assertHeader('X-Robots-Tag', 'noindex, nofollow')
        ->assertHeader('Content-Security-Policy', 'frame-ancestors *');
});

it('carries Open Graph tags and the brand colour from the media meta', function (): void {
    $this->get('/v/branded')
        ->assertOk()
        ->assertSee('<meta property="og:title" content="Fight night">', false)
        ->assertSee('<meta property="og:image" content="https://img.example.test/fight.jpg">', false)
        ->assertSee('<meta property="og:type" content="video.other">', false)
        ->assertSee('<meta name="theme-color" content="#e50914">', false)
        ->assertSee('data-brand-color="#e50914"', false)
        ->assertSee('data-brand-text-color="#ffffff"', false);
});

it('builds frame-ancestors from embed.allowed_domains, subdomains included', function (): void {
    config()->set('scarlett-player.embed.allowed_domains', ['host.test', '.partner.example']);

    $this->get('/v/video-1')
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'self' host.test *.host.test partner.example *.partner.example");
});

it('honours autoplay, muted and a valid startTime from the query', function (): void {
    $this->get('/v/video-1?autoplay=1&startTime=42')
        ->assertOk()
        ->assertSee('data-autoplay="true"', false)
        ->assertSee('data-muted="true"', false)
        ->assertSee('data-start-time="42"', false);
});

it('drops a startTime that is negative or not a number', function (string $value): void {
    $this->get('/v/video-1?startTime='.urlencode($value))
        ->assertOk()
        ->assertDontSee('data-start-time', false);
})->with(['-5', 'abc', '1e999x']);

it('ignores startTime on live media', function (): void {
    $this->get('/v/live-1?startTime=30')->assertOk()->assertDontSee('data-start-time', false);
});

it('drops a shareUrl that is not an absolute http(s) URL, even with no allowed domains', function (string $value): void {
    $this->get('/v/video-1?shareUrl='.urlencode($value))
        ->assertOk()
        ->assertDontSee('data-share-url', false)
        ->assertDontSee(e($value), false);
})->with(['javascript:alert(1)', '/relative/page', 'ftp://host.test/file']);

it('adds share with this page as the embed base when shareUrl is valid', function (): void {
    $this->get('/v/video-1?shareUrl='.urlencode('https://anywhere.test/watch'))
        ->assertOk()
        ->assertSee('data-share-url="https://anywhere.test/watch"', false)
        ->assertSee('data-embed-base-url="http://localhost/v/video-1"', false);
});

it('answers 404 for unknown media', function (): void {
    $this->get('/v/nope')->assertNotFound();
});

it('requires a signature for protected media', function (): void {
    $this->get('/v/paid-1')->assertForbidden();
});

it('requires a signature for every embed when always_sign is on', function (): void {
    config()->set('scarlett-player.embed.always_sign', true);

    $this->get('/v/video-1')->assertForbidden();
    $this->get(ScarlettPlayer::embedUrl('video-1'))->assertOk();
});

it('checks a signature that is present even on unprotected media', function (): void {
    $this->get('/v/video-1?signature=forged')->assertForbidden();
});

it('rejects a signed URL with a signed parameter added', function (): void {
    $this->get(ScarlettPlayer::embedUrl('paid-1').'&poster=https://evil.example.net/x.jpg')->assertForbidden();
});

it('rejects an expired signed URL and accepts it before expiry', function (): void {
    $url = ScarlettPlayer::embedUrl('paid-1', now()->addMinutes(5));

    $this->get($url)->assertOk();

    $this->travel(6)->minutes();

    $this->get($url)->assertForbidden();
});

it('drops a shareUrl that parse_url and a browser would read differently', function (string $value): void {
    config()->set('scarlett-player.embed.allowed_domains', ['host.test']);

    $this->get('/v/video-1?shareUrl='.rawurlencode($value))
        ->assertOk()
        ->assertDontSee('data-share-url', false)
        ->assertDontSee('evil.test', false);
})->with([
    'backslash before userinfo' => 'https://evil.test\@host.test/',
    'literal backslash-t' => 'https://evil.test\t.host.test/',
    'real tab' => "https://evil.test\t.host.test/",
    'space' => 'https://evil.test .host.test/',
    'control character' => "https://evil.test\x01.host.test/",
]);

it('drops a shareUrl carrying userinfo, even on an allowed host', function (string $value): void {
    config()->set('scarlett-player.embed.allowed_domains', ['host.test']);

    $this->get('/v/video-1?shareUrl='.rawurlencode($value))
        ->assertOk()
        ->assertDontSee('data-share-url', false);
})->with([
    'user' => 'https://evil@host.test/watch',
    'user and password' => 'https://evil:pw@host.test/watch',
]);

it('accepts a startTime of plain seconds only', function (string $value, ?string $expected): void {
    $response = $this->get('/v/video-1?startTime='.rawurlencode($value))->assertOk();

    $expected === null
        ? $response->assertDontSee('data-start-time', false)
        : $response->assertSee('data-start-time="'.$expected.'"', false);
})->with([
    'whole' => ['42', '42'],
    'decimal' => ['42.5', '42.5'],
    'sign' => ['+5', null],
    'exponent' => ['1e9', null],
    'hex' => ['0x1A', null],
    'trailing dot' => ['5.', null],
]);

it('still 403s an expired signature that carries a valid startTime and shareUrl', function (): void {
    $url = ScarlettPlayer::embedUrl('paid-1', now()->addMinutes(5));

    $this->travel(6)->minutes();

    $this->get($url.'&startTime=30&shareUrl='.rawurlencode('https://host.test/watch'))->assertForbidden();
});

it('never lets expires or signature into unsigned_params', function (): void {
    config()->set('scarlett-player.embed.unsigned_params', ['startTime', 'shareUrl', 'expires', 'signature']);

    $url = ScarlettPlayer::embedUrl('paid-1', now()->addMinutes(5));
    $stripped = preg_replace('/expires=\d+&/', '', $url);

    expect($stripped)->not->toContain('expires=');

    $this->get($stripped)->assertForbidden();
    $this->get($url)->assertOk();
});

it('normalises allowed_domains into bare hosts for the CSP and the shareUrl check', function (): void {
    config()->set('scarlett-player.embed.allowed_domains', ['https://Host.test:443/path', '*.partner.example']);

    $this->get('/v/video-1?shareUrl='.rawurlencode('https://www.partner.example/w'))
        ->assertOk()
        ->assertHeader('Content-Security-Policy', "frame-ancestors 'self' host.test *.host.test partner.example *.partner.example")
        ->assertSee('data-share-url="https://www.partner.example/w"', false);
});

it('beacons from the embed page when the ingest and its key are configured', function (): void {
    $response = $this->get('/v/video-1')
        ->assertOk()
        ->assertSee('data-analytics-beacon-url="'.route('scarlett.beacons.store').'"', false)
        ->assertSee('data-analytics-video-id="video-1"', false)
        ->assertSee('data-analytics-api-key="'.TestCase::BEACON_KEY.'"', false);

    // The default pin (1.28.1) loads the analytics addon after the bundle.
    $base = 'https://cdn.example.test/scarlett-player/v'.config('scarlett-player.player.player_version');

    expect(embedPageScripts((string) $response->getContent()))->toBe(["{$base}/embed.js", "{$base}/embed.addon.analytics.js"]);
});

it('renders the embed page with a configured heartbeat interval, which embed mode leaves out', function (): void {
    config()->set('scarlett-player.player.heartbeat_interval', 5);

    $response = $this->get('/v/video-1')->assertOk()->assertSee('data-analytics-video-id="video-1"', false);

    // The page builds through withAnalytics() in embed mode, where the bundle has no
    // attribute for the interval: nothing is emitted and the player default applies.
    expect($response->getContent())->not->toContain('heartbeat');
});

it('keeps clips off the embed page, which has no session or csrf meta tag of the host', function (): void {
    // The default pin (1.28.1) loads the analytics, share and media-session addons, never clips.
    expect(config('scarlett-player.player.player_version'))->toBe('1.28.1');

    $content = (string) $this->get('/v/branded?shareUrl='.urlencode('https://anywhere.test/watch'))->assertOk()->getContent();
    $base = 'https://cdn.example.test/scarlett-player/v1.28.1';

    expect($content)->not->toContain('data-clips-')
        ->and($content)->not->toContain('data-chapters')
        ->and($content)->not->toContain('embed.addon.clips')
        ->and($content)->not->toContain('embed.addon.chapters')
        ->and(embedPageScripts($content))->toBe([
            "{$base}/embed.js",
            "{$base}/embed.addon.analytics.js",
            "{$base}/embed.addon.share.js",
            "{$base}/embed.addon.media-session.js",
        ]);

    // An explicit pin below 1.28.0 loads the bundle and no addon at all.
    config()->set('scarlett-player.player.player_version', '1.27.1');

    $content = (string) $this->get('/v/branded?shareUrl='.urlencode('https://anywhere.test/watch'))->assertOk()->getContent();

    expect($content)->not->toContain('data-clips-')
        ->and($content)->not->toContain('embed.addon.')
        ->and(embedPageScripts($content))->toBe(['https://cdn.example.test/scarlett-player/v1.27.1/embed.js']);
});

/**
 * The src of every script tag on the page, in document order.
 *
 * @return list<string>
 */
function embedPageScripts(string $html): array
{
    preg_match_all('#<script src="([^"]+)"#', $html, $scripts);

    return $scripts[1];
}

it('loads the analytics addon after the bundle on a 1.28.0 pin', function (): void {
    config()->set('scarlett-player.player.player_version', '1.28.0');

    $content = (string) $this->get('/v/video-1')->assertOk()->getContent();
    $base = 'https://cdn.example.test/scarlett-player/v1.28.0';

    // video-1 has no title and the request no shareUrl: analytics is all the page needs.
    expect(embedPageScripts($content))->toBe(["{$base}/embed.js", "{$base}/embed.addon.analytics.js"])
        ->and($content)->toContain('<script src="'.$base.'/embed.js" type="module"></script>')
        ->and($content)->toContain('<script src="'.$base.'/embed.addon.analytics.js" type="module"></script>')
        ->and($content)->not->toContain('nonce=')
        ->and($content)->not->toContain('data-title');
});

it('loads the share addon only with a shareUrl and the media-session addon only for titled media, in order', function (): void {
    config()->set('scarlett-player.player.player_version', '1.28.0');

    $base = 'https://cdn.example.test/scarlett-player/v1.28.0';
    $share = '?shareUrl='.urlencode('https://anywhere.test/watch');

    expect(embedPageScripts((string) $this->get('/v/branded'.$share)->assertOk()->assertSee('data-title="Fight night"', false)->getContent()))->toBe([
        "{$base}/embed.js",
        "{$base}/embed.addon.analytics.js",
        "{$base}/embed.addon.share.js",
        "{$base}/embed.addon.media-session.js",
    ])
        ->and(embedPageScripts((string) $this->get('/v/branded')->getContent()))->toBe([
            "{$base}/embed.js",
            "{$base}/embed.addon.analytics.js",
            "{$base}/embed.addon.media-session.js",
        ])
        ->and(embedPageScripts((string) $this->get('/v/video-1'.$share)->getContent()))->toBe([
            "{$base}/embed.js",
            "{$base}/embed.addon.analytics.js",
            "{$base}/embed.addon.share.js",
        ])
        // A shareUrl the middleware dropped configures no share, so no share addon.
        ->and(embedPageScripts((string) $this->get('/v/video-1?shareUrl='.urlencode('javascript:alert(1)'))->getContent()))->toBe([
            "{$base}/embed.js",
            "{$base}/embed.addon.analytics.js",
        ]);
});

it('loads the 1.28.0 addons as classic scripts beside a UMD bundle', function (): void {
    config()->set('scarlett-player.player.player_version', '1.28.0');
    config()->set('scarlett-player.player.embed_bundle', '{cdn_url}/v{player_version}/embed.umd.cjs');

    $content = (string) $this->get('/v/branded')->assertOk()->getContent();
    $base = 'https://cdn.example.test/scarlett-player/v1.28.0';

    expect(embedPageScripts($content))->toBe([
        "{$base}/embed.umd.cjs",
        "{$base}/embed.addon.analytics.umd.cjs",
        "{$base}/embed.addon.media-session.umd.cjs",
    ])
        ->and($content)->toContain('<script src="'.$base.'/embed.addon.analytics.umd.cjs"></script>')
        ->and($content)->not->toContain('type="module"');
});

it('loads no analytics addon when the page does not beacon', function (): void {
    config()->set('scarlett-player.player.player_version', '1.28.0');
    config()->set('scarlett-player.beacons.key', '');

    expect(embedPageScripts((string) $this->get('/v/video-1')->assertOk()->getContent()))
        ->toBe(['https://cdn.example.test/scarlett-player/v1.28.0/embed.js']);
});

it('loads only the bundle on a pin below 1.28.0 or one that is not a version', function (string $pin): void {
    config()->set('scarlett-player.player.player_version', $pin);

    $content = (string) $this->get('/v/branded?shareUrl='.urlencode('https://anywhere.test/watch'))->assertOk()->getContent();

    expect(embedPageScripts($content))->toBe(["https://cdn.example.test/scarlett-player/v{$pin}/embed.js"])
        ->and($content)->not->toContain('embed.addon.')
        ->and($content)->toContain('data-analytics-video-id="branded"')
        ->and($content)->toContain('data-share-url="https://anywhere.test/watch"')
        ->and($content)->toContain('data-title="Fight night"');
})->with(['1.27.1', '1.27.99', 'latest', 'dev', 'not-a-version']);

it('loads the same scripts, in the same order, as the Blade component does for the same config', function (string $pin, string $bundle): void {
    config()->set('scarlett-player.player.player_version', $pin);
    config()->set('scarlett-player.player.embed_bundle', $bundle);

    $page = (string) $this->get('/v/branded?shareUrl='.urlencode('https://anywhere.test/watch'))->assertOk()->getContent();
    $component = (string) $this->blade('<x-scarlett-player media="branded" mode="embed" analytics share-url="https://anywhere.test/watch" />');

    preg_match_all('#<script src="[^"]+"[^>]*></script>#', $page, $pageTags);
    preg_match_all('#<script src="[^"]+"[^>]*></script>#', $component, $componentTags);

    expect($pageTags[0])->toBe($componentTags[0])
        ->and($pageTags[0])->toHaveCount($pin === '1.28.0' ? 4 : 1);
})->with([
    '1.28.0, ES module' => ['1.28.0', '{cdn_url}/v{player_version}/embed.js'],
    '1.28.0, UMD' => ['1.28.0', '{cdn_url}/v{player_version}/embed.umd.cjs'],
    '1.27.1, ES module' => ['1.27.1', '{cdn_url}/v{player_version}/embed.js'],
]);

it('leaves analytics off the embed page without a key, or with beacons off', function (string $key, mixed $value): void {
    config()->set("scarlett-player.{$key}", $value);

    $this->get('/v/video-1')->assertOk()->assertDontSee('data-analytics-', false);
})->with([
    'no key' => ['beacons.key', ''],
    'beacons disabled' => ['beacons.enabled', false],
]);

/**
 * @return array<string, array{string, bool}>
 */
function shareUrlPayloads(): array
{
    $rows = [];

    foreach (file(__DIR__.'/../../Fixtures/embed/share-url-payloads.tsv', FILE_IGNORE_NEW_LINES) ?: [] as $line) {
        if ($line === '' || str_starts_with($line, '#')) {
            continue;
        }

        [$verdict, $payload] = explode("\t", $line, 2);
        $rows[$payload] = [$payload, $verdict === 'keep'];
    }

    return $rows;
}

it('keeps only plain-ASCII shareUrls on an allowed domain from the fuzzed payload set', function (string $payload, bool $keep): void {
    config()->set('scarlett-player.embed.allowed_domains', ['allowed.test']);

    $response = $this->get('/v/video-1?shareUrl='.rawurlencode($payload))->assertOk();

    $keep
        ? $response->assertSee('data-share-url="'.e($payload).'"', false)
        : $response->assertDontSee('data-share-url', false);
})->with(shareUrlPayloads());

it('uses the configured privacy flags on the package embed page', function (): void {
    config()->set('scarlett-player.player.analytics_anonymous', true);
    config()->set('scarlett-player.player.analytics_respect_do_not_track', true);
    $this->get('/v/video-1')->assertOk()
        ->assertSee('data-analytics-anonymous="true"', false)
        ->assertSee('data-analytics-respect-dnt="true"', false)
        ->assertDontSee('data-analytics-batch', false);
});

it('carries both privacy flags and loads the analytics addon after the bundle on the Video build of the embed page', function (): void {
    config()->set('scarlett-player.player.embed_bundle', '{cdn_url}/v{player_version}/embed.video.js');
    config()->set('scarlett-player.player.analytics_anonymous', true);
    config()->set('scarlett-player.player.analytics_respect_do_not_track', true);

    $response = $this->get('/v/video-1')->assertOk()
        ->assertSee('data-analytics-anonymous="true"', false)
        ->assertSee('data-analytics-respect-dnt="true"', false);

    // The default pin (1.28.1) loads the analytics addon after the Video bundle.
    expect(config('scarlett-player.player.player_version'))->toBe('1.28.1');
    $base = 'https://cdn.example.test/scarlett-player/v1.28.1';

    expect(embedPageScripts((string) $response->getContent()))->toBe(["{$base}/embed.video.js", "{$base}/embed.addon.analytics.js"]);
});
