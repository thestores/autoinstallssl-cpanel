<?php

declare(strict_types=1);

namespace SslPlugin\Migration;

use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\GatewayException;
use SslPlugin\Gateway\InvalidTokenException;
use SslPlugin\Gateway\Token;
use SslPlugin\Order\CertBundle;
use SslPlugin\Order\InstallException;
use SslPlugin\Order\Installer;
use SslPlugin\Order\RedeemException;
use SslPlugin\Order\Redeemer;
use SslPlugin\Order\Snapshot;
use SslPlugin\Panel\Domains;
use SslPlugin\Panel\Keys;
use SslPlugin\Panel\PanelException;
use SslPlugin\Panel\Sites;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\StoreData;

/**
 * Moves the orders of the earlier version, AutoInstall SSL 3.x, over to this one, for one cPanel account. Runs as
 * the account. This version is installed in place of 3.x (the same ID), so 3.x's own tasks no longer run: what is
 * left of it is each account's order list (~/.autoinstallssl) and the keys it made in cPanel. An order is moved
 * like this:
 *
 *  1. the token 3.x saved (its TokenID and TokenCode) becomes this plugin's token: the same 40 characters
 *     "TokenID#!TokenCode", base64 encoded, which is what the customer gets today,
 *  2. the order is checked with the certificate service and goes onto this account's list,
 *  3. an issued order's certificate is installed from its files with the key 3.x made, found in cPanel: nothing
 *     is reissued and the website keeps the same certificate. An order whose certificate the website does not use
 *     now (the customer put another one there since) is not moved: it would put itself back over what is there,
 *  4. the 3.x row is marked as moved (with the state 3.x itself used for "replaced"), so it is not moved twice.
 *
 * A row 3.x had asked a new certificate for and not installed yet (its nightly task was gone before that) moves
 * like any other: its new key is tried first, and the new certificate goes over the order's older one.
 *
 * When step 2 or 3 does not work out nothing is kept here and the 3.x row stays as it was. The customer is never
 * asked for a token. A token is never shown or logged.
 */
final class Mover
{
    /** what a moved row carries as its note; also how a row moved by an earlier build is recognised */
    public const MARK = 'Moved to the new AutoInstall SSL';

    public const MOVABLE  = 'movable';   // can be moved now
    public const MOVED    = 'moved';     // moved before
    public const REPLACED = 'replaced';  // 3.x replaced it with a newer order itself: nothing to move
    public const NO_TOKEN = 'no_token';  // 3.x has no usable token: the customer adds it on the page
    public const GONE     = 'gone';      // the domain is not in this account any more
    public const ENDED    = 'ended';     // the order was cancelled or has ended
    public const NOT_USED = 'not_used';  // the website uses another certificate now
    public const FAILED   = 'failed';    // the move was tried and did not work out (text says why)

    public function __construct(
        private readonly OldStore $old,
        private readonly AccountStore $store,
        private readonly Client $client,
        private readonly Redeemer $redeemer,
        private readonly Installer $installer,
        private readonly Domains $domains,
        private readonly Sites $sites,
        private readonly ?Keys $keys = null,
    ) {
    }

    /**
     * The 3.x rows of this account and what would happen to each; nothing is changed.
     *
     * @return list<array{order:string,domain:string,state:string,text:string}>
     */
    public function look(): array
    {
        $list = [];
        foreach ($this->old->rows() as $order => $row) {
            $state  = $this->state($row);
            $list[] = self::result((string)$order, self::domain($row), $state);
        }

        return $list;
    }

    /**
     * Moves every row that can be moved now.
     *
     * @param array<string,Token> $given tokens root read by order number for rows 3.x kept none for (OrderToken)
     * @return list<array{order:string,domain:string,state:string,text:string,record?:string}>
     */
    public function moveAll(array $given = []): array
    {
        $list = [];
        foreach ($this->old->rows() as $order => $row) {
            $token  = $given[(string)$order] ?? null;
            $state  = $this->state($row, $token !== null);
            $list[] = $state === self::MOVABLE ? $this->move((string)$order, $token) : self::result((string)$order, self::domain($row), $state);
        }

        return $list;
    }

