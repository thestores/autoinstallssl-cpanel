<?php

declare(strict_types=1);

namespace SslPlugin\Alert;

use SslPlugin\I18n\Lang;
use SslPlugin\Config;
use SslPlugin\Order\Renewal;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;
use SslPlugin\View\View;

/**
 * Tells the account owner by e-mail when a certificate needs them: the things the plugin cannot solve alone.
 * Runs at the end of the account's background job.
 *
 *   order ends in 30 / 14 / 7 days, or has ended      -> renew with the hosting provider
 *   order cancelled or revoked while installed        -> ask the hosting provider
 *   order cancelled before its certificate was installed -> no certificate will come; ask the hosting provider
 *   validation waiting for more than a day            -> something has to be done by hand
 *   DNS proof changed to an approval e-mail           -> open the e-mail and click the link
 *   file proof not accepted after an hour             -> try a DNS record or an approval e-mail
 *   a problem that outlived two hours of retries      -> install or replacement keeps failing
 *   certificate replaced somewhere else               -> the owner has to decide
 *   certificate ends within 7 days and is not replaced
 *   account moved from another server                 -> confirm in cPanel
 *
 * Every alert is sent once per occasion: what was sent is remembered in the record under a key that names the
 * occasion (the order end, the day the problem began...). A mail that could not be sent is tried again on the
 * next run. Mails carry no token, no key and no seller name.
 */
final class Alerts
{
    /** validation may take this long before the owner is told */
    public const STUCK_AFTER = 86400;
    /** a validation file may wait this long before the owner is advised to use another way */
    public const FILE_SLOW_AFTER = 3600;
    /** a problem must outlive this (the job retries meanwhile) before the owner is told */
    public const PROBLEM_AFTER = 7200;
    /** a certificate that ends within this many days and has no successor is reported */
    public const EXPIRY_DAYS = 7;
    /** never more mails than this from one run of one account */
    public const MAX_PER_RUN = 5;

    /** @param \Closure():string $recipient the account's contact address, '' when there is none */
    public function __construct(
        private readonly AccountStore $store,
        private readonly Mailer $mailer,
        private readonly \Closure $recipient,
        private readonly Config $config,
    ) {
    }

    /** @return int mails sent */
    public function run(?int $now = null): int
    {
        $now  = $now ?? time();
        $data = $this->store->read();
        $this->keepTime($data, $now);
        if (!$this->config->alertsOn()) {
            return 0;
        }
        $data  = $this->store->read();
        $moved = $this->store->isFromAnotherServer($data);
        $due   = [];
        foreach ($data->all() as $record) {
            foreach (self::due($record, $data, $now, $moved) as $key => $message) {
                $due[] = [$record->id, $key, $message];
            }
        }
        if ($moved && $due !== []) {
            $due = [$due[0]]; // one mail for the whole account
        }
        if ($due === []) {
            return 0;
        }
        $copy = $this->config->alertCopy();
        [$to, $cc] = self::recipients($data, ($this->recipient)(), $copy);
        if ($to === '') {
            return 0; // nobody to tell: the pages still show everything
        }
        $sent = [];
        foreach (array_slice($due, 0, self::MAX_PER_RUN) as [$id, $key, $message]) {
            if ($this->deliver($to, $message, $cc)) {
                $sent[] = [$id, $key];
            }
        }
        if ($sent !== []) {
            $this->store->update(static function (StoreData $data) use ($sent, $now, $moved): void {
                foreach ($sent as [$id, $key]) {
                    foreach ($data->all() as $record) {
                        // "moved" is said once for the account, so every record remembers it
                        if ($record->id === $id || ($moved && str_starts_with($key, 'moved:'))) {
                            $record->alerts = ($record->alerts ?? []) + [$key => $now];
                            $data->put($record);
                        }
                    }
                }
            });
        }

        return count($sent);
    }

