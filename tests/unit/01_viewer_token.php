<?php
/**
 * signViewerToken(): the published test vector, Wolvy's own verifier, the API's limits and the
 * API's exact JSON spelling. Every token names its video (required by Wolvy since 2026-11-22).
 *
 * The verifier is the player server's own token code when it can be found (env
 * WOLVY_ORIGIN_VIEWER_TOKEN, or a checkout beside this one), else the pinned transcription in
 * tests/support/origin_verifier.php. The API's own minting code is compared too when it can be
 * found (env WOLVY_API_VIEWER_TOKEN, or a checkout beside this one).
 */

use Wolvy\Exception\InvalidArgumentException;
use Wolvy\ViewerToken;
use Wolvy\Wolvy;

T::section('Viewer tokens');

require_once dirname(__DIR__) . '/support/origin_verifier.php';
echo '  (verifier: ', WOLVY_ORIGIN_VERIFIER, ')', PHP_EOL;

// docs.wolvy.net/viewer-tokens/#test-vectors
$SECRET = 'd80d15d09b7c0e56b4d787f6a212ed8bf8d53c761b6df521278f030cb12a7781';
$VIDEO = 'a1b2c3d4e5f60718293a';
$VECTOR = 'eyJ2aWQiOiJ1c2VyLTg4MTMiLCJleHAiOjE3OTAwMDAwMDAsInZpZGVvIjoiYTFiMmMzZDRlNWY2MDcxODI5M2EifQ.KPYNjR-agijPtfv9s1VbBOSs_QJmi3NMlQ7tsUXCY9M';
$EXP = 1790000000;

/** A token signed by hand from a JSON payload, as other code might write it. */
function hand_signed(string $json, string $secret): string
{
    $payload = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');
    return $payload . '.' . rtrim(strtr(base64_encode(hash_hmac('sha256', $payload, $secret, true)), '+/', '-_'), '=');
}

T::run('test vector', function () use ($SECRET, $VIDEO, $VECTOR, $EXP) {
    T::same(Wolvy::signViewerToken('user-8813', 3600, $SECRET, $VIDEO, $EXP - 3600), $VECTOR, 'Wolvy::signViewerToken matches the published vector');
    T::same(\Wolvy\signViewerToken('user-8813', 3600, $SECRET, $VIDEO, $EXP - 3600), $VECTOR, '\\Wolvy\\signViewerToken() matches it too');
    T::same(ViewerToken::sign('user-8813', 86400, $SECRET, $VIDEO, $EXP - 86400), $VECTOR, 'the same exp from another ttl gives the same token');
    $created = ViewerToken::create('user-8813', 3600, $SECRET, $VIDEO, $EXP - 3600);
    T::same([$created['expires_at'], $created['video']], [$EXP, $VIDEO], 'create() reports expires_at = now + ttl, and the video');
    [$payload, $sig] = explode('.', $VECTOR);
    $json = '{"vid":"user-8813","exp":1790000000,"video":"a1b2c3d4e5f60718293a"}';
    T::same(base64_decode(strtr($payload, '-_', '+/')), $json, 'payload is compact JSON: vid, exp, video');
    T::same(ViewerToken::decode($VECTOR), ['vid' => 'user-8813', 'exp' => 1790000000, 'video' => $VIDEO], 'decode() reads the payload');
    T::same(ViewerToken::videoOf($VECTOR), $VIDEO, 'videoOf() reads the video');
    T::ok(strpbrk($VECTOR, '+/=') === false, 'base64url without padding');
    T::ok($sig !== rtrim(strtr(base64_encode(hash_hmac('sha256', $json, $SECRET, true)), '+/', '-_'), '='), 'signed over the encoded payload, not the JSON');
});

