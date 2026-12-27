<?php

declare(strict_types=1);

namespace SslPlugin\Order;

use SslPlugin\I18n\Lang;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\Token;
use SslPlugin\Panel\Domains;
use SslPlugin\Panel\ProofException;
use SslPlugin\Panel\ProofFiles;
use SslPlugin\Panel\ProofNames;
use SslPlugin\Panel\ProofZones;
use SslPlugin\Panel\SharedProofFiles;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;

/**
 * Proves to the certificate authority that the names belong to this account: puts the validation file on the
 * website or the validation record into DNS, then asks the authority to look. What cannot be placed from here
 * (DNS kept elsewhere, approval by e-mail) is reported with what the customer has to do.
 *
 * Placing is safe to repeat: a proof that is already there is left as it is. Every proof the plugin placed is
 * remembered in the record, so it can be taken away again once the certificate is issued.
 */
final class Prover
{
    /**
     * The authority is not asked more often than this (seconds). A check asked for through the API makes it look
     * once and then not again for an hour, so asking sooner brings nothing.
     */
    public const RECHECK_EVERY = 3600;
    /** the background job does not ask the authority to look before a new proof has been in place this long (seconds) */
    public const FIRST_RECHECK_AFTER = 300;
    /** the customer's button does not ask before a new proof has been in place this long (seconds) */
    public const BUTTON_AFTER = 60;
    /**
     * A file or a DNS record is the first way to prove a name. A DNS proof that has not got through after this
     * long is changed to an approval e-mail by the background job, once per name; the owner is told by e-mail.
     * The time counts from when the record was placed or first seen in DNS, or from the order while there is none.
     */
    public const DNS_TO_EMAIL_AFTER          = 8 * 3600;
    public const WILDCARD_DNS_TO_EMAIL_AFTER = 65 * 60;
    /** a refused change to e-mail is not tried again sooner than this */
    public const EMAIL_RETRY = 3600;
    /**
     * A name that waits this long for a file or record the authority never handed out (seen at one certificate authority for a
     * name added by a replacement) is asked for the same way once more by the background job, which brings it.
     */
    public const DETAILS_AFTER = 600;
    /**
     * A DNS record that cannot be seen yet is not reported to the authority: its check would find nothing and then
     * hold the order for about an hour. After this long it is asked anyway (the server's own resolver may be wrong).
     */
    public const SPREAD_WAIT_MAX = 3600;

    /** true while the order is read again after such an ask, so it happens once per run */
    private bool $rereading = false;
    /** @var list<array<string,mixed>> proofs this run replaced with new ones */
    private array $replaced = [];
    /** the mailbox the approval e-mail goes to when the plugin changes the way by itself */
    public const FALLBACK_BOX = 'admin';
    private const CHANGED_NOTE = 'The DNS record was not confirmed in time, so we changed the way to an approval e-mail.';

    public const STATE_PROVEN  = 'proven';
    /** the proof is in place, the authority has not confirmed it yet */
    public const STATE_PLACED  = 'placed';
    /** the customer has to place the proof: "file" or "dns" in the row says what */
    public const STATE_MANUAL  = 'manual';
    /** an approval e-mail went to the address in the row */
    public const STATE_EMAIL   = 'email';
    /** the authority has not said yet what it wants to see */
    public const STATE_WAITING = 'waiting';

    /** @param (\Closure(string):?string)|null $fetch reads a web address and returns its content, null when it cannot tell */
    public function __construct(
        private readonly Client $client,
        private readonly AccountStore $store,
        private readonly Domains $domains,
        private readonly ProofFiles $files,
        private readonly ProofZones $dns,
        private readonly ?\Closure $fetch = null,
        /** the hosting provider's waiting times; without it the defaults below apply */
        private readonly ?\SslPlugin\Config $config = null,
        /** @var (\Closure(string,int):array<int,array<string,mixed>>)|null DNS records of a name; null = DNS proofs are not looked up */
        private readonly ?\Closure $lookup = null,
    ) {
    }

