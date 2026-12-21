<?php

declare(strict_types=1);

namespace SslPlugin\Acme;

use SslPlugin\Gateway\HttpTransport;
use SslPlugin\Order\CertBundle;
use SslPlugin\Panel\Domains;
use SslPlugin\Panel\LocalCsr;
use SslPlugin\Panel\ProofFiles;
use SslPlugin\Panel\Sites;

/**
 * Certificates for the account's websites from the account owner's own ACME subscription (the server address and
 * EAB keys their certificate seller shows for it). Runs as the account in its unattended run; nothing here needs
 * root or the Gateway.
 *
 *   per website (parked domains go with the website they point to): names = the domain and www.domain
 *   a website is due when it has no certificate from here, when ours ends within RENEW_DAYS, or when ours lacks a
 *   name that may be added
 *   names the server refuses as "not on the subscription" are left out (asked again after REFUSED_TTL); names whose
 *   http-01 proof fails are left out for FAILED_TTL; a new certificate is only finalized when it brings something
 *   (no certificate yet, a renewal, or a name more than the installed one)
 *
 * Files in the account's store folder, mode 0600: acme.json (server, EAB key ID and HMAC key), acme-state.json
 * (account key and URL, accepted terms, per website what was issued, names left out).
 */
final class AcmeIssuer
{
    public const SETTINGS    = 'acme.json';
    public const STATE       = 'acme-state.json';
    public const RENEW_DAYS  = 30;
    public const RETRY       = 3600;
    public const REFUSED_TTL = 3600;
    public const FAILED_TTL  = 86400;
    /** an installed certificate from here is looked at on the website this often */
    public const LOOK_EVERY  = 21600;
    /** an installed certificate from here that cannot be seen on its website is counted as gone after this long */
    public const EMPTY_FOR   = 3600;
    private const MAX_PER_RUN = 3;
    private const PROOF_WAIT  = 120;
    private const ISSUE_WAIT  = 300;

    private readonly \Closure $sleep;
    private readonly \Closure $now;

    public function __construct(
        private readonly string $dir,
        private readonly HttpTransport $http,
        private readonly Domains $domains,
        private readonly Sites $sites,
        private readonly ProofFiles $proofs,
        ?\Closure $sleep = null,
        ?\Closure $now = null,
    ) {
        $this->sleep = $sleep ?? static function (int $seconds): void {
            sleep($seconds);
        };
        $this->now = $now ?? static fn (): int => time();
    }

    public function settings(): ?AcmeSettings
    {
        return AcmeSettings::load($this->dir . '/' . self::SETTINGS);
    }

    /** @return array<string,mixed> */
    public function state(): array
    {
        $state = is_readable($this->dir . '/' . self::STATE) ? json_decode((string)@file_get_contents($this->dir . '/' . self::STATE), true) : null;

        return is_array($state) ? $state : [];
    }

    /**
     * Saves the subscription and registers the ACME account with it at once, so wrong keys are found while the
     * owner is still on the page.
     *
     * @param string $acceptedTerms the terms address the owner accepted ('' = none yet)
     * @return array{terms:string,registered:bool} registered false = the server has terms the owner must accept first
     * @throws AcmeException
     */
    public function connect(AcmeSettings $settings, string $acceptedTerms): array
    {
        $state = $this->state();
        $for   = hash('sha256', $settings->directory . '|' . $settings->kid);
        if (($state['for'] ?? '') !== $for || !is_string($state['key'] ?? null)) {
            $state = ['for' => $for, 'key' => AcmeClient::newAccountKey(), 'sites' => $state['sites'] ?? [], 'off' => $state['off'] ?? []];
        }
        $client = new AcmeClient($this->http, $settings->directory, (string)$state['key']);
        $terms  = $client->termsOfService();
        if ($terms !== '' && $terms !== $acceptedTerms) {
            return ['terms' => $terms, 'registered' => false];
        }
        $state['account_url'] = $client->register($settings->kid, $settings->hmacKey());
        $state['terms']       = $terms;
        if (!$settings->save($this->dir . '/' . self::SETTINGS)) {
            throw new AcmeException('The ACME settings could not be saved.');
        }
        // what changed while the server was asked (a website turned off, a run of the job) is kept
        $this->updateState(static function (array $fresh) use ($state): array {
            $keep = ($fresh['for'] ?? '') === $state['for'] ? $fresh : ['sites' => $fresh['sites'] ?? [], 'off' => $fresh['off'] ?? []];
            foreach (['for', 'key', 'account_url', 'terms'] as $field) {
                $keep[$field] = $state[$field];
            }
            unset($keep['refused'], $keep['failed']);

            return $keep;
        });

        return ['terms' => $terms, 'registered' => true];
    }

