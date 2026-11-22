<?php

namespace Hojabbr\Social\Drivers\Instagram;

use Closure;
use Hojabbr\Social\Support\Payload;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The HTTP seam for both Graph hosts an Instagram professional account answers
 * on: graph.instagram.com for an Instagram Login token, and graph.facebook.com
 * for a Facebook Login token, the one a Business system user holds.
 *
 * The token decides the host, and nothing in its shape settles which: Instagram's
 * host has accepted tokens beginning `EAA…`, the prefix Facebook's own carry, and
 * refuses a system user's `EAA…` token as unreadable. Instagram's host answers a
 * token it cannot read with `190 Invalid OAuth access token -
 * Cannot parse access token`, before it has done anything, so the same request is
 * sent once more to Facebook's host, and a token Facebook reads is sent there
 * from then on ({@see self::send()}). The container ladder, the reads and the
 * comment writes are the same calls on both hosts, addressed to the same
 * Instagram user id.
 *
 * No SDK: the whole publishing path is four calls and two reads, and a Graph SDK
 * would be a large dependency to own six URLs.
 *
 * Every method returns the decoded body plus the HTTP status, and NOTHING throws
 * except a genuine transport failure (ConnectionException), which the driver
 * turns into the Unknown outcome. That split is the whole reason this class
 * exists separately from the driver: "Instagram said no" and "we never heard
 * back" have to arrive at the driver as two different things.
 */
class InstagramClient
{
    /**
     * The tokens Instagram's host could not read and Facebook's host did, by digest.
     *
     * @var array<string, true>
     */
    private array $facebookTokens = [];

    public function __construct(
        private readonly string $baseUrl,
        private readonly int $timeout = 60,
        private readonly ?string $facebookBaseUrl = null,
    ) {}

    /**
     * @param  array<string, mixed>  $payload
     *
     * @throws ConnectionException
     */
    public function post(string $path, array $payload, string $token): Response
    {
        return $this->send($token, fn (string $base): Response => $this->request($token)->asForm()->post($this->url($base, $path), $payload));
    }

    /**
     * @param  array<string, mixed>  $query
     *
     * @throws ConnectionException
     */
    public function get(string $path, array $query, string $token): Response
    {
        return $this->send($token, fn (string $base): Response => $this->request($token)->get($this->url($base, $path), $query));
    }

    /**
     * @throws ConnectionException
     */
    public function delete(string $path, string $token): Response
    {
        return $this->send($token, fn (string $base): Response => $this->request($token)->delete($this->url($base, $path)));
    }

    /**
     * The one call on this host that refuses a Bearer header.
     *
     * `refresh_access_token` is an OAuth operation wearing a Graph URL. The
     * token is the SUBJECT of the request rather than the authentication for
     * it, and Meta reads it only from the query string: sent as a header, the
     * endpoint answers `400 IGApiException code 100 — The parameter
     * access_token is required`, on both the versioned and unversioned paths.
     *
     * That refusal is indistinguishable, at every surface above this line, from
     * the one a genuinely dead token earns. So a rotation that never once
     * worked reported "the network refused the renewal" every night, which
     * reads as an account needing re-consent — and an Instagram long-lived
     * token is renewable ONLY while it is still valid, so the failure mode of
     * believing that report is a publishing path that stops dead at sixty days
     * with no way back but a human re-authorising.
     *
     * @param  array<string, mixed>  $query
     *
     * @throws ConnectionException
     */
    public function getWithTokenInQuery(string $path, array $query, string $token): Response
    {
        return $this->send($token, fn (string $base): Response => $this->pending()->get($this->url($base, $path), [...$query, 'access_token' => $token]));
    }

    /**
     * Whether this token is a Facebook Login token, learned from the first request
     * Instagram's host could not read and Facebook's host did. False until then,
     * so the answer can change after any request made with the token.
     *
     * @phpstan-impure
     */
    public function usesFacebookLogin(string $token): bool
    {
        return isset($this->facebookTokens[self::digest($token)]);
    }

