<?php

declare(strict_types=1);

use Hei\ScarlettPlayer\Data\MediaSource;
use Hei\ScarlettPlayer\Exceptions\ClipPolicyMissingException;
use Hei\ScarlettPlayer\Exceptions\InvalidPlayerConfigException;
use Hei\ScarlettPlayer\Exceptions\ScarlettPlayerException;
use Hei\ScarlettPlayer\Exceptions\UnsupportedInEmbedMode;
use Hei\ScarlettPlayer\Facades\ScarlettPlayer;
use Hei\ScarlettPlayer\Models\Clip;
use Hei\ScarlettPlayer\Player\FeatureMatrix;
use Hei\ScarlettPlayer\Player\PlayerConfigBuilder;
use Hei\ScarlettPlayer\Policies\ClipPolicy;
use Hei\ScarlettPlayer\Tests\Fixtures\Provider\ArrayResolver;
use Hei\ScarlettPlayer\Tests\TestCase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;

/** A host policy that decides clip creation itself, which is what "published" means. */
class PlayerTestHostClipPolicy
{
    public function create(): bool
    {
        return true;
    }
}

/** Inherits the package default's create(), so it does not decide clip creation. */
class PlayerTestInheritingClipPolicy extends ClipPolicy {}

beforeEach(function (): void {
    ScarlettPlayer::fake()->withMedia(
        ArrayResolver::source('video-1'),
        ArrayResolver::source('paid-1', isProtected: true),
    );

    // The clips module owns routes/clips.php; until its store route exists, stand
    // one in under the same name so the builder has something to point at.
    if (! Route::has('scarlett.clips.store')) {
        Route::post('api/scarlett/clips', fn (): string => '')->name('scarlett.clips.store');
        Route::getRoutes()->refreshNameLookups();
    }
});

it('emits schema version 1 with the media source and defaults', function (): void {
    $config = ScarlettPlayer::for('video-1')->toArray();

    expect($config)->toMatchArray([
        'scarlettConfigVersion' => 1,
        'mode' => 'module',
        'playerVersion' => '1.28.1',   // the validated default
        'mediaId' => 'video-1',
        'source' => ['src' => 'https://media.example.test/video-1.m3u8', 'isLive' => false, 'duration' => 120.0],
        'poster' => null,
        'title' => null,
        'playback' => ['autoplay' => false, 'muted' => false, 'loop' => false, 'controls' => true, 'startTime' => null],
        'brand' => ['color' => null, 'textColor' => null],
        'analytics' => null,
        'clips' => null,
        'chapters' => null,
        'captions' => null,
        'share' => null,
    ])->and($config)->not->toHaveKey('embed');
});

it('applies playback, poster, title and brand settings', function (): void {
    $config = ScarlettPlayer::for('video-1')
        ->autoplay()->muted()->loop()->controls(false)->startTime(42)
        ->poster('https://img.example.test/p.jpg')->title('Main event')
        ->brandColor('#e50914')->brandTextColor('#ffffff')
        ->toArray();

    expect($config['playback'])->toBe(['autoplay' => true, 'muted' => true, 'loop' => true, 'controls' => false, 'startTime' => 42.0])
        ->and($config['poster'])->toBe('https://img.example.test/p.jpg')
        ->and($config['title'])->toBe('Main event')
        ->and($config['brand'])->toBe(['color' => '#e50914', 'textColor' => '#ffffff']);
});

it('treats a zero or negative start time and empty colours as unset', function (): void {
    $config = ScarlettPlayer::for('video-1')->startTime(0)->brandColor('')->toArray();

    expect($config['playback']['startTime'])->toBeNull()
        ->and($config['brand']['color'])->toBeNull()
        ->and(ScarlettPlayer::for('video-1')->startTime(-3)->toArray()['playback']['startTime'])->toBeNull();
});

it('wires analytics from the beacon route, the media id and the beacon key', function (): void {
    expect(ScarlettPlayer::for('video-1')->withAnalytics()->toArray()['analytics'])->toBe([
        'beaconUrl' => route('scarlett.beacons.store'),
        'videoId' => 'video-1',
        'apiKey' => TestCase::BEACON_KEY,
        'videoTitle' => null,
        'isLive' => false,
        // From the 1.20.0 gate (the default pin is 1.28.1) the flags are explicit.
        'anonymous' => false,
        'respectDoNotTrack' => false,
    ]);
});

it('carries isLive from the MediaSource into the analytics block', function (bool $live): void {
    ScarlettPlayer::fake()->withMedia(new MediaSource(
        id: 'stream-1',
        playbackUrl: 'https://media.example.test/stream-1.m3u8',
        isLive: $live,
        isProtected: false,
        duration: $live ? null : 60.0,
    ));

    expect(ScarlettPlayer::for('stream-1')->withAnalytics()->toArray()['analytics']['isLive'])->toBe($live);
})->with(['live' => true, 'vod' => false]);

it('emits no isLive data attribute in embed mode, where the embed documents none', function (): void {
    $attributes = ScarlettPlayer::for('video-1')->mode('embed')->withAnalytics()->toDataAttributes();

    expect(array_filter(array_keys($attributes), fn (string $name): bool => str_contains($name, 'live')))->toBe([])
        ->and(FeatureMatrix::supports('analytics_live', 'embed', '1.16.2'))->toBeFalse();
});

