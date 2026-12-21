<?php

declare(strict_types=1);

namespace SslPlugin\Web;

use SslPlugin\Branding\Logo;
use SslPlugin\Config;
use SslPlugin\Acme\AcmeSettings;
use SslPlugin\Gateway\Credentials;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\Token;
use SslPlugin\Gateway\TransportException;
use SslPlugin\Migration\Mover;
use SslPlugin\Migration\OldCredentials;
use SslPlugin\Update\Updater;
use SslPlugin\Version;
use SslPlugin\View\View;
use SslPlugin\Whm\Diagnostics;
use SslPlugin\Whm\Overview;
use SslPlugin\Whm\Settings;
use SslPlugin\Worker\Index;
use SslPlugin\Worker\LogBook;

/**
 * The WHM side, for the root user only: turns a request into the HTML of the content area.
 *
 *   ?page=           overview of every account's certificates (POST do=run starts the scheduler now)
 *   ?page=settings   test mode, branding (name, logo, colour) and links (POST saves); TSS reseller API credentials
 *                    (POST do=credentials saves them root-only and tries each saved pair)
 *   ?page=logs       what the accounts' runs and pages did: Gateway calls, problems (&account=, &problems=1,
 *                    &download=1 gives the same entries as a text file for support)
 *   ?page=diagnostics  one text file for support: versions, scheduler, settings, certificates, recent problems
 *   ?page=migrate    orders of the earlier version, AutoInstall SSL 3.x,: look for them, move them (POST do=look|run, both
 *                    run bin/migrate.php in the background) and take its reseller API credentials over (do=credentials)
 */
final class WhmApp
{
    public const SELF = 'index.php';

    /** @param \Closure():bool $startScheduler starts a scheduler run in the background, true when it was started */
    public function __construct(
        private readonly FormGuard $guard,
        private readonly View $view,
        private readonly \Closure $startScheduler,
        private readonly string $settingsFile = Config::FILE,
        private readonly string $indexFile = Index::FILE,
        private readonly string $cronFile = '/etc/cron.d/autoinstallssl',
        private readonly string $autosslFile = '/var/cpanel/autossl.json',
        private readonly string $logDir = LogBook::DIR,
        private readonly string $cpanelVersionFile = '/usr/local/cpanel/version',
        private readonly string $osFile = '/etc/os-release',
        /** starts bin/update.php check|install|rollback in the background, true when it was started @var (\Closure(string):bool)|null */
        private readonly ?\Closure $startUpdate = null,
        private readonly string $updateState = Updater::STATE,
        private readonly string $updateWork = Updater::WORK,
        private readonly string $credentialsFile = Credentials::FILE,
        /** tries a pair: fn(string $mode, string $authorization): ?bool (true accepted, false refused, null no answer) @var (\Closure(string,string):?bool)|null */
        private readonly ?\Closure $checkCredentials = null,
        private readonly string $acmeFile = AcmeSettings::FILE,
        private readonly string $acmeRefusedFile = AcmeSettings::REFUSED,
        private readonly string $acmeProviderFile = AcmeSettings::PROVIDER,
        /** reads an ACME server address: fn(string $url): ?bool (true an ACME directory, false not one, null no answer) @var (\Closure(string):?bool)|null */
        private readonly ?\Closure $checkAcmeDirectory = null,
        /** starts bin/migrate.php look|run in the background, true when it was started @var (\Closure(string):bool)|null */
        private readonly ?\Closure $startMigration = null,
        private readonly string $migrationFile = '/var/cpanel/autoinstallssl/migration.json',
        private readonly string $oldPluginDir = OldCredentials::LEGACY,
        private readonly string $oldSettings = OldCredentials::SETTINGS,
        private readonly string $oldKeyFile = OldCredentials::KEYFILE,
    ) {
    }