    /** Takes the subscription away. Certificates already installed stay on the websites. */
    public function disconnect(): void
    {
        $this->locked(function (): void {
            @unlink($this->dir . '/' . self::SETTINGS);
            @unlink($this->dir . '/' . self::STATE);
        });
    }

    public function connected(): bool
    {
        return $this->settings() !== null && is_string($this->state()['account_url'] ?? null);
    }

    /** Turns the subscription on or off for one website. */
    public function setOn(string $website, bool $on): void
    {
        $this->updateState(static function (array $state) use ($website, $on): array {
            $off = array_values(array_diff((array)($state['off'] ?? []), [$website]));
            if (!$on) {
                $off[] = $website;
            }
            $state['off'] = $off;

            return $state;
        });
    }

    /**
     * The websites and what this subscription does for each, for the page and the server overview.
     *
     * @param string[] $taken websites a certificate order of the plugin looks after: left alone here
     * @return array<int,array{website:string,names:string[],on:bool,taken:bool,not_after:int,issued_names:string[],left_out:array<string,string>,problem:string,next_try:int}>
     */
    public function websites(array $taken = []): array
    {
        $state = $this->state();
        $now   = ($this->now)();
        $rows  = [];
        foreach ($this->groups() as $website => $names) {
            $site     = (array)($state['sites'][$website] ?? []);
            $leftOut  = [];
            foreach ($names as $name) {
                if (($state['refused'][$name] ?? 0) > $now - self::REFUSED_TTL) {
                    $leftOut[$name] = 'refused';
                } elseif (($state['failed'][$name] ?? 0) > $now - self::FAILED_TTL) {
                    $leftOut[$name] = 'failed';
                }
            }
            $rows[] = [
                'website'      => $website,
                'names'        => $names,
                'on'           => !in_array($website, (array)($state['off'] ?? []), true),
                'taken'        => in_array($website, $taken, true),
                'not_after'    => (int)($site['not_after'] ?? 0),
                'issued_names' => array_values((array)($site['names'] ?? [])),
                'left_out'     => $leftOut,
                'problem'      => (string)($site['problem'] ?? ''),
                'next_try'     => (int)($site['next_try'] ?? 0),
            ];
        }

        return $rows;
    }

    /**
     * One unattended step: issues or renews what is due, at most MAX_PER_RUN websites.
     *
     * @param string[] $taken websites a certificate order of the plugin looks after
     * @return array<int,array<string,mixed>> what happened, one line per website worked on (no secrets)
     */
    public function run(array $taken = []): array
    {
        $settings = $this->settings();
        $state    = $this->state();
        if ($settings === null || !is_string($state['account_url'] ?? null) || !is_string($state['key'] ?? null)) {
            return [];
        }
        $client = new AcmeClient($this->http, $settings->directory, $state['key'], $state['account_url']);
        $done   = [];
        foreach ($this->websites($taken) as $row) {
            if (count($done) >= self::MAX_PER_RUN) {
                break;
            }
            if (!$row['on'] || $row['taken'] || $row['next_try'] > ($this->now)()) {
                continue;
            }
            $website = $row['website'];
            $pending = $this->pending($website);
            if ($pending === null && !$this->due($row)) {
                continue;
            }
            try {
                // a certificate issued earlier whose install failed is installed again, never ordered again
                $result = $pending !== null
                    ? $this->installPending($website, $pending)
                    : $this->issue($client, $website, array_values(array_diff($row['names'], array_keys($row['left_out']))));
                $this->changeSite($website, ['problem' => '', 'next_try' => 0] + $result);
                $done[] = ['website' => $website, 'result' => isset($result['serial']) ? 'issued' : 'kept'];
            } catch (AcmeException | \SslPlugin\Panel\PanelException | \InvalidArgumentException $e) {
                $this->changeSite($website, ['problem' => mb_substr($e->getMessage(), 0, 300), 'next_try' => ($this->now)() + self::RETRY]);
                $done[] = ['website' => $website, 'result' => 'problem', 'problem' => mb_substr($e->getMessage(), 0, 300)];
            }
        }

        return $done;
    }

