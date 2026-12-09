<?php

namespace Wolvy;

use Wolvy\Exception\InvalidArgumentException;

/**
 * Signed viewer tokens (`vt`), made locally with the account's viewer signing secret
 * (dashboard: Settings → Watermark → Signing secret; never send it to a browser or an app).
 *
 *     payload = base64url( json_encode({"vid": <viewer id>, "exp": <unix seconds>, "video": <video id>[, "dl": true or <days>]}) )
 *     sig     = base64url( HMAC-SHA256(secret, payload) )      // over the ENCODED payload
 *     vt      = payload . "." . sig
 *
 * Every token names the one video it plays: Wolvy refuses a token without a "video" claim
 * (since 2026-11-22), so a token copied out of one page cannot open the account's other videos.
 * Sign one token per video.
 *
 * The optional "dl" claim lets the viewer download the video in your own app (offline downloads,
 * Wolvy mobile SDKs only): true for the account's number of days, or 1 to 30 for fewer. Wolvy
 * uses the smaller of the token's days and the account's. Without it, the token only streams.
 *
 * sign() is byte-identical to `POST /v1/videos/{id}/playback-tokens` for the same viewer id,
 * video, lifetime and second: the same input checks (the id is trimmed, then 1 to 64 bytes; 60 to
 * 86,400 seconds) and PHP's default json_encode(), which escapes "/" and non-ASCII characters
 * exactly as the API does. A token made by other code that spells the JSON differently still
 * verifies; it just is not the same string.
 */
final class ViewerToken
{
    /** Shortest lifetime the API issues, in seconds. */
    const MIN_TTL = 60;

    /** Longest lifetime the API issues (24 hours). */
    const MAX_TTL = 86400;

    /** The API's default lifetime (6 hours). */
    const DEFAULT_TTL = 21600;

    /** How far ahead an `exp` may be and still verify at playback (30 days). */
    const VERIFY_MAX_TTL = 2592000;

    /** Longest viewer id, in bytes. */
    const MAX_VIEWER_ID_BYTES = 64;

    /** Most days a token can allow a download for (the account's own days still apply). */
    const MAX_DOWNLOAD_DAYS = 30;

    /**
     * Signs a token for one viewer and one video.
     *
     * @param string|int $viewerId   your id for the person watching; trimmed, then 1-64 bytes
     * @param int        $ttlSeconds 60 to 86400
     * @param string     $secret     the account's viewer signing secret, as shown (do not hex-decode)
     * @param string     $video      the Wolvy video id the token plays (required)
     * @param int|null   $now        Unix time to sign at (tests); default time()
     * @param bool|int|null $allowDownload offline downloads in your own app: true for the account's
     *                      number of days, 1 to 30 for fewer, null or false for none (the default).
     *                      The downloads of a viewer id containing "/" cannot be revoked through
     *                      the API ($client->viewers->revokeDownloads() needs the id in the path).
     *                      A viewer id of "." or ".." cannot be in a path at all, so a download
     *                      token for it is refused.
     *
     * @throws InvalidArgumentException
     */
    public static function sign(
        $viewerId,
        int $ttlSeconds,
        #[\SensitiveParameter]
        string $secret,
        string $video,
        ?int $now = null,
        $allowDownload = null
    ): string {
        $secretValue = Sensitive::take($secret); // out of stack traces on PHP < 8.2 too
        return self::create($viewerId, $ttlSeconds, $secretValue, $video, $now, $allowDownload)['vt'];
    }

    /**
     * Like sign(), with the expiry as well.
     *
     * @param string|int    $viewerId
     * @param bool|int|null $allowDownload as sign()
     * @return array{vt: string, expires_at: int, viewer_id: string, video: string, allow_download: bool|int}
     *         allow_download is false, true or the number of days, as in the API's answer
     *
     * @throws InvalidArgumentException
     */
    public static function create(
        $viewerId,
        int $ttlSeconds,
        #[\SensitiveParameter]
        string $secret,
        string $video,
        ?int $now = null,
        $allowDownload = null
    ): array {
        $secretValue = Sensitive::take($secret); // out of stack traces on PHP < 8.2 too
        $vid = self::normaliseViewerId($viewerId);
        self::checkVideoId($video);
        $dl = self::downloadClaim($allowDownload);
        if ($dl !== null && ($vid === '.' || $vid === '..')) {
            throw new InvalidArgumentException(
                "A viewer id of '{$vid}' cannot be used with allowDownload: its downloads could not be revoked, "
                . 'because $client->viewers->revokeDownloads() needs the id in a URL path. Use another viewer id.'
            );
        }

        if ($ttlSeconds < self::MIN_TTL || $ttlSeconds > self::MAX_TTL) {
            throw new InvalidArgumentException(sprintf(
                'The viewer token lifetime must be between %d and %d seconds; %d given.',
                self::MIN_TTL,
                self::MAX_TTL,
                $ttlSeconds
            ));
        }
        if ($secretValue === '') {
            throw new InvalidArgumentException('The viewer signing secret is empty.');
        }

        $exp = ($now !== null ? $now : time()) + $ttlSeconds;
        // Default flags on purpose: the API signs json_encode(['vid' => …, 'exp' => …, 'video' => …])
        // without any, in this order, with 'dl' => true or <days> last when downloads are allowed.
        $claims = ['vid' => $vid, 'exp' => $exp, 'video' => $video];
        if ($dl !== null) {
            $claims['dl'] = $dl;
        }
        $json = json_encode($claims);
        if (!is_string($json)) {
            throw new InvalidArgumentException('The viewer id could not be encoded as JSON.');
        }
        $payload = self::base64url($json);
        $sig = self::base64url(hash_hmac('sha256', $payload, $secretValue, true));

        return [
            'vt'             => $payload . '.' . $sig,
            'expires_at'     => $exp,
            'viewer_id'      => $vid,
            'video'          => $video,
            'allow_download' => $dl !== null ? $dl : false,
        ];
    }