it('sends no api key when none is configured', function (): void {
    config()->set('scarlett-player.beacons.key', '');

    expect(ScarlettPlayer::for('video-1')->withAnalytics()->toArray()['analytics']['apiKey'])->toBeNull();
});

it('refuses analytics when the beacon route is off', function (): void {
    $this->withScarlettConfig(['routes.beacons' => false]);
    ScarlettPlayer::fake()->withMedia(ArrayResolver::source('video-1'));

    ScarlettPlayer::for('video-1')->withAnalytics();
})->throws(InvalidPlayerConfigException::class, 'scarlett.beacons.store');

it('wires clips from the clip route with csrf and the configured bounds', function (): void {
    expect(ScarlettPlayer::for('video-1')->withClips()->toArray()['clips'])->toBe([
        'endpoint' => ['url' => route('scarlett.clips.store', absolute: false), 'csrf' => true],
        'mediaId' => 'video-1',
        'minDuration' => 5,
        'maxDuration' => 60,
    ]);
});

it('refuses clips on protected media with no Clip policy', function (): void {
    ScarlettPlayer::for('paid-1')->withClips();
})->throws(ClipPolicyMissingException::class, 'paid-1');

it('refuses clips on protected media under the package default policy', function (): void {
    expect(Gate::getPolicyFor(Clip::class))->toBeInstanceOf(ClipPolicy::class);

    ScarlettPlayer::for('paid-1')->withClips();
})->throws(ClipPolicyMissingException::class);

it('allows clips on protected media once a host policy with create() is registered', function (): void {
    Gate::policy(Clip::class, PlayerTestHostClipPolicy::class);

    expect(ScarlettPlayer::for('paid-1')->withClips()->toArray()['clips']['mediaId'])->toBe('paid-1');
});

it('refuses clips on protected media under a host subclass that inherits create()', function (): void {
    Gate::policy(Clip::class, PlayerTestInheritingClipPolicy::class);

    ScarlettPlayer::for('paid-1')->withClips();
})->throws(ClipPolicyMissingException::class);

it('emits the clips endpoint as a path and the beacon URL as an absolute URL', function (): void {
    $config = ScarlettPlayer::for('video-1')->withClips()->withAnalytics()->toArray();

    expect($config['clips']['endpoint']['url'])->toBe('/api/scarlett/clips')
        ->and($config['analytics']['beaconUrl'])->toStartWith('http://localhost/');
});

it('emits chapters in the player Chapter shape, or takes a chapters file URL', function (): void {
    $config = ScarlettPlayer::for('video-1')->withChapters([
        ['time' => 0, 'label' => 'Intro'],
        ['time' => '90.5', 'label' => 'Round 1', 'endTime' => 300, 'subtitle' => 'Main card', 'ignored' => true],
        ['time' => 400, 'label' => 'Round 2', 'end' => 500, 'thumbnail' => 'https://img.example.test/r2.jpg'],
    ])->toArray();

    expect($config['chapters'])->toBe(['chapters' => [
        ['time' => 0.0, 'label' => 'Intro'],
        ['time' => 90.5, 'label' => 'Round 1', 'endTime' => 300.0, 'subtitle' => 'Main card'],
        // 'end' is an input alias; the wire name is endTime.
        ['time' => 400.0, 'label' => 'Round 2', 'endTime' => 500.0, 'thumbnail' => 'https://img.example.test/r2.jpg'],
    ]])->and(ScarlettPlayer::for('video-1')->withChapters('https://cdn.example.test/ch.vtt')->toArray()['chapters'])
        ->toBe(['src' => 'https://cdn.example.test/ch.vtt']);
});

it('emits only keys the player Chapter and CaptionSource interfaces declare', function (): void {
    $config = ScarlettPlayer::for('video-1')
        ->withChapters([['time' => 0, 'label' => 'A', 'end' => 5, 'subtitle' => 's', 'thumbnail' => 't', 'extra' => 1]])
        ->withCaptions([['language' => 'en', 'label' => 'English', 'src' => 'https://c.test/en.vtt', 'kind' => 'captions', 'default' => true, 'extra' => 1]])
        ->toArray();

    // @scarlett-player/core Chapter and @scarlett-player/captions CaptionSource, 1.27.0 (unchanged from 1.22.0).
    $chapterKeys = ['time', 'label', 'endTime', 'subtitle', 'thumbnail', 'metadata'];
    $captionKeys = ['language', 'label', 'src', 'kind', 'default'];

    expect(array_diff(array_keys($config['chapters']['chapters'][0]), $chapterKeys))->toBe([])
        ->and(array_diff(array_keys($config['captions']['sources'][0]), $captionKeys))->toBe([]);
});

it('rejects a malformed chapter', function (): void {
    ScarlettPlayer::for('video-1')->withChapters([['label' => 'No time']]);
})->throws(InvalidPlayerConfigException::class, 'chapter entry [0]');