    /** @param array<string,mixed> $row */
    private function due(array $row): bool
    {
        $wanted = array_values(array_diff($row['names'], array_keys($row['left_out'])));
        if ($wanted === []) {
            return false;
        }
        $site = (array)($this->state()['sites'][$row['website']] ?? []);
        $now  = ($this->now)();
        if (($site['fingerprint'] ?? '') !== '' && ($site['looked_at'] ?? 0) > $now - self::LOOK_EVERY
            && (int)($site['not_after'] ?? 0) - $now > self::RENEW_DAYS * 86400 && array_diff($wanted, (array)($site['names'] ?? [])) === []) {
            return false; // ours, looked at lately, far from its end and complete: no call to the panel
        }
        $served = ($site['fingerprint'] ?? '') !== '' ? $this->sites->fingerprint($row['website']) : '';
        $ours   = ($site['fingerprint'] ?? '') !== '' && $served === $site['fingerprint'];
        if (($site['fingerprint'] ?? '') !== '' && $served === '') {
            // nothing read: the panel may just not have answered. Ours stays ours until the website has shown no
            // certificate for EMPTY_FOR, so a passing hiccup never orders a certificate that is still in place.
            $since = (int)($site['empty_since'] ?? 0);
            if ($since === 0 || $now - $since < self::EMPTY_FOR) {
                $this->changeSite($row['website'], ['empty_since' => $since === 0 ? $now : $since]);

                return false;
            }
        }
        $this->changeSite($row['website'], ['looked_at' => $now, 'empty_since' => 0] + ($ours ? [] : ['fingerprint' => '']));

        return !$ours || (int)($site['not_after'] ?? 0) - $now <= self::RENEW_DAYS * 86400 || array_diff($wanted, (array)($site['names'] ?? [])) !== [];
    }

    /** Whether a certificate for these names brings anything over the installed one from here. */
    private function worth(string $website, array $names): bool
    {
        $site = (array)($this->state()['sites'][$website] ?? []);

        return ($site['fingerprint'] ?? '') === '' || (int)($site['not_after'] ?? 0) - ($this->now)() <= self::RENEW_DAYS * 86400
            || array_diff($names, (array)($site['names'] ?? [])) !== [];
    }

    /**
     * @param string[] $names
     * @return array<string,mixed> what to keep for the website
     */
    private function issue(AcmeClient $client, string $website, array $names): array
    {
        for ($round = 0; $round < 3; $round++) {
            [$order, $names] = $this->placeOrder($client, $names);
            if (!$this->worth($website, $names)) {
                return [];
            }
            $failed = $this->prove($client, $order['order']);
            if ($failed === []) {
                break;
            }
            $this->remember('failed', array_keys($failed));
            $names = array_values(array_diff($names, array_keys($failed)));
            if ($names === []) {
                throw new AcmeException('The certificate authority could not reach the proof file: ' . implode('; ', array_map(static fn (string $n, string $why): string => $n . ': ' . $why, array_keys($failed), $failed)));
            }
            if ($round === 2) {
                throw new AcmeException('The names kept failing their proof.');
            }
        }
        $current = $this->waitFor($client, $order['url'], ['ready', 'valid'], self::PROOF_WAIT);
        $key     = self::newKey();
        if (($current['status'] ?? '') === 'ready') {
            $client->finalize((string)$current['finalize'], LocalCsr::forNames($key, $names));
            $current = $this->waitFor($client, $order['url'], ['valid'], self::ISSUE_WAIT);
        }
        $chain  = CertBundle::certificates([['content' => $client->certificate((string)($current['certificate'] ?? ''))]]);
        $leaf   = array_shift($chain);
        $parsed = is_string($leaf) ? openssl_x509_parse($leaf) : false;
        if (!is_array($parsed)) {
            throw new AcmeException('The certificate the ACME server sent could not be read.');
        }
        $result = [
            'fingerprint' => CertBundle::fingerprintOf($leaf),
            'serial'      => strtolower((string)($parsed['serialNumberHex'] ?? '')),
            'not_after'   => (int)($parsed['validTo_time_t'] ?? 0),
            'names'       => $names,
            'issued_at'   => ($this->now)(),
            'looked_at'   => ($this->now)(),
        ];
        // kept before the install: if the install fails, the next run installs this one instead of ordering again
        $pending = $result + ['certificate' => $leaf, 'key' => $key, 'chain' => implode("\n", $chain)];
        $this->changeSite($website, ['pending' => $pending]);

        return $this->installPending($website, $pending);
    }