    /** @return \Closure(string,int):array<int,array<string,mixed>> the server's own resolver */
    public static function systemLookup(): \Closure
    {
        return static function (string $name, int $type): array {
            $rows = @dns_get_record($name, $type);

            return is_array($rows) ? $rows : [];
        };
    }

    /**
     * Can the DNS record of this row be seen? Null when it cannot be told (no lookup). Looked up once per run.
     *
     * @param array<string,mixed> $row
     */
    private function seen(ProofRun $run, array $row): ?bool
    {
        if ($this->lookup === null || !isset($row['dns']['host'], $row['dns']['type'], $row['dns']['value'])) {
            return null;
        }
        $key = implode('|', $row['dns']);
        if (!array_key_exists($key, $run->looked)) {
            $run->looked[$key] = $this->look($row);
        }

        return $run->looked[$key];
    }

    /** @param array<string,mixed> $row with its DNS record */
    private function look(array $row): ?bool
    {
        $plain = static fn (string $v): string => strtolower(rtrim(trim($v), '.'));
        $want  = (string)$row['dns']['value'];
        $cname = strtoupper((string)$row['dns']['type']) === 'CNAME';
        try {
            $rows = ($this->lookup)(rtrim((string)$row['dns']['host'], '.'), $cname ? DNS_CNAME : DNS_TXT);
        } catch (\Throwable $e) {
            return null;
        }
        foreach ($rows as $r) {
            if ($cname ? $plain((string)($r['target'] ?? '')) === $plain($want)
                : (trim((string)($r['txt'] ?? '')) === trim($want) || in_array($want, array_map('strval', (array)($r['entries'] ?? [])), true))) {
                return true;
            }
        }

        return false;
    }

    /**
     * Notes on a record that these names were asked to be proven with a DNS record.
     *
     * The order call carries a way per name, but an order can come back with one way for all its names: a
     * multi-name order first showed the extra name as "DNS record", as sent, and a minute later as "file"
     * (seen 2026-12-19). The customer had been told "DNS record", no record was placed and the name waited for
     * a file nobody can serve. With this note prove() changes such a name back, once.
     *
     * @param string[] $names
     */
    public static function wantDns(Record $record, array $names): void
    {
        if ($record->stage !== Snapshot::STAGE_PENDING) {
            return;
        }
        $waits = $record->waits ?? [];
        foreach ($names as $name) {
            if (!str_starts_with($name, '*.')) { // a wildcard has no other way than DNS or e-mail
                $waits[$name] = ['method' => 'dns', 'since' => time(), 'want' => 'dns'];
            }
        }
        $record->waits = $waits !== [] ? $waits : null;
    }

    /** The customer chose a way for this name: nothing is changed behind their back afterwards. */
    public function chosen(string $recordId, string $name): void
    {
        $this->store->update(static function (StoreData $data) use ($recordId, $name): void {
            $record = $data->get($recordId);
            if ($record !== null && isset($record->waits[$name]['want'])) {
                $waits = $record->waits;
                unset($waits[$name]['want']);
                $record->waits = $waits;
            }
        });
    }

