<?php
/**
 * verify_viewer_token(), the function Wolvy's player backend runs on every signed play: the
 * player server's own token code when it can be found (env WOLVY_ORIGIN_VIEWER_TOKEN, or a
 * checkout beside this one), else a pinned transcription of it. WOLVY_ORIGIN_VERIFIER says which
 * one is in use. viewer_token_dl(), the server's reader of the "dl" claim, comes from the same
 * code, or from its own transcription.
 */

$origin = getenv('WOLVY_ORIGIN_VIEWER_TOKEN') ?: dirname(__DIR__, 3) . '/Wolvy-Backend/viewer_token.php';
if (!function_exists('verify_viewer_token') && is_readable($origin)) {
    require_once $origin;
    define('WOLVY_ORIGIN_VERIFIER', realpath($origin));
}
if (!function_exists('verify_viewer_token')) {
    /**
     * Transcription of the player server's verify_viewer_token() as of 2026-11-22
     * (the "video" claim required). A second opinion: do not replace it with a call into the SDK.
     */
    function verify_viewer_token($vt, $secret, $videoId = null)
    {
        if (!is_string($vt) || $vt === '' || !is_string($secret) || $secret === '') {
            return null;
        }
        $parts = explode('.', $vt);
        if (count($parts) !== 2) {
            return null;
        }
        list($payloadB64, $sigB64) = $parts;
        $expected = hash_hmac('sha256', $payloadB64, $secret, true);
        $provided = base64_decode(strtr($sigB64, '-_', '+/'), true);
        if ($provided === false || !hash_equals($expected, $provided)) {
            return null;
        }
        $json = base64_decode(strtr($payloadB64, '-_', '+/'), true);
        if ($json === false) {
            return null;
        }
        $payload = json_decode($json, true);
        if (!is_array($payload) || !isset($payload['vid'])) {
            return null;
        }
        if (!isset($payload['exp']) || time() > (int) $payload['exp']) {
            return null;
        }
        $maxTtl = (int) (getenv('VIEWER_TOKEN_MAX_TTL') ?: 2592000);
        if ((int) $payload['exp'] - time() > $maxTtl) {
            return null;
        }
        if (!array_key_exists('video', $payload) || !is_string($payload['video']) || $payload['video'] === '') {
            return null;
        }
        if (!is_string($videoId) || $videoId === '' || !hash_equals($payload['video'], $videoId)) {
            return null;
        }
        $vid = (string) $payload['vid'];
        return ($vid === '') ? null : $vid;
    }
}
if (!function_exists('viewer_token_dl')) {
    /**
     * Transcription of the player server's viewer_token_dl() as of 2026-12-08: how
     * the origin reads the "dl" claim (offline downloads). True, a whole number of days from 1 to
     * 30 (a JSON number), or null for anything else.
     *
     * @param mixed $raw
     * @return true|int|null
     */
    function viewer_token_dl($raw)
    {
        if ($raw === true) {
            return true;
        }
        if (is_int($raw) && $raw >= 1 && $raw <= 30) {
            return $raw;
        }
        if (is_float($raw) && floor($raw) === $raw && $raw >= 1 && $raw <= 30) {
            return (int) $raw;
        }
        return null;
    }
}
if (!defined('WOLVY_ORIGIN_VERIFIER')) {
    define('WOLVY_ORIGIN_VERIFIER', 'pinned transcription of the player server\'s token code (2026-11-22)');
}