it('normalises caption tracks', function (): void {
    $config = ScarlettPlayer::for('video-1')->withCaptions([
        ['language' => 'en', 'label' => 'English', 'src' => 'https://cdn.example.test/en.vtt', 'kind' => 'captions', 'default' => true],
        ['language' => 'es', 'label' => 'Espanol', 'src' => 'https://cdn.example.test/es.vtt', 'kind' => 'bogus'],
    ])->toArray();

    expect($config['captions'])->toBe(['sources' => [
        ['language' => 'en', 'label' => 'English', 'src' => 'https://cdn.example.test/en.vtt', 'kind' => 'captions', 'default' => true],
        ['language' => 'es', 'label' => 'Espanol', 'src' => 'https://cdn.example.test/es.vtt'],
    ]]);
});

it('rejects a caption track without a src', function (): void {
    ScarlettPlayer::for('video-1')->withCaptions([['language' => 'en', 'label' => 'English']]);
})->throws(InvalidPlayerConfigException::class, 'needs a string src');

it('adds share with the embed URL as the embed base, or without it', function (): void {
    expect(ScarlettPlayer::for('video-1')->title('T')->withShare('https://host.test/watch/1')->toArray()['share'])->toBe([
        'url' => 'https://host.test/watch/1',
        'title' => 'T',
        'embedBaseUrl' => ScarlettPlayer::embedUrl('video-1'),
    ])->and(ScarlettPlayer::for('video-1')->withShare('https://host.test/watch/1', embed: false)->toArray()['share']['embedBaseUrl'])
        ->toBeNull();
});

it('throws UnsupportedInEmbedMode for clips, chapters and captions in embed mode before player 1.17.0', function (Closure $enable): void {
    config()->set('scarlett-player.player.player_version', '1.16.3');

    $enable(ScarlettPlayer::for('video-1')->mode('embed'));
})->with([
    'clips' => [fn (PlayerConfigBuilder $b) => $b->withClips()],
    'chapters' => [fn (PlayerConfigBuilder $b) => $b->withChapters([])],
    'captions' => [fn (PlayerConfigBuilder $b) => $b->withCaptions([])],
])->throws(UnsupportedInEmbedMode::class, "->mode('module')");

it('throws when switching to embed after enabling a feature the player cannot carry there', function (): void {
    config()->set('scarlett-player.player.player_version', '1.16.3');

    ScarlettPlayer::for('video-1')->withClips()->mode('embed');
})->throws(UnsupportedInEmbedMode::class, 'clips');

it('names the feature and version on UnsupportedInEmbedMode', function (): void {
    $e = new UnsupportedInEmbedMode('chapters', '1.16.2');

    expect($e)->toBeInstanceOf(ScarlettPlayerException::class)
        ->and($e->feature)->toBe('chapters')
        ->and($e->playerVersion)->toBe('1.16.2')
        ->and($e->getMessage())->toContain('module mode');
});

it('defaults to player.mode and rejects an unknown mode', function (): void {
    config()->set('scarlett-player.player.mode', 'embed');

    expect(ScarlettPlayer::for('video-1')->currentMode())->toBe('embed');

    ScarlettPlayer::for('video-1')->mode('iframe');
})->throws(InvalidPlayerConfigException::class, 'iframe');

it('adds the pinned embed bundle in embed mode', function (): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player/');

    expect(ScarlettPlayer::for('video-1')->mode('embed')->toArray()['embed'])
        ->toBe(['bundleUrl' => 'https://cdn.example.test/scarlett-player/v'.config('scarlett-player.player.player_version').'/embed.js']);
});

it('renders embed_bundle for a CDN on /latest/ or another file name', function (): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/sp');
    config()->set('scarlett-player.player.embed_bundle', '{cdn_url}/latest/embed.video.umd.cjs');

    expect(ScarlettPlayer::for('video-1')->embedBundleUrl())->toBe('https://cdn.example.test/sp/latest/embed.video.umd.cjs');

    config()->set('scarlett-player.player.embed_bundle', 'https://static.example.test/{player_version}/e.js');
    config()->set('scarlett-player.player.cdn_url', null);

    expect(ScarlettPlayer::for('video-1')->embedBundleUrl())->toBe('https://static.example.test/'.config('scarlett-player.player.player_version').'/e.js');
});

it('ships the versioned layout as the embed_bundle default', function (): void {
    expect(config('scarlett-player.player.embed_bundle'))->toBe('{cdn_url}/v{player_version}/embed.js')
        ->and(PlayerConfigBuilder::DEFAULT_EMBED_BUNDLE)->toBe('{cdn_url}/v{player_version}/embed.js');
});

it('loads the ES module build as a module and the UMD build as a classic script', function (): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/sp');

    expect(ScarlettPlayer::for('video-1')->embedBundleIsModule())->toBeTrue();

    config()->set('scarlett-player.player.embed_bundle', '{cdn_url}/latest/embed.umd.cjs');

    expect(ScarlettPlayer::for('video-1')->embedBundleIsModule())->toBeFalse();

    config()->set('scarlett-player.player.embed_bundle', 'https://static.example.test/embed.umd.cjs?v=2');

    expect(ScarlettPlayer::for('video-1')->embedBundleIsModule())->toBeFalse();
});