    /**
     * @param bool $ask the customer pressed "check again": ask the authority even when nothing new was placed
     * @param bool $fallback the background job: a DNS proof that waited too long is changed to an approval e-mail
     * @return array{names:array<int,array<string,mixed>>,asked:bool,note:string}
     */
    public function prove(string $recordId, Snapshot $snapshot, bool $ask = false, bool $fallback = false): array
    {
        $record = $this->store->read()->get($recordId);
        if ($record === null || $snapshot->stage !== Snapshot::STAGE_PENDING) {
            return ['names' => [], 'asked' => false, 'note' => ''];
        }
        $run    = new ProofRun($record, $ask, $fallback);
        $byFile = self::namesByFile($snapshot);
        $rows   = [];
        foreach ($snapshot->domains as $domain) {
            if ($this->backToDns($run, $domain)) {
                // this name only: it is placed once the order is read again
                $rows[] = ['name' => $domain->name, 'method' => $domain->method, 'state' => self::STATE_WAITING, 'note' => ''];
                continue;
            }
            $row = $this->row($run, $domain, $byFile[$domain->fileName] ?? [$domain->name]);
            $this->noteWait($run, $domain, $row);
            $rows[] = $row;
        }
        [$rows, $asked, $note] = $this->askForCheck($run, $rows);

        $run->waits = array_intersect_key($run->waits, array_flip(array_map(static fn (DomainState $d): string => $d->name, $snapshot->domains)));
        if ($run->changed()) {
            $this->save($run);
        }
        $this->dropReplaced($run->proofs);

        // what was asked for usually comes at once: read the order again and place it in this same run
        if ($run->reread && !$this->rereading) {
            $this->rereading = true;
            try {
                return $this->prove($recordId, Snapshot::fromGateway($this->client->details(Token::parse($record->token))), $ask, $fallback);
            } catch (GatewayException | \UnexpectedValueException $e) {
                // the next run reads it
            } finally {
                $this->rereading = false;
            }
        }

        return ['names' => $rows, 'asked' => $asked, 'note' => $note];
    }

    /**
     * The names each validation file proves: one file of Sectigo or DigiCert usually stands for the whole order.
     *
     * @return array<string,string[]>
     */
    private static function namesByFile(Snapshot $snapshot): array
    {
        $byFile  = [];
        foreach ($snapshot->domains as $domain) {
            if ($domain->isAutomatic() && $domain->fileName !== '' && !$domain->isValidated()) {
                $byFile[$domain->fileName][] = $domain->name;
            }
        }

        return $byFile;
    }

    /**
     * A name asked as "DNS record" but shown as "file" is changed back, once; the order is then read again.
     * False when there is nothing to change back or it was refused (the name then stays with the file).
     */
    private function backToDns(ProofRun $run, DomainState $domain): bool
    {
        if (($run->waits[$domain->name]['want'] ?? '') !== 'dns' || $domain->isValidated() || isset($run->confirmed[$domain->name])
            || ($domain->method !== DomainState::METHOD_HTTP && $domain->method !== DomainState::METHOD_HTTPS)) {
            return false;
        }
        $run->waits[$domain->name] = ['method' => 'dns', 'since' => $run->now];
        try {
            $this->client->changeValidation(Token::parse($run->before->token), $domain->name, DomainState::METHOD_DNS);
        } catch (GatewayException $e) {
            $run->waits[$domain->name] = ['method' => 'http', 'since' => $run->now];

            return false;
        }
        $run->reread = true;

        return true;
    }

    /**
     * How one name is being proven, with its file or DNS record put in place where that can be done.
     *
     * @param string[] $sameFile the names the validation file of this one proves
     * @return array<string,mixed>
     */
    private function row(ProofRun $run, DomainState $domain, array $sameFile): array
    {
        $row = ['name' => $domain->name, 'method' => $domain->method, 'state' => self::STATE_WAITING, 'note' => ''];
        if ($domain->isValidated() || isset($run->confirmed[$domain->name])) {
            $row['state'] = self::STATE_PROVEN;
            $row['proven'] = true;
        } elseif ($domain->method === DomainState::METHOD_EMAIL) {
            $row['state'] = self::STATE_EMAIL;
            $row['email'] = $domain->email;
            if (isset($run->mailed[$domain->name]) && ($domain->email === '' || $domain->email === ($run->mailed[$domain->name]['to'] ?? ''))) {
                $row['note'] = Lang::t(self::CHANGED_NOTE);
            }
        } elseif ($domain->method === DomainState::METHOD_DNS) {
            // placed first: a record that could only be placed now gets its full time before a change to e-mail
            $proof      = $this->dnsProof($domain, $row);
            $run->fresh = $this->remember($run->proofs, $domain->name, $proof) || $run->fresh;
            if ($run->job) {
                $this->noteSeen($run, $domain, $row);
                $to = $this->toEmail($run, $domain);
                if ($to !== '') {
                    return ['method' => DomainState::METHOD_EMAIL, 'state' => self::STATE_EMAIL, 'email' => $to, 'note' => Lang::t(self::CHANGED_NOTE), 'name' => $domain->name];
                }
            }
        } elseif ($domain->isAutomatic()) {
            $proof      = $this->fileProof($domain, $row, $sameFile);
            $new        = $this->remember($run->proofs, $domain->name, $proof);
            $run->fresh = $new || $run->fresh;
            if ($proof !== null && ($new || $run->ask)) {
                $this->lookAt($domain, $row); // a new file, or the customer asks: is it visible from outside?
            }
        }

        return $row;
    }

