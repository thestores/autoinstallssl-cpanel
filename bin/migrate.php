#!/usr/local/cpanel/3rdparty/bin/php
<?php

declare(strict_types=1);

/**
 * Moving the orders of the earlier plugin "AutoInstall SSL" 3.x over, started as root from WHM (or by hand):
 * runs "sslplugin.php migrate:look" or "migrate:run" as each cPanel account that has a 3.x order list, and keeps
 * what they report in /var/cpanel/sslautomation/migration.json (root, 0600) for the WHM page.
 *
 * Root opens nothing inside a home directory: it only sees whether the 3.x list exists there. The work runs with
 * the account's own rights, as the scheduler's jobs do, and never at the same moment as one of them.
 *
 *   migrate.php look              which 3.x orders there are and whether each can move (nothing changes)
 *   migrate.php run               move every order that can move now
 *   migrate.php run --only=USER   one account
 */

use SslPlugin\Config;
use SslPlugin\Migration\OldStore;
use SslPlugin\Worker\HookEvent;
use SslPlugin\Worker\LogBook;

if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    fwrite(STDERR, "Run as root from the command line.\n");
    exit(1);
}
require dirname(__DIR__) . '/src/Autoload.php';

const SP_PHP     = '/usr/local/cpanel/3rdparty/bin/php';
const SP_TIMEOUT = 900;
const SP_STATE   = '/var/cpanel/sslautomation';
const SP_RESULT  = SP_STATE . '/migration.json';

$action = $argv[1] ?? '';
if (!in_array($action, ['look', 'run'], true)) {
    fwrite(STDERR, "Usage: migrate.php look|run [--only=USER]\n");
    exit(2);
}
$only = '';
foreach ($argv as $argument) {
    if (str_starts_with($argument, '--only=')) {
        $only = HookEvent::name(substr($argument, 7));
        if ($only === '') {
            exit(2);
        }
    }
}
$runAs = is_executable('/usr/sbin/runuser') ? '/usr/sbin/runuser' : (is_executable('/sbin/runuser') ? '/sbin/runuser' : '');
if ($runAs === '') {
    fwrite(STDERR, "runuser was not found on this server.\n");
    exit(1);
}

@mkdir(SP_STATE, 0755, true);
// one move at a time, and never while the scheduler runs the accounts
$mine = fopen(SP_STATE . '/migrate.lock', 'c');
if ($mine === false || !flock($mine, LOCK_EX | LOCK_NB)) {
    fwrite(STDERR, "A move is running already.\n");
    exit(0);
}
$lock = fopen(SP_STATE . '/scheduler.lock', 'c');
if ($lock === false || !flock($lock, LOCK_EX)) {
    exit(1);
}
$state = ['action' => $action, 'running' => true, 'started_at' => time(), 'finished_at' => 0, 'accounts' => []];
$old   = is_readable(SP_RESULT) ? json_decode((string)file_get_contents(SP_RESULT), true) : null;
if ($only !== '' && is_array($old['accounts'] ?? null)) {
    $state['accounts'] = $old['accounts']; // one account again: the others keep what was found before
}
$write = static function (array $state): void {
    $temp = SP_RESULT . '.' . bin2hex(random_bytes(4)) . '.tmp';
    $old  = umask(0077);
    if (@file_put_contents($temp, (string)json_encode($state, JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE), LOCK_EX) !== false) {
        @chmod($temp, 0600);
        @rename($temp, SP_RESULT) || @unlink($temp);
    }
    umask($old);
};
$write($state);

