<?php

declare(strict_types=1);

use Hei\ScarlettPlayer\Facades\ScarlettPlayer;
use Hei\ScarlettPlayer\Tests\Fixtures\Provider\ArrayResolver;

beforeEach(function (): void {
    ScarlettPlayer::fake()->withMedia(
        ArrayResolver::source('video-1'),
    );
});

it('names the analytics addon beside a slashless page-relative bundle, with no directory prefix', function (): void {
    config()->set('scarlett-player.player.player_version', '1.28.1');
    config()->set('scarlett-player.player.embed_bundle', 'embed.video.js');

    expect(ScarlettPlayer::for('video-1')->mode('embed')->withAnalytics()->embedAddonUrls())
        ->toBe(['embed.addon.analytics.js']);
});

it('names the analytics addon beside a slashless UMD bundle in the UMD flavour', function (): void {
    config()->set('scarlett-player.player.player_version', '1.28.1');
    config()->set('scarlett-player.player.embed_bundle', 'embed.audio.umd.cjs');

    expect(ScarlettPlayer::for('video-1')->mode('embed')->withAnalytics()->embedAddonUrls())
        ->toBe(['embed.addon.analytics.umd.cjs']);
});

it('keeps the addon URL beside a slashed CDN bundle exactly as it was', function (): void {
    config()->set('scarlett-player.player.player_version', '1.28.1');
    config()->set('scarlett-player.player.cdn_url', 'https://cdn.example.test/scarlett-player');
    config()->set('scarlett-player.player.embed_bundle', '{cdn_url}/v{player_version}/embed.video.js');

    expect(ScarlettPlayer::for('video-1')->mode('embed')->withAnalytics()->embedAddonUrls())
        ->toBe(['https://cdn.example.test/scarlett-player/v1.28.1/embed.addon.analytics.js']);
});