T::run('origin verifier', function () use ($SECRET, $VIDEO) {
    $vt = Wolvy::signViewerToken('user-8813', 3600, $SECRET, $VIDEO);
    T::same(verify_viewer_token($vt, $SECRET, $VIDEO), 'user-8813', 'verify_viewer_token() accepts a fresh token for its video');
    T::same(verify_viewer_token($vt, $SECRET, 'vidB2'), null, 'another video is refused');
    T::same(verify_viewer_token($vt, $SECRET, null), null, 'no video given is refused');
    T::same(verify_viewer_token(hand_signed('{"vid":"user-8813","exp":' . (time() + 600) . '}', $SECRET), $SECRET, $VIDEO), null, 'a token that names no video is refused');
    T::same(verify_viewer_token(Wolvy::signViewerToken('user-8813', 86400, $SECRET, $VIDEO), $SECRET, $VIDEO), 'user-8813', 'the longest lifetime (24 h) verifies');
    T::same(verify_viewer_token(Wolvy::signViewerToken('user-8813', 60, $SECRET, $VIDEO), $SECRET, $VIDEO), 'user-8813', 'the shortest lifetime (60 s) verifies');
    T::same(verify_viewer_token($vt, strrev($SECRET), $VIDEO), null, 'a wrong secret is refused');
    T::same(verify_viewer_token(Wolvy::signViewerToken('user-8813', 3600, $SECRET, $VIDEO, time() - 7200), $SECRET, $VIDEO), null, 'an expired token is refused');
    [$payload, $sig] = explode('.', $vt);
    $forged = rtrim(strtr(base64_encode('{"vid":"user-0001","exp":' . (time() + 3600) . ',"video":"' . $VIDEO . '"}'), '+/', '-_'), '=') . '.' . $sig;
    T::same(verify_viewer_token($forged, $SECRET, $VIDEO), null, 'a changed payload is refused');
    T::same(verify_viewer_token($payload . '.' . strrev($sig), $SECRET, $VIDEO), null, 'a changed signature is refused');
    $hexKey = Wolvy::signViewerToken('user-8813', 3600, (string) hex2bin($SECRET), $VIDEO);
    T::same(verify_viewer_token($hexKey, $SECRET, $VIDEO), null, 'a hex-decoded secret gives a token Wolvy refuses (the docs\' warning)');
    $odd = Wolvy::signViewerToken('  ünï/côdé 42  ', 600, $SECRET, $VIDEO);
    T::same(verify_viewer_token($odd, $SECRET, $VIDEO), 'ünï/côdé 42', 'non-ASCII and "/" ids verify, trimmed');
});

T::run('own verify() agrees with the origin', function () use ($SECRET, $VIDEO) {
    $now = time();
    $v = ',"video":"' . $VIDEO . '"';
    $cases = [
        'fresh'          => Wolvy::signViewerToken('a', 3600, $SECRET, $VIDEO),
        'another video'  => Wolvy::signViewerToken('a', 3600, $SECRET, 'vidB2'),
        'no video'       => rtrim(strtr(base64_encode('{"vid":"a","exp":' . ($now + 600) . '}'), '+/', '-_'), '='),
        'empty video'    => rtrim(strtr(base64_encode('{"vid":"a","exp":' . ($now + 600) . ',"video":""}'), '+/', '-_'), '='),
        'video not text' => rtrim(strtr(base64_encode('{"vid":"a","exp":' . ($now + 600) . ',"video":["' . $VIDEO . '"]}'), '+/', '-_'), '='),
        'expired'        => Wolvy::signViewerToken('a', 60, $SECRET, $VIDEO, $now - 120),
        'wrong secret'   => Wolvy::signViewerToken('a', 3600, 'other', $VIDEO),
        '30 days ahead'  => rtrim(strtr(base64_encode('{"vid":"a","exp":' . ($now + 2592000 - 5) . $v . '}'), '+/', '-_'), '='),
        '31 days ahead'  => rtrim(strtr(base64_encode('{"vid":"a","exp":' . ($now + 2678400) . $v . '}'), '+/', '-_'), '='),
        'exp in ms'      => rtrim(strtr(base64_encode('{"vid":"a","exp":' . ($now * 1000) . $v . '}'), '+/', '-_'), '='),
        'no exp'         => rtrim(strtr(base64_encode('{"vid":"a"' . $v . '}'), '+/', '-_'), '='),
        'three segments' => 'a.b.c',
    ];
    foreach ($cases as $name => $vt) {
        if (strpos($vt, '.') === false) {
            $vt .= '.' . rtrim(strtr(base64_encode(hash_hmac('sha256', $vt, $SECRET, true)), '+/', '-_'), '=');
        }
        T::same(ViewerToken::verify($vt, $SECRET, $VIDEO), verify_viewer_token($vt, $SECRET, $VIDEO), "verify() = origin for: {$name}");
    }
    T::same(ViewerToken::verify($cases['fresh'], $SECRET, $VIDEO), 'a', 'and the fresh one does verify');
});

