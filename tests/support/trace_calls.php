<?php
/**
 * Calls that throw while holding an API key, a secret or the Authorization header, and a search
 * of an exception's trace for the value. Used by tests/unit/09_stack_traces.php, in this process
 * and in a child PHP with OPcache on.
 */

use Wolvy\Client;
use Wolvy\Http\CurlTransport;
use Wolvy\Laravel\WolvyServiceProvider;
use Wolvy\ViewerToken;
use Wolvy\Webhook;
use Wolvy\Wolvy;

/**
 * Where $secret appears in $e's trace (or a previous exception's): "Class::method() argument N",
 * or null when nowhere.
 */
function wolvy_test_trace_leak(\Throwable $e, string $secret): ?string
{
    for ($t = $e; $t !== null; $t = $t->getPrevious()) {
        if (strpos($t->getTraceAsString(), $secret) !== false) {
            return 'getTraceAsString()';
        }
        foreach ($t->getTrace() as $frame) {
            foreach (isset($frame['args']) ? $frame['args'] : [] as $i => $arg) {
                if (PHP_VERSION_ID >= 80200 && $arg instanceof \SensitiveParameterValue) {
                    $arg = $arg->getValue();
                }
                if (strpos(print_r($arg, true), $secret) !== false) {
                    return (isset($frame['class']) ? $frame['class'] . $frame['type'] : '') . $frame['function'] . '() argument ' . $i;
                }
            }
        }
    }
    return null;
}

/**
 * The calls that must throw while holding a key or secret, as [label => [secret, callable]].
 *
 * @return array<string,array{0:string,1:callable}>
 */
function wolvy_test_secret_calls(): array
{
    $key = 'wv_live_' . str_repeat('K', 32);
    $webhook = 'whsec_' . str_repeat('w', 40);
    $viewer = str_repeat('v', 64);
    $body = '{"id":"evt_1","type":"video.ready"}';
    $refused = ['base_url' => 'http://127.0.0.1:1/v1', 'max_retries' => 0, 'connect_timeout' => 2, 'timeout' => 5];
    return [
        'Webhook::verify(), unsigned delivery'      => [$webhook, function () use ($webhook, $body) { Webhook::verify($body, null, $webhook); }],
        'Webhook::verify(), wrong signature'        => [$webhook, function () use ($webhook, $body) { Webhook::verify($body, 't=1790000000,v1=' . str_repeat('0', 64), $webhook, 0); }],
        'Wolvy::verifyWebhook()'                    => [$webhook, function () use ($webhook, $body) { Wolvy::verifyWebhook($body, 't=1', $webhook); }],
        '\Wolvy\verifyWebhook()'                    => [$webhook, function () use ($webhook, $body) { \Wolvy\verifyWebhook($body, '', $webhook); }],
        '$client->verifyWebhook()'                  => [$webhook, function () use ($webhook, $body) { (new Client(null, ['webhook_secret' => $webhook]))->verifyWebhook($body, null); }],
        'ViewerToken::sign()'                       => [$viewer, function () use ($viewer) { ViewerToken::sign(' ', 600, $viewer, 'vidA1'); }],
        'ViewerToken::create()'                     => [$viewer, function () use ($viewer) { ViewerToken::create('u', 600, $viewer, 'not a video id'); }],
        'Wolvy::signViewerToken()'                  => [$viewer, function () use ($viewer) { Wolvy::signViewerToken('u', 10, $viewer, 'vidA1'); }],
        '\Wolvy\signViewerToken()'                  => [$viewer, function () use ($viewer) { \Wolvy\signViewerToken('u', 600, $viewer, 'vidA1', null, 99); }],
        '$client->signViewerToken()'                => [$viewer, function () use ($viewer) { (new Client(null, ['viewer_sign_secret' => $viewer]))->signViewerToken('', 600, 'vidA1'); }],
        'new Client(), a malformed key'             => ['wv_live_bad key', function () { new Client('wv_live_bad key'); }],
        'new Client(), a bad option beside the key' => [$key, function () use ($key) { new Client($key, ['timeout' => 0]); }],
        'new Client(), a bad option beside secrets' => [$webhook, function () use ($webhook, $viewer) { new Client(null, ['webhook_secret' => $webhook, 'viewer_sign_secret' => $viewer, 'nope' => 1]); }],
        'CurlTransport::request(), refused'         => [$key, function () use ($key) {
            (new CurlTransport())->request('GET', 'http://127.0.0.1:1/v1/videos', ['Authorization' => 'Bearer ' . $key], null, ['timeout' => 5, 'connect_timeout' => 2]);
        }],
        'a client call that cannot connect'         => [$key, function () use ($key, $refused) { (new Client($key, $refused))->videos->list(); }],
        'curl_setopt_array() refusing ca_bundle'    => [$key, function () use ($key, $refused) { (new Client($key, ['ca_bundle' => "/tmp/ca\0.pem"] + $refused))->videos->list(); }],
        'WolvyServiceProvider::makeClient()'        => [$webhook, function () use ($key, $webhook) {
            if (!class_exists(WolvyServiceProvider::class)) {
                throw new \RuntimeException('no Laravel stubs');
            }
            WolvyServiceProvider::makeClient(['api_key' => $key, 'webhook_secret' => $webhook, 'base_url' => 'ftp://x']);
        }],
    ];
}

/** Runs every call; returns null when no trace held its secret, else what leaked where. */
function wolvy_test_trace_run(): ?string
{
    foreach (wolvy_test_secret_calls() as $label => [$secret, $call]) {
        try {
            $call();
            return "{$label}: nothing was thrown";
        } catch (\Throwable $e) {
            $leak = wolvy_test_trace_leak($e, $secret);
            if ($leak !== null) {
                return "{$label}: {$leak}";
            }
        }
    }
    return null;
}