    /**
     * Notes when a DNS record was first seen: a customer whose DNS is kept elsewhere may add it long after the order.
     *
     * @param array<string,mixed> $row
     */
    private function noteSeen(ProofRun $run, DomainState $domain, array $row): void
    {
        $wait = $run->waits[$domain->name] ?? null;
        if (!is_array($wait) || ($wait['method'] ?? '') !== 'dns' || ($wait['seen']['value'] ?? null) === $domain->value) {
            return;
        }
        if ($this->seen($run, $row) === true) {
            $run->waits[$domain->name]['seen'] = ['value' => $domain->value, 'at' => $run->now];
        }
    }

    /** Since when the authority could find the DNS proof of this name: placed, or seen; from the order while neither. */
    private static function dnsSince(ProofRun $run, DomainState $domain): int
    {
        $wait  = $run->waits[$domain->name] ?? [];
        $proof = $run->proofs[$domain->name] ?? [];

        return max(
            (int)($wait['since'] ?? $run->now),
            ($proof['kind'] ?? '') === 'dns' ? (int)($proof['placed_at'] ?? 0) : 0,
            ($wait['seen']['value'] ?? null) === $domain->value ? (int)($wait['seen']['at'] ?? 0) : 0,
        );
    }

    /**
     * Notes since when a name has been waiting for a file or a DNS proof. The background job asks once more for the
     * details of a file or record the authority never handed out (DETAILS_AFTER).
     *
     * @param array<string,mixed> $row
     */
    private function noteWait(ProofRun $run, DomainState $domain, array $row): void
    {
        $name = $domain->name;
        $way  = $row['method'] === DomainState::METHOD_DNS ? 'dns' : ($row['method'] === DomainState::METHOD_HTTP || $row['method'] === DomainState::METHOD_HTTPS ? 'http' : '');
        if ($way === '' || $row['state'] === self::STATE_PROVEN || $row['state'] === self::STATE_EMAIL) {
            unset($run->waits[$name]);

            return;
        }
        if (($run->waits[$name]['method'] ?? '') !== $way) {
            $run->waits[$name] = ['method' => $way, 'since' => $run->now];
        }
        if ($run->job && $row['state'] === self::STATE_WAITING
            && ($way === 'http' ? $domain->fileName === '' || $domain->value === '' : $domain->value === '')
            && !isset($run->waits[$name]['asked'])
            && $run->now - (int)($run->waits[$name]['since'] ?? $run->now) >= self::DETAILS_AFTER) {
            $run->waits[$name]['asked'] = $run->now; // once per name and way, refused or not
            try {
                $this->client->changeValidation(Token::parse($run->before->token), $name, $domain->method);
                $run->reread = true;
            } catch (GatewayException $e) {
                // the customer can still choose another way on the page
            }
        }
    }