T::run('the API\'s limits', function () use ($SECRET, $VIDEO) {
    T::throws(function () use ($SECRET, $VIDEO) { Wolvy::signViewerToken('u', 59, $SECRET, $VIDEO); }, InvalidArgumentException::class, 'ttl 59 s is refused (API minimum 60)');
    T::throws(function () use ($SECRET, $VIDEO) { Wolvy::signViewerToken('u', 86401, $SECRET, $VIDEO); }, InvalidArgumentException::class, 'ttl 86401 s is refused (API maximum 24 h)');
    T::throws(function () use ($SECRET, $VIDEO) { Wolvy::signViewerToken('u', 2592000, $SECRET, $VIDEO); }, InvalidArgumentException::class, 'ttl 30 days is refused although playback would accept it');
    T::throws(function () use ($VIDEO) { Wolvy::signViewerToken('u', 3600, '', $VIDEO); }, InvalidArgumentException::class, 'an empty secret is refused');
    T::throws(function () use ($SECRET, $VIDEO) { Wolvy::signViewerToken('', 3600, $SECRET, $VIDEO); }, InvalidArgumentException::class, 'an empty viewer id is refused');
    T::throws(function () use ($SECRET, $VIDEO) { Wolvy::signViewerToken(" \t\n", 3600, $SECRET, $VIDEO); }, InvalidArgumentException::class, 'a blank viewer id is refused (trimmed like the API)');
    T::throws(function () use ($SECRET, $VIDEO) { Wolvy::signViewerToken(str_repeat('x', 65), 3600, $SECRET, $VIDEO); }, InvalidArgumentException::class, 'a 65-byte viewer id is refused');
    T::throws(function () use ($SECRET, $VIDEO) { Wolvy::signViewerToken(str_repeat('é', 33), 3600, $SECRET, $VIDEO); }, InvalidArgumentException::class, '33 two-byte characters (66 bytes) are refused: the limit is bytes, as in the API');
    T::ok(is_string(Wolvy::signViewerToken(str_repeat('x', 64), 3600, $SECRET, $VIDEO)), 'a 64-byte viewer id is accepted');
    T::throws(function () use ($SECRET, $VIDEO) { Wolvy::signViewerToken("bad\xff", 3600, $SECRET, $VIDEO); }, InvalidArgumentException::class, 'invalid UTF-8 is refused');
    T::throws(function () use ($SECRET, $VIDEO) { ViewerToken::sign(['u'], 3600, $SECRET, $VIDEO); }, InvalidArgumentException::class, 'a non-string viewer id is refused');
    T::same(Wolvy::signViewerToken(42, 3600, $SECRET, $VIDEO, 1000), Wolvy::signViewerToken('42', 3600, $SECRET, $VIDEO, 1000), 'an integer id is signed as its string, like the API');
    T::same(Wolvy::signViewerToken("  user-1 \n", 3600, $SECRET, $VIDEO, 1000), Wolvy::signViewerToken('user-1', 3600, $SECRET, $VIDEO, 1000), 'the id is trimmed, like the API');
});

T::run('the video is required', function () use ($SECRET) {
    T::throws(function () use ($SECRET) { Wolvy::signViewerToken('u', 3600, $SECRET, ''); }, InvalidArgumentException::class, 'an empty video is refused');
    foreach (['a/b' => 'a slash', 'a b' => 'a space', str_repeat('a', 65) => '65 characters', 'not a video id!' => 'punctuation'] as $id => $label) {
        T::throws(function () use ($SECRET, $id) { ViewerToken::sign('u', 3600, $SECRET, (string) $id); }, InvalidArgumentException::class, "video id refused: {$label}");
    }
    $threw = false;
    try {
        call_user_func('Wolvy\\Wolvy::signViewerToken', 'u', 3600, $SECRET); // a 1.x call
    } catch (\ArgumentCountError $e) {
        $threw = true;
    }
    T::ok($threw, 'a 1.x call without a video throws (ArgumentCountError), not a token Wolvy would refuse');
    T::same(ViewerToken::videoOf(hand_signed('{"vid":"u","exp":1}', $SECRET)), null, 'videoOf(): null for a token that names no video');
    T::same(ViewerToken::videoOf('not a token'), null, 'videoOf(): null for something that is not a token');
});

