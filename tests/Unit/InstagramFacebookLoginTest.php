<?php

use Hojabbr\Social\Drivers\Instagram\InstagramDriver;
use Hojabbr\Social\Enums\Placement;
use Hojabbr\Social\Values\Media;
use Hojabbr\Social\Values\PublishRequest;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;

/**
 * A Facebook Login token, the kind a Business system user holds, on the same
 * Instagram account.
 *
 * Instagram's host cannot read such a token and says so before it has done
 * anything (`190`, "Cannot parse access token"), while Facebook's host serves the
 * same calls for the same Instagram user id. The token's prefix does not tell the
 * two apart (Instagram's host has accepted `EAA…` tokens too), so the host is
 * learned from that refusal, once per token.
 */
function facebookLoginDriver(array $network = []): InstagramDriver
{
    return new InstagramDriver(
        [
            'enabled' => true,
            'api_base' => 'https://graph.instagram.com/v23.0',
            'poll_interval_seconds' => 0,
            ...$network,
        ],
        ['fa' => ['id' => '17841400000000001', 'handle' => 'sahminocom', 'token' => 'EAA-system-user']],
        'instagram',
    );
}

function unreadableToken(): array
{
    return ['error' => ['message' => 'Invalid OAuth access token - Cannot parse access token', 'type' => 'OAuthException', 'code' => 190]];
}

function onHost(string $host): Closure
{
    return static fn (Request $request): bool => parse_url($request->url(), PHP_URL_HOST) === $host;
}

it('sends a request Instagram cannot read to Facebook, and keeps the token there', function () {
    Http::fake([
        'graph.instagram.com/*' => Http::response(unreadableToken(), 400),
        'graph.facebook.com/*' => Http::response(['id' => '17841400000000001', 'username' => 'sahminocom', 'media_count' => 64]),
    ]);

    $driver = facebookLoginDriver();
    $first = $driver->health();
    $second = $driver->health();

    expect($first->details['fa'])->toMatchArray(['username' => 'sahminocom', 'mediaCount' => 64, 'error' => null])
        ->and($second->details['fa']['error'])->toBeNull()
        ->and($driver->client()->usesFacebookLogin('EAA-system-user'))->toBeTrue();

    // Instagram's host once, to learn the token is not its own; Facebook's for both reads.
    Http::assertSentCount(3);
    expect(Http::recorded(fn (Request $request): bool => onHost('graph.instagram.com')($request)))->toHaveCount(1)
        ->and(Http::recorded(fn (Request $request): bool => onHost('graph.facebook.com')($request)))->toHaveCount(2);
});

it('reads the account with fields both hosts serve', function () {
    // Facebook's host refuses the whole read for naming `account_type`, which
    // only Instagram's serves, so the health read never names it.
    Http::fake([
        'graph.instagram.com/*' => Http::response(unreadableToken(), 400),
        'graph.facebook.com/*' => Http::response(['id' => '17841400000000001', 'username' => 'sahminocom', 'media_count' => 64]),
    ]);

    facebookLoginDriver()->health();

    Http::assertSent(function (Request $request): bool {
        parse_str(parse_url($request->url(), PHP_URL_QUERY) ?: '', $query);

        return onHost('graph.facebook.com')($request) && $query['fields'] === 'id,username,media_count';
    });
});