    /**
     * Asks the authority to look. Nothing is asked right after a proof was put in place: the customer asks with
     * the button (not within BUTTON_AFTER), and the background job asks once the newest proof has been there
     * for FIRST_RECHECK_AFTER. A check that is asked for and finds nothing is held against the order: for about
     * an hour the authority does not look again, whatever is asked (seen with Sectigo on 2026-12-14, where a
     * check asked a second before the DNS service gave the record out cost the customer that hour).
     *
     * @param array<int,array<string,mixed>> $rows
     * @return array{0:array<int,array<string,mixed>>,1:bool,2:string} the rows, whether it was asked, and the note for the customer
     */
    private function askForCheck(ProofRun $run, array $rows): array
    {
        $open    = [];
        $dnsRows = [];
        foreach ($rows as $row) {
            if ($row['state'] === self::STATE_PLACED || $row['state'] === self::STATE_MANUAL) {
                $open[] = $row['name'];
                if (isset($row['dns'])) {
                    $dnsRows[$row['name']] = $row;
                }
            }
        }
        if ($open === [] || !$run->ask) {
            return [$rows, false, ''];
        }
        $since = 0;
        foreach ($open as $name) {
            $since = max($since, (int)($run->proofs[$name]['placed_at'] ?? 0), (int)($run->waits[$name]['since'] ?? 0));
        }
        if ($run->job && $run->now - $since < self::FIRST_RECHECK_AFTER) {
            return [$rows, false, '']; // the job comes back with its next run
        }
        if (!$run->job && $run->now - $since < self::BUTTON_AFTER) {
            return [$rows, false, Lang::t('The proof was put in place a moment ago. Please wait a minute before you ask for a check.')];
        }
        $hidden = $this->hidden($run, $dnsRows);
        if ($hidden !== []) {
            // the job comes back with its next run; the customer is told what is not visible yet
            return [$rows, false, $run->job ? '' : self::hiddenNote($hidden)];
        }
        if ($run->now - $run->recheckedAt < self::RECHECK_EVERY) {
            return [$rows, false, Lang::t('The certificate authority was asked to check {when}. After a check it does not look again for about an hour, so please try again later.', ['when' => self::ago($run->now - $run->recheckedAt)])];
        }
        try {
            $this->client->recheckValidation(Token::parse($run->before->token), $open);
        } catch (GatewayException $e) {
            $run->recheckedAt = time();
            if (!self::alreadyProven($e)) {
                return [$rows, false, Lang::t('The certificate authority could not be asked to check right now. It also checks on its own from time to time.')];
            }
            foreach ($open as $name) {
                $run->confirmed[$name] = $run->now;
            }
            $rows = array_map(static fn (array $r): array => in_array($r['name'], $open, true) ? ['state' => self::STATE_PROVEN, 'proven' => true] + $r : $r, $rows);

            return [$rows, false, $run->job ? '' : Lang::t('The certificate authority has already accepted the proof. The certificate is issued once its other checks are done.')];
        }
        $run->recheckedAt = time();

        return [$rows, true, ''];
    }

    /** @param string[] $names whose DNS record cannot be seen yet */
    private static function hiddenNote(array $names): string
    {
        return count($names) === 1
            ? Lang::t('The DNS record for {name} cannot be seen yet. DNS changes can take a while to spread; we ask the certificate authority to check once it can be seen.', ['name' => $names[0]])
            : Lang::t('The DNS records for {names} cannot be seen yet. DNS changes can take a while to spread; we ask the certificate authority to check once they can be seen.', ['names' => implode(', ', $names)]);
    }

    /**
     * Only what this run changed is written, name by name, onto the record as it is now: the page may have changed
     * it meanwhile (a customer's choice of proof), and that change must not be undone.
     */
    private function save(ProofRun $run): void
    {
        $this->store->update(static function (StoreData $data) use ($run): void {
            $current = $data->get($run->before->id);
            if ($current !== null) {
                $current->proofs      = self::merge($current->proofs, $run->before->proofs, $run->proofs);
                $current->waits       = self::merge($current->waits, $run->before->waits, $run->waits);
                $current->mailed      = self::merge($current->mailed, $run->before->mailed, $run->mailed);
                $current->confirmed   = self::merge($current->confirmed, $run->before->confirmed, $run->confirmed);
                $current->recheckedAt = max((int)$current->recheckedAt, $run->recheckedAt);
                $data->put($current);
            }
        });
    }

