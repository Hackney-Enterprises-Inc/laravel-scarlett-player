<?php

declare(strict_types=1);

namespace Hei\ScarlettPlayer\Player;

use Hei\ScarlettPlayer\Data\MediaSource;
use Hei\ScarlettPlayer\Exceptions\ClipPolicyMissingException;
use Hei\ScarlettPlayer\Exceptions\InvalidPlayerConfigException;
use Hei\ScarlettPlayer\Exceptions\UnsupportedInEmbedMode;
use Hei\ScarlettPlayer\Models\Clip;
use Hei\ScarlettPlayer\Policies\ClipPolicy;
use Illuminate\Contracts\Auth\Access\Gate;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Support\Arrayable;
use Illuminate\Routing\Router;
use JsonSerializable;

/**
 * Builds the host player configuration for one media source: the versioned,
 * serialisable schema (scarlettConfigVersion 1) that toArray() returns, the Blade
 * component writes into the page, and resources/js/init.js turns into plugins.
 *
 * beaconUrl, the clips endpoint and mediaId come from the package's own routes and
 * the host's MediaSource, never from the host's hand. What each mode may carry is
 * FeatureMatrix, enforced here: an unsupported feature throws at build time.
 *
 * @implements Arrayable<string, mixed>
 */
class PlayerConfigBuilder implements Arrayable, JsonSerializable
{
    /** The host config schema version toArray() emits. */
    public const SCHEMA_VERSION = 1;

    protected ?bool $analyticsAnonymous = null;

    protected ?bool $analyticsRespectDoNotTrack = null;

    /**
     * The longest heartbeat interval, in milliseconds: the largest delay browsers honour
     * in setInterval() (a signed 32-bit int). Anything longer fires almost immediately.
     */
    public const MAX_HEARTBEAT_MS = 2147483647;

    /**
     * The player version this package release was verified against. It is what
     * player.player_version resolves to when that key is null, so it moves with the
     * package and not with a host's config file.
     */
    public const DEFAULT_PLAYER_VERSION = '1.28.3';

    /**
     * The first player version whose CDN directory holds the analytics, share and
     * media-session embed addon files (with playlist and watermark, which this package
     * never loads). Before it only the chapters and clips addons exist as files: the
     * others live inside the bundle, and asking for their files would 404.
     */
    public const SPLIT_ADDONS_SINCE = '1.28.0';

    /** The player CDN layout: versioned directories, the ES module build. */
    public const DEFAULT_EMBED_BUNDLE = '{cdn_url}/v{player_version}/embed.js';

    protected string $mode;

    protected bool $autoplay = false;

    protected bool $muted = false;

    protected bool $loop = false;

    protected bool $controls = true;

    protected ?float $startTime = null;

    protected ?string $poster;

    protected ?string $title;

    protected ?string $brandColor = null;

    protected ?string $brandTextColor = null;

    /** @var array<string, mixed>|null */
    protected ?array $analytics = null;

    /** A beacon URL set by analyticsBeaconUrl(), replacing the unsigned route URL. */
    protected ?string $analyticsBeaconUrl = null;

    /** Seconds, set by heartbeatInterval(); null reads player.heartbeat_interval. */
    protected ?float $heartbeatInterval = null;

    /** @var array<string, mixed>|null */
    protected ?array $clips = null;

    /** @var array<string, mixed>|null */
    protected ?array $chapters = null;

    /** @var array<string, mixed>|null */
    protected ?array $captions = null;

    /** @var array<string, mixed>|null */
    protected ?array $share = null;

    public function __construct(
        protected readonly MediaSource $media,
        protected readonly Repository $config,
        protected readonly UrlGenerator $url,
        protected readonly Router $router,
        protected readonly Gate $gate,
        protected readonly EmbedUrlGenerator $embeds,
    ) {
        $this->mode = $this->validMode((string) $config->get('scarlett-player.player.mode', FeatureMatrix::MODULE));
        $this->poster = $media->poster;
        $this->title = $media->title;
    }

    /**
     * The media source this builder configures.
     */
    public function media(): MediaSource
    {
        return $this->media;
    }