it('refuses the embed bundle without a CDN URL', function (): void {
    ScarlettPlayer::for('video-1')->embedBundleUrl();
})->throws(InvalidPlayerConfigException::class, 'SCARLETT_CDN_URL');

it('maps to embed data attributes using only README names', function (): void {
    $attributes = ScarlettPlayer::for('video-1')->mode('embed')
        ->autoplay()->muted()->controls(false)->startTime(12.5)->title('Main event')
        ->brandColor('#e50914')->withAnalytics()->withShare('https://host.test/watch/1')
        ->toDataAttributes();

    expect($attributes)->toBe([
        'data-scarlett-player' => '',
        'data-src' => 'https://media.example.test/video-1.m3u8',
        'data-title' => 'Main event',
        'data-autoplay' => 'true',
        'data-muted' => 'true',
        'data-controls' => 'false',
        'data-start-time' => '12.5',
        'data-brand-color' => '#e50914',
        'data-share-url' => 'https://host.test/watch/1',
        'data-embed-base-url' => ScarlettPlayer::embedUrl('video-1'),
        'data-analytics-beacon-url' => route('scarlett.beacons.store'),
        'data-analytics-video-id' => 'video-1',
        'data-analytics-api-key' => TestCase::BEACON_KEY,
        // 1.27.0 embed reads any value but "false" as on, so off is written explicitly.
        'data-analytics-anonymous' => 'false',
        'data-analytics-respect-dnt' => 'false',
    ]);

    // The published embed README for the pinned player (tests/Fixtures/embed/attributes/).
    $readme = (string) file_get_contents(__DIR__.'/../../Fixtures/embed/attributes/1.28.1/README.md');

    foreach (array_keys($attributes) as $name) {
        expect($readme)->toContain("`{$name}`");
    }
});

it('serialises to JSON with the same content', function (): void {
    $builder = ScarlettPlayer::for('video-1')->autoplay();

    expect(json_decode($builder->toJson(), true))->toBe($builder->toArray())
        ->and($builder->jsonSerialize())->toBe($builder->toArray())
        ->and($builder->media()->id)->toBe('video-1');
});

it('emits no heartbeat interval while none is configured', function (): void {
    expect(config('scarlett-player.player.heartbeat_interval'))->toBeNull()
        ->and(ScarlettPlayer::for('video-1')->withAnalytics()->toArray()['analytics'])->not->toHaveKey('heartbeatInterval');
});

it('emits the configured heartbeat interval in milliseconds', function (mixed $seconds, int $ms): void {
    config()->set('scarlett-player.player.heartbeat_interval', $seconds);

    expect(ScarlettPlayer::for('video-1')->withAnalytics()->toArray()['analytics']['heartbeatInterval'])->toBe($ms);
})->with([
    'int' => [5, 5000],
    'float' => [2.5, 2500],
    'env string' => ['5', 5000],
    'env decimal string' => ['2.5', 2500],
]);

it('lets the setter beat the config, in either order with withAnalytics()', function (): void {
    config()->set('scarlett-player.player.heartbeat_interval', 5);

    expect(ScarlettPlayer::for('video-1')->heartbeatInterval(20)->withAnalytics()->toArray()['analytics']['heartbeatInterval'])->toBe(20000)
        ->and(ScarlettPlayer::for('video-1')->withAnalytics()->heartbeatInterval(2.5)->toArray()['analytics']['heartbeatInterval'])->toBe(2500)
        ->and(ScarlettPlayer::for('video-1')->withAnalytics()->heartbeatInterval(20)->heartbeatInterval(null)->toArray()['analytics']['heartbeatInterval'])->toBe(5000);
});

it('emits no heartbeat interval without analytics', function (): void {
    expect(ScarlettPlayer::for('video-1')->heartbeatInterval(5)->toArray()['analytics'])->toBeNull();
});

it('rejects a heartbeat interval that is not a number above zero', function (mixed $value): void {
    config()->set('scarlett-player.player.heartbeat_interval', $value);

    ScarlettPlayer::for('video-1')->withAnalytics()->toArray();
})->with([
    'zero' => [0],
    'negative' => [-5],
    'zero string' => ['0'],
    'word' => ['abc'],
    'bool' => [true],
    'array' => [[5]],
    'under a millisecond' => [0.0001],
    'out of int range' => [1e300],
    'env string out of range' => ['1e300'],
    'past the browser timer limit' => [2147483.648],
])->throws(InvalidPlayerConfigException::class, 'heartbeat interval');

it('rejects a setter value that is not above zero', function (int|float $value): void {
    ScarlettPlayer::for('video-1')->heartbeatInterval($value);
})->with(['zero' => 0, 'negative' => -1.5, 'infinite' => INF])
    ->throws(InvalidPlayerConfigException::class, 'heartbeat interval');

it('omits a configured heartbeat interval in embed mode and still renders', function (): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.heartbeat_interval', 5);
    $builder = ScarlettPlayer::for('video-1')->mode('embed')->withAnalytics();

    expect($builder->toArray()['analytics'])->not->toHaveKey('heartbeatInterval')
        ->and(array_filter(array_keys($builder->toDataAttributes()), fn (string $name): bool => str_contains($name, 'heartbeat')))->toBe([]);
});