    /**
     * A certificate issued here that still waits for its install, while it has more than RENEW_DAYS left; one closer to
     * its end is dropped (a new one is ordered instead).
     *
     * @return array<string,mixed>|null
     */
    private function pending(string $website): ?array
    {
        $pending = $this->state()['sites'][$website]['pending'] ?? null;
        if ($pending === null) {
            return null;
        }
        if (!is_array($pending) || !is_string($pending['certificate'] ?? null) || !is_string($pending['key'] ?? null)
            || (int)($pending['not_after'] ?? 0) - ($this->now)() <= self::RENEW_DAYS * 86400) {
            $this->changeSite($website, ['pending' => null]);

            return null;
        }

        return $pending;
    }

    /**
     * Installs a kept certificate on the website.
     *
     * @param array<string,mixed> $pending
     * @return array<string,mixed> what to keep for the website
     * @throws \SslPlugin\Panel\PanelException when the panel refuses it (it stays kept for the next try)
     */
    private function installPending(string $website, array $pending): array
    {
        $this->sites->install($website, (string)$pending['certificate'], (string)$pending['key'], (string)($pending['chain'] ?? ''));

        return ['pending' => null, 'empty_since' => 0, 'looked_at' => ($this->now)()] + array_diff_key($pending, ['certificate' => 0, 'key' => 0, 'chain' => 0]);
    }

    /**
     * Places an order, leaving out names the server refuses for this subscription.
     *
     * @param string[] $names
     * @return array{0:array{url:string,order:array<string,mixed>},1:string[]}
     */
    private function placeOrder(AcmeClient $client, array $names): array
    {
        for ($try = 0; $try < 6 && $names !== []; $try++) {
            try {
                return [$client->newOrder($names), $names];
            } catch (AcmeException $e) {
                if (!$e->namesNotAllowed()) {
                    throw $e;
                }
                $bad = array_values(array_intersect($names, $e->names));
                if ($bad === [] && count($names) > 1) {
                    foreach ($names as $name) { // the server did not say which: ask for each on its own
                        try {
                            $client->newOrder([$name]);
                        } catch (AcmeException $one) {
                            if ($one->namesNotAllowed() || $one->type === 'unauthorized') { // one name asked: it is about that name
                                $bad[] = $name;
                            }
                        }
                    }
                }
                if ($bad === []) {
                    $bad = $names;
                }
                $this->remember('refused', $bad);
                $names = array_values(array_diff($names, $bad));
            }
        }

        throw new AcmeException('None of the names of this website is on the ACME subscription. Add them to the subscription with your certificate seller.');
    }

    /**
     * Places the http-01 files, asks the server to look and waits for the answers.
     *
     * @param array<string,mixed> $order
     * @return array<string,string> names whose proof failed, with the server's reason
     */
    private function prove(AcmeClient $client, array $order): array
    {
        $waiting = [];
        $failed  = [];
        $placed  = [];
        try {
            foreach (array_slice((array)($order['authorizations'] ?? []), 0, 100) as $url) {
                $auth = $client->read((string)$url);
                $name = strtolower((string)($auth['identifier']['value'] ?? ''));
                if (($auth['status'] ?? '') === 'valid') {
                    continue;
                }
                $challenge = null;
                foreach ((array)($auth['challenges'] ?? []) as $c) {
                    if (is_array($c) && ($c['type'] ?? '') === 'http-01') {
                        $challenge = $c;
                    }
                }
                $owner = $this->domains->owner($name);
                if ($challenge === null || $owner === null || ($owner['root'] ?? '') === '') {
                    $failed[$name] = $challenge === null ? 'no file proof offered for this name' : 'not a website of this account';
                    continue;
                }
                $token    = (string)($challenge['token'] ?? '');
                $placed[] = $this->proofs->place((string)$owner['root'], $token, $client->keyAuthorization($token));
                $client->respond((string)$challenge['url']);
                $waiting[$name] = (string)$url;
            }
            $until = ($this->now)() + self::PROOF_WAIT;
            while ($waiting !== []) {
                ($this->sleep)(3);
                foreach ($waiting as $name => $url) {
                    $auth   = $client->read($url);
                    $status = (string)($auth['status'] ?? '');
                    if ($status === 'valid') {
                        unset($waiting[$name]);
                    } elseif ($status !== 'pending' && $status !== 'processing') {
                        $failed[$name] = self::reason($auth);
                        unset($waiting[$name]);
                    }
                }
                if ($waiting !== [] && ($this->now)() > $until) {
                    foreach (array_keys($waiting) as $name) {
                        $failed[$name] = 'no answer from the certificate authority in time';
                    }
                    break;
                }
            }
        } finally {
            foreach ($placed as $path) {
                try {
                    $this->proofs->remove($path);
                } catch (\SslPlugin\Panel\ProofException $e) {
                    // a leftover challenge file harms nothing
                }
            }
        }

        return $failed;
    }

