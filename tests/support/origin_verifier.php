<?php
/**
 * The token check of Wolvy's player, when its code is at hand: WOLVY_ORIGIN_VIEWER_TOKEN names a
 * PHP file that defines verify_viewer_token($vt, $secret, $videoId) and viewer_token_dl($raw), and
 * may define viewer_token_check(). The checks that need it are skipped when it is not set; the
 * SDK's own ViewerToken::verify() is tested either way. WOLVY_ORIGIN_VERIFIER says which file is
 * in use.
 */

$origin = getenv('WOLVY_ORIGIN_VIEWER_TOKEN');
if ($origin && !function_exists('verify_viewer_token')) {
    if (!is_readable($origin)) {
        throw new RuntimeException("WOLVY_ORIGIN_VIEWER_TOKEN names a file that cannot be read: {$origin}");
    }
    require_once $origin;
    if (!function_exists('verify_viewer_token')) {
        throw new RuntimeException("WOLVY_ORIGIN_VIEWER_TOKEN ({$origin}) defines no verify_viewer_token()");
    }
}
if (!defined('WOLVY_ORIGIN_VERIFIER')) {
    define('WOLVY_ORIGIN_VERIFIER', function_exists('verify_viewer_token')
        ? (string) realpath((string) $origin)
        : 'none (set WOLVY_ORIGIN_VIEWER_TOKEN to compare with the player\'s own token check)');
}
