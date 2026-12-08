<?php
/**
 * time() for the Developer API's own minting code (namespace Wolvy\Api\Wire) when the tests load
 * it: the second in $GLOBALS['WOLVY_TEST_API_NOW'] when set, else the real clock. It lets a test
 * compare tokens with the API's own minting for a fixed exp. Load it before that code first
 * calls time(): PHP remembers which time() a call site uses.
 */

namespace Wolvy\Api\Wire;

if (!function_exists('Wolvy\\Api\\Wire\\time')) {
    function time(): int
    {
        return isset($GLOBALS['WOLVY_TEST_API_NOW']) ? (int) $GLOBALS['WOLVY_TEST_API_NOW'] : \time();
    }
}