    /**
     * Who gets the alerts of this account: the owner's own address if they set one, otherwise the cPanel contact
     * address. An owner who switched alerts off gets none; the hosting provider's copy address still gets them.
     *
     * @return array{0:string,1:string[]} to ('' = nobody), copies
     */
    public static function recipients(StoreData $data, string $contact, string $copy): array
    {
        $own = $data->mailsOff ? '' : SendmailMailer::address($data->mailTo !== '' ? $data->mailTo : $contact);
        if ($own === '') {
            return [$copy, []];
        }

        return [$own, $copy !== '' && strcasecmp($copy, $own) !== 0 ? [$copy] : []];
    }

    /**
     * What this record's owner should be told now and has not been told yet.
     *
     * @return array<string,array{subject:string,lines:string[]}> by occasion key
     */
    public static function due(Record $record, StoreData $data, int $now, bool $moved = false): array
    {
        $told = is_array($record->alerts) ? $record->alerts : [];
        if ($moved) {
            $out = self::movedHere($data);
        } elseif (Renewal::retired($record) || (string)($record->names[0] ?? '') === '') {
            return [];
        } else {
            $out = self::orderCancelled($record, $now)
                + self::orderEnding($record, $data, $now)
                + self::needsOwner($record, $now)
                + self::validationSlow($record, $now)
                + self::certificateExpiring($record, $now);
        }

        return array_filter($out, static fn (string $key): bool => !isset($told[$key]), ARRAY_FILTER_USE_KEY);
    }

    /** @return array<string,array{subject:string,lines:string[]}> */
    private static function movedHere(StoreData $data): array
    {
        return self::message('moved:' . substr(hash('sha256', $data->serverId), 0, 12), Lang::t('Your certificates are waiting for you after the move'), [
            Lang::t('This hosting account was moved from another server. Your certificates came along, but nothing is checked, replaced or installed for them until you confirm that this server should look after them.'),
            Lang::t('Open the certificates page and press "Manage them on this server". If the old server still runs this account, leave it to the old one.'),
        ]);
    }

    /** @return array<string,array{subject:string,lines:string[]}> the order was cancelled before its time */
    private static function orderCancelled(Record $record, int $now): array
    {
        if ($record->stage !== Snapshot::STAGE_ENDED || ($record->orderEndsAt > 0 && $now >= $record->orderEndsAt - Renewal::SLACK)) {
            return [];
        }
        $name = (string)$record->names[0];

        return self::message('cancelled', Lang::t('The certificate order for {name} was cancelled', ['name' => $name]), [
            $record->installed !== null
                ? Lang::t('The order behind the certificate of {name} was cancelled or revoked. The certificate can no longer be replaced and may stop working; visitors then see a security warning.', ['name' => $name])
                // cancelled while the certificate was still on its way: the owner would otherwise wait for nothing
                : Lang::t('The order for the certificate of {name} was cancelled before the certificate was installed, so no certificate will come from it. Nothing was changed on your website.', ['name' => $name]),
            Lang::t('Please contact your hosting provider, or add a new token on the certificates page.'),
        ]);
    }