$sandbox = Config::load()->environment()->mode() === \SslPlugin\Gateway\Environment::SANDBOX;
$moved   = 0;
foreach (glob('/var/cpanel/users/*') ?: [] as $file) {
    $user = basename($file);
    if (!preg_match('/^[a-z0-9][a-z0-9_.-]{0,31}$/', $user) || $user === 'system' || ($only !== '' && $user !== $only)) {
        continue;
    }
    $account = posix_getpwnam($user);
    if ($account === false || (int)$account['uid'] === 0 || !is_dir((string)$account['dir'])) {
        continue;
    }
    if (!(new OldStore((string)$account['dir']))->exists()) {
        unset($state['accounts'][$user]);
        continue;
    }
    if (file_exists('/var/cpanel/suspended/' . $user)) {
        $state['accounts'][$user] = ['error' => 'The account is suspended; it was left as it is.', 'rows' => []];
        continue;
    }
    $env = ['PATH' => '/usr/local/cpanel/3rdparty/bin:/usr/local/bin:/usr/bin:/bin', 'HOME' => (string)$account['dir'], 'USER' => $user, 'LOGNAME' => $user, 'LANG' => 'C'];
    if ($sandbox) {
        $env['SSLPLUGIN_ENV'] = 'sandbox';
    }
    $process = proc_open(
        [$runAs, '-u', $user, '--', SP_PHP, __DIR__ . '/sslplugin.php', $action === 'look' ? 'migrate:look' : 'migrate:run'],
        [0 => ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        '/',
        $env,
    );
    if (!is_resource($process)) {
        continue;
    }
    stream_set_blocking($pipes[1], false);
    $out      = '';
    $why      = '';
    $deadline = microtime(true) + SP_TIMEOUT;
    while (true) {
        $out .= (string)stream_get_contents($pipes[1]);
        if (strlen($out) > 1048576) {
            $why = 'it printed too much and was stopped';
            proc_terminate($process, 9);
            break;
        }
        if (!proc_get_status($process)['running']) {
            $out .= (string)stream_get_contents($pipes[1]);
            break;
        }
        if (microtime(true) >= $deadline) {
            $why = 'it did not finish within ' . (SP_TIMEOUT / 60) . ' minutes and was stopped';
            proc_terminate($process, 9);
            break;
        }
        usleep(50000);
    }
    fclose($pipes[1]);
    proc_close($process);

    $report = json_decode($out, true);
    $rows   = [];
    foreach (is_array($report['rows'] ?? null) && $why === '' ? $report['rows'] : [] as $row) {
        if (!is_array($row)) {
            continue;
        }
        $rows[] = [
            'order'  => preg_match('/^[0-9]{1,15}$/', (string)($row['order'] ?? '')) === 1 ? (string)$row['order'] : '',
            'domain' => preg_match('/^[a-z0-9.*-]{0,253}$/', (string)($row['domain'] ?? '')) === 1 ? (string)$row['domain'] : '',
            'state'  => preg_match('/^[a-z_]{1,20}$/', (string)($row['state'] ?? '')) === 1 ? (string)$row['state'] : 'failed',
            'text'   => mb_substr((string)($row['text'] ?? ''), 0, 400),
        ];
        if (($row['state'] ?? '') === 'moved' && $action === 'run') {
            $moved++;
        }
    }
    $state['accounts'][$user] = is_array($report) && $why === ''
        ? ['error' => '', 'rows' => $rows, 'at' => time()]
        : ['error' => 'The run for this account gave no result: ' . ($why !== '' ? $why : 'it ended without a report (see the PHP error log)') . '.', 'rows' => [], 'at' => time()];
    $write($state);
}
ksort($state['accounts']);
$state['running']     = false;
$state['finished_at'] = time();
$write($state);
if ($action === 'run') {
    LogBook::server('info', 'Moved from AutoInstall SSL 3.x: ' . $moved . ' order' . ($moved === 1 ? '' : 's') . '.');
}
flock($lock, LOCK_UN);
flock($mine, LOCK_UN);

// the overview shows the moved orders right away
if ($moved > 0) {
    passthru(escapeshellarg(SP_PHP) . ' ' . escapeshellarg(__DIR__ . '/scheduler.php') . ' --now >/dev/null 2>&1');
}
exit(0);