    /**
     * module (the host bundles @scarlett-player/* and the initialiser) or embed (the
     * data-* attributes and the embed bundle).
     *
     * @throws UnsupportedInEmbedMode when a feature already enabled cannot go to embed.
     */
    public function mode(string $mode): static
    {
        $this->mode = $this->validMode($mode);

        foreach (['clips' => $this->clips, 'chapters' => $this->chapters, 'captions' => $this->captions, 'analytics_heartbeat' => $this->heartbeatInterval] as $feature => $value) {
            if ($value !== null) {
                $this->assertSupported($feature);
            }
        }

        return $this;
    }

    public function currentMode(): string
    {
        return $this->mode;
    }

    public function autoplay(bool $autoplay = true): static
    {
        $this->autoplay = $autoplay;

        return $this;
    }

    public function muted(bool $muted = true): static
    {
        $this->muted = $muted;

        return $this;
    }

    public function loop(bool $loop = true): static
    {
        $this->loop = $loop;

        return $this;
    }

    public function controls(bool $controls = true): static
    {
        $this->controls = $controls;

        return $this;
    }

    /**
     * Start position in seconds. Null or zero starts at the beginning.
     */
    public function startTime(int|float|null $seconds): static
    {
        $this->startTime = $seconds === null || $seconds <= 0 ? null : (float) $seconds;

        return $this;
    }

    /**
     * Override the poster the MediaSource supplied.
     */
    public function poster(?string $poster): static
    {
        $this->poster = $poster;

        return $this;
    }

    /**
     * Override the title the MediaSource supplied.
     */
    public function title(?string $title): static
    {
        $this->title = $title;

        return $this;
    }

    /**
     * Accent colour, any CSS colour value.
     */
    public function brandColor(?string $color): static
    {
        $this->brandColor = $color === '' ? null : $color;

        return $this;
    }

    /**
     * Accent for text; the player derives a readable one from the brand colour when unset.
     */
    public function brandTextColor(?string $color): static
    {
        $this->brandTextColor = $color === '' ? null : $color;

        return $this;
    }

    /**
     * Wire the analytics plugin to this package's beacon route, the media id and the
     * configured beacon key.
     *
     * @throws InvalidPlayerConfigException when the beacon route is not registered.
     */
    public function withAnalytics(): static
    {
        $this->assertSupported('analytics');

        $key = $this->config->get('scarlett-player.beacons.key');

        // Resolved even when a URL was given, so a missing beacon route fails the same
        // way for every caller.
        $routeUrl = $this->routeUrl('scarlett.beacons.store', 'analytics', 'routes.beacons');

        $this->analytics = [
            'beaconUrl' => $this->analyticsBeaconUrl ?? $routeUrl,
            'videoId' => $this->media->id,
            'apiKey' => is_string($key) && $key !== '' ? $key : null,
            'videoTitle' => $this->title,
            'isLive' => $this->media->isLive,
        ];

        return $this;
    }

    /**
     * Use this URL as the analytics beacon URL instead of the plain route URL: the page
     * hands the player a signed one (a partner proof). Works before or after
     * withAnalytics(); the URL is printed as given, so the caller builds it from the URL
     * generator and signs it.
     */
    public function analyticsBeaconUrl(string $url): static
    {
        $this->analyticsBeaconUrl = $url;

        if ($this->analytics !== null) {
            $this->analytics['beaconUrl'] = $url;
        }

        return $this;
    }

    /** Override per-view identity and browser privacy signals for this player. */
    public function analyticsPrivacy(?bool $anonymous = null, ?bool $respectDoNotTrack = null): static
    {
        $this->analyticsAnonymous = $anonymous;
        $this->analyticsRespectDoNotTrack = $respectDoNotTrack;

        return $this;
    }

    /**
     * Seconds between the analytics plugin's heartbeats for this player, overriding
     * player.heartbeat_interval; null goes back to the config value. Emitted in the
     * analytics block, in milliseconds, whenever analytics is on, in either call order.
     *
     * @throws UnsupportedInEmbedMode in embed mode: the embed bundle has no attribute for it.
     * @throws InvalidPlayerConfigException for a value that is not above zero.
     */
    public function heartbeatInterval(int|float|null $seconds): static
    {
        if ($seconds !== null) {
            $this->assertSupported('analytics_heartbeat');
        }

        $this->heartbeatInterval = self::heartbeatSeconds($seconds);

        return $this;
    }