    /** @return array<string,array{subject:string,lines:string[]}> the order itself is ending: only the owner can renew it */
    private static function orderEnding(Record $record, StoreData $data, int $now): array
    {
        $level = $record->installed !== null && Renewal::successor($data, $record) === null ? Renewal::level($record, $now) : '';
        if ($level === '') {
            return [];
        }
        $name    = (string)$record->names[0];
        $expires = (int)($record->installed['not_after'] ?? 0);
        $ends    = View::date($record->orderEndsAt);
        $days    = max(0, (int)Renewal::daysLeft($record, $now));

        return self::message('ends:' . $level . ':' . $record->orderEndsAt,
            match (true) {
                $level === Renewal::LEVEL_ENDED => Lang::t('The certificate order for {name} has ended', ['name' => $name]),
                $days === 0                     => Lang::t('Renew the certificate for {name}: the order ends today', ['name' => $name]),
                $days === 1                     => Lang::t('Renew the certificate for {name}: the order ends in 1 day', ['name' => $name]),
                default                         => Lang::t('Renew the certificate for {name}: the order ends in {n} days', ['name' => $name, 'n' => $days]),
            },
            [
                match (true) {
                    $level === Renewal::LEVEL_ENDED && $expires > 0 => Lang::t('The order behind the certificate of {name} ended on {date}. The certificate can no longer be replaced and expires on {expires}. After that visitors see a security warning.', ['name' => $name, 'date' => $ends, 'expires' => View::date($expires)]),
                    $level === Renewal::LEVEL_ENDED                 => Lang::t('The order behind the certificate of {name} ended on {date}. The certificate can no longer be replaced. After that visitors see a security warning.', ['name' => $name, 'date' => $ends]),
                    $expires > 0                                    => Lang::t('The order behind the certificate of {name} ends on {date}. Until then the certificate is replaced for you. After that day it cannot be replaced any more, and visitors see a security warning once it expires ({expires}).', ['name' => $name, 'date' => $ends, 'expires' => View::date($expires)]),
                    default                                         => Lang::t('The order behind the certificate of {name} ends on {date}. Until then the certificate is replaced for you. After that day it cannot be replaced any more, and visitors see a security warning once it expires.', ['name' => $name, 'date' => $ends]),
                },
                Lang::t('Renew the order with your hosting provider. You receive a new token: add it on the page of this certificate ("I have a new token") and the new certificate is set up with the same settings.'),
                '{renewal}',
            ]);
    }

    /** @return array<string,array{subject:string,lines:string[]}> one of: a decision, a problem that stays, validation that got stuck */
    private static function needsOwner(Record $record, int $now): array
    {
        $name      = (string)$record->names[0];
        $installed = $record->installed !== null;
        $expires   = (int)($record->installed['not_after'] ?? 0);
        if ($record->foreign !== null && $record->manage !== 'elsewhere' && $record->stage === Snapshot::STAGE_ISSUED) {
            return self::message('decision:' . (int)($record->foreign['seen_at'] ?? 0), Lang::t('The certificate for {name} needs your decision', ['name' => $name]), [
                Lang::t('A newer certificate was issued for {name} somewhere else, with a private key this server does not have (for example in your provider\'s client area or on another server). Nothing was changed on your website.', ['name' => $name]),
                Lang::t('Open the page of this certificate and choose: take it over on this server, upload the private key, or leave it to the other system.'),
            ]);
        } elseif ($record->lastError !== '' && $record->problemSince > 0 && $now - $record->problemSince >= self::PROBLEM_AFTER) {
            return self::message('problem:' . $record->problemSince, Lang::t('The certificate for {name} needs attention', ['name' => $name]), [
                Lang::t('We could not finish the work on the certificate of {name}, and trying again has not helped so far:', ['name' => $name]),
                $record->lastError,
                $installed && $expires > $now
                    ? Lang::t('Your website keeps using its current certificate (valid until {date}). We keep trying; open the page of this certificate to see the details.', ['date' => View::date($expires)])
                    : Lang::t('We keep trying; open the page of this certificate to see the details.'),
            ]);
        } elseif ($record->stage === Snapshot::STAGE_PENDING && $record->pendingSince > 0 && $now - $record->pendingSince >= self::STUCK_AFTER) {
            return self::message('stuck:' . $record->pendingSince, Lang::t('The certificate for {name} is still waiting for validation', ['name' => $name]), [
                Lang::t('The certificate authority has not yet confirmed that {name} is yours. This usually takes minutes; it has now been more than a day, so something probably has to be done by hand: a DNS record to add, a file that cannot be reached from outside, or an approval e-mail to answer.', ['name' => $name]),
                Lang::t('Open the page of this certificate: it shows for each name what is missing.'),
                $installed && $expires > $now ? Lang::t('Your website keeps using its current certificate (valid until {date}).', ['date' => View::date($expires)]) : '',
            ]);
        }

        return [];
    }

