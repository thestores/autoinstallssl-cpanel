#!/usr/local/cpanel/3rdparty/bin/php
<?php

declare(strict_types=1);

/**
 * Moving the orders of the earlier version, AutoInstall SSL 3.x, over, started as root from WHM (or by hand):
 * runs "sslplugin.php migrate:look" or "migrate:run" as each cPanel account that has a 3.x order list, and keeps
 * what they report in /var/cpanel/autoinstallssl/migration.json (root, 0600) for the WHM page.
 *
 * Root opens nothing inside a home directory: it only sees whether the 3.x list exists there. The work runs with
 * the account's own rights, as the scheduler's jobs do, and never at the same moment as one of them.
 *
 *   migrate.php look              which 3.x orders there are and whether each can move (nothing changes)
 *   migrate.php run               move every order that can move now
 *   migrate.php run --only=USER   one account
 *   migrate.php auto              what the install and the daily task start: nothing on a server that never had
 *                                 3.x; otherwise 3.x's API credentials and (once) its test/live mode are taken
 *                                 over, then the same as "run". An order that could not move is tried again daily.
 *                                 Once every order is done with (not before 7 days, at the latest 90 days after the
 *                                 first automatic move), the files
 *                                 3.x left behind are deleted (see Cleanup): each account's ~/.autoinstallssl as the
 *                                 account, then legacy-3x and 3.x's key file; the daily task does nothing after that.
 *
 * For a 3.x order with no token kept, root reads the token by the order number with the reseller API credentials,
 * and hands it to the account only when the order's domain belongs to that account and its website on this server
 * serves the order's certificate already (OrderToken). The token goes on the standard input, never the command line.
 */

use SslPlugin\Config;
use SslPlugin\Gateway\Credentials;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Migration\Cleanup;
use SslPlugin\Migration\OldCredentials;
use SslPlugin\Migration\OldStore;
use SslPlugin\Migration\OrderToken;
use SslPlugin\Worker\HookEvent;
use SslPlugin\Whm\Settings;
use SslPlugin\Worker\LogBook;

if (PHP_SAPI !== 'cli' || !function_exists('posix_geteuid') || posix_geteuid() !== 0) {
    fwrite(STDERR, "Run as root from the command line.\n");
    exit(1);
}
require dirname(__DIR__) . '/src/Autoload.php';

const SP_PHP     = '/usr/local/cpanel/3rdparty/bin/php';
const SP_TIMEOUT = 900;
const SP_STATE   = '/var/cpanel/autoinstallssl';
const SP_RESULT  = SP_STATE . '/migration.json';