    /**
     * The names whose DNS record cannot be seen yet and has not waited SPREAD_WAIT_MAX.
     *
     * @param array<string,array<string,mixed>> $dnsRows
     * @return string[]
     */
    private function hidden(ProofRun $run, array $dnsRows): array
    {
        $out = [];
        foreach ($dnsRows as $name => $row) {
            $since = max((int)($run->proofs[$name]['placed_at'] ?? 0), (int)($run->waits[$name]['since'] ?? 0));
            if ($run->now - $since < self::SPREAD_WAIT_MAX && $this->seen($run, $row) === false) {
                $out[] = $name;
            }
        }

        return $out;
    }

    private static function ago(int $seconds): string
    {
        $minutes = intdiv(max(0, $seconds), 60);

        return $minutes < 1 ? Lang::t('a moment ago') : ($minutes === 1 ? Lang::t('a minute ago') : Lang::t('{n} minutes ago', ['n' => $minutes]));
    }

    /** Takes away every proof the plugin placed for this certificate. Called once it is issued or the order has ended. */
    public function cleanup(string $recordId): void
    {
        $record = $this->store->read()->get($recordId);
        if ($record === null || ($record->proofs ?? []) === []) {
            return;
        }
        $left = [];
        foreach ($record->proofs as $name => $proof) {
            if (is_array($proof) && !$this->takeAway($proof) && time() - (int)($proof['placed_at'] ?? 0) < self::KEEP_TRYING) {
                $left[$name] = $proof; // tried again with the next cleanup
            }
        }
        $this->store->update(static function (StoreData $data) use ($recordId, $left): void {
            $current = $data->get($recordId);
            if ($current !== null) {
                $current->proofs = $left === [] ? null : $left;
                $data->put($current);
            }
        });
    }

    /** how long a proof that could not be taken away is tried again (seconds since it was placed) */
    private const KEEP_TRYING = 7 * 86400;

    /** @param array<string,mixed> $proof @return bool false when it could not be taken away now */
    private function takeAway(array $proof): bool
    {
        try {
            if (($proof['kind'] ?? '') === 'file') {
                $this->files->remove((string)($proof['path'] ?? ''));
            } elseif (($proof['kind'] ?? '') === 'dns') {
                $this->dns->remove((string)($proof['zone'] ?? ''), (string)($proof['host'] ?? ''), (string)($proof['type'] ?? ''), (string)($proof['value'] ?? ''));
            }

            return true;
        } catch (ProofException | \SslPlugin\Panel\PanelException $e) {
            return false;
        }
    }

    /** Takes away proofs a name no longer uses (the authority gave a new file or value), unless another name still does. */
    private function dropReplaced(array $proofs): void
    {
        $inUse = static fn (array $p): string => ($p['kind'] ?? '') === 'file' ? 'file|' . ($p['path'] ?? '') : 'dns|' . ($p['zone'] ?? '') . '|' . ($p['host'] ?? '') . '|' . ($p['type'] ?? '') . '|' . ($p['value'] ?? '');
        $now   = array_map($inUse, array_filter($proofs, 'is_array'));
        foreach ($this->replaced as $old) {
            if (!in_array($inUse($old), $now, true)) {
                $this->takeAway($old);
            }
        }
        $this->replaced = [];
    }

