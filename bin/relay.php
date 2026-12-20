<?php

declare(strict_types=1);

/**
 * Root side of a TSS Gateway call (CP-40). Run only by the admin binary AutoInstallSsl/Gateway, which cPanel
 * starts as root when an account calls UAPI AutoInstallSsl::gateway:
 *
 *   php relay.php --account <cPanel account>     request JSON on standard input, answer JSON on standard output
 *
 * The account name comes from cPanel, never from the request. See SslPlugin\Gateway\Relay for every check.
 */

use SslPlugin\Config;
use SslPlugin\Gateway\Credentials;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Gateway\Relay;

if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    exit(1);
}
require dirname(__DIR__) . '/src/Autoload.php';

$account = ($argv[1] ?? '') === '--account' ? (string)($argv[2] ?? '') : '';
if (!preg_match('/^[a-z0-9][a-z0-9_.-]{0,31}$/', $account) || $account === 'root' || posix_getpwnam($account) === false) {
    echo json_encode(['status' => 400, 'body' => json_encode(['code' => 'VAX-0', 'message' => 'Unknown account.'])]);
    exit(0);
}

$payload = (string)stream_get_contents(STDIN, Relay::MAX_BODY * 2);
$relay   = new Relay(new CurlTransport(), Config::load()->environment(), Credentials::load());
echo json_encode($relay->handle($account, $payload), JSON_UNESCAPED_SLASHES);