T::run('JSON spelled as the API spells it', function () use ($SECRET) {
    $vt = Wolvy::signViewerToken('ünï/côdé', 600, $SECRET, 'vidA1', 1000);
    $json = base64_decode(strtr(explode('.', $vt)[0], '-_', '+/'));
    // Written with escapes so the expectation cannot be re-encoded by an editor.
    T::same($json, "{\"vid\":\"\\u00fcn\\u00ef\\/c\\u00f4d\\u00e9\",\"exp\":1600,\"video\":\"vidA1\"}", 'PHP\'s default json_encode: "/" and non-ASCII escaped; video last');
});

// The docs vector with a download claim, made by the API's own minting code with time() pinned
// to $EXP - 3600 (2026-12-08). The claim comes last: vid, exp, video, dl.
$DL_VECTORS = [
    'true' => [true, 'eyJ2aWQiOiJ1c2VyLTg4MTMiLCJleHAiOjE3OTAwMDAwMDAsInZpZGVvIjoiYTFiMmMzZDRlNWY2MDcxODI5M2EiLCJkbCI6dHJ1ZX0.u_fHEUHBLaao-hAXMWoqJNItrk7dqMr8UiAwNZoUbGA'],
    '7'    => [7, 'eyJ2aWQiOiJ1c2VyLTg4MTMiLCJleHAiOjE3OTAwMDAwMDAsInZpZGVvIjoiYTFiMmMzZDRlNWY2MDcxODI5M2EiLCJkbCI6N30.o9a6rodHcwvcGRtAYnSGZSS-m82Va9-y50YTKQ0Flzs'],
    '1'    => [1, 'eyJ2aWQiOiJ1c2VyLTg4MTMiLCJleHAiOjE3OTAwMDAwMDAsInZpZGVvIjoiYTFiMmMzZDRlNWY2MDcxODI5M2EiLCJkbCI6MX0.b63RLlCBE4J86ZW7CO5DupJ0ZjS_1wiNZYy7ngxw-XM'],
    '30'   => [30, 'eyJ2aWQiOiJ1c2VyLTg4MTMiLCJleHAiOjE3OTAwMDAwMDAsInZpZGVvIjoiYTFiMmMzZDRlNWY2MDcxODI5M2EiLCJkbCI6MzB9.hxKtQe_6RUAbSb2qC6NabbjOIlF3fxIBKliwAnnyCfQ'],
];