it('does not validate a configured heartbeat interval in embed mode, where it is never emitted', function (): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.heartbeat_interval', 'abc');

    expect(ScarlettPlayer::for('video-1')->mode('embed')->withAnalytics()->toArray()['analytics'])->not->toHaveKey('heartbeatInterval');
});

it('throws UnsupportedInEmbedMode for an explicit heartbeat interval in embed mode', function (): void {
    ScarlettPlayer::for('video-1')->mode('embed')->heartbeatInterval(5);
})->throws(UnsupportedInEmbedMode::class, 'heartbeat');

it('throws when switching to embed after setting a heartbeat interval', function (): void {
    ScarlettPlayer::for('video-1')->heartbeatInterval(5)->mode('embed');
})->throws(UnsupportedInEmbedMode::class, 'heartbeat');

it('accepts a null heartbeat interval in embed mode, which asks for nothing', function (): void {
    expect(ScarlettPlayer::for('video-1')->mode('embed')->heartbeatInterval(null)->currentMode())->toBe('embed');
});

it('builds clips, chapters and captions in embed mode from player 1.17.0', function (Closure $enable, string $feature): void {
    config()->set('scarlett-player.player.player_version', '1.17.0');
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');

    expect($enable(ScarlettPlayer::for('video-1')->mode('embed'))->toArray()[$feature])->not->toBeNull()
        ->and($enable(ScarlettPlayer::for('video-1'))->mode('embed')->currentMode())->toBe('embed');
})->with([
    'clips' => [fn (PlayerConfigBuilder $b) => $b->withClips(), 'clips'],
    'chapters' => [fn (PlayerConfigBuilder $b) => $b->withChapters([]), 'chapters'],
    'captions' => [fn (PlayerConfigBuilder $b) => $b->withCaptions([]), 'captions'],
]);

it('keeps the protected-media clip policy rule in embed mode', function (): void {
    ScarlettPlayer::for('paid-1')->mode('embed')->withClips();
})->throws(ClipPolicyMissingException::class);

it('emits clips, chapters and captions as the embed README attributes, in the module shapes', function (): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.clips.min_duration', 5);
    config()->set('scarlett-player.clips.max_duration', 60);

    $builder = ScarlettPlayer::for('video-1')->mode('embed')
        ->withClips()
        ->withChapters([['time' => 0, 'label' => 'Intro', 'end' => 95], ['time' => 95, 'label' => 'Main', 'subtitle' => 'Round one']])
        ->withCaptions([['language' => 'en', 'label' => 'English', 'src' => 'https://cdn.example.test/en.vtt', 'default' => true]]);
    $attributes = $builder->toDataAttributes();
    $module = $builder->toArray();

    expect($attributes)->toMatchArray([
        'data-clips-endpoint' => route('scarlett.clips.store', absolute: false),
        'data-clips-csrf' => 'meta',
        'data-clips-media-id' => 'video-1',
        'data-clips-min-duration' => '5',
        'data-clips-max-duration' => '60',
    ])
        ->and(json_decode($attributes['data-chapters'], true))->toEqual($module['chapters']['chapters'])
        ->and($attributes['data-chapters'])->toStartWith('[')
        ->and(json_decode($attributes['data-captions'], true))->toEqual($module['captions']['sources'])
        ->and(json_decode($attributes['data-captions'], true)[0])->toBe(['language' => 'en', 'label' => 'English', 'src' => 'https://cdn.example.test/en.vtt', 'default' => true]);

    $readme = (string) file_get_contents(__DIR__.'/../../Fixtures/embed/attributes/1.28.1/README.md');

    foreach (array_keys($attributes) as $name) {
        expect($readme)->toContain("`{$name}`");
    }
});

it('emits a chapters file URL as given, not as JSON', function (): void {
    expect(ScarlettPlayer::for('video-1')->mode('embed')->withChapters('https://cdn.example.test/ch.vtt')->toDataAttributes()['data-chapters'])
        ->toBe('https://cdn.example.test/ch.vtt');
});

it('names the addon files the embed config needs, beside the bundle and in its flavour', function (): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');

    $both = ScarlettPlayer::for('video-1')->mode('embed')->withClips()->withChapters([])->withCaptions([]);

    expect($both->embedAddonUrls())->toBe([
        'https://cdn.example.test/scarlett-player/v1.28.1/embed.addon.chapters.js',
        'https://cdn.example.test/scarlett-player/v1.28.1/embed.addon.clips.js',
    ])
        ->and(ScarlettPlayer::for('video-1')->mode('embed')->withCaptions([])->embedAddonUrls())->toBe([])
        ->and(ScarlettPlayer::for('video-1')->withClips()->embedAddonUrls())->toBe([]);

    config()->set('scarlett-player.player.embed_bundle', '{cdn_url}/latest/embed.video.umd.cjs?v=2');

    expect(ScarlettPlayer::for('video-1')->mode('embed')->withClips()->embedAddonUrls())
        ->toBe(['https://cdn.example.test/scarlett-player/latest/embed.addon.clips.umd.cjs']);
});