    /**
     * A heartbeat interval in seconds from config, an attribute or the setter: a number,
     * or a numeric string (an env value). Null and '' mean the player default.
     *
     * Player 1.28.2 and later raise any interval under 1000 ms to 1000 ms. Values down
     * to 0.001 s are still accepted here, for hosts that pin an older player.
     *
     * @throws InvalidPlayerConfigException for anything that is not a number above zero.
     */
    public static function heartbeatSeconds(mixed $value): ?float
    {
        if ($value === null || $value === '') {
            return null;
        }

        $seconds = is_int($value) || is_float($value) || (is_string($value) && is_numeric($value))
            ? (float) $value
            : null;

        $milliseconds = $seconds === null ? NAN : round($seconds * 1000);

        // Under a millisecond rounds to 0, which the player reads as its default. Above
        // the browser timer limit, setInterval() fires almost at once (a heartbeat flood);
        // that bound also keeps the int cast in analyticsConfig() in range.
        if (! is_finite($milliseconds) || $milliseconds < 1 || $milliseconds > self::MAX_HEARTBEAT_MS) {
            throw InvalidPlayerConfigException::heartbeatInterval($value);
        }

        return $seconds;
    }

    /**
     * Wire the clips plugin to this package's clip route. csrf true tells the
     * initialiser to attach X-CSRF-TOKEN from the page's meta tag on every request.
     *
     * @throws UnsupportedInEmbedMode in embed mode on a player whose embed bundle cannot carry it (FeatureMatrix).
     * @throws ClipPolicyMissingException for protected media with no Clip policy.
     * @throws InvalidPlayerConfigException when the clips route is not registered.
     */
    public function withClips(): static
    {
        $this->assertSupported('clips');

        if ($this->media->isProtected && ! $this->hostClipPolicyRegistered()) {
            throw ClipPolicyMissingException::forProtectedMedia($this->media->id, Clip::class);
        }

        $this->clips = [
            'endpoint' => [
                // A path, not an absolute URL: the plugin posts with credentials
                // same-origin, so an endpoint on APP_URL sends no session cookie from a
                // page on another host (a tenant domain, www against the apex).
                'url' => $this->routeUrl('scarlett.clips.store', 'clips', 'routes.clips', absolute: false),
                'csrf' => true,
            ],
            'mediaId' => $this->media->id,
            'minDuration' => $this->number('scarlett-player.clips.min_duration'),
            'maxDuration' => $this->number('scarlett-player.clips.max_duration'),
        ];

        return $this;
    }

    /**
     * Chapters as a list of ['time' => seconds, 'label' => string, 'endTime' => ?seconds,
     * 'subtitle' => ?string, 'thumbnail' => ?url], or the URL of a WebVTT chapters file.
     *
     * The names are the player's Chapter contract (@scarlett-player/core Chapter, read by
     * the chapters plugin's normaliseChapters()): endTime is honoured, and a chapter
     * without one runs until the next chapter starts. 'end' is accepted as an input
     * alias for endTime and emitted as endTime.
     *
     * @param  iterable<array-key, mixed>|string  $chapters
     *
     * @throws UnsupportedInEmbedMode in embed mode on a player whose embed bundle cannot carry it (FeatureMatrix).
     * @throws InvalidPlayerConfigException for a malformed chapter.
     */
    public function withChapters(iterable|string $chapters): static
    {
        $this->assertSupported('chapters');

        if (is_string($chapters)) {
            $this->chapters = ['src' => $chapters];

            return $this;
        }

        $list = [];

        foreach ($chapters as $index => $chapter) {
            if (! is_array($chapter) || ! is_numeric($chapter['time'] ?? null) || ! is_string($chapter['label'] ?? null)) {
                throw InvalidPlayerConfigException::invalidEntry('chapter', $index, 'needs a numeric time and a string label');
            }

            $entry = ['time' => (float) $chapter['time'], 'label' => $chapter['label']];
            $end = $chapter['endTime'] ?? $chapter['end'] ?? null;

            if (is_numeric($end)) {
                $entry['endTime'] = (float) $end;
            }

            foreach (['subtitle', 'thumbnail'] as $key) {
                if (is_string($chapter[$key] ?? null) && $chapter[$key] !== '') {
                    $entry[$key] = $chapter[$key];
                }
            }

            $list[] = $entry;
        }

        $this->chapters = ['chapters' => $list];

        return $this;
    }

