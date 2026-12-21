<?php

declare(strict_types=1);

namespace SslPlugin\Order;

use SslPlugin\I18n\Lang;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\Environment;
use SslPlugin\Gateway\Token;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\Record;
use SslPlugin\Store\StoreData;

/**
 * Takes a token the customer pasted and makes it a certificate of this account:
 * checks the format, asks the Gateway what is behind it and saves a record.
 */
final class Redeemer
{
    public function __construct(private readonly Client $client, private readonly Environment $environment, private readonly AccountStore $store)
    {
    }

    /**
     * @return array{record:Record,snapshot:Snapshot,added:bool} added is false when the token was already here
     * @throws \SslPlugin\Gateway\InvalidTokenException the text is not a token
     * @throws \SslPlugin\Gateway\GatewayException      the Gateway refused it or could not be reached
     * @throws RedeemException                          the order behind it can no longer be used
     */
    public function redeem(string $pasted): array
    {
        $token    = Token::parse($pasted);
        $snapshot = Snapshot::fromGateway($this->client->details($token, true));

        if ($snapshot->stage === Snapshot::STAGE_ENDED) {
            throw new RedeemException(Lang::t('This certificate order was cancelled or has ended. Please ask your hosting provider for a new token.'));
        }

        return $this->store->update(function (StoreData $data) use ($token, $snapshot): array {
            $record = $data->findByFingerprint($token->fingerprint());
            $added  = $record === null;
            if ($record === null) {
                $record              = Record::create();
                $record->token       = $token->value();
                $record->vendor      = $token->vendor();
                $record->environment = $this->environment->mode();
            }
            self::apply($record, $snapshot);
            $data->put($record);

            return ['record' => $record, 'snapshot' => $snapshot, 'added' => $added];
        });
    }

    /** Copies what the Gateway reported into the record. Used by every later status check as well. */
    public static function apply(Record $record, Snapshot $snapshot): void
    {
        $was = $record->stage;
        if ($snapshot->stage === Snapshot::STAGE_UNKNOWN
            && in_array($was, [Snapshot::STAGE_NEW, Snapshot::STAGE_PENDING, Snapshot::STAGE_ISSUED, Snapshot::STAGE_ENDED], true)) {
            // a status word not known here (or none): noted, but the stage, its timers and the switch to e-mail stay
            $record->vendorStatus = $snapshot->vendorStatus;
            $record->checkedAt    = time();

            return;
        }
        // Right after an order or a reissue is sent the Gateway may show the order without its names for a moment,
        // which reads as "not set up". A record that already has its key was sent: it is waiting, not new.
        $record->stage        = $snapshot->stage === Snapshot::STAGE_NEW && $record->keyId !== '' ? Snapshot::STAGE_PENDING : $snapshot->stage;
        $record->vendorStatus = $snapshot->vendorStatus;
        if ($was === Snapshot::STAGE_PENDING && $record->stage === Snapshot::STAGE_ISSUED && $record->installed !== null
            && $record->keyId === (string)($record->installed['key_id'] ?? '')) {
            // the order went through validation and issued again, but not for a request made here
            $record->unseenSince = time();
        }
        $record->checkedAt    = time();
        // how long it has been waiting, so the owner can be told when validation does not get through
        $record->pendingSince = $record->stage === Snapshot::STAGE_PENDING ? ($record->pendingSince > 0 ? $record->pendingSince : time()) : 0;
        if ($record->stage !== Snapshot::STAGE_PENDING) {
            $record->waits  = null;
            $record->mailed = null;
        }
        if ($snapshot->productId !== '') {
            $record->productId = $snapshot->productId;
        }
        if ($snapshot->orderEnds > 0) {
            $record->orderEndsAt = $snapshot->orderEnds;
        }
        if ($snapshot->orderRef !== '') {
            $record->orderRef = $snapshot->orderRef;
        }
        if ($snapshot->san !== null) {
            $record->san = $snapshot->san;
        }
        if ($snapshot->product !== null) {
            $record->product = $snapshot->product;
            // said only while the order waits; an answer without it does not take back a finished check
            if ($snapshot->orgCheck !== '' || $snapshot->stage !== Snapshot::STAGE_PENDING) {
                $record->orgCheck = $snapshot->stage === Snapshot::STAGE_PENDING ? $snapshot->orgCheck : '';
            }
        }
        if ($snapshot->term > 0) {
            $record->termMonths = $snapshot->term;
        }
        if ($snapshot->domains !== []) {
            // the Gateway may list an automatically added "www." name first; the name the order was made for stays first
            $main          = (string)($record->names[0] ?? '');
            $names         = $snapshot->names();
            $record->names = in_array($main, $names, true) ? array_merge([$main], array_values(array_diff($names, [$main]))) : $names;
        }
    }
}