    /**
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     * @param array<string,array{error:int,bytes:string}> $uploads uploaded files by field name, already read
     */
    public function handle(string $method, array $query, array $post, array $uploads = []): string
    {
        return match ($query['page'] ?? '') {
            'settings' => $this->settings($method, $post, $uploads),
            'logs'     => $this->logs($query),
            'update'   => $this->update($method, $post),
            'migrate'  => $this->migrate($method, $post),
            default    => $this->overview($method, $post),
        };
    }

    /**
     * The log as a text file instead of a page, or null when the request is not for one.
     *
     * @param array<string,mixed> $query
     * @return array{name:string,type:string,body:string}|null
     */
    public function download(string $method, array $query): ?array
    {
        if (strtoupper($method) === 'GET' && ($query['page'] ?? '') === 'diagnostics') {
            return $this->diagnostics();
        }
        if (strtoupper($method) !== 'GET' || ($query['page'] ?? '') !== 'logs' || ($query['download'] ?? '') !== '1') {
            return null;
        }
        $filter = $this->logFilter($query);
        $lines  = [];
        foreach (LogBook::read($this->logDir, $filter['account'], $filter['problems'], 5000) as $entry) {
            $lines[] = implode(chr(9), [
                gmdate('Y-m-d H:i:s', (int)$entry['t']) . ' UTC',
                $entry['account'] === LogBook::SERVER ? 'server' : $entry['account'],
                $entry['level'],
                $entry['what'],
                $entry['status'] > 0 ? (string)$entry['status'] : '',
                $entry['kind'] === 'gateway' ? $entry['seconds'] . 's' : '',
                $entry['trace'],
                $entry['text'],
            ]);
        }
        $name = 'ssl-log-' . ($filter['account'] !== '' ? str_replace('_', '', $filter['account']) . '-' : '') . gmdate('Ymd-His') . '.txt';

        $head = 'Module ' . Version::current() . ', ' . count($lines) . ' entries, newest first';

        return ['name' => $name, 'type' => 'text/plain; charset=utf-8', 'body' => implode(PHP_EOL, array_merge([$head], $lines)) . PHP_EOL];
    }

    /** @return array{name:string,type:string,body:string} */
    private function diagnostics(): array
    {
        preg_match('/^PRETTY_NAME="?([^"\n]*)/m', (string)@file_get_contents($this->osFile), $os);
        $server = [
            'cpanel'           => trim((string)@file_get_contents($this->cpanelVersionFile)),
            'php'              => PHP_VERSION,
            'os'               => (string)($os[1] ?? ''),
            'scheduled'        => is_file($this->cronFile),
            'credentials'      => (static fn (Credentials $c): array => ['live' => $c->pair(Environment::PRODUCTION) !== null, 'test' => $c->pair(Environment::SANDBOX) !== null])(Credentials::load($this->credentialsFile)),
            'autossl_replaces' => self::autosslReplaces($this->autosslFile),
            'uapi_input'       => \SslPlugin\Whm\UapiInput::reads($this->cpanelVersionFile),
        ];
        $body = Diagnostics::text($server, Settings::current($this->settingsFile), Overview::load($this->indexFile), LogBook::read($this->logDir, '', true, Diagnostics::PROBLEMS));

        return ['name' => 'ssl-diagnostics-' . gmdate('Ymd-His') . '.txt', 'type' => 'text/plain; charset=utf-8', 'body' => $body];
    }

    /** @param array<string,mixed> $query */
    private function logs(array $query): string
    {
        $filter = $this->logFilter($query);

        return $this->view->render('whm/logs', [
            'entries'  => LogBook::read($this->logDir, $filter['account'], $filter['problems'], 300),
            'accounts' => $filter['accounts'],
            'account'  => $filter['account'],
            'problems' => $filter['problems'],
            'version'  => Version::current(),
        ]);
    }