$action = $argv[1] ?? '';
if (!in_array($action, ['look', 'run', 'auto'], true)) {
    fwrite(STDERR, "Usage: migrate.php look|run|auto [--only=USER]\n");
    exit(2);
}
$auto = $action === 'auto';
if ($auto) {
    if (!is_dir(OldCredentials::LEGACY) || is_link(OldCredentials::LEGACY)) {
        exit(0); // 3.x was never on this server
    }
    $old3x = new OldCredentials();
    $old3x->takeInto();
    // the first automatic move: 3.x's files go at the latest Cleanup::WAIT after it
    if (!is_file(OldCredentials::LEGACY . '/.since')) {
        @file_put_contents(OldCredentials::LEGACY . '/.since', gmdate('c') . "\n");
        @chmod(OldCredentials::LEGACY . '/.since', 0600);
    }
    // 3.x's mode, once: a server whose 3.x worked in test mode goes on in test mode; later the setting is the admin's
    $taken = OldCredentials::LEGACY . '/.mode-taken';
    if (!is_file($taken)) {
        if ($old3x->mode() === \SslPlugin\Gateway\Environment::SANDBOX && Settings::current()['environment'] !== 'sandbox') {
            Settings::save(array_merge(Settings::current(), ['environment' => 'sandbox']));
        }
        @file_put_contents($taken, gmdate('c') . "\n");
        @chmod($taken, 0600);
    }
    $action = 'run';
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
$runUser = is_executable('/usr/sbin/runuser') ? '/usr/sbin/runuser' : (is_executable('/sbin/runuser') ? '/sbin/runuser' : '');
if ($runUser === '') {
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
$state = ['action' => $action, 'auto' => $auto, 'running' => true, 'started_at' => time(), 'finished_at' => 0, 'accounts' => []];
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
// a run that dies on the way (a fatal error, a full disk) does not leave WHM saying "moving" for an hour
register_shutdown_function(static function () use (&$state, $write): void {
    if (($state['running'] ?? false) === true) {
        $state['running']     = false;
        $state['finished_at'] = time();
        $write($state);
        LogBook::server('error', 'The move from AutoInstall SSL 3.x stopped before it finished (see the PHP error log). It can be started again.');
    }
});

$environment = Config::load()->environment();
$sandbox     = $environment->mode() === \SslPlugin\Gateway\Environment::SANDBOX;
$header      = Credentials::load()->header($environment->mode());
// which account each domain belongs to and where its SSL site listens, from cPanel's own list (root only):
// "domain: user==owner==type==parent==docroot==ip:80==ip:443==..."
$owners = [];
$listen = [];
foreach (@file('/etc/userdatadomains', FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [] as $line) {
    [$domain, $rest] = array_map('trim', explode(':', $line, 2) + [1 => '']);
    $fields = explode('==', $rest);
    $domain = strtolower($domain);
    $owners[$domain] = $fields[0] ?? '';
    $listen[$domain] = $fields[6] ?? '';
}
$served = static function (string $host) use ($listen): string {
    $domain = (string)preg_replace('/^www\./', '', $host);

    return OrderToken::servedHere($host, ($listen[$domain] ?? '') !== '' ? $listen[$domain] : '127.0.0.1:443');
};
$lookup = $header !== null ? new OrderToken(new CurlTransport(), $environment, $header, $served) : null;

/**
 * Runs one sslplugin.php command as the account; tokens (if any) go on its standard input.
 *
 * @param array<string,string>|null $tokens
 * @return array{0:mixed,1:string} the decoded report, and why there is none
 */
$runAs = static function (string $user, array $env, string $command, ?array $tokens, string $order = '') use ($runUser): array {
    if ($tokens !== null) {
        $env['SSLPLUGIN_TOKENS_ON_STDIN'] = '1';
    }
    $process = proc_open(
        array_merge([$runUser, '-u', $user, '--', SP_PHP, __DIR__ . '/sslplugin.php', $command], $order !== '' ? [$order] : []),
        [0 => $tokens !== null ? ['pipe', 'r'] : ['file', '/dev/null', 'r'], 1 => ['pipe', 'w'], 2 => ['file', '/dev/null', 'w']],
        $pipes,
        '/',
        $env,
    );
    if (!is_resource($process)) {
        return [null, 'it could not be started'];
    }
    if ($tokens !== null) {
        fwrite($pipes[0], (string)json_encode(['tokens' => $tokens]));
        fclose($pipes[0]);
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

    return [$why === '' ? $report : null, $why !== '' ? $why : (is_array($report) ? '' : 'it ended without a report (see the PHP error log)')];
};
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
        $state['accounts'][$user] = ['error' => '', 'skipped' => 'The account is suspended; it was left as it is. Move its orders once it is active again.', 'rows' => []];
        continue;
    }
    $env = ['PATH' => '/usr/local/cpanel/3rdparty/bin:/usr/local/bin:/usr/bin:/bin', 'HOME' => (string)$account['dir'], 'USER' => $user, 'LOGNAME' => $user, 'LANG' => 'C'];
    if ($sandbox) {
        $env['SSLPLUGIN_ENV'] = 'sandbox';
    }
    $why    = '';
    $report = null;
    $first  = null;
    $tokens = [];
    $notes  = [];
    $out    = '';
    if ($lookup !== null) {
        // first see which rows have no token, then read those by order number (checked, see OrderToken)
        [$first, $why] = $runAs($user, $env, 'migrate:look', null);
        foreach ($why === '' && is_array($first['rows'] ?? null) ? $first['rows'] : [] as $row) {
            $order  = (string)($row['order'] ?? '');
            $domain = strtolower((string)($row['domain'] ?? ''));
            if (($row['state'] ?? '') !== 'no_token' || $order === '') {
                continue;
            }
            if (($owners[$domain] ?? '') !== $user) {
                $notes[$order] = 'The website of this order is not one of this account, so its token was not read by the order number.';
                continue;
            }
            $found = $lookup->verified($order, $domain);
            if ($found instanceof \SslPlugin\Gateway\Token) {
                $tokens[$order] = $found->value();
            } else {
                $notes[$order] = $found;
            }
        }
    }
    if ($why === '') {
        if ($action === 'look' && $lookup !== null) {
            $report = $first;
        } else {
            [$report, $why] = $runAs($user, $env, $action === 'look' ? 'migrate:look' : 'migrate:run', $action === 'run' && $tokens !== [] ? $tokens : null);
        }
    }
    // a saved token the service refused comes back as "no token" from the run: read those by order number too
    // and run once more for them only
    if ($why === '' && $action === 'run' && $lookup !== null && is_array($report['rows'] ?? null)) {
        $again = [];
        foreach ($report['rows'] as $row) {
            $order  = (string)($row['order'] ?? '');
            $domain = strtolower((string)($row['domain'] ?? ''));
            if (($row['state'] ?? '') !== 'no_token' || $order === '' || isset($tokens[$order]) || isset($notes[$order])) {
                continue;
            }
            if (($owners[$domain] ?? '') !== $user) {
                $notes[$order] = 'The website of this order is not one of this account, so its token was not read by the order number.';
                continue;
            }
            $found = $lookup->verified($order, $domain);
            if ($found instanceof \SslPlugin\Gateway\Token) {
                $again[$order] = $found->value();
            } else {
                $notes[$order] = $found;
            }
        }
        $byOrder = [];
        foreach ($again as $order => $value) {
            // only that order: the others were tried once already
            [$second, $whyAgain] = $runAs($user, $env, 'migrate:run', [$order => $value], (string)$order);
            foreach ($whyAgain === '' && is_array($second['rows'] ?? null) ? $second['rows'] : [] as $row) {
                $byOrder[(string)($row['order'] ?? '')] = $row;
            }
        }
        if ($byOrder !== []) {
            foreach ($report['rows'] as $i => $row) {
                $order = (string)($row['order'] ?? '');
                if (isset($again[$order], $byOrder[$order])) {
                    $report['rows'][$i] = $byOrder[$order];
                }
            }
        }
        unset($again);
    }
    if (is_array($report ?? null) && is_array($report['rows'] ?? null)) {
        foreach ($report['rows'] as $i => $row) {
            $order = (string)($row['order'] ?? '');
            if (($row['state'] ?? '') === 'no_token' && isset($tokens[$order])) {
                $report['rows'][$i]['state'] = 'movable';
                $report['rows'][$i]['text']  = 'Ready: the token is read with your reseller API credentials, and the website uses this order\'s certificate.';
            } elseif (($row['state'] ?? '') === 'no_token' && isset($notes[$order])) {
                $report['rows'][$i]['text'] = $notes[$order];
            }
        }
    }
    $out = json_encode($report ?? null);
    unset($tokens);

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
// the files 3.x left behind go once nothing more can come from them (automatic runs over every account only)
$since = (int)@filemtime(OldCredentials::LEGACY . '/.since');
if ($auto && $only === '' && Cleanup::due($state, $since, time(), (new OldCredentials())->allTaken())) {
    $left = 0;
    foreach (glob('/var/cpanel/users/*') ?: [] as $file) {
        $user    = basename($file);
        $account = preg_match('/^[a-z0-9][a-z0-9_.-]{0,31}$/', $user) === 1 && $user !== 'system' ? posix_getpwnam($user) : false;
        if ($account === false || (int)$account['uid'] === 0 || !is_dir((string)$account['dir']) || !(new OldStore((string)$account['dir']))->hasFolder()) {
            continue;
        }
        $env = ['PATH' => '/usr/local/cpanel/3rdparty/bin:/usr/local/bin:/usr/bin:/bin', 'HOME' => (string)$account['dir'], 'USER' => $user, 'LOGNAME' => $user, 'LANG' => 'C'];
        [$done] = $runAs($user, $env, 'migrate:clean', null);
        if (!is_array($done) || ($done['removed'] ?? false) !== true) {
            $left++;
        }
    }
    if ($left === 0) {
        // root's own files only: never follows a link
        $wipe = static function (string $dir) use (&$wipe): void {
            foreach (scandir($dir) ?: [] as $name) {
                if ($name === '.' || $name === '..') {
                    continue;
                }
                $path = $dir . '/' . $name;
                is_dir($path) && !is_link($path) ? $wipe($path) : @unlink($path);
            }
            @rmdir($dir);
        };
        if (is_dir(OldCredentials::LEGACY) && !is_link(OldCredentials::LEGACY)) {
            $wipe(OldCredentials::LEGACY);
        }
        if (is_file(OldCredentials::KEYFILE) && !is_link(OldCredentials::KEYFILE)) {
            @unlink(OldCredentials::KEYFILE);
        }
        $state['cleaned_at'] = time();
        $write($state);
        LogBook::server('info', 'The files AutoInstall SSL 3.x left behind were deleted: its orders are moved or done with.');
    }
}
flock($lock, LOCK_UN);
flock($mine, LOCK_UN);

// the overview shows the moved orders right away
if ($moved > 0) {
    passthru(escapeshellarg(SP_PHP) . ' ' . escapeshellarg(__DIR__ . '/scheduler.php') . ' --now >/dev/null 2>&1');
}
exit(0);