    /**
     * @param Token|null $given the token root read by the order number, for a row 3.x kept no token for: then the
     *                          order is only taken when the website serves its certificate already
     * @return array{order:string,domain:string,state:string,text:string,record?:string}
     */
    public function move(string $order, ?Token $given = null): array
    {
        $row = $this->old->rows()[$order] ?? null;
        if (!is_array($row)) {
            return self::result($order, '', self::FAILED, 'The earlier version has no such order.');
        }
        $domain = self::domain($row);
        $state  = $this->state($row, $given !== null);
        if ($state !== self::MOVABLE) {
            return self::result($order, $domain, $state);
        }
        $token = $given ?? self::token($row); // root's token wins: it is read when the saved one is missing or refused
        if ($token === null) {
            return self::result($order, $domain, self::NO_TOKEN);
        }

        try {
            $redeemed = $this->redeemer->redeem($token->value());
        } catch (RedeemException | InvalidTokenException | GatewayException $e) {
            return self::notRedeemed($order, $domain, $e);
        }
        $record = $redeemed['record'];
        $issued = $redeemed['snapshot']->stage === Snapshot::STAGE_ISSUED;
        $strict = $given !== null; // a token read by order number: nothing new is installed with it
        // 3.x had asked a new certificate for this order and not installed it yet: its new key belongs to that one
        $waiting = (int)($row['status'] ?? 0) === 1 && (int)($row['is_active'] ?? 0) === 0 && (string)($row['pending_key_id'] ?? '') !== '';

        $refused = null;
        if ($strict && (!$issued || ($redeemed['snapshot']->orderRef !== '' && $redeemed['snapshot']->orderRef !== $order))) {
            $refused = self::result($order, $domain, self::NOT_USED);
        } else {
            if ($redeemed['added'] && $record->keyId === '') {
                $this->useOldKey($record->id, !$waiting && (string)($row['key_id'] ?? '') !== '' ? (string)$row['key_id'] : (string)($row['pending_key_id'] ?? ''));
            }
            if ($issued) {
                $refused = $this->takeOver($order, $domain, $record->id, $token, $strict, $waiting);
            }
        }
        if ($refused !== null) {
            if ($redeemed['added']) {
                $this->store->update(static fn (StoreData $data) => $data->remove($record->id)); // nothing is kept of a move that did not work out
            }

            return $refused;
        }
        $this->ownKey($record->id, $row, $issued);

        if (!$this->markMoved($order)) {
            // 3.x would go on with the order as its own (and the next run would count it again): said, tried again
            return self::result($order, $domain, self::FAILED, 'Taken over, but the earlier version\'s order list could not be changed, so it still counts the order as its own. The next run tries again.') + ['record' => $record->id];
        }

        return self::result($order, $domain, self::MOVED, 'Moved.') + ['record' => $record->id];
    }

    /** @return array{order:string,domain:string,state:string,text:string} */
    private static function result(string $order, string $domain, string $state, ?string $text = null): array
    {
        return ['order' => $order, 'domain' => $domain, 'state' => $state, 'text' => $text ?? self::text($state)];
    }

    /** @return array{order:string,domain:string,state:string,text:string} */
    private static function notRedeemed(string $order, string $domain, RedeemException | InvalidTokenException | GatewayException $e): array
    {
        if ($e instanceof RedeemException) {
            return self::result($order, $domain, self::ENDED);
        }
        if ($e instanceof InvalidTokenException) {
            return self::result($order, $domain, self::NO_TOKEN);
        }
        if ($e->kind === GatewayException::KIND_TOKEN) {
            // refused: as good as no token
            return self::result($order, $domain, self::NO_TOKEN, 'The token the earlier version saved is not accepted by the certificate service. The customer adds the order\'s current token on the AutoInstall SSL page.');
        }

        return self::result($order, $domain, self::FAILED, 'The certificate service did not accept the saved token: ' . $e->getMessage());
    }

