<?php

namespace Wolvy\Service;

use Wolvy\Collection;
use Wolvy\Exception\InvalidArgumentException;
use Wolvy\Model\DownloadsRevoked;
use Wolvy\Model\Viewer;
use Wolvy\Model\ViewerSharing;

/**
 * Viewers (grouped by the `vid` of the viewer token) and the possible-sharing report. Scope
 * `analytics:read`; a viewer's networks need `sessions:read` as well. revokeDownloads() needs
 * `playback:sign`.
 */
class ViewersService extends AbstractService
{
    /**
     * GET /v1/viewers: one row per viewer over a date range, most recently seen first.
     *
     * @param array<string,mixed> $params from, to, limit, starting_after, q (id starts with),
     *        viewer_id (exact), folder_id, video_id
     * @param array<string,mixed> $opts
     * @return Collection<Viewer>
     */
    public function list(array $params = [], array $opts = []): Collection
    {
        return $this->requestList('/viewers', $params, $opts);
    }

    /**
     * Every viewer matching the filters, across all pages.
     *
     * @param array<string,mixed> $params as list()
     * @param array<string,mixed> $opts
     * @return \Generator<int,Viewer>
     */
    public function listAll(array $params = [], array $opts = []): \Generator
    {
        return $this->iterateList('/viewers', $params, $opts);
    }

    /**
     * GET /v1/viewers/{viewer_id}: one viewer's totals, videos, folders, clients, countries,
     * networks (with `sessions:read`) and sharing line. An id containing "/" cannot travel in a
     * path: use list(['viewer_id' => …]) for it.
     *
     * @param array<string,mixed> $params from, to
     * @param array<string,mixed> $opts
     */
    public function retrieve(string $viewerId, array $params = [], array $opts = []): Viewer
    {
        if (strpos($viewerId, '/') !== false) {
            throw new InvalidArgumentException("A viewer id containing '/' cannot be read by path; use \$client->viewers->list(['viewer_id' => …]).");
        }
        return self::cast($this->requestGet('/viewers/' . self::segment($viewerId, 'viewer id'), $params, $opts), Viewer::class);
    }

    /**
     * DELETE /v1/viewers/{viewer_id}/downloads (scope `playback:sign`): revokes every active
     * offline download of this viewer in your apps. `revoked` is how many were active. A phone
     * deletes its files when it next goes online; a phone that stays offline plays until its
     * licence ends. The id is trimmed as signing trims it, so the id you signed `allowDownload`
     * tokens with finds them. A viewer id containing "/" can be signed but cannot travel in a
     * path, so its downloads cannot be revoked through the API and it is refused here: give
     * download tokens viewer ids without "/". An id of "." or ".." is refused too (signing refuses
     * it with allowDownload). Retried only after a 429, never after a lost answer.
     *
     * @param array<string,mixed> $opts
     */
    public function revokeDownloads(string $viewerId, array $opts = []): DownloadsRevoked
    {
        $id = trim($viewerId); // as ViewerToken::normaliseViewerId() and the API trim it
        if (strpos($id, '/') !== false) {
            throw new InvalidArgumentException("A viewer id containing '/' cannot travel in a path, so its downloads cannot be revoked through the API.");
        }
        if ($id === '.' || $id === '..') {
            throw new InvalidArgumentException("A viewer id of '{$id}' cannot travel in a path, so its downloads cannot be revoked through the API.");
        }
        return self::cast(
            $this->requestWrite('DELETE', '/viewers/' . self::segment($id, 'viewer id') . '/downloads', [], $opts),
            DownloadsRevoked::class
        );
    }

    /**
     * GET /v1/analytics/sharing: signed viewers whose last 30 days look like a shared login,
     * highest score first. Possible sharing, never proof.
     *
     * @param array<string,mixed> $params limit, starting_after, grade (info|warn|critical)
     * @param array<string,mixed> $opts
     * @return Collection<ViewerSharing>
     */
    public function listSharing(array $params = [], array $opts = []): Collection
    {
        return $this->requestList('/analytics/sharing', $params, $opts);
    }

    /**
     * Every line of the possible-sharing report, across all pages.
     *
     * @param array<string,mixed> $params as listSharing()
     * @param array<string,mixed> $opts
     * @return \Generator<int,ViewerSharing>
     */
    public function listSharingAll(array $params = [], array $opts = []): \Generator
    {
        return $this->iterateList('/analytics/sharing', $params, $opts);
    }
}