    /**
     * @param array<string,mixed> $query
     * @return array{account:string,problems:bool,accounts:string[]}
     */
    private function logFilter(array $query): array
    {
        $accounts = LogBook::accounts($this->logDir);
        $asked    = is_string($query['account'] ?? null) ? $query['account'] : '';

        return [
            'account'  => in_array($asked, $accounts, true) ? $asked : '',
            'problems' => ($query['problems'] ?? '') === '1',
            'accounts' => $accounts,
        ];
    }

    /** @param array<string,mixed> $post */
    private function overview(string $method, array $post): string
    {
        $flash = null;
        if (strtoupper($method) === 'POST') {
            if (($post['do'] ?? '') === 'run' && $this->guard->accepts('run', $method, $post)) {
                $flash = ($this->startScheduler)()
                    ? ['tone' => 'success', 'title' => 'A run was started', 'text' => 'Every account is checked now. Reload this page in a minute to see the result.']
                    : ['tone' => 'danger', 'title' => 'The run could not be started', 'text' => 'Check that the scheduler file of the module is in place.'];
            } else {
                $flash = ['tone' => 'warning', 'title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.'];
            }
        }
        $overview = Overview::load($this->indexFile);

        return $this->view->render('whm/overview', [
            'flash'     => $flash,
            'rows'      => $overview->rows,
            'counts'    => $overview->counts,
            'writtenAt' => $overview->writtenAt,
            'scheduled' => is_file($this->cronFile),
            'sandbox'   => Settings::current($this->settingsFile)['environment'] === 'sandbox',
            'autosslReplaces' => self::autosslReplaces($this->autosslFile),
            'unsafeUapi' => \SslPlugin\Whm\UapiInput::reads($this->cpanelVersionFile) === false,
            'version'   => Version::current(),
            'newVersion' => ($state = $this->updates()->state())['available'] ? (string)$state['latest'] : '',
            'oldPlugin' => $this->oldPluginHere(),
            'moveWaits' => $this->oldPluginHere() && !is_file($this->migrationFile),
            'moveLeft'  => $this->moveLeft(),
        ]);
    }

    /** Did this version take the place of AutoInstall SSL 3.x on this server (the installer set its settings aside) */
    private function oldPluginHere(): bool
    {
        return is_dir($this->oldPluginDir) || is_file($this->oldSettings) || is_file($this->migrationFile);
    }

    /** @param array<string,mixed> $post */
    /** how many orders of 3.x the last move left behind although they should move (ready, or tried and failed) */
    private function moveLeft(): int
    {
        $state = is_readable($this->migrationFile) ? json_decode((string)@file_get_contents($this->migrationFile), true) : null;
        $left  = 0;
        foreach (is_array($state['accounts'] ?? null) ? $state['accounts'] : [] as $found) {
            $left += is_array($found) && ($found['error'] ?? '') !== '' ? 1 : 0;
            foreach (is_array($found['rows'] ?? null) ? $found['rows'] : [] as $row) {
                $left += is_array($row) && in_array($row['state'] ?? '', [Mover::MOVABLE, Mover::FAILED], true) ? 1 : 0;
            }
        }

        return $left;
    }