    /**
     * WebVTT caption tracks as ['language', 'label', 'src', 'kind' => ?, 'default' => ?].
     *
     * @param  iterable<array-key, mixed>  $tracks
     *
     * @throws UnsupportedInEmbedMode in embed mode on a player whose embed bundle cannot carry it (FeatureMatrix).
     * @throws InvalidPlayerConfigException for a malformed track.
     */
    public function withCaptions(iterable $tracks): static
    {
        $this->assertSupported('captions');

        $sources = [];

        foreach ($tracks as $index => $track) {
            if (! is_array($track)) {
                throw InvalidPlayerConfigException::invalidEntry('caption track', $index, 'must be an array');
            }

            foreach (['language', 'label', 'src'] as $key) {
                if (! is_string($track[$key] ?? null) || $track[$key] === '') {
                    throw InvalidPlayerConfigException::invalidEntry('caption track', $index, "needs a string {$key}");
                }
            }

            $source = ['language' => $track['language'], 'label' => $track['label'], 'src' => $track['src']];

            if (in_array($track['kind'] ?? null, ['subtitles', 'captions'], true)) {
                $source['kind'] = $track['kind'];
            }

            if (($track['default'] ?? false) === true) {
                $source['default'] = true;
            }

            $sources[] = $source;
        }

        $this->captions = ['sources' => $sources];

        return $this;
    }

    /**
     * Add the share button for this page URL. With $embed true, the share sheet also
     * offers the iframe snippet, built on embedUrl() for this media; a string is used
     * as the embed base URL as given; false leaves the snippet out.
     */
    public function withShare(string $url, bool|string $embed = true): static
    {
        $this->assertSupported('share');

        $this->share = [
            'url' => $url,
            'title' => $this->title,
            'embedBaseUrl' => match (true) {
                is_string($embed) => $embed,
                $embed => $this->embeds->embedUrl($this->media),
                default => null,
            },
        ];

        return $this;
    }

    /**
     * The host config, schema version 1.
     *
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $config = [
            'scarlettConfigVersion' => self::SCHEMA_VERSION,
            'mode' => $this->mode,
            'playerVersion' => $this->playerVersion(),
            'mediaId' => $this->media->id,
            'source' => [
                'src' => $this->media->playbackUrl,
                'isLive' => $this->media->isLive,
                'duration' => $this->media->duration,
            ],
            'poster' => $this->poster,
            'title' => $this->title,
            'playback' => [
                'autoplay' => $this->autoplay,
                'muted' => $this->muted,
                'loop' => $this->loop,
                'controls' => $this->controls,
                'startTime' => $this->startTime,
            ],
            'brand' => [
                'color' => $this->brandColor,
                'textColor' => $this->brandTextColor,
            ],
            'analytics' => $this->analyticsConfig(),
            'clips' => $this->clips,
            'chapters' => $this->chapters,
            'captions' => $this->captions,
            'share' => $this->share,
        ];

        if ($this->mode === FeatureMatrix::EMBED) {
            $config['embed'] = ['bundleUrl' => $this->embedBundleUrl()];
        }

        return $config;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }

    public function toJson(int $options = 0): string
    {
        return (string) json_encode($this->toArray(), $options | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /**
     * The config as the embed bundle's data-* attributes. Every name is one the embed
     * README documents; nothing is invented. Booleans are written as "true"/"false",
     * which the embed parser reads as given.
     *
     * @return array<string, string>
     */
    public function toDataAttributes(): array
    {
        $analytics = $this->analyticsConfig();

        $attributes = [
            'data-scarlett-player' => '',
            'data-src' => $this->media->playbackUrl,
            'data-poster' => $this->poster,
            'data-title' => $this->title,
            'data-autoplay' => $this->autoplay ? 'true' : null,
            'data-muted' => $this->muted ? 'true' : null,
            'data-loop' => $this->loop ? 'true' : null,
            'data-controls' => $this->controls ? null : 'false',
            'data-start-time' => $this->startTime === null ? null : $this->formatNumber($this->startTime),
            'data-brand-color' => $this->brandColor,
            'data-brand-text-color' => $this->brandTextColor,
            'data-share-url' => $this->share['url'] ?? null,
            'data-embed-base-url' => $this->share['embedBaseUrl'] ?? null,
            'data-analytics-beacon-url' => $this->analytics['beaconUrl'] ?? null,
            'data-analytics-video-id' => $this->analytics['videoId'] ?? null,
            'data-analytics-api-key' => $this->analytics['apiKey'] ?? null,
            'data-analytics-anonymous' => isset($analytics['anonymous']) ? ($analytics['anonymous'] ? 'true' : 'false') : null,
            'data-analytics-respect-dnt' => isset($analytics['respectDoNotTrack']) ? ($analytics['respectDoNotTrack'] ? 'true' : 'false') : null,
            // No isLive or heartbeat interval attribute: the embed README documents
            // neither (FeatureMatrix 'analytics_live', 'analytics_heartbeat'). Add them
            // here when the player ships them.
            'data-captions' => $this->captions === null ? null : $this->json($this->captions['sources']),
            // A JSON list (the parser reads a value starting with '[' as JSON), or the
            // WebVTT URL the host gave.
            'data-chapters' => match (true) {
                $this->chapters === null => null,
                isset($this->chapters['src']) => $this->chapters['src'],
                default => $this->json($this->chapters['chapters'] ?? []),
            },
            // Inert without data-clips-csrf="meta"; the media id is emitted because the
            // player's fallback is data-src, the playback URL.
            'data-clips-endpoint' => $this->clips['endpoint']['url'] ?? null,
            'data-clips-csrf' => $this->clips === null ? null : 'meta',
            'data-clips-media-id' => $this->clips['mediaId'] ?? null,
            'data-clips-min-duration' => is_int($this->clips['minDuration'] ?? null) || is_float($this->clips['minDuration'] ?? null) ? $this->formatNumber((float) $this->clips['minDuration']) : null,
            'data-clips-max-duration' => is_int($this->clips['maxDuration'] ?? null) || is_float($this->clips['maxDuration'] ?? null) ? $this->formatNumber((float) $this->clips['maxDuration']) : null,
        ];

        return array_map(
            fn (mixed $value): string => (string) $value,
            array_filter($attributes, fn (mixed $value): bool => $value !== null && $value !== false),
        );
    }