/** An embed builder with every feature that has an addon from player 1.28.0, and no chapters or clips. */
function splitAddonBuilder(): PlayerConfigBuilder
{
    return ScarlettPlayer::for('video-1')->mode('embed')->title('Main event')
        ->withAnalytics()
        ->withShare('https://host.test/watch/1');
}

it('adds the analytics, share and media-session addons from player 1.28.0, after chapters and clips', function (string $bundle, string $extension): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.player_version', '1.28.0');
    config()->set('scarlett-player.player.embed_bundle', $bundle);

    $base = 'https://cdn.example.test/scarlett-player/v1.28.0/embed.addon.';

    expect(splitAddonBuilder()->withClips()->withChapters([])->withCaptions([])->embedAddonUrls())->toBe([
        "{$base}chapters{$extension}",
        "{$base}clips{$extension}",
        "{$base}analytics{$extension}",
        "{$base}share{$extension}",
        "{$base}media-session{$extension}",
    ]);
})->with([
    'ES module bundle' => ['{cdn_url}/v{player_version}/embed.js', '.js'],
    'UMD bundle' => ['{cdn_url}/v{player_version}/embed.umd.cjs?v=2', '.umd.cjs'],
]);

it('adds each 1.28.0 addon only for the feature the config carries', function (): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.player_version', '1.28.0');

    $base = 'https://cdn.example.test/scarlett-player/v1.28.0/embed.addon.';
    $embed = fn (): PlayerConfigBuilder => ScarlettPlayer::for('video-1')->mode('embed');

    expect($embed()->embedAddonUrls())->toBe([])
        ->and($embed()->withCaptions([])->embedAddonUrls())->toBe([])
        ->and($embed()->withAnalytics()->embedAddonUrls())->toBe(["{$base}analytics.js"])
        ->and($embed()->withShare('https://host.test/watch/1')->embedAddonUrls())->toBe(["{$base}share.js"])
        ->and($embed()->title('Main event')->embedAddonUrls())->toBe(["{$base}media-session.js"])
        // An empty title is no title: nothing for the media session to show.
        ->and($embed()->title('')->embedAddonUrls())->toBe([])
        ->and($embed()->title('Main event')->title(null)->embedAddonUrls())->toBe([])
        // Module mode loads no embed file at all.
        ->and(ScarlettPlayer::for('video-1')->title('Main event')->withAnalytics()->withShare('https://host.test/watch/1')->embedAddonUrls())->toBe([]);
});

it('loads the 1.28.0 addons for a pin at or above 1.28.0, compared as numbers', function (string $pin): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.player_version', $pin);

    $base = "https://cdn.example.test/scarlett-player/v{$pin}/embed.addon.";

    expect(PlayerConfigBuilder::hasSplitAddons($pin))->toBeTrue()
        ->and(splitAddonBuilder()->embedAddonUrls())->toBe(["{$base}analytics.js", "{$base}share.js", "{$base}media-session.js"]);
})->with(['1.28.0', '1.28.1', '1.29.0', '1.100.0', '2.0.0', '10.0.0']);

it('loads none of the 1.28.0 addons for an older pin or one that is not major.minor.patch', function (string $pin): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.player_version', $pin);

    expect(PlayerConfigBuilder::hasSplitAddons($pin))->toBeFalse()
        ->and(splitAddonBuilder()->embedAddonUrls())->toBe([]);
})->with([
    'the previous default pin' => ['1.27.1'],
    'a high patch below the minor' => ['1.27.99'],
    'a lower major' => ['0.99.0'],
    'a minor that only sorts higher as text' => ['1.3.0'],
    'latest' => ['latest'],
    'dev' => ['dev'],
    'empty' => [''],
    'two parts' => ['1.28'],
    'a v prefix' => ['v1.28.0'],
    'a pre-release' => ['1.28.0-beta.1'],
    'a wildcard' => ['1.28.x'],
    'four parts' => ['1.28.0.1'],
    'a leading zero on the major' => ['01.28.0'],
    'a leading zero on the minor' => ['1.028.0'],
    'a leading zero on the patch' => ['1.28.00'],
    'padded' => [' 1.28.0'],
    'garbage' => ['not a version'],
]);

it('skips the share and media-session addons on the Audio build and keeps analytics', function (string $bundle): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.player_version', '1.28.0');
    config()->set('scarlett-player.player.embed_bundle', $bundle);

    $urls = splitAddonBuilder()->embedAddonUrls();

    expect($urls)->toHaveCount(1)
        ->and($urls[0])->toContain('embed.addon.analytics.')
        ->and(ScarlettPlayer::for('video-1')->mode('embed')->title('Main event')->withShare('https://host.test/w')->embedAddonUrls())->toBe([]);
})->with(['{cdn_url}/v{player_version}/embed.audio.js', '{cdn_url}/v{player_version}/embed.audio.umd.cjs']);

it('keeps all three addons on the Video build', function (): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.player_version', '1.28.0');
    config()->set('scarlett-player.player.embed_bundle', '{cdn_url}/v{player_version}/embed.video.js');

    expect(splitAddonBuilder()->embedAddonUrls())->toHaveCount(3);
});

