# Changelog

All notable changes to `wolvy/wolvy-php`. The format follows
[Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and the project uses
[semantic versioning](https://semver.org/).

## 2.1.1 (2026-12-09)

### Fixed

- A `timeout` or `connect_timeout` given for one call (`['timeout' => …]` as the last argument of
  a method) must be a number of seconds above 0, as in the constructor. `0`, `''` or a negative
  number used to mean no timeout at all. Neither option accepts an infinite or NaN value any more,
  in the constructor or per call; each throws `InvalidArgumentException`.

### Security

- Signing with `$allowDownload` refuses a viewer id of `.` or `..`, and
  `$wolvy->viewers->revokeDownloads()` refuses it with a message that says why. Such an id cannot
  be put in a URL path, so the downloads of that viewer could never be revoked. Tokens that only
  stream are unchanged.
- `verifyWebhook()` follows the same rules as the Node SDK: the signature is checked before the
  time, so a forged delivery is reported as a signature mismatch whatever its timestamp; only the
  first `t=` in the header counts (a later one used to replace it); and a negative `$now` throws
  `InvalidArgumentException`.

### Changed

- The README names the dashboard page where API keys are created as Settings → API keys.

## 2.1.0 (2026-12-09)

Offline downloads: viewers can download a video and watch it offline in your own apps built on the
Wolvy mobile SDKs 1.0.0 or later. The account turns it on under Settings → Offline. Nothing changes
for a token that does not allow a download.

### Added

- A last, optional `$allowDownload` argument when signing: `true` for the account's number of
  days, or 1 to 30 for fewer. It adds the `dl` claim after `video`, byte-identical to the API.
  `null` or `false` (the default) adds nothing; anything else throws `InvalidArgumentException`.
  `$wolvy->signViewerToken($viewerId, $ttl, $videoId, $allowDownload)`;
  `Wolvy::signViewerToken($viewerId, $ttl, $secret, $videoId, $now, $allowDownload)`,
  `\Wolvy\signViewerToken()`, `ViewerToken::sign()` and `create()` the same.
  `create()` also returns `allow_download` (false, true or the days).
- `playback->createToken()` documents `allow_download`, and `PlaybackToken::$allow_download`.
- `$wolvy->viewers->revokeDownloads($viewerId)`: `DELETE /v1/viewers/{viewer_id}/downloads`
  (scope `playback:sign`). Returns `Model\DownloadsRevoked` (`viewer_id`, `revoked`). The id is
  trimmed as signing and the API trim it. A viewer id containing `/` can be signed, but its
  downloads cannot be revoked through the API, so `revokeDownloads()` refuses it.
- `ConnectionException::wasNotSent()`: true when the request certainly never left (the host name
  did not resolve, or no connection could be opened). A transport of your own can say so through
  the constructor's new last argument.
- `PlayerSettings::$offline`: `{enabled, days, devices, allow_software_drm}`.
- README: an "Offline downloads" section.

### Security

- The API key and the `viewer_sign_secret` and `webhook_secret` options are no longer stored in
  the client's properties. Laravel's `dd()` and `dump()` (Symfony VarDumper), `var_export()` and
  `(array)` casts used to show them in full, as VarDumper reads the properties and only adds the
  `__debugInfo()` entries; `var_dump()` and `print_r()` still show the redacted configuration.
  A clone keeps them.
- `serialize()` of a `Wolvy\Client` (a queued job holding one, say) throws a `LogicException`
  instead of writing the key and secrets in clear; `unserialize()` throws too. Build the client
  again from configuration where it is needed.
- The API key, the secrets and the request headers stay out of exception stack traces on every
  PHP version. Their parameters carry `#[\SensitiveParameter]` (PHP 8.2 and later), and each
  function that takes one replaces it with `[redacted]` in its own arguments as it starts, which
  covers PHP 7.4 to 8.1, where the attribute is a comment: with `zend.exception_ignore_args = Off`
  an unsigned webhook delivery used to put the webhook secret in the exception's trace.
  `curl_setopt_array()` no longer receives the `Authorization` header, so an error it raises
  cannot show it either.
- An `idempotency_key`, or a per-call header name or value, that contains CR, LF or NUL throws
  `InvalidArgumentException` before anything is sent (the cURL transport checks every header
  too). An API key with any character outside printable ASCII is refused, not only whitespace.
- An `idempotency_key` must be 1 to 255 printable ASCII characters, not only spaces. A blank one
  used to be sent as an empty header, which the API reads as no key, while the SDK still retried
  the `POST` as if it had one.
- `base_url` must use `https://`; plain `http://` is accepted only for `localhost`, `127.0.0.1`
  and `[::1]`, so the API key is never sent unencrypted. A `base_url` with whitespace or control
  characters is refused.

### Fixed

- A `DELETE` is retried only after a `429`, or after a connection error that came before the
  request was sent (`ConnectionException::wasNotSent()`). It used to be retried after any network
  error or 5xx too. Chapters and moments are deleted by position and the rest renumbered, so a
  retry after a lost answer could delete the next one; any other repeated `DELETE` answered 404
  for what the first attempt had deleted. A connection error before sending is now retried for a
  `POST` without an `Idempotency-Key` as well.
- A `PATCH` to a chapter or moment (`chapters->update()`, `moments->update()`) follows the same
  rule as a `DELETE`: it names the item by position and an edit can re-sort the list, so a repeat
  could change another item.
- Only a 2xx answer is a success. A 3xx (redirects are not followed) used to be returned as one,
  so a call could return `null` or an object built from the redirect's body; it now throws an
  `ApiException` that says the redirect was not followed, and is not retried.
- A video id with a trailing line break (`"abc\n"`) is refused by `embedUrl()` and `deepLink()`,
  as the player refuses it; the same for an account id, and for numeric path segments. Patterns
  ending in `$` now use the `D` modifier, so `$` matches only at the very end.

## 2.0.0 (2026-11-22)

Wolvy now refuses viewer tokens that name no video, for every account. Every token is signed for
the one video it plays, so a token copied out of one page or app cannot open the account's other
videos.

### Changed (breaking)

- The video is required when signing: `Wolvy::signViewerToken($viewerId, $ttl, $secret, $videoId)`
  and `\Wolvy\signViewerToken()` (the video comes before the optional `$now`, which is now the
  fifth argument), `ViewerToken::sign()` and `create()` the same, and
  `$wolvy->signViewerToken($viewerId, $ttl, $videoId)` (the lifetime has no default any more).
  A 1.x call without a video throws instead of making a token Wolvy would refuse.
- `ViewerToken::verify($vt, $secret, $videoId, $now = null)`: the video is the third argument and
  required; a token that names no video, or another one, does not verify.
- `embedUrl()` and `deepLink()` throw `InvalidArgumentException` for a token that names another
  video, or none.
- `playback->createToken()` no longer documents `bind_video`: the API binds every token, and
  refuses `bind_video: false`. `PlaybackToken::$bound_to_video` is always true.

### Added

- `ViewerToken::videoOf($vt)`: the video a token names, read without the secret.

## 1.1.0 (2026-11-22)

- Viewer tokens can be bound to one video: `Wolvy::signViewerToken($viewerId, $ttl, $secret, null, $videoId)`, `\Wolvy\signViewerToken(...)` and `$wolvy->signViewerToken($viewerId, $ttl, $videoId)` add a `video` claim, and `playback->createToken($videoId, ['viewer_id' => …, 'bind_video' => true])` asks the API for one. Wolvy then plays that token only for that video, so a token copied out of one page cannot open the account's other videos. Without it, nothing changes.
- `ViewerToken::verify()` takes the video id as a fourth argument and checks the claim as Wolvy does. `PlaybackToken` has `bound_to_video`.

## 1.0.1 (2026-11-19)

### Changed

- Package author is now "Wolvy" (was the company's legal name). No code change; the
  `User-Agent` reports `wolvy-php/1.0.1`.

## 1.0.0 (2026-11-19)

First release, for the Wolvy Developer API v1 as of November 2026.

### Added

- `Wolvy\Client` with one method for each of the 54 documented endpoints, grouped by resource:
  `health`, `account`, `videos`, `folders`, `tags`, `captions`, `chapters`, `moments`,
  `playback`, `analytics`, `usage`, `sessions`, `viewers`, `securityEvents`, `webhookEndpoints`,
  `webhookDeliveries`; and `request()` for routes not wrapped yet.
- Typed, read-only results (`Wolvy\Model\*`, chosen by the API's `object` field) and
  `Wolvy\Collection` for lists, with `nextPage()`, `autoPagingIterator()` and the services'
  `listAll()` generators.
- An `Idempotency-Key` on every `POST` except playback-token minting (which the docs advise to
  send without one, and which is safe to repeat), kept across retries and overridable per call.
  Bounded retries of network errors, 5xx, `429` (after `Retry-After` or `X-RateLimit-Reset`, up
  to `max_retry_delay`) and `409 request_in_progress`; token minting is retried too.
- Exceptions per HTTP status family (`InvalidRequestException`, `AuthenticationException`,
  `PermissionException`, `NotFoundException`, `ConflictException`,
  `UnprocessableEntityException`, `RateLimitException`, `ServerException`), all carrying the
  API's `code`, `type`, `param`, `request_id`, the status and the rate-limit numbers;
  `ConnectionException`, `SignatureVerificationException`, `InvalidArgumentException`.
- `Wolvy::signViewerToken()` (byte-identical to the API's tokens, same limits),
  `Wolvy::verifyWebhook()` (5-minute tolerance), `Wolvy::embedUrl()` and `Wolvy::deepLink()`;
  the same as functions in the `Wolvy` namespace and on a configured client.
- `$client->viewerSignSecretIsCurrent()`, the stored-secret check from the docs.
- Laravel: auto-discovered service provider (`WOLVY_API_KEY`, `WOLVY_VIEWER_SIGN_SECRET`,
  `WOLVY_WEBHOOK_SECRET`, …), the `Wolvy` facade, and the `VerifyWebhookSignature` middleware.
- `User-Agent: wolvy-php/1.0.0 PHP/<version>` on every request.
- PHP 7.4 or later; `ext-curl` and `ext-json` only.