    /** The key 3.x made is tried first: an account with many keys may have it beyond the ones a search looks at. */
    private function useOldKey(string $recordId, string $oldKey): void
    {
        if (preg_match('/^[A-Za-z0-9_.-]{1,200}$/', $oldKey) !== 1) {
            return;
        }
        $this->store->update(static function (StoreData $data) use ($recordId, $oldKey): void {
            $now = $data->get($recordId);
            if ($now !== null) {
                $now->keyId = $oldKey;
                $data->put($now);
            }
        });
    }

    /**
     * Installs an issued order's certificate from its files, unless the website uses another one now.
     *
     * @return array{order:string,domain:string,state:string,text:string}|null null when it is in place, otherwise why the order is not moved
     */
    private function takeOver(string $order, string $domain, string $recordId, Token $token, bool $strict, bool $waiting): ?array
    {
        try {
            $pems   = $this->orderCertificates($token);
            $theirs = array_values(array_filter(array_map(static fn (string $pem): string => CertBundle::fingerprintOf($pem), $pems)));
            if ($theirs === []) {
                return self::result($order, $domain, self::FAILED, 'The certificate of this order could not be read from the certificate service. Please try again later.');
            }
            $served       = $this->sites->fingerprint($domain);
            $theirsServed = in_array($served, $theirs, true);
            if (($strict && !$theirsServed) || (!$waiting && $served !== '' && !$theirsServed && $this->servesValidOther($domain))) {
                return self::result($order, $domain, self::NOT_USED);
            }
            $this->findOldKey($recordId, $pems);
            $installed = $this->installer->install($recordId);
            if (array_filter($installed['sites'], static fn (string $why): bool => $why === '') === []) {
                return self::result($order, $domain, self::NOT_USED);
            }
        } catch (InstallException | PanelException | GatewayException $e) {
            return self::result($order, $domain, self::FAILED, 'The certificate could not be taken over: ' . $e->getMessage());
        }

        return null;
    }

    /**
     * The key 3.x made for this order is this plugin's own from here on: once a later certificate replaces it,
     * the regular cleanup removes it, as 3.x would have (a key some other certificate in cPanel still uses is
     * kept by the cleanup all the same). 3.x drops the key's ID from its row once the certificate is installed:
     * for an issued order it is the key the certificate was just found to belong to.
     *
     * @param array<string,mixed> $row
     */
    private function ownKey(string $recordId, array $row, bool $issued): void
    {
        $keyIds = array_filter([(string)($row['key_id'] ?? ''), (string)($row['pending_key_id'] ?? '')]);
        $this->store->update(static function (StoreData $data) use ($recordId, $keyIds, $issued): void {
            $now = $data->get($recordId);
            if ($now !== null && $now->keyId !== '' && ($issued ? ($now->installed['key_id'] ?? '') === $now->keyId : in_array($now->keyId, $keyIds, true))) {
                $now->ownsKey($now->keyId);
                $data->put($now);
            }
        });
    }

    private function markMoved(string $order): bool
    {
        return $this->old->change($order, static function (array $row): array {
            $row['is_active']             = 0;
            $row['status']                = 2;
            $row['reissue_error_message'] = self::MARK . ' on ' . gmdate('Y-m-d');
            $row['moved_at']              = gmdate('Y-m-d H:i:s');
            $row['updated_at']            = gmdate('Y-m-d H:i:s');

            return $row;
        });
    }

    /** @param array<string,mixed> $row */
    public function state(array $row, bool $tokenGiven = false): string
    {
        $status = (int)($row['status'] ?? 0);
        $active = (int)($row['is_active'] ?? 0);
        if (!empty($row['moved_at']) || str_starts_with((string)($row['reissue_error_message'] ?? ''), 'Moved to ')) {
            return self::MOVED;
        }
        if ($status === 2) {
            return self::REPLACED;
        }
        if (self::token($row) === null && !$tokenGiven) {
            return self::NO_TOKEN;
        }
        $domain = self::domain($row);
        if ($domain === '' || $this->domains->owner($domain) === null) {
            return self::GONE;
        }

        return self::MOVABLE;
    }

