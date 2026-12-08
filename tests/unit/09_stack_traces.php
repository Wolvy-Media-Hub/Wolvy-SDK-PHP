<?php
/**
 * The API key, the secrets and the Authorization header never appear in an exception's stack
 * trace, on any PHP version. PHP 7.4 to 8.1 ignore #[\SensitiveParameter], so each check opens
 * the SensitiveParameterValue that 8.2+ records and looks at the value itself: what an older PHP
 * would show with zend.exception_ignore_args = Off. Then the same in a child PHP with OPcache on,
 * whose optimiser removes assignments that nothing reads.
 */

use Wolvy\Webhook;

T::section('Secrets in stack traces');

require_once dirname(__DIR__) . '/support/laravel_stubs.php';
require_once dirname(__DIR__) . '/support/trace_calls.php';

T::run('no key or secret in any frame, even without #[\SensitiveParameter]', function () {
    $saved = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0'); // arguments recorded in traces, as on many dev setups
    try {
        foreach (wolvy_test_secret_calls() as $label => [$secret, $call]) {
            try {
                $call();
                T::ok(false, "{$label}: expected an exception");
            } catch (\Throwable $e) {
                $leak = wolvy_test_trace_leak($e, $secret);
                T::ok($leak === null, "{$label}: not in the trace (" . get_class($e) . ')', (string) $leak);
            }
        }
    } finally {
        ini_set('zend.exception_ignore_args', (string) $saved);
    }
});

T::run('the parameter itself reads [redacted] once the function has started', function () {
    $saved = ini_get('zend.exception_ignore_args');
    ini_set('zend.exception_ignore_args', '0');
    try {
        try {
            Webhook::verify('{}', null, 'whsec_visible?');
        } catch (\Throwable $e) {
            $arg = $e->getTrace()[0]['args'][2];
            if (PHP_VERSION_ID >= 80200 && $arg instanceof \SensitiveParameterValue) {
                $arg = $arg->getValue();
            }
            T::same($arg, '[redacted]', 'Webhook::verify() records "[redacted]" as its secret argument');
        }
    } finally {
        ini_set('zend.exception_ignore_args', (string) $saved);
    }
});

T::run('with OPcache optimising (a child PHP)', function () {
    $php = escapeshellarg(PHP_BINARY);
    $probe = shell_exec($php . ' -d opcache.enable_cli=1 -r ' . escapeshellarg('echo function_exists("opcache_get_status") && is_array(@opcache_get_status(false)) ? "on" : "off";') . ' 2>&1');
    if (trim((string) $probe) !== 'on') {
        echo '  (skipped: OPcache is not available to the command-line PHP)', PHP_EOL;
        return;
    }
    $support = dirname(__DIR__) . '/support';
    $script = 'require ' . var_export(dirname(__DIR__) . '/bootstrap.php', true) . ';'
        . 'require ' . var_export($support . '/laravel_stubs.php', true) . ';'
        . 'require ' . var_export($support . '/trace_calls.php', true) . ';'
        . 'echo is_array(opcache_get_status(false)) ? "" : "OPcache off ", wolvy_test_trace_run() ?? "clean";';
    // file_update_protection=0: OPcache otherwise leaves a file changed in the last 2 seconds
    // unoptimised, which would hide the problem right after an edit.
    $flags = ' -d opcache.enable_cli=1 -d opcache.file_update_protection=0 -d zend.exception_ignore_args=0';
    foreach (['' => 'OPcache', ' -d opcache.jit=tracing -d opcache.jit_buffer_size=16M' => 'OPcache and the JIT'] as $jit => $label) {
        $output = shell_exec($php . $flags . $jit . ' -r ' . escapeshellarg($script) . ' 2>&1');
        T::same(trim((string) $output), 'clean', "no key or secret in any frame with {$label} on");
    }
});