    /**
     * Changes a name whose DNS proof has waited too long to an approval e-mail. Once per name: a customer who
     * goes back to a DNS record afterwards is left alone.
     *
     * @return string the address the approval e-mail goes to, '' when nothing was changed
     */
    private function toEmail(ProofRun $run, DomainState $domain): string
    {
        $name  = $domain->name;
        $wait  = $run->waits[$name] ?? null;
        $limit = str_starts_with($name, '*.')
            ? ($this->config?->wildcardDnsToEmailAfter() ?? self::WILDCARD_DNS_TO_EMAIL_AFTER)
            : ($this->config?->dnsToEmailAfter() ?? self::DNS_TO_EMAIL_AFTER);
        if ($limit <= 0 || isset($run->mailed[$name]) || !is_array($wait) || ($wait['method'] ?? '') !== 'dns' || $run->now - self::dnsSince($run, $domain) < $limit
            || $run->now - (int)($wait['tried_at'] ?? 0) < self::EMAIL_RETRY) {
            return '';
        }
        $run->waits[$name]['tried_at'] = $run->now;
        try {
            $wildcard = str_starts_with($name, '*.');
            $zone     = $wildcard || $this->domains->owner($name) !== null ? (string)($this->dns->authority($wildcard ? substr($name, 2) : $name)['zone'] ?? '') : '';
            $all      = Approvers::of($name, $zone);
            if ($all === []) {
                return '';
            }
            // the shortest domain on the list: the domain itself, where such a mailbox is most likely to exist
            $to = self::FALLBACK_BOX . substr((string)end($all), (int)strpos((string)end($all), '@'));
            $this->client->changeValidation(Token::parse($run->before->token), $name, $to);
        } catch (GatewayException | \SslPlugin\Gateway\InvalidTokenException | \SslPlugin\Panel\PanelException $e) {
            return ''; // tried again in an hour; the DNS proof stays as it is meanwhile
        }
        $run->mailed[$name] = ['to' => $to, 'at' => $run->now];

        return $to;
    }

    /**
     * @param array<string,mixed> $row filled in for the page
     * @param string[] $sameFile every name of the order this very file proves
     * @return array<string,mixed>|null what was placed, null when nothing was
     */
    private function fileProof(DomainState $domain, array &$row, array $sameFile): ?array
    {
        if ($domain->fileName === '' || $domain->value === '') {
            return null; // the authority has not handed out the file yet
        }
        $row['file'] = ['name' => $domain->fileName, 'content' => $domain->value, 'url' => ProofNames::url($domain->name, $domain->fileName)];
        if (!ProofNames::fileAllowed($domain->fileName, $domain->value)) {
            $row['state'] = self::STATE_MANUAL;
            $row['note']  = Lang::t('The certificate authority sent a validation file the plugin does not place on its own. Check it before you place it by hand, or choose "Use another way".');

            return null;
        }
        $owner       = str_starts_with($domain->name, '*.') ? null : $this->domains->owner($domain->name);
        if ($owner === null) {
            $row['state'] = self::STATE_MANUAL;
            $row['note']  = Lang::t('This name is not a website of this account, so the file has to be placed where the website is hosted.');

            return null;
        }
        $others = $this->files instanceof SharedProofFiles ? $this->files->strangers($domain->fileName, $sameFile) : [];
        if ($others !== []) {
            // the server shows this folder on every website: the file would prove another customer's website too
            $row['state'] = self::STATE_MANUAL;
            $row['note']  = Lang::t('This file would also prove {names} on this server, which are not your websites, so it was not put in place. Please use a DNS record for this certificate.', ['names' => implode(', ', $others)]);
            unset($row['file']);

            return null;
        }
        try {
            $path = $this->files->place($owner['root'], $domain->fileName, $domain->value);
        } catch (ProofException $e) {
            $row['state'] = self::STATE_MANUAL;
            $row['note']  = $e->getMessage();

            return null;
        }
        $row['state'] = self::STATE_PLACED;

        return ['kind' => 'file', 'path' => $path];
    }