    /** @return array<string,array{subject:string,lines:string[]}> the way was changed to an e-mail, or a file is not accepted */
    private static function validationSlow(Record $record, int $now): array
    {
        if ($record->stage !== Snapshot::STAGE_PENDING || $record->foreign !== null) {
            return [];
        }
        $name = (string)$record->names[0];
        $out  = [];
        $mailed = array_filter(is_array($record->mailed) ? $record->mailed : [], 'is_array');
        if ($mailed !== []) {
            $to = array_values(array_unique(array_map(static fn (array $m): string => (string)($m['to'] ?? ''), $mailed)));
            $out += self::message('tomail:' . min(array_map(static fn (array $m): int => (int)($m['at'] ?? 0), $mailed)), Lang::t('The certificate for {name} now waits for an approval e-mail', ['name' => $name]), [
                count($mailed) === 1
                    ? Lang::t('The DNS record that proves {names} is yours has not been confirmed by the certificate authority in time. To get the certificate issued, the way was changed to an approval e-mail.', ['names' => (string)array_key_first($mailed)])
                    : Lang::t('The DNS records that prove {names} are yours have not been confirmed by the certificate authority in time. To get the certificate issued, the way was changed to an approval e-mail.', ['names' => implode(', ', array_keys($mailed))]),
                Lang::t('The e-mail went to {address}. Open it and click the link in it.', ['address' => implode(', ', $to)]),
                Lang::t('No such mailbox, or you prefer the DNS record? Open the page of this certificate and choose "Use another way to prove this name": another address, a file or the DNS record again.'),
            ]);
        }
        $slow = array_filter(is_array($record->waits) ? $record->waits : [], static fn (mixed $w): bool => is_array($w) && ($w['method'] ?? '') === 'http' && $now - (int)($w['since'] ?? $now) >= self::FILE_SLOW_AFTER);
        if ($slow !== [] && $now - $record->pendingSince < self::STUCK_AFTER) {
            $out += self::message('slow:' . min(array_map(static fn (array $w): int => (int)($w['since'] ?? 0), $slow)), Lang::t('The certificate for {name} is waiting longer than usual', ['name' => $name]), [
                Lang::t('The validation file for {names} has not been accepted by the certificate authority yet. This usually takes minutes. The domain may point to another server, or a redirect, a proxy or a firewall keeps the file from being read.', ['names' => implode(', ', array_keys($slow))]),
                Lang::t('You can prove the name another way: open the page of this certificate and choose "Use another way to prove this name", then a DNS record or an approval e-mail.'),
            ]);
        }

        return $out;
    }

    /**
     * About to expire with nothing on the way; the last certificate of an order is covered by the renewal mails.
     *
     * @return array<string,array{subject:string,lines:string[]}>
     */
    private static function certificateExpiring(Record $record, int $now): array
    {
        $expires = (int)($record->installed['not_after'] ?? 0);
        if ($record->installed === null || $record->stage === Snapshot::STAGE_ENDED || Renewal::lastCertificate($record) || $expires <= 0 || $expires - $now > self::EXPIRY_DAYS * 86400) {
            return [];
        }
        $name = (string)$record->names[0];
        $gone = $expires <= $now;

        return self::message(($gone ? 'expired:' : 'expires:') . $expires, $gone ? Lang::t('The certificate for {name} has expired', ['name' => $name]) : Lang::t('The certificate for {name} expires on {date}', ['name' => $name, 'date' => View::date($expires)]), [
            $gone
                ? Lang::t('The certificate of {name} expired on {date} and no new one could be installed. Visitors now see a security warning.', ['name' => $name, 'date' => View::date($expires)])
                : Lang::t('The certificate of {name} expires on {date} and its replacement is not installed yet.', ['name' => $name, 'date' => View::date($expires)]),
            $record->lastError !== '' ? Lang::t('What stands in the way: {reason}', ['reason' => $record->lastError]) : ($record->manage === 'elsewhere' ? Lang::t('Another system replaces this certificate; a new version is installed here once its private key is in {panel}.', ['panel' => \SslPlugin\Panel\PanelName::get()]) : ''),
            Lang::t('Please open the page of this certificate.'),
        ]);
    }