    /**
     * The human-readable half of a Graph error. Graph nests it under `error`,
     * with `error_user_msg` being the one written for a person when it exists.
     */
    public static function errorOf(Response $response): string
    {
        $error = $response->json('error');

        if (! is_array($error)) {
            return 'Instagram returned HTTP '.$response->status().' with no error detail.';
        }

        $message = $error['error_user_msg'] ?? $error['message'] ?? 'the request was refused';
        $code = $error['code'] ?? $response->status();
        $subcode = $error['error_subcode'] ?? null;

        return sprintf(
            'Instagram refused the request (code %s%s): %s',
            is_scalar($code) ? $code : '?',
            $subcode === null ? '' : '/'.(is_scalar($subcode) ? $subcode : '?'),
            is_scalar($message) ? $message : 'the request was refused',
        );
    }

    /**
     * Whether a refusal is Meta's anti-spam block rather than an ordinary error.
     *
     * Error 368 ("Action Blocked") with OAuthException code 9 is an undocumented,
     * account-level judgement about POSTING BEHAVIOUR — it scores burst rate and
     * repetitive text, not a daily total — and nothing reports whether it has
     * lifted. It is exposed here as a question rather than an outcome because it
     * does not change what happened to the request: nothing was created, so it is
     * still a rejection. What it changes is what the CALLER should do next, which
     * is stop writing comments for a while.
     */
    public static function isSpamBlock(Response $response): bool
    {
        $error = $response->json('error');

        if (! is_array($error)) {
            return false;
        }

        $code = Payload::int($error['code'] ?? null);

        return $code === 368 || ($code === 9 && ($error['type'] ?? null) === 'OAuthException');
    }

    /**
     * Send a request to the host that reads this token.
     *
     * A token Facebook's host has read before goes straight there. Otherwise the
     * request goes to the configured host, and when that host cannot parse the
     * token at all, the same request goes once more to Facebook's host: nothing
     * was done on a token that was never read, so a publish is safe to send again.
     * Facebook's answer stands, and the token is remembered, unless Facebook cannot
     * parse it either, in which case the first host's refusal is returned as it
     * came. A transport failure on either host is the caller's, as it was.
     *
     * @param  Closure(string): Response  $call  the request, given the host's base URL
     *
     * @throws ConnectionException
     */
    private function send(string $token, Closure $call): Response
    {
        $facebook = $this->facebookBaseUrl === null || $this->facebookBaseUrl === '' || rtrim($this->facebookBaseUrl, '/') === rtrim($this->baseUrl, '/')
            ? null
            : $this->facebookBaseUrl;

        if ($facebook !== null && $this->usesFacebookLogin($token)) {
            return $call($facebook);
        }

        $response = $call($this->baseUrl);

        if ($facebook === null || ! self::cannotParseToken($response)) {
            return $response;
        }

        $answer = $call($facebook);

        if (self::cannotParseToken($answer)) {
            return $response;
        }

        $this->facebookTokens[self::digest($token)] = true;

        return $answer;
    }

    /**
     * Whether the host refused the token as unreadable, rather than as expired,
     * revoked or short of a permission: `190`, "Cannot parse access token".
     */
    private static function cannotParseToken(Response $response): bool
    {
        $error = $response->json('error');

        return is_array($error)
            && Payload::int($error['code'] ?? null) === 190
            && str_contains(Payload::string($error['message'] ?? null), 'Cannot parse access token');
    }

    private static function digest(string $token): string
    {
        return hash('sha256', $token);
    }

    private function url(string $base, string $path): string
    {
        return rtrim($base, '/').'/'.ltrim($path, '/');
    }

    private function request(string $token): PendingRequest
    {
        return $this->pending()->withToken($token);
    }

    private function pending(): PendingRequest
    {
        return Http::acceptJson()
            ->timeout($this->timeout)
            ->connectTimeout(5);
    }
}
