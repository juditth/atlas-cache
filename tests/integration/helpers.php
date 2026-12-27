<?php
declare(strict_types=1);
if (PHP_SAPI !== 'cli' || !defined('ATLAS_TEST_SUITE') || !ATLAS_TEST_SUITE) { exit(1); }
function expectCache(bool $ok, string $label): void
{
    if (!$ok) { throw new RuntimeException($label); }
    echo "PASS $label\n";
}

// A HIT terminates the PHP process before WordPress loads.
function readCache(array $server, array $cookies = []): string
{
    $code = '[$_SERVER, $_COOKIE] = json_decode($argv[1], true); require $argv[2]; echo "wordpress";';
    if (getenv('ATLAS_LINE_DIR')) $code = 'require ini_get("auto_prepend_file"); ' . $code;
    $proc = proc_open([PHP_BINARY, '-r', $code, json_encode([$server, $cookies], JSON_THROW_ON_ERROR),
        WP_CONTENT_DIR . '/advanced-cache.php'], [1 => ['pipe', 'w']], $pipes);
    $output = stream_get_contents($pipes[1]);
    fclose($pipes[1]);
    if (proc_close($proc) !== 0) { throw new RuntimeException('Drop-in failed'); }
    return $output;
}