    /** @param array<string,mixed> $row */
    private function lookAt(DomainState $domain, array &$row): void
    {
        if ($this->fetch === null || !isset($row['file']['url'])) {
            return;
        }
        $seen = ($this->fetch)($row['file']['url']);
        if ($seen !== null && trim($seen) !== trim($domain->value)) {
            $row['note'] = Lang::t('The file is in place, but the website does not show it at the address below. The domain may point to another server, or a redirect, a proxy or a rule in .htaccess hides the folder. A DNS record may work better: choose "Use another way".');
        }
    }

    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>|null
     */
    private function dnsProof(DomainState $domain, array &$row): ?array
    {
        if ($domain->value === '') {
            return null;
        }
        $host = ProofNames::fullHost($domain->dnsHost, $domain->name);
        $type = $domain->dnsType !== '' ? $domain->dnsType : (str_starts_with($host, '_') && preg_match('/^[a-z0-9._-]+\.[a-z]{2,}\.?$/i', $domain->value) ? 'CNAME' : 'TXT');
        $row['dns'] = ['host' => $host, 'type' => $type, 'value' => $domain->value];
        if (!ProofNames::dnsAllowed($host, $type, $domain->value, $domain->name)) {
            $row['state'] = self::STATE_MANUAL;
            $row['note']  = Lang::t('The certificate authority sent a DNS record the plugin does not add on its own. Check it before you add it by hand, or choose "Use another way".');

            return null;
        }

        $base      = str_starts_with($domain->name, '*.') ? substr($domain->name, 2) : $domain->name;
        $authority = $this->domains->owner($domain->name) === null ? ['zone' => '', 'local' => false] : $this->dns->authority($base);
        if ($authority['zone'] === '' || !$authority['local']) {
            $row['state'] = self::STATE_MANUAL;
            $row['note']  = Lang::t('The DNS of this domain is not kept on this server, so the record has to be added where the DNS is managed.');
            if ($authority['zone'] !== '' && ($authority['mirror'] ?? false) === true) {
                // other name servers answer, but the panel keeps a zone they may take their records from
                try {
                    $this->dns->place($authority['zone'], $host, $type, $domain->value);
                } catch (ProofException $e) {
                    return null;
                }
                $row['note'] = Lang::t('The record was added to the DNS zone on this server. Other name servers answer for this domain: if they do not take their records from this server, add the record where the DNS is managed too.');

                return ['kind' => 'dns', 'zone' => $authority['zone'], 'host' => $host, 'type' => $type, 'value' => $domain->value];
            }

            return null;
        }
        try {
            $this->dns->place($authority['zone'], $host, $type, $domain->value);
        } catch (ProofException $e) {
            $row['state'] = self::STATE_MANUAL;
            $row['note']  = $e->getMessage();

            return null;
        }
        $row['state'] = self::STATE_PLACED;

        return ['kind' => 'dns', 'zone' => $authority['zone'], 'host' => $host, 'type' => $type, 'value' => $domain->value];
    }

    /**
     * @param array<string,array<string,mixed>> $proofs
     * @param array<string,mixed>|null $proof
     * @return bool true when this proof was not known before
     */
    /** The authority refused a check because the names are proven already (Sectigo: "Domain has already been validated!") */
    private static function alreadyProven(GatewayException $e): bool
    {
        return $e->kind === GatewayException::KIND_REFUSED && preg_match('/already\s+(been\s+)?validated/i', $e->gatewayMessage) === 1;
    }

    private function remember(array &$proofs, string $name, ?array $proof): bool
    {
        if ($proof === null) {
            return false;
        }
        $known = $proofs[$name] ?? [];
        unset($known['placed_at']);
        if ($known === $proof) {
            return false;
        }
        if ($known !== []) {
            $this->replaced[] = $known; // taken away once this run's proofs are saved
        }
        $proofs[$name] = $proof + ['placed_at' => time()];

        return true;
    }

    /**
     * This run's changes of one list (by name), put onto the list as it is now.
     *
     * @param array<string,mixed>|null $now the list in the store now
     * @param array<string,mixed>|null $before the list this run started from
     * @param array<string,mixed> $mine the list this run ended with
     * @return array<string,mixed>|null null = empty
     */
    public static function merge(?array $now, ?array $before, array $mine): ?array
    {
        $now    = $now ?? [];
        $before = $before ?? [];
        foreach ($mine as $name => $value) {
            if (!array_key_exists($name, $before) || $before[$name] !== $value) {
                $now[$name] = $value;
            }
        }
        foreach (array_diff_key($before, $mine) as $name => $value) {
            unset($now[$name]);
        }

        return $now === [] ? null : $now;
    }
}