    /**
     * The embed bundle URL: player.embed_bundle with {cdn_url} and {player_version}
     * filled in.
     *
     * @throws InvalidPlayerConfigException when the template needs a CDN URL and none is set.
     */
    public function embedBundleUrl(): string
    {
        return self::renderEmbedBundle($this->config);
    }

    /**
     * Render player.embed_bundle from config. Shared with the doctor check.
     *
     * @throws InvalidPlayerConfigException when the template needs a CDN URL and none is set.
     */
    public static function renderEmbedBundle(Repository $config): string
    {
        $template = $config->get('scarlett-player.player.embed_bundle');
        $template = is_string($template) && $template !== '' ? $template : self::DEFAULT_EMBED_BUNDLE;
        $cdn = $config->get('scarlett-player.player.cdn_url');
        $cdn = is_string($cdn) ? rtrim($cdn, '/') : '';

        if (str_contains($template, '{cdn_url}') && $cdn === '') {
            throw new InvalidPlayerConfigException('Embed mode needs the embed bundle location: set SCARLETT_CDN_URL (scarlett-player.player.cdn_url), or a full player.embed_bundle.');
        }

        return strtr($template, [
            '{cdn_url}' => $cdn,
            '{player_version}' => (string) $config->get('scarlett-player.player.player_version'),
        ]);
    }

    /**
     * The embed addon files this config needs, in the order they load after the bundle:
     * chapters, clips, then (only on a pin that hasSplitAddons()) analytics, share and
     * media-session. Each sits beside the bundle, in the same version directory, in the
     * same build flavour (embed.addon.<name>.js beside an ES module bundle,
     * embed.addon.<name>.umd.cjs beside the UMD build), because an addon refuses an
     * embed of another version. Empty in module mode.
     *
     * Chapters and clips load whenever they are set, whatever the pin. The other three
     * load for what the config carries: analytics with a beacon URL, share with a share
     * URL and controls on, media-session with a title (see hasMediaSessionTitle()). The
     * Audio build (embed.audio*) gets neither share (it has no video share UI) nor
     * media-session (the player refuses it beside the bundled one); analytics stays.
     *
     * @return list<string>
     *
     * @throws InvalidPlayerConfigException when the bundle URL cannot be built.
     */
    public function embedAddonUrls(): array
    {
        if ($this->mode !== FeatureMatrix::EMBED) {
            return [];
        }

        $split = self::hasSplitAddons($this->playerVersion());
        $audio = str_starts_with(strtolower($this->embedBundleFile()), 'embed.audio');

        $names = array_keys(array_filter([
            'chapters' => $this->chapters !== null,
            'clips' => $this->clips !== null,
            'analytics' => $split && is_string($this->analytics['beaconUrl'] ?? null) && $this->analytics['beaconUrl'] !== '',
            'share' => $split && ! $audio && $this->controls && is_string($this->share['url'] ?? null) && $this->share['url'] !== '',
            'media-session' => $split && ! $audio && $this->hasMediaSessionTitle(),
        ]));

        if ($names === []) {
            return [];
        }

        $bundle = (string) strtok($this->embedBundleUrl(), '?#');
        $slash = strrpos($bundle, '/');
        $directory = $slash === false ? '' : substr($bundle, 0, $slash + 1);
        $extension = $this->embedBundleIsModule() ? '.js' : '.umd.cjs';

        return array_map(fn (string $name): string => "{$directory}embed.addon.{$name}{$extension}", $names);
    }