it('skips the share addon when controls are off, and keeps the rest', function (): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.player_version', '1.28.0');

    $base = 'https://cdn.example.test/scarlett-player/v1.28.0/embed.addon.';

    expect(splitAddonBuilder()->controls(false)->embedAddonUrls())->toBe(["{$base}analytics.js", "{$base}media-session.js"])
        ->and(splitAddonBuilder()->controls(false)->controls()->embedAddonUrls())->toHaveCount(3);
});

it('keeps chapters and clips exactly as they were on a pin below 1.28.0', function (): void {
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.player_version', '1.27.1');

    expect(PlayerConfigBuilder::DEFAULT_PLAYER_VERSION)->toBe('1.28.1')
        ->and(PlayerConfigBuilder::SPLIT_ADDONS_SINCE)->toBe('1.28.0')
        ->and(splitAddonBuilder()->withClips()->withChapters([])->embedAddonUrls())->toBe([
            'https://cdn.example.test/scarlett-player/v1.27.1/embed.addon.chapters.js',
            'https://cdn.example.test/scarlett-player/v1.27.1/embed.addon.clips.js',
        ]);
});

it('accepts the longest interval browsers honour and rejects 1e300 seconds from the setter', function (): void {
    config()->set('scarlett-player.player.heartbeat_interval', 2147483.647);

    expect(ScarlettPlayer::for('video-1')->withAnalytics()->toArray()['analytics']['heartbeatInterval'])->toBe(PlayerConfigBuilder::MAX_HEARTBEAT_MS);

    ScarlettPlayer::for('video-1')->heartbeatInterval(1e300);
})->throws(InvalidPlayerConfigException::class, 'browser timer limit');

it('refuses clips, chapters and captions on the embed Audio build, naming the build', function (Closure $enable): void {
    config()->set('scarlett-player.player.embed_bundle', '{cdn_url}/v{player_version}/embed.audio.js');

    $enable(ScarlettPlayer::for('video-1')->mode('embed'));
})->with([
    'clips' => [fn (PlayerConfigBuilder $b) => $b->withClips()],
    'chapters' => [fn (PlayerConfigBuilder $b) => $b->withChapters([])],
    'captions' => [fn (PlayerConfigBuilder $b) => $b->withCaptions([])],
    'switching to embed' => [fn (PlayerConfigBuilder $b) => $b->mode('module')->withCaptions([])->mode('embed')],
])->throws(UnsupportedInEmbedMode::class, 'Audio build [embed.audio.js]');

it('keeps clips, chapters and captions for the Full and Video builds, and the rest on Audio', function (string $bundle): void {
    config()->set('scarlett-player.player.embed_bundle', $bundle);

    $builder = ScarlettPlayer::for('video-1')->mode('embed')->withClips()->withChapters([])->withCaptions([]);

    expect($builder->toDataAttributes())->toHaveKeys(['data-clips-endpoint', 'data-chapters', 'data-captions']);
})->with(['{cdn_url}/v{player_version}/embed.js', '{cdn_url}/latest/embed.video.umd.cjs', 'https://cdn.example.test/embed.video.js?v=1']);

it('still builds analytics and share on the Audio build', function (): void {
    config()->set('scarlett-player.player.embed_bundle', '{cdn_url}/v{player_version}/embed.audio.umd.cjs');

    $attributes = ScarlettPlayer::for('video-1')->mode('embed')->withAnalytics()->withShare('https://host.test/w')->toDataAttributes();

    expect($attributes)->toHaveKeys(['data-analytics-video-id', 'data-share-url']);

    try {
        ScarlettPlayer::for('video-1')->mode('embed')->withCaptions([]);
        $this->fail('Expected UnsupportedInEmbedMode.');
    } catch (UnsupportedInEmbedMode $e) {
        expect($e->build)->toBe('embed.audio.umd.cjs')->and($e->feature)->toBe('captions');
    }
});

it('refuses enabled privacy on module and embed players before 1.20.0', function (string $mode, string $version, string $key): void {
    config()->set('scarlett-player.player.player_version', $version);
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.'.$key, true);
    expect(fn () => ScarlettPlayer::for('video-1')->mode($mode)->withAnalytics()->toArray())
        ->toThrow(ScarlettPlayerException::class);
})->with(['module', 'embed'])->with(['1.19.1', '1.19.3'])->with(['analytics_anonymous', 'analytics_respect_do_not_track']);

it('parses boolean environment-style privacy values in either integration mode', function (string $mode, mixed $value, bool $expected): void {
    config()->set('scarlett-player.player.player_version', '1.20.0');
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.analytics_anonymous', $value);
    config()->set('scarlett-player.player.analytics_respect_do_not_track', $value);
    $analytics = ScarlettPlayer::for('video-1')->mode($mode)->withAnalytics()->toArray()['analytics'];
    expect($analytics['anonymous'])->toBe($expected)->and($analytics['respectDoNotTrack'])->toBe($expected);
})->with(['module', 'embed'])->with([
    ['1', true], ['on', true], ['yes', true], [1, true], ['true', true],
    ['0', false], ['off', false], ['no', false], [0, false], ['false', false],
]);

