<?php
/**
 * The helpers as functions, loaded by Composer (`autoload.files`):
 *
 *     use function Wolvy\signViewerToken;
 *     use function Wolvy\verifyWebhook;
 *     use function Wolvy\embedUrl;
 */

namespace Wolvy;

use Wolvy\Model\WebhookEvent;

if (!function_exists('Wolvy\\signViewerToken')) {
    /**
     * A signed viewer token for one video, byte-identical to the API's. See ViewerToken::sign().
     *
     * @param string|int    $viewerId
     * @param bool|int|null $allowDownload true, 1 to 30 days, or null/false for none
     */
    function signViewerToken(
        $viewerId,
        int $ttlSeconds,
        #[\SensitiveParameter]
        string $secret,
        string $video,
        ?int $now = null,
        $allowDownload = null
    ): string {
        return ViewerToken::sign($viewerId, $ttlSeconds, Sensitive::take($secret), $video, $now, $allowDownload);
    }
}

if (!function_exists('Wolvy\\verifyWebhook')) {
    /**
     * Verifies a webhook delivery and returns its event. See Webhook::verify().
     *
     * @throws Exception\SignatureVerificationException
     */
    function verifyWebhook(
        string $rawBody,
        ?string $signatureHeader,
        #[\SensitiveParameter]
        string $secret,
        int $tolerance = Webhook::DEFAULT_TOLERANCE,
        ?int $now = null
    ): WebhookEvent {
        return Webhook::verify($rawBody, $signatureHeader, Sensitive::take($secret), $tolerance, $now);
    }
}

if (!function_exists('Wolvy\\embedUrl')) {
    /**
     * The embed URL of a video, signed when a viewer token is given. See Embed::url().
     *
     * @param int|string $accountId
     */
    function embedUrl(string $videoId, $accountId, ?string $viewerToken = null, string $baseUrl = Embed::DEFAULT_BASE_URL): string
    {
        return Embed::url($videoId, $accountId, $viewerToken, $baseUrl);
    }
}