T::run('offline downloads: the dl claim', function () use ($SECRET, $VIDEO, $VECTOR, $EXP, $DL_VECTORS) {
    $now = $EXP - 3600;
    foreach ($DL_VECTORS as $label => [$dl, $expected]) {
        T::same(Wolvy::signViewerToken('user-8813', 3600, $SECRET, $VIDEO, $now, $dl), $expected, "allowDownload {$label}: the vector made by the API's mint() (fixed exp)");
    }
    T::same(\Wolvy\signViewerToken('user-8813', 3600, $SECRET, $VIDEO, $now, 7), $DL_VECTORS['7'][1], '\\Wolvy\\signViewerToken() takes it too');
    T::same(ViewerToken::sign('user-8813', 3600, $SECRET, $VIDEO, $now, true), $DL_VECTORS['true'][1], 'ViewerToken::sign() takes it too');

    $json = function (string $vt): string {
        return (string) base64_decode(strtr(explode('.', $vt)[0], '-_', '+/'));
    };
    T::same($json($DL_VECTORS['true'][1]), '{"vid":"user-8813","exp":1790000000,"video":"a1b2c3d4e5f60718293a","dl":true}', 'true: "dl":true, after the video');
    T::same($json($DL_VECTORS['7'][1]), '{"vid":"user-8813","exp":1790000000,"video":"a1b2c3d4e5f60718293a","dl":7}', 'days: "dl":7, a JSON number');
    T::same(array_keys((array) ViewerToken::decode($DL_VECTORS['7'][1])), ['vid', 'exp', 'video', 'dl'], 'claim order: vid, exp, video, dl');

    T::same(Wolvy::signViewerToken('user-8813', 3600, $SECRET, $VIDEO, $now), $VECTOR, 'absent: no claim, the docs vector unchanged');
    T::same(Wolvy::signViewerToken('user-8813', 3600, $SECRET, $VIDEO, $now, null), $VECTOR, 'null: no claim');
    T::same(Wolvy::signViewerToken('user-8813', 3600, $SECRET, $VIDEO, $now, false), $VECTOR, 'false: no claim');

    $created = ViewerToken::create('user-8813', 3600, $SECRET, $VIDEO, $now, 7);
    T::same([$created['vt'], $created['allow_download']], [$DL_VECTORS['7'][1], 7], 'create() reports allow_download, as the API does');
    T::same(ViewerToken::create('user-8813', 3600, $SECRET, $VIDEO, $now)['allow_download'], false, 'create(): allow_download false without a claim');
    T::same(ViewerToken::create('user-8813', 3600, $SECRET, $VIDEO, $now, true)['allow_download'], true, 'create(): allow_download true');

    $invalid = ['0' => 0, '31' => 31, '-1' => -1, '7.0 (a float)' => 7.0, '"7" (a string)' => '7', '"true" (a string)' => 'true', 'an array' => [7], 'an object' => new \stdClass()];
    foreach ($invalid as $label => $value) {
        T::throws(function () use ($SECRET, $VIDEO, $value) { Wolvy::signViewerToken('u', 3600, $SECRET, $VIDEO, null, $value); }, InvalidArgumentException::class, "allowDownload {$label} is refused");
    }

    // A token with the claim still plays (streaming ignores dl), and the origin reads the claim.
    $fresh = Wolvy::signViewerToken('user-8813', 3600, $SECRET, $VIDEO, null, 7);
    T::same(verify_viewer_token($fresh, $SECRET, $VIDEO), 'user-8813', 'a token with dl verifies like any other');
    T::same(ViewerToken::verify($fresh, $SECRET, $VIDEO), 'user-8813', 'and with the SDK\'s verify()');
    foreach ([[true, true], [7, 7], [1, 1], [30, 30], [null, null], [false, null]] as [$given, $read]) {
        $payload = ViewerToken::decode(Wolvy::signViewerToken('u', 3600, $SECRET, $VIDEO, null, $given));
        T::same(viewer_token_dl($payload['dl'] ?? null), $read, 'the origin\'s viewer_token_dl() reads ' . json_encode($given) . ' as ' . json_encode($read));
    }
    if (function_exists('viewer_token_check')) {
        T::same(viewer_token_check($fresh, $SECRET, $VIDEO)['dl'], 7, 'the origin\'s viewer_token_check() reports dl 7');
    }
});

T::run('offline downloads: a viewer id of "." or ".."', function () use ($SECRET, $VIDEO) {
    foreach (['.', '..', " ..\n"] as $id) {
        foreach ([true, 7] as $dl) {
            T::throws(function () use ($SECRET, $VIDEO, $id, $dl) { Wolvy::signViewerToken($id, 3600, $SECRET, $VIDEO, null, $dl); }, InvalidArgumentException::class, 'refused with allowDownload ' . json_encode($dl) . ' for ' . json_encode($id) . ': its downloads could not be revoked', function (\Throwable $e) {
                return strpos($e->getMessage(), 'revokeDownloads()') !== false;
            });
        }
        T::same(ViewerToken::decode(Wolvy::signViewerToken($id, 3600, $SECRET, $VIDEO))['vid'], trim($id), 'a token that only streams is still signed for ' . json_encode($id));
    }
});