    private function migrate(string $method, array $post): string
    {
        $flash = null;
        $do    = is_string($post['do'] ?? null) ? $post['do'] : '';
        if (strtoupper($method) === 'POST') {
            if (!in_array($do, ['look', 'run', 'credentials'], true) || !$this->guard->accepts('migrate:' . $do, $method, $post)) {
                $flash = ['tone' => 'warning', 'title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.'];
            } elseif ($do === 'credentials') {
                $old   = new OldCredentials($this->oldSettings, $this->oldKeyFile);
                $had   = array_keys($old->pairs());
                $taken = $old->takeInto($this->credentialsFile);
                $name  = static fn (string $mode): string => $mode === Environment::SANDBOX ? 'test' : 'live';
                $flash = match (true) {
                    $taken !== [] => ['tone' => 'success', 'title' => 'Credentials taken over', 'text' => 'The ' . implode(' and ', array_map($name, $taken)) . ' credentials of AutoInstall SSL are saved here now. Check them in Settings.'],
                    $had !== []   => ['tone' => 'info', 'title' => 'Nothing to take over', 'text' => 'Credentials are saved here already for every mode AutoInstall SSL has; saved ones are never replaced.'],
                    default       => ['tone' => 'warning', 'title' => 'No credentials found', 'text' => 'AutoInstall SSL has no readable credentials on this server. Enter them in Settings.'],
                };
            } else {
                $started = $this->startMigration !== null && ($this->startMigration)($do);
                $flash   = $started
                    ? ['tone' => 'success', 'title' => $do === 'run' ? 'The move was started' : 'The accounts are being looked at', 'text' => 'Reload this page in a minute to see the result.']
                    : ['tone' => 'danger', 'title' => 'It could not be started', 'text' => 'Check that the module\'s files are in place.'];
            }
        }
        $state = is_readable($this->migrationFile) ? json_decode((string)@file_get_contents($this->migrationFile), true) : null;
        $state = is_array($state) ? $state : [];
        $rows  = [];
        $count = array_fill_keys([Mover::MOVABLE, Mover::MOVED, 'other'], 0);
        foreach (is_array($state['accounts'] ?? null) ? $state['accounts'] : [] as $account => $found) {
            if (!is_array($found)) {
                continue;
            }
            if (($found['skipped'] ?? '') !== '') {
                // left alone on purpose (a suspended account): not a problem
                $rows[] = ['account' => (string)$account, 'domain' => '', 'order' => '', 'state' => 'gone', 'text' => (string)$found['skipped']];
            }
            if (($found['error'] ?? '') !== '') {
                $rows[] = ['account' => (string)$account, 'domain' => '', 'order' => '', 'state' => 'failed', 'text' => (string)$found['error']];
            }
            foreach (is_array($found['rows'] ?? null) ? $found['rows'] : [] as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $rows[] = ['account' => (string)$account, 'domain' => (string)($row['domain'] ?? ''), 'order' => (string)($row['order'] ?? ''), 'state' => (string)($row['state'] ?? ''), 'text' => (string)($row['text'] ?? '')];
                $key = in_array($row['state'] ?? '', [Mover::MOVABLE, Mover::MOVED], true) ? (string)$row['state'] : 'other';
                $count[$key]++;
            }
        }
        $credentials = Credentials::load($this->credentialsFile);
        $oldPairs    = array_keys((new OldCredentials($this->oldSettings, $this->oldKeyFile))->pairs());

        return $this->view->render('whm/migrate', [
            'flash'      => $flash,
            'rows'       => $rows,
            'counts'     => $count,
            'running'    => ($state['running'] ?? false) === true && time() - (int)($state['started_at'] ?? 0) < 3600,
            'action'     => (string)($state['action'] ?? ''),
            'finishedAt' => (int)($state['finished_at'] ?? 0),
            'cleanedAt'  => (int)($state['cleaned_at'] ?? 0),
            'canTake'    => array_values(array_filter($oldPairs, static fn (string $mode): bool => $credentials->pair($mode) === null)) !== [],
            'missing'    => $credentials->pair(Environment::PRODUCTION) === null && $credentials->pair(Environment::SANDBOX) === null,
        ]);
    }

    /** What the self-update knows; this object only reads, it never installs (that runs as bin/update.php) */
    private function updates(): Updater
    {
        $none = static fn (): mixed => null;

        return new Updater($none, static fn (): bool => false, static fn (): array => [1, ''], [], Updater::SOURCE, Updater::CORE, $this->updateWork, $this->updateState);
    }