    /**
     * Whether this player version ships the analytics, share and media-session embed
     * addon files (SPLIT_ADDONS_SINCE onwards). The version must be plain
     * major.minor.patch digits and is compared as three numbers, so 1.100.0 is above
     * 1.28.0. Anything else (latest, dev, an empty pin, a v prefix, a pre-release or
     * build suffix, two or four parts) answers false: the package cannot know what that
     * directory holds, and a request for a missing addon file is a 404 on every load.
     */
    public static function hasSplitAddons(string $playerVersion): bool
    {
        $parts = self::versionParts($playerVersion);
        $since = self::versionParts(self::SPLIT_ADDONS_SINCE);

        return $parts !== null && $since !== null && $parts >= $since;
    }

    /**
     * Whether the page carries a title for the media session: the same value
     * toDataAttributes() writes as data-title (the title() override, else the
     * MediaSource title), when it is not empty. The builder emits no data-type, so every
     * player it renders is the embed's default video type, which uses the media session
     * for a titled source. The Audio build is excluded by embedAddonUrls(), not here.
     */
    protected function hasMediaSessionTitle(): bool
    {
        return $this->title !== null && $this->title !== '';
    }

    /**
     * A plain major.minor.patch version as three integers, or null when it is anything else.
     *
     * @return array{int, int, int}|null
     */
    private static function versionParts(string $version): ?array
    {
        // Each part is 0 or digits with no leading zero, so 01.28.0 is not 1.28.0.
        if (preg_match('/\A(0|[1-9]\d{0,8})\.(0|[1-9]\d{0,8})\.(0|[1-9]\d{0,8})\z/', $version, $match) !== 1) {
            return null;
        }

        return [(int) $match[1], (int) $match[2], (int) $match[3]];
    }

    /**
     * Whether the embed bundle loads as an ES module: every bundle but the UMD build
     * (a path ending in .cjs), which is a classic script.
     *
     * @throws InvalidPlayerConfigException when the bundle URL cannot be built.
     */
    public function embedBundleIsModule(): bool
    {
        $path = (string) parse_url($this->embedBundleUrl(), PHP_URL_PATH);

        return ! str_ends_with(strtolower($path), '.cjs');
    }

    public function playerVersion(): string
    {
        return (string) $this->config->get('scarlett-player.player.player_version');
    }

    /**
     * The analytics block with the heartbeat interval resolved now, so the setter and
     * withAnalytics() work in either order. Embed mode leaves a configured interval out:
     * the page still renders and the player default applies.
     *
     * @return array<string, mixed>|null
     *
     * @throws InvalidPlayerConfigException for a malformed player.heartbeat_interval.
     */
    protected function analyticsConfig(): ?array
    {
        if ($this->analytics === null) {
            return null;
        }

        $analytics = $this->analytics;
        $privacy = [
            'anonymous' => $this->analyticsAnonymous ?? $this->config->get('scarlett-player.player.analytics_anonymous', false),
            'respectDoNotTrack' => $this->analyticsRespectDoNotTrack ?? $this->config->get('scarlett-player.player.analytics_respect_do_not_track', false),
        ];

        foreach ($privacy as $key => $value) {
            $parsed = is_bool($value) ? $value : (is_string($value) || is_int($value)
                ? filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) : null);

            if ($parsed === null) {
                throw new InvalidPlayerConfigException("Analytics {$key} must be a boolean.");
            }

            $privacy[$key] = $parsed;
        }