    /**
     * @param string[] $lines
     * @return array<string,array{subject:string,lines:string[]}>
     */
    private static function message(string $key, string $subject, array $lines): array
    {
        return [$key => ['subject' => $subject, 'lines' => $lines]];
    }

    /** Remembers since when a record has had a problem, so a problem is reported only when retries did not solve it. */
    private function keepTime(StoreData $data, int $now): void
    {
        $changed = false;
        foreach ($data->all() as $record) {
            $want = $record->lastError === '' ? 0 : ($record->problemSince > 0 ? $record->problemSince : $now);
            $old  = array_filter(is_array($record->alerts) ? $record->alerts : [], static fn (mixed $at): bool => is_int($at) && $at < $now - 400 * 86400);
            if ($want !== $record->problemSince || $old !== []) {
                $changed = true;
            }
        }
        if (!$changed) {
            return;
        }
        $this->store->update(static function (StoreData $data) use ($now): void {
            foreach ($data->all() as $record) {
                $record->problemSince = $record->lastError === '' ? 0 : ($record->problemSince > 0 ? $record->problemSince : $now);
                if (is_array($record->alerts)) {
                    $record->alerts = array_filter($record->alerts, static fn (mixed $at): bool => !is_int($at) || $at >= $now - 400 * 86400) ?: null;
                }
                $data->put($record);
            }
        });
    }

    private function subject(string $subject): string
    {
        $brand = $this->config->brandName();

        return ($brand !== '' ? '[' . $brand . '] ' : '') . $subject;
    }

    /**
     * The designed mail when the panel's mailer can send one, with the same sentences as plain text beside it.
     *
     * @param array{subject:string,lines:string[]} $message
     * @param string[] $cc
     */
    private function deliver(string $to, array $message, array $cc): bool
    {
        [$paragraphs, $footer] = $this->paragraphs($message);
        $subject               = $this->subject($message['subject']);
        $text                  = implode("\n\n", array_map(static fn (string $p): string => wordwrap($p, 76, "\n", false), [...$paragraphs, $footer]));
        if (!$this->mailer instanceof HtmlMailer) {
            return $this->mailer->send($to, $subject, $text, $cc);
        }
        $logo = $this->config->logoImage();
        $html = HtmlBody::render($message['subject'], $paragraphs, $footer, $this->config->brandName(), $this->config->accentColour(), $logo !== null,
            [$this->config->renewalUrl(), $this->config->supportUrl()]);

        return $this->mailer->sendHtml($to, $subject, $text, $html, $cc, $logo !== null ? [HtmlBody::LOGO_ID => $logo] : []);
    }

    /**
     * @param  array{subject:string,lines:string[]} $message
     * @return array{0:string[],1:string}           the message's paragraphs, and the closing note
     */
    private function paragraphs(array $message): array
    {
        $paragraphs = [];
        foreach ($message['lines'] as $line) {
            if ($line === '{renewal}') {
                $line = $this->config->renewalUrl() !== '' ? Lang::t('Renew here: {url}', ['url' => $this->config->renewalUrl()]) : '';
            }
            if ($line !== '') {
                $paragraphs[] = $line;
            }
        }
        $paragraphs[] = Lang::t('To see the details, log in to {panel} and open "{product}".', ['panel' => \SslPlugin\Panel\PanelName::get(), 'product' => \SslPlugin\Branding\Product::NAME]) . ($this->config->supportUrl() !== '' ? ' ' . Lang::t('Need help? {url}', ['url' => $this->config->supportUrl()]) : '');
        $brand  = $this->config->brandName();
        $footer = $brand !== '' ? Lang::t('This message was sent automatically by {brand} because a certificate of your hosting account needs your attention.', ['brand' => $brand]) : Lang::t('This message was sent automatically because a certificate of your hosting account needs your attention.');

        return [$paragraphs, $footer];
    }
}