    /** @param array<string,mixed> $post */
    private function update(string $method, array $post): string
    {
        $flash = null;
        if (strtoupper($method) === 'POST') {
            $do = is_string($post['do'] ?? null) ? $post['do'] : '';
            if (!in_array($do, ['check', 'install', 'rollback'], true) || !$this->guard->accepts('update:' . $do, $method, $post)) {
                $flash = ['tone' => 'warning', 'title' => 'Nothing was changed', 'text' => 'The page was open for too long. Please try again.'];
            } elseif ($this->updates()->state()['running']) {
                $flash = ['tone' => 'warning', 'title' => 'An update is already running', 'text' => 'Reload this page in a minute.'];
            } elseif ($this->startUpdate === null || !($this->startUpdate)($do)) {
                $flash = ['tone' => 'danger', 'title' => 'It could not be started', 'text' => 'The update program of the module is missing. Install the plugin again by hand.'];
            } else {
                $flash = match ($do) {
                    'check'   => ['tone' => 'success', 'title' => 'Looking for a new version', 'text' => 'Reload this page in a few seconds.'],
                    'install' => ['tone' => 'success', 'title' => 'The update was started', 'text' => 'It takes about a minute. Reload this page to see the result. The certificate pages keep working meanwhile.'],
                    default   => ['tone' => 'success', 'title' => 'Going back to the previous version', 'text' => 'It takes about a minute. Reload this page to see the result.'],
                };
            }
        }

        return $this->view->render('whm/update', [
            'flash'     => $flash,
            'state'     => $this->updates()->state(),
            'automatic' => Settings::current($this->settingsFile)['updates'] === 'auto',
            'signing'   => \SslPlugin\Update\Signature::available(),
        ]);
    }

    /** True when the server lets AutoSSL replace certificates it did not issue (WHM: Manage AutoSSL, Options). */
    public static function autosslReplaces(string $file): bool
    {
        $data = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;

        return is_array($data) && !empty($data['metadata']['clobber_externally_signed']) && ($data['provider'] ?? '') !== '';
    }