it('publishes a reel through Facebook once Instagram cannot read the token, creating one container', function () {
    Http::fake([
        'graph.instagram.com/*' => Http::response(unreadableToken(), 400),
        'graph.facebook.com/v23.0/17841400000000001/media' => Http::response(['id' => 'container-1']),
        'graph.facebook.com/v23.0/container-1*' => Http::response(['status_code' => 'FINISHED']),
        'graph.facebook.com/v23.0/17841400000000001/media_publish' => Http::response(['id' => '18000000000000001']),
        'graph.facebook.com/v23.0/18000000000000001*' => Http::response(['permalink' => 'https://www.instagram.com/reel/abc/']),
    ]);

    $driver = facebookLoginDriver();
    $result = $driver->publish(new PublishRequest(
        destination: $driver->destination('fa', Placement::Reel),
        body: 'caption',
        media: [Media::video(url: 'https://example.test/a.mp4')],
    ));

    expect($result->isSent())->toBeTrue()
        ->and($result->externalId)->toBe('18000000000000001')
        ->and($result->url)->toBe('https://www.instagram.com/reel/abc/');

    // The only request Instagram's host saw was the first container, which it
    // refused unread; the container, the poll and the publish all went to Facebook.
    expect(Http::recorded(fn (Request $request): bool => onHost('graph.instagram.com')($request)))->toHaveCount(1)
        ->and(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/media')))->toHaveCount(2)
        ->and(Http::recorded(fn (Request $request): bool => str_ends_with($request->url(), '/media_publish')))->toHaveCount(1);
    Http::assertSent(fn (Request $request): bool => onHost('graph.facebook.com')($request) && str_ends_with($request->url(), '/media_publish'));
});

it('never asks Facebook about a token Instagram reads', function () {
    Http::fake([
        'graph.instagram.com/*' => Http::response(['id' => '17841400000000001', 'username' => 'sahminocom', 'media_count' => 12]),
        'graph.facebook.com/*' => Http::response(['id' => 'unexpected']),
    ]);

    $driver = facebookLoginDriver();
    $driver->health();

    expect($driver->client()->usesFacebookLogin('EAA-system-user'))->toBeFalse();
    Http::assertNotSent(onHost('graph.facebook.com'));
});

it('keeps any other refusal of the token on Instagram\'s host', function () {
    // A token Instagram READ and refused (expired, revoked, a password change)
    // belongs to Instagram's host; sending it to Facebook would report Facebook's
    // view of a token that is not Facebook's.
    Http::fake([
        'graph.instagram.com/*' => Http::response(['error' => [
            'message' => 'Error validating access token: The session has been invalidated because the user changed their password.',
            'type' => 'OAuthException',
            'code' => 190,
            'error_subcode' => 460,
        ]], 400),
        'graph.facebook.com/*' => Http::response(['id' => 'unexpected']),
    ]);

    $response = facebookLoginDriver()->client()->get('17841400000000001', ['fields' => 'id'], 'EAA-system-user');

    expect($response->status())->toBe(400);
    Http::assertNotSent(onHost('graph.facebook.com'));
});

it('returns Instagram\'s refusal when neither host can read the token, and learns nothing', function () {
    Http::fake([
        'graph.instagram.com/*' => Http::response(unreadableToken(), 400),
        'graph.facebook.com/*' => Http::response(['error' => [
            'message' => 'Invalid OAuth access token - Cannot parse access token (Facebook)',
            'type' => 'OAuthException',
            'code' => 190,
        ]], 400),
    ]);

    $client = facebookLoginDriver()->client();
    $response = $client->get('17841400000000001', ['fields' => 'id'], 'garbage');
    $client->get('17841400000000001', ['fields' => 'id'], 'garbage');

    expect($response->json('error.message'))->toBe('Invalid OAuth access token - Cannot parse access token')
        ->and($client->usesFacebookLogin('garbage'))->toBeFalse();
    // Nothing learned: the second request asks Instagram's host first again.
    expect(Http::recorded(fn (Request $request): bool => onHost('graph.instagram.com')($request)))->toHaveCount(2);
});

it('turns the fallback off with a blank Facebook host', function () {
    Http::fake([
        'graph.instagram.com/*' => Http::response(unreadableToken(), 400),
        'graph.facebook.com/*' => Http::response(['id' => 'unexpected']),
    ]);

    $health = facebookLoginDriver(['facebook_api_base' => ''])->health();

    expect($health->details['fa']['error'])->not->toBeNull();
    Http::assertNotSent(onHost('graph.facebook.com'));
});

it('confirms a Facebook Login token instead of renewing it', function () {
    // Facebook has no `refresh_access_token`, and a system user's token never
    // expires: the nightly renewal proves the account still reads on it.
    Http::fake([
        'graph.instagram.com/*' => Http::response(unreadableToken(), 400),
        'graph.facebook.com/v23.0/refresh_access_token*' => Http::response(['error' => [
            'message' => "Unsupported get request. Object with ID 'refresh_access_token' does not exist",
            'type' => 'GraphMethodException',
            'code' => 100,
            'error_subcode' => 33,
        ]], 400),
        'graph.facebook.com/v23.0/17841400000000001*' => Http::response(['id' => '17841400000000001']),
    ]);

    $driver = facebookLoginDriver();
    $first = $driver->refresh($driver->account('fa'));
    $second = $driver->refresh($driver->account('fa'));

    expect($first?->accessToken)->toBe('EAA-system-user')
        ->and($first?->renewed)->toBeFalse()
        ->and($first?->expiresAt)->toBeNull()
        ->and($second?->renewed)->toBeFalse();

    // Learned once: the second night asks Facebook for the account and nothing else.
    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'refresh_access_token')))->toHaveCount(2);
});

it('hands back nothing when Facebook refuses the token it holds', function () {
    Http::fake([
        'graph.instagram.com/*' => Http::response(unreadableToken(), 400),
        'graph.facebook.com/v23.0/refresh_access_token*' => Http::response(['error' => ['message' => 'Unsupported get request.', 'type' => 'GraphMethodException', 'code' => 100, 'error_subcode' => 33]], 400),
        'graph.facebook.com/v23.0/17841400000000001*' => Http::response(['error' => [
            'message' => 'Error validating access token: The user has not authorized application.',
            'type' => 'OAuthException',
            'code' => 190,
        ]], 400),
    ]);

    $driver = facebookLoginDriver();

    expect($driver->refresh($driver->account('fa')))->toBeNull();
});

it('still reports an Instagram Login renewal as renewed', function () {
    Http::fake(['graph.instagram.com/*' => Http::response(['access_token' => 'IGAA-new', 'expires_in' => 5_184_000])]);

    $driver = facebookLoginDriver();
    $credentials = $driver->refresh($driver->account('fa'));

    expect($credentials?->renewed)->toBeTrue()
        ->and($driver->credentials($driver->account('fa'))?->renewed)->toBeFalse();
    Http::assertNotSent(onHost('graph.facebook.com'));
});
