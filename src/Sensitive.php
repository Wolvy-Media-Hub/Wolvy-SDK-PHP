<?php

namespace Wolvy;

/**
 * Keeps API keys and secrets out of stack traces, on every PHP version. @internal
 *
 * A stack trace records each parameter's value at the moment the exception is created, and
 * #[\SensitiveParameter] hides one only from PHP 8.2 on. On PHP 7.4 to 8.1 with
 * `zend.exception_ignore_args` off (the development default), an exception thrown while a key
 * was still in a parameter would carry it in getTrace(), error trackers and logs. So every
 * public function that takes a key or secret starts with
 *
 *     $secretValue = Sensitive::take($secret);
 *
 * which returns the value and leaves "[redacted]" in the parameter. Passing the parameter by
 * reference matters: OPcache drops a plain `$secret = '[redacted]';` that nothing reads afterwards
 * as a dead store, and the trace would show the secret again.
 */
final class Sensitive
{
    /** What a trace shows instead of the value. */
    const REDACTED = '[redacted]';

    /**
     * Returns the parameter's value and replaces it with "[redacted]".
     *
     * @param mixed $parameter
     * @return mixed
     */
    public static function take(&$parameter)
    {
        $value = $parameter;
        $parameter = self::REDACTED;
        return $value;
    }
}