    /**
     * @param array<string,mixed> $post
     * @param array<string,array{error:int,bytes:string}> $uploads
     */
    private function settings(string $method, array $post, array $uploads = []): string
    {
        $dir   = dirname($this->settingsFile);
        $saved = Settings::current($this->settingsFile);
        $state = ['values' => $saved, 'errors' => [], 'flash' => null, 'version' => Version::current(), 'logoUri' => Logo::dataUri($dir, $saved['logo'])]
            + $this->credentialState(Credentials::load($this->credentialsFile))
            + $this->acmeState(AcmeSettings::load($this->acmeFile));
        if (strtoupper($method) !== 'POST') {
            return $this->view->render('whm/settings', $state);
        }
        if (($post['do'] ?? '') === 'credentials') {
            return $this->credentials($method, $post, $state);
        }
        if (($post['do'] ?? '') === 'acme') {
            return $this->acme($method, $post, $state);
        }
        if (!$this->guard->accepts('settings', $method, $post)) {
            $state['flash'] = ['tone' => 'warning', 'title' => 'Nothing was saved', 'text' => 'The page was open for too long. Please check the form and save again.'];

            return $this->view->render('whm/settings', $state);
        }

        $checked = Settings::fromForm($post);
        // the logo: kept as it is, taken away, or replaced by an uploaded picture that passed the check
        $checked['values']['logo'] = isset($post['logo_remove']) ? '' : $saved['logo'];
        $picture = null;
        $upload  = $uploads['logo'] ?? null;
        if (is_array($upload) && (int)($upload['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_NO_FILE) {
            if ((int)$upload['error'] !== UPLOAD_ERR_OK) {
                $checked['errors']['logo'] = 'The picture did not arrive (it may be larger than 1 MB). Please try again.';
            } else {
                try {
                    $picture = Logo::prepare((string)($upload['bytes'] ?? ''));
                } catch (\InvalidArgumentException $e) {
                    $checked['errors']['logo'] = $e->getMessage();
                }
            }
        }
        $state['values'] = $checked['values'];
        $state['errors'] = $checked['errors'];
        if ($checked['errors'] !== []) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'Please check the marked fields', 'text' => 'Nothing was saved.'];

            return $this->view->render('whm/settings', $state);
        }
        if ($picture !== null) {
            $name = Logo::store($picture['bytes'], $picture['extension'], $dir);
            if ($name === '') {
                $state['flash'] = ['tone' => 'danger', 'title' => 'The settings could not be saved', 'text' => 'The logo could not be written.'];

                return $this->view->render('whm/settings', $state);
            }
            $checked['values']['logo'] = $state['values']['logo'] = $name;
        }
        if (!Settings::save($checked['values'], $this->settingsFile)) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'The settings could not be saved', 'text' => 'The settings file could not be written.'];
        } else {
            Logo::clean($dir, $checked['values']['logo']);
            $state['logoUri'] = Logo::dataUri($dir, $checked['values']['logo']);
            $state['flash']   = ['tone' => 'success', 'title' => 'Settings saved', 'text' => 'They apply to every account from the next page view.'];
        }

        return $this->view->render('whm/settings', $state);
    }

    /**
     * Saves the TSS reseller API credentials. Per environment: a new Partner Code + API key replace the saved pair,
     * an empty key keeps the saved key for the same Partner Code, "remove" forgets the pair. Every saved pair is
     * tried against the Gateway afterwards, so a typo shows at once.
     *
     * @param array<string,mixed> $post
     * @param array<string,mixed> $state
     */
    private function credentials(string $method, array $post, array $state): string
    {
        if (!$this->guard->accepts('credentials', $method, $post)) {
            $state['flash'] = ['tone' => 'warning', 'title' => 'The credentials were not saved', 'text' => 'The page was open for too long. Please enter them again.'];

            return $this->view->render('whm/settings', $state);
        }
        $text   = static fn (string $key): string => is_string($post[$key] ?? null) ? trim($post[$key]) : '';
        $now    = Credentials::load($this->credentialsFile);
        $next   = $now;
        $errors = [];
        foreach ([Environment::PRODUCTION, Environment::SANDBOX] as $mode) {
            $code = $text('tss_code_' . $mode);
            $key  = $text('tss_key_' . $mode);
            $old  = $now->pair($mode);
            if (isset($post['tss_remove_' . $mode])) {
                $next = $next->with($mode, null);
                continue;
            }
            if ($code === '' && $key === '') {
                continue;
            }
            if ($key === '' && $old !== null && $old['code'] === $code) {
                continue;
            }
            if ($key === '') {
                $errors['tss_key_' . $mode] = 'Please enter the API key that belongs to this Partner Code.';
                continue;
            }
            if (!Credentials::valid($code, $key)) {
                $errors['tss_code_' . $mode] = 'The Partner Code or the API key contains characters they never have. Please copy them again.';
                continue;
            }
            $next = $next->with($mode, ['code' => $code, 'key' => $key]);
        }
        if ($errors !== []) {
            $state['credentialErrors'] = $errors;
            $state['flash'] = ['tone' => 'danger', 'title' => 'Please check the marked fields', 'text' => 'The credentials were not saved.'];

            return $this->view->render('whm/settings', $state);
        }
        if (!$next->save($this->credentialsFile)) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'The credentials could not be saved', 'text' => 'The file could not be written.'];

            return $this->view->render('whm/settings', $state);
        }

        $state  = $this->credentialState($next) + $state;
        $checks = [];
        foreach ([Environment::PRODUCTION => 'Live', Environment::SANDBOX => 'Test'] as $mode => $label) {
            $header = $next->header($mode);
            if ($header === null) {
                continue;
            }
            $result   = $this->tryCredentials($mode, $header);
            $checks[] = $label . ': ' . ($result === true ? 'accepted' : ($result === false ? 'NOT accepted - please check the Partner Code and the API key' : 'could not be tried now (no answer)'));
        }
        $refused = array_filter($checks, static fn (string $line): bool => str_contains($line, 'NOT'));
        $state['flash'] = [
            'tone'  => $refused !== [] ? 'warning' : 'success',
            'title' => 'Credentials saved',
            'text'  => $checks === [] ? 'No credentials are saved now.' : implode('. ', $checks) . '.',
        ];

        return $this->view->render('whm/settings', $state);
    }

    /**
     * Saves the ACME subscription the AutoSSL provider uses: the server address + EAB key ID + EAB HMAC key.
     * An empty HMAC key keeps the saved one for the same server and key ID; "remove" forgets them.
     *
     * @param array<string,mixed> $post
     * @param array<string,mixed> $state
     */
    private function acme(string $method, array $post, array $state): string
    {
        if (!$this->guard->accepts('acme', $method, $post)) {
            $state['flash'] = ['tone' => 'warning', 'title' => 'The ACME subscription was not saved', 'text' => 'The page was open for too long. Please enter it again.'];

            return $this->view->render('whm/settings', $state);
        }
        $text   = static fn (string $key): string => is_string($post[$key] ?? null) ? trim($post[$key]) : '';
        $active = AcmeSettings::active($this->autosslFile);
        $now    = AcmeSettings::load($this->acmeFile);
        if (isset($post['acme_remove'])) {
            if (!AcmeSettings::remove($this->acmeFile)) {
                $state['flash'] = ['tone' => 'danger', 'title' => 'The ACME subscription could not be removed', 'text' => 'The file could not be deleted.'];

                return $this->view->render('whm/settings', $state);
            }
            AcmeSettings::forgetRefused($this->acmeRefusedFile);
            $state = $this->acmeState(null) + $state;
            $state['flash'] = $active
                ? ['tone' => 'warning', 'title' => 'ACME subscription removed', 'text' => 'AutoSSL still uses AutoInstall SSL (ACME) and will fail until you enter a subscription again or choose another provider in WHM > SSL/TLS > Manage AutoSSL.']
                : ['tone' => 'success', 'title' => 'ACME subscription removed', 'text' => 'Nothing else changed.'];

            return $this->view->render('whm/settings', $state);
        }
        $directory = $text('acme_directory');
        $kid       = $text('acme_kid');
        $hmac      = AcmeSettings::normaliseHmac($text('acme_hmac'));
        $caa       = strtolower($text('acme_caa'));
        $errors    = [];
        if (($error = AcmeSettings::caaError($caa)) !== null) {
            $errors['acme_caa'] = $error;
        }
        if (($error = AcmeSettings::directoryError($directory)) !== null) {
            $errors['acme_directory'] = $error;
        }
        if (($error = AcmeSettings::kidError($kid)) !== null) {
            $errors['acme_kid'] = $kid === '' ? 'Please enter the EAB key ID of the subscription.' : $error;
        }
        if ($hmac === '' && $now !== null && $now->directory === $directory && $now->kid === $kid) {
            $next = $now->withCaa($caa);
        } elseif ($hmac === '') {
            $errors['acme_hmac'] = 'Please enter the EAB HMAC key that belongs to this key ID.';
        } elseif (($error = AcmeSettings::hmacError($hmac)) !== null) {
            $errors['acme_hmac'] = $error;
        }
        $state['acmeValues'] = ['acme_directory' => $directory, 'acme_kid' => $kid, 'acme_caa' => $caa];
        if ($errors !== []) {
            $state['acmeErrors'] = $errors;
            $state['flash'] = ['tone' => 'danger', 'title' => 'Please check the marked fields', 'text' => 'The ACME subscription was not saved.'];

            return $this->view->render('whm/settings', $state);
        }
        $next ??= new AcmeSettings($directory, $kid, $hmac, $caa);
        $found = $this->tryAcmeDirectory($directory);
        if ($found === false) {
            $state['acmeErrors'] = ['acme_directory' => 'No ACME server answers at this address. Please check it against the subscription.'];
            $state['flash'] = ['tone' => 'danger', 'title' => 'Please check the marked fields', 'text' => 'The ACME subscription was not saved.'];

            return $this->view->render('whm/settings', $state);
        }
        if (!$next->save($this->acmeFile)) {
            $state['flash'] = ['tone' => 'danger', 'title' => 'The ACME subscription could not be saved', 'text' => 'The file could not be written.'];

            return $this->view->render('whm/settings', $state);
        }
        if (!$next->sameKeysAs($now)) {
            AcmeSettings::forgetRefused($this->acmeRefusedFile);
        }
        $state = $this->acmeState($next) + $state;
        $how   = $active
            ? 'AutoSSL already uses AutoInstall SSL (ACME)' . ($next->sameKeysAs($now) ? '.' : ': choose it once more in WHM > SSL/TLS > Manage AutoSSL so it registers with the new keys.')
            : 'Next: in WHM > SSL/TLS > Manage AutoSSL, choose "AutoInstall SSL (ACME)" as the provider and accept the terms.';
        $state['flash'] = [
            'tone'  => $found === null ? 'warning' : 'success',
            'title' => 'ACME subscription saved',
            'text'  => ($found === null ? 'The ACME server could not be reached just now, so the address was not checked. ' : '') . $how,
        ];

        return $this->view->render('whm/settings', $state);
    }

    /** @return array{acmeHint:string,acmeValues:array<string,string>,acmeErrors:array<string,string>,acmeProvider:bool,acmeActive:bool} */
    private function acmeState(?AcmeSettings $acme): array
    {
        return [
            'acmeHint'     => $acme?->hint() ?? '',
            'acmeValues'   => ['acme_directory' => $acme?->directory ?? '', 'acme_kid' => $acme?->kid ?? '', 'acme_caa' => $acme?->caa ?? ''],
            'acmeErrors'   => [],
            'acmeProvider' => is_file($this->acmeProviderFile),
            'acmeActive'   => AcmeSettings::active($this->autosslFile),
        ];
    }

    private function tryAcmeDirectory(string $url): ?bool
    {
        if ($this->checkAcmeDirectory !== null) {
            return ($this->checkAcmeDirectory)($url);
        }
        try {
            $answer = (new CurlTransport())->send('GET', $url, ['Accept: application/json'], null, 20);
        } catch (TransportException) {
            return null;
        }
        if ($answer->status >= 500) {
            return null;
        }
        $data = json_decode($answer->body, true);

        return $answer->status === 200 && is_array($data) && isset($data['newAccount'], $data['newNonce']);
    }

    /** @return array{credentialHints:array<string,string>,credentialCodes:array<string,string>,credentialErrors:array<string,string>} */
    private function credentialState(Credentials $credentials): array
    {
        return [
            'credentialHints'  => [Environment::PRODUCTION => $credentials->hint(Environment::PRODUCTION), Environment::SANDBOX => $credentials->hint(Environment::SANDBOX)],
            'credentialCodes'  => [Environment::PRODUCTION => (string)($credentials->pair(Environment::PRODUCTION)['code'] ?? ''), Environment::SANDBOX => (string)($credentials->pair(Environment::SANDBOX)['code'] ?? '')],
            'credentialErrors' => [],
        ];
    }

    private function tryCredentials(string $mode, string $header): ?bool
    {
        if ($this->checkCredentials !== null) {
            return ($this->checkCredentials)($mode, $header);
        }
        try {
            $answer = (new CurlTransport())->send('GET', (new Environment($mode))->baseFor(Token::VENDOR_TSS) . '/products', ['Accept: application/json', 'Authorization: ' . $header], null, 30);
        } catch (TransportException) {
            return null;
        }

        return $answer->status === 200 ? true : ($answer->status === 401 || $answer->status === 403 ? false : null);
    }
}