        if (in_array(true, $privacy, true)) {
            $this->assertSupported('analytics_privacy');
        }

        if (FeatureMatrix::supports('analytics_privacy', $this->mode, $this->playerVersion())) {
            $analytics = [...$analytics, ...$privacy];
        }

        if (! FeatureMatrix::supports('analytics_heartbeat', $this->mode, $this->playerVersion())) {
            return $analytics;
        }

        $seconds = $this->heartbeatInterval
            ?? self::heartbeatSeconds($this->config->get('scarlett-player.player.heartbeat_interval'));

        if ($seconds === null) {
            return $analytics;
        }

        return [...$analytics, 'heartbeatInterval' => (int) round($seconds * 1000)];
    }

    /**
     * @throws UnsupportedInEmbedMode when the current mode cannot carry the feature.
     */
    protected function assertSupported(string $feature): void
    {
        if ($this->mode !== FeatureMatrix::EMBED) {
            if (! FeatureMatrix::supports($feature, $this->mode, $this->playerVersion())) {
                throw new InvalidPlayerConfigException("Scarlett {$feature} requires player 1.20.0 or later; configured player is {$this->playerVersion()}.");
            }

            return;
        }

        if (! FeatureMatrix::supports($feature, $this->mode, $this->playerVersion())) {
            throw new UnsupportedInEmbedMode($feature, $this->playerVersion());
        }

        $build = $this->embedBundleFile();

        // The Video and Audio builds take the privacy attributes only through the analytics
        // addon, which the package loads for a plain pin from 1.28.0 (hasSplitAddons()).
        if ($feature === 'analytics_privacy' && preg_match('/^embed\.(audio|video)\./i', $build)
            && ! self::hasSplitAddons($this->playerVersion())) {
            throw new InvalidPlayerConfigException("Analytics privacy on the Video and Audio embed builds comes from the analytics addon, which the package loads only for a plain pin from 1.28.0 (configured: {$this->playerVersion()}). Set player.player_version to a plain 1.28.0 or later, use the Full embed build (embed.js or embed.umd.cjs), or module mode.");
        }

        if (in_array($feature, FeatureMatrix::VIDEO_BUILD_ONLY, true) && str_starts_with(strtolower($build), 'embed.audio')) {
            throw new UnsupportedInEmbedMode($feature, $this->playerVersion(), $build);
        }
    }

    /**
     * The embed bundle's file name, from the player.embed_bundle template (no CDN URL
     * needed), e.g. embed.js, embed.video.umd.cjs, embed.audio.js.
     */
    protected function embedBundleFile(): string
    {
        $template = $this->config->get('scarlett-player.player.embed_bundle');
        $template = is_string($template) && $template !== '' ? $template : self::DEFAULT_EMBED_BUNDLE;
        $path = (string) strtok($template, '?#');

        return substr($path, (int) strrpos($path, '/') + (str_contains($path, '/') ? 1 : 0));
    }

    /**
     * A Clip policy the host registered. The rule lives on ClipPolicy so the create
     * ability and this builder apply the same test.
     */
    protected function hostClipPolicyRegistered(): bool
    {
        return ClipPolicy::hostPolicyPublished($this->gate);
    }

    protected function validMode(string $mode): string
    {
        if (! in_array($mode, FeatureMatrix::MODES, true)) {
            throw InvalidPlayerConfigException::unknownMode($mode);
        }

        return $mode;
    }

    protected function routeUrl(string $name, string $feature, string $switch, bool $absolute = true): string
    {
        if (! $this->router->has($name)) {
            // A name given after the route was added is indexed on the next refresh.
            $this->router->getRoutes()->refreshNameLookups();
        }

        if (! $this->router->has($name)) {
            throw InvalidPlayerConfigException::routeMissing($feature, $name, $switch);
        }

        return $this->url->route($name, [], $absolute);
    }

    protected function number(string $key): int|float|null
    {
        $value = $this->config->get($key);

        return is_int($value) || is_float($value) ? $value : null;
    }

    /**
     * @param  array<array-key, mixed>  $value
     */
    protected function json(array $value): string
    {
        return json_encode($value, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    protected function formatNumber(float $value): string
    {
        return floor($value) === $value ? (string) (int) $value : (string) $value;
    }
}