    /**
     * Checks a token the way Wolvy's player backend does: signature, expiry, an `exp` at most 30
     * days ahead, and a "video" claim equal to $videoId. Returns the viewer id, or null when the
     * token is not valid for that video. Useful in tests, and to check that a stored secret is
     * still the account's.
     */
    public static function verify(
        ?string $vt,
        #[\SensitiveParameter]
        ?string $secret,
        string $videoId,
        ?int $now = null
    ): ?string {
        $secretValue = Sensitive::take($secret); // out of stack traces on PHP < 8.2 too
        if ($vt === null || $vt === '' || $secretValue === null || $secretValue === '' || $videoId === '') {
            return null;
        }
        $parts = explode('.', $vt);
        if (count($parts) !== 2) {
            return null;
        }
        [$payloadB64, $sigB64] = $parts;

        $expected = hash_hmac('sha256', $payloadB64, $secretValue, true);
        $provided = base64_decode(strtr($sigB64, '-_', '+/'), true);
        if ($provided === false || !hash_equals($expected, $provided)) {
            return null;
        }

        $payload = self::decode($vt);
        if ($payload === null || !isset($payload['vid']) || !isset($payload['exp'])) {
            return null;
        }
        $now = $now !== null ? $now : time();
        $exp = (int) $payload['exp'];
        if ($now > $exp || $exp - $now > self::VERIFY_MAX_TTL) {
            return null;
        }
        // The token must name this video, as at playback.
        if (!is_string($payload['video'] ?? null) || $payload['video'] === '' || !hash_equals($payload['video'], $videoId)) {
            return null;
        }
        $vid = (string) $payload['vid'];
        return $vid === '' ? null : $vid;
    }

    /**
     * The video a token names, read WITHOUT checking its signature, or null when it names none
     * (or is not a token). For catching mix-ups early, never for access decisions.
     */
    public static function videoOf(string $vt): ?string
    {
        $payload = self::decode($vt);
        $video = $payload['video'] ?? null;
        return is_string($video) && $video !== '' ? $video : null;
    }

    /**
     * Reads a token's payload WITHOUT checking its signature: `['vid' => …, 'exp' => …, 'video' => …]`
     * (and `'dl' => …` when it allows a download), or null when it is not a token. Never trust it for
     * access decisions; use verify().
     *
     * @return array<string,mixed>|null
     */
    public static function decode(string $vt): ?array
    {
        $parts = explode('.', $vt);
        if (count($parts) !== 2) {
            return null;
        }
        $json = base64_decode(strtr($parts[0], '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $payload = json_decode($json, true);
        return is_array($payload) ? $payload : null;
    }

    /**
     * The viewer id as the API stores it: a string, trimmed, 1 to 64 bytes of valid UTF-8.
     *
     * @param mixed $viewerId
     * @throws InvalidArgumentException
     */
    public static function normaliseViewerId($viewerId): string
    {
        if (is_int($viewerId)) {
            $viewerId = (string) $viewerId;
        }
        if (!is_string($viewerId)) {
            throw new InvalidArgumentException('The viewer id must be a string (or an integer).');
        }
        $vid = trim($viewerId); // the API trims viewer_id before signing
        if ($vid === '') {
            throw new InvalidArgumentException('The viewer id is empty.');
        }
        if (strlen($vid) > self::MAX_VIEWER_ID_BYTES) {
            throw new InvalidArgumentException(sprintf(
                'The viewer id is %d bytes; at most %d are allowed.',
                strlen($vid),
                self::MAX_VIEWER_ID_BYTES
            ));
        }
        if (preg_match('//u', $vid) !== 1) {
            throw new InvalidArgumentException('The viewer id is not valid UTF-8.');
        }
        return $vid;
    }

    /**
     * The "dl" claim: true, or a whole number of days from 1 to 30; null (no claim) for null or
     * false. Anything else throws, as the API's own minting does.
     *
     * @param mixed $allowDownload
     * @return true|int|null
     * @throws InvalidArgumentException
     */
    private static function downloadClaim($allowDownload)
    {
        if ($allowDownload === null || $allowDownload === false) {
            return null;
        }
        if ($allowDownload === true) {
            return true;
        }
        if (is_int($allowDownload) && $allowDownload >= 1 && $allowDownload <= self::MAX_DOWNLOAD_DAYS) {
            return $allowDownload;
        }
        throw new InvalidArgumentException(sprintf(
            'allowDownload must be true, false, or a whole number of days from 1 to %d.',
            self::MAX_DOWNLOAD_DAYS
        ));
    }

    /**
     * @throws InvalidArgumentException
     */
    private static function checkVideoId(string $video): void
    {
        if (preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $video) !== 1) {
            throw new InvalidArgumentException($video === ''
                ? 'A viewer token must name the video it plays: pass the Wolvy video id.'
                : 'The video must be a Wolvy video id: 1 to 64 letters, digits, "-" or "_".');
        }
    }

    private static function base64url(string $bytes): string
    {
        return rtrim(strtr(base64_encode($bytes), '+/', '-_'), '=');
    }
}