T::run('offline downloads on a configured client', function () use ($SECRET, $VIDEO) {
    $client = new \Wolvy\Client(null, ['viewer_sign_secret' => $SECRET]);
    T::same(ViewerToken::decode($client->signViewerToken('u', 3600, $VIDEO, true))['dl'], true, '$wolvy->signViewerToken($id, $ttl, $video, true)');
    T::same(ViewerToken::decode($client->signViewerToken('u', 3600, $VIDEO, 14))['dl'], 14, '$wolvy->signViewerToken($id, $ttl, $video, 14)');
    T::ok(!array_key_exists('dl', (array) ViewerToken::decode($client->signViewerToken('u', 3600, $VIDEO))), 'no claim by default');
    T::throws(function () use ($client, $VIDEO) { $client->signViewerToken('u', 3600, $VIDEO, 31); }, InvalidArgumentException::class, '31 days is refused');
});

$apiMint = getenv('WOLVY_API_VIEWER_TOKEN') ?: dirname(__DIR__, 3) . '/Wolvy-APIs/app/src/Wire/ViewerToken.php';
if (is_readable($apiMint) && PHP_VERSION_ID >= 70400) {
    T::run('the API\'s own minting code', function () use ($apiMint, $SECRET, $VIDEO) {
        require_once dirname(__DIR__) . '/support/pinned_api_clock.php'; // before mint() first runs
        require_once $apiMint;
        echo '  (API source: ', realpath($apiMint), ')', PHP_EOL;
        $mint = new \ReflectionMethod(\Wolvy\Api\Wire\ViewerToken::class, 'mint');
        if ($mint->getNumberOfRequiredParameters() < 4) {
            echo '  (skipped: that API source still mints tokens without a video)', PHP_EOL;
            return;
        }
        foreach (['user-8813', ' ünï/côdé 42 ', '<script>"&\'', str_repeat('z', 64)] as $id) {
            $trimmed = trim($id); // the API's input check trims before minting
            for ($try = 0; $try < 3; $try++) {
                $second = time();
                $theirs = \Wolvy\Api\Wire\ViewerToken::mint($trimmed, $SECRET, 7200, $VIDEO);
                $mine = Wolvy::signViewerToken($id, 7200, $SECRET, $VIDEO, $second);
                if ($theirs['expires_at'] === $second + 7200) {
                    break; // same second on both sides
                }
            }
            T::same($mine, $theirs['vt'], 'byte-identical to the API\'s own minting for ' . json_encode($id, JSON_UNESCAPED_UNICODE));
        }
    });

    T::run('the API\'s own minting code: the download claim', function () use ($SECRET, $VIDEO, $EXP, $DL_VECTORS) {
        $mint = new \ReflectionMethod(\Wolvy\Api\Wire\ViewerToken::class, 'mint');
        if ($mint->getNumberOfParameters() < 5) {
            echo '  (skipped: that API source mints no download claim)', PHP_EOL;
            return;
        }
        $now = $EXP - 3600;
        foreach ([null, true, 1, 7, 30] as $dl) {
            $GLOBALS['WOLVY_TEST_API_NOW'] = $now;
            try {
                $theirs = \Wolvy\Api\Wire\ViewerToken::mint('user-8813', $SECRET, 3600, $VIDEO, $dl);
            } finally {
                unset($GLOBALS['WOLVY_TEST_API_NOW']);
            }
            T::same($theirs['expires_at'], $EXP, 'mint() ran at the pinned second');
            T::same(Wolvy::signViewerToken('user-8813', 3600, $SECRET, $VIDEO, $now, $dl), $theirs['vt'], 'byte-identical to mint() with dl ' . json_encode($dl));
            if ($dl !== null) {
                T::same($theirs['vt'], $DL_VECTORS[json_encode($dl)][1], 'and to the pinned vector for dl ' . json_encode($dl));
            }
        }
        foreach ([0, 31, -1] as $dl) {
            T::throws(function () use ($SECRET, $VIDEO, $dl) { \Wolvy\Api\Wire\ViewerToken::mint('u', $SECRET, 3600, $VIDEO, $dl); }, \InvalidArgumentException::class, "mint() refuses dl {$dl}…");
            T::throws(function () use ($SECRET, $VIDEO, $dl) { Wolvy::signViewerToken('u', 3600, $SECRET, $VIDEO, null, $dl); }, InvalidArgumentException::class, "…and so does the SDK");
        }
    });
} else {
    echo '  (skipped: the API source was not found; set WOLVY_API_VIEWER_TOKEN to compare with it)', PHP_EOL;
}