it('rejects malformed privacy values instead of silently disabling privacy', function (): void {
    config()->set('scarlett-player.player.player_version', '1.20.0');
    config()->set('scarlett-player.player.analytics_respect_do_not_track', 'sometimes');
    expect(fn () => ScarlettPlayer::for('video-1')->withAnalytics()->toArray())->toThrow(InvalidPlayerConfigException::class);
});

it('accepts analytics privacy on the Video and Audio builds from 1.28.0, in toArray()', function (string $bundle): void {
    config()->set('scarlett-player.player.player_version', '1.28.0');
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.embed_bundle', $bundle);

    $analytics = ScarlettPlayer::for('video-1')->mode('embed')->withAnalytics()->analyticsPrivacy(true, true)->toArray()['analytics'];

    expect($analytics['anonymous'])->toBeTrue()
        ->and($analytics['respectDoNotTrack'])->toBeTrue();
})->with([
    'Video build' => ['{cdn_url}/v{player_version}/embed.video.js'],
    'Audio build' => ['{cdn_url}/v{player_version}/embed.audio.js'],
]);

it('accepts either privacy flag alone on the Video and Audio builds from 1.28.0', function (string $bundle, bool $anonymous, bool $respectDoNotTrack): void {
    config()->set('scarlett-player.player.player_version', '1.28.0');
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.embed_bundle', $bundle);

    $analytics = ScarlettPlayer::for('video-1')->mode('embed')->withAnalytics()->analyticsPrivacy($anonymous, $respectDoNotTrack)->toArray()['analytics'];

    expect($analytics['anonymous'])->toBe($anonymous)
        ->and($analytics['respectDoNotTrack'])->toBe($respectDoNotTrack);
})->with([
    'Video build' => ['{cdn_url}/v{player_version}/embed.video.js'],
    'Audio build' => ['{cdn_url}/v{player_version}/embed.audio.js'],
])->with([
    'anonymous alone' => [true, false],
    'respect do not track alone' => [false, true],
]);

it('refuses analytics privacy on the Video and Audio builds for a pin without verifiable addon files', function (string $bundle, string $pin): void {
    config()->set('scarlett-player.player.player_version', $pin);
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.embed_bundle', $bundle);

    try {
        ScarlettPlayer::for('video-1')->mode('embed')->withAnalytics()->analyticsPrivacy(true, true)->toArray();
        $this->fail('The addon guard accepted '.$pin.' on '.$bundle.'.');
    } catch (InvalidPlayerConfigException $e) {
        // The guard and the remedy it names.
        expect($e->getMessage())->toContain('analytics addon')
            ->and($e->getMessage())->toContain('plain 1.28.0 or later');
    }
})->with([
    'Video build' => ['{cdn_url}/v{player_version}/embed.video.js'],
    'Audio build' => ['{cdn_url}/v{player_version}/embed.audio.js'],
])->with([
    'the previous default pin' => ['1.27.1'],
    'a pre-release' => ['1.28.0-beta.1'],
    'a leading zero on the major' => ['01.28.0'],
]);

it('refuses either privacy flag alone on the Video and Audio builds for a pin without verifiable addon files', function (string $bundle, string $pin, bool $anonymous, bool $respectDoNotTrack): void {
    config()->set('scarlett-player.player.player_version', $pin);
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.embed_bundle', $bundle);

    try {
        ScarlettPlayer::for('video-1')->mode('embed')->withAnalytics()->analyticsPrivacy($anonymous, $respectDoNotTrack)->toArray();
        $this->fail('The addon guard accepted '.$pin.' on '.$bundle.'.');
    } catch (InvalidPlayerConfigException $e) {
        // The guard and the remedy it names.
        expect($e->getMessage())->toContain('analytics addon')
            ->and($e->getMessage())->toContain('plain 1.28.0 or later');
    }
})->with([
    'Video build' => ['{cdn_url}/v{player_version}/embed.video.js'],
    'Audio build' => ['{cdn_url}/v{player_version}/embed.audio.js'],
])->with([
    'the previous default pin' => ['1.27.1'],
    'a pre-release' => ['1.28.0-beta.1'],
])->with([
    'anonymous alone' => [true, false],
    'respect do not track alone' => [false, true],
]);

it('emits false privacy flags without tripping the guard on a pin without addon files', function (): void {
    config()->set('scarlett-player.player.player_version', '1.27.1');
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.embed_bundle', '{cdn_url}/v{player_version}/embed.video.js');

    $analytics = ScarlettPlayer::for('video-1')->mode('embed')->withAnalytics()->analyticsPrivacy(false, false)->toArray()['analytics'];

    expect($analytics['anonymous'])->toBeFalse()
        ->and($analytics['respectDoNotTrack'])->toBeFalse();
});

it('does not enable analytics when only the privacy flags are set', function (): void {
    config()->set('scarlett-player.player.analytics_anonymous', true);

    expect(ScarlettPlayer::for('video-1')->toArray()['analytics'])->toBeNull();
});