    /**
     * @param string[] $statuses
     * @return array<string,mixed>
     */
    private function waitFor(AcmeClient $client, string $orderUrl, array $statuses, int $seconds): array
    {
        $until = ($this->now)() + $seconds;
        while (true) {
            $order  = $client->read($orderUrl);
            $status = (string)($order['status'] ?? '');
            if (in_array($status, $statuses, true)) {
                return $order;
            }
            if ($status === 'invalid') {
                throw new AcmeException('The certificate authority refused the order: ' . (string)($order['error']['detail'] ?? 'no reason given'));
            }
            if (($this->now)() > $until) {
                throw new AcmeException('The certificate authority did not finish in time. It is asked again later.');
            }
            ($this->sleep)(3);
        }
    }

    /** @param array<string,mixed> $auth */
    private static function reason(array $auth): string
    {
        foreach ((array)($auth['challenges'] ?? []) as $c) {
            if (is_array($c) && isset($c['error']['detail'])) {
                return mb_substr((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', (string)$c['error']['detail']), 0, 200);
            }
        }

        return 'the proof was not accepted';
    }

    /**
     * Websites and their names: each domain with its www name; a parked domain goes with the main domain.
     *
     * @return array<string,string[]>
     */
    private function groups(): array
    {
        $groups = [];
        $main   = '';
        foreach ($this->domains->all() as $domain) {
            $name = (string)$domain['name'];
            if (($domain['type'] ?? '') === 'main_domain') {
                $main = $name;
            }
            if ($name === '' || str_starts_with($name, '*.')) {
                continue;
            }
            $website = ($domain['type'] ?? '') === 'parked_domain' && $main !== '' ? $main : $name;
            $groups[$website] ??= [];
            array_push($groups[$website], $name, ...(str_starts_with($name, 'www.') ? [] : ['www.' . $name]));
        }

        return array_map(static fn (array $names): array => array_values(array_unique($names)), $groups);
    }

    /** @param string[] $names */
    private function remember(string $kind, array $names): void
    {
        $now  = ($this->now)();
        $keep = $kind === 'refused' ? self::REFUSED_TTL : self::FAILED_TTL;
        $this->updateState(static function (array $state) use ($kind, $names, $now, $keep): array {
            $list = array_filter((array)($state[$kind] ?? []), static fn (mixed $at): bool => (int)$at > $now - $keep);
            foreach ($names as $name) {
                $list[$name] = $now;
            }
            $state[$kind] = $list;

            return $state;
        });
    }

    /** @param array<string,mixed> $change */
    private function changeSite(string $website, array $change): void
    {
        $this->updateState(static function (array $state) use ($website, $change): array {
            $state['sites'][$website] = $change + (array)($state['sites'][$website] ?? []);

            return $state;
        });
    }

    /**
     * Every change of the state reads the file again under a lock and writes it back before the lock is let go,
     * so the page and the background job never undo each other's changes.
     *
     * @param \Closure(array<string,mixed>): array<string,mixed> $change
     */
    private function updateState(\Closure $change): void
    {
        $this->locked(function () use ($change): void {
            $this->saveState($change($this->state()));
        });
    }

    private function locked(\Closure $work): void
    {
        $old  = umask(077);
        $lock = @fopen($this->dir . '/' . self::STATE . '.lock', 'c');
        umask($old);
        if ($lock === false || !flock($lock, LOCK_EX)) {
            throw new AcmeException('The ACME state could not be locked.');
        }
        try {
            $work();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    /** @param array<string,mixed> $state */
    private function saveState(array $state): void
    {
        $file = $this->dir . '/' . self::STATE;
        $temp = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
        $old  = umask(077);
        try {
            if (@file_put_contents($temp, (string)json_encode($state, JSON_UNESCAPED_SLASHES), LOCK_EX) === false || !@chmod($temp, 0600) || !@rename($temp, $file)) {
                @unlink($temp);
                throw new AcmeException('The ACME state could not be saved.');
            }
        } finally {
            umask($old);
        }
    }

    private static function newKey(): string
    {
        $key = openssl_pkey_new(['private_key_type' => OPENSSL_KEYTYPE_RSA, 'private_key_bits' => 2048]);
        $pem = '';
        if ($key === false || !openssl_pkey_export($key, $pem)) {
            throw new AcmeException('No key could be made for the certificate.');
        }

        return $pem;
    }
}
