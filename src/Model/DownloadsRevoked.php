<?php

namespace Wolvy\Model;

use Wolvy\WolvyObject;

/**
 * DELETE /v1/viewers/{viewer_id}/downloads: the viewer's offline downloads were revoked.
 *
 * API object `downloads_revoked`.
 *
 * @property-read string $object "downloads_revoked"
 * @property-read string $viewer_id
 * @property-read int    $revoked How many active downloads were revoked (0 when there were none).
 */
class DownloadsRevoked extends WolvyObject
{
}