    /**
     * The token of a 3.x row as this plugin takes it, null when the row has none that fits.
     *
     * @param array<string,mixed> $row
     */
    public static function token(array $row): ?Token
    {
        $id   = trim((string)($row['token_id'] ?? ''));
        $code = trim((string)($row['token_code'] ?? ''));
        if ($id === '' || $code === '' || preg_match('/^[\x21-\x7e]+$/', $id . $code) !== 1) {
            return null;
        }
        try {
            $token = Token::parse(rtrim(base64_encode($id . '#!' . $code), '='));
        } catch (InvalidTokenException $e) {
            return null;
        }

        return $token->vendor() === Token::VENDOR_TSS ? $token : null;
    }

    /** @param array<string,mixed> $row */
    public static function domain(array $row): string
    {
        $name = strtolower(trim((string)($row['domain_name'] ?? '')));

        return preg_match('/^(\*\.)?[a-z0-9.-]{1,253}$/', $name) === 1 ? (string)preg_replace('/^(www\.|\*\.)/', '', $name) : '';
    }

    public static function text(string $state): string
    {
        return match ($state) {
            self::MOVABLE  => 'Ready to move.',
            self::MOVED    => 'Moved before.',
            self::REPLACED => 'Replaced by a newer order in the earlier version; nothing to move.',
            self::NO_TOKEN => 'The earlier version has no usable token for this order. The customer adds the token on the AutoInstall SSL page.',
            self::GONE     => 'The domain is not part of this account any more; skipped.',
            self::ENDED    => 'The order was cancelled or has ended; nothing to move.',
            self::NOT_USED => 'The website uses another certificate now, so this order was not moved.',
            default        => 'The move did not work out.',
        };
    }

    /** @return string[] PEM of the order's certificates (the issued one, and any older still in the files) */
    private function orderCertificates(Token $token): array
    {
        return CertBundle::certificates((array)($this->client->files($token)['files'] ?? []));
    }

    /**
     * The key the issued certificate belongs to, looked for among ALL of the account's keys: an account that used
     * 3.x for years has more than the installer's own search looks at. Saved as the record's key when found.
     *
     * @param string[] $pems
     */
    private function findOldKey(string $recordId, array $pems): void
    {
        if ($this->keys === null) {
            return;
        }
        $record = $this->store->read()->get($recordId);
        if ($record === null) {
            return;
        }
        if ($record->keyId !== '') {
            try {
                $text = $this->keys->keyText($record->keyId);
                foreach ($pems as $pem) {
                    if (@openssl_x509_check_private_key($pem, $text)) {
                        return; // the key 3.x named is the right one
                    }
                }
            } catch (PanelException $e) {
                // gone from cPanel: look for it
            }
        }
        $found = $this->keys->findKeyFor($pems, PHP_INT_MAX);
        while (openssl_error_string() !== false) {
            // drain OpenSSL's queue after the key checks
        }
        if ($found !== null) {
            $this->store->update(static function (StoreData $data) use ($recordId, $found): void {
                $now = $data->get($recordId);
                if ($now !== null) {
                    $now->keyId = (string)$found['id'];
                    $data->put($now);
                }
            });
        }
    }

    /** Does the website use a certificate that is valid now (not expired, not self-signed) */
    private function servesValidOther(string $domain): bool
    {
        $now  = $this->sites->current($domain);
        $data = $now === null ? false : @openssl_x509_parse((string)$now['certificate']);
        if (!is_array($data)) {
            return false;
        }

        return (int)($data['validTo_time_t'] ?? 0) > time() && (int)($data['validFrom_time_t'] ?? 0) <= time() && ($data['subject'] ?? null) != ($data['issuer'] ?? null);
    }
}
