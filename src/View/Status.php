<?php

declare(strict_types=1);

namespace SslPlugin\View;

use SslPlugin\I18n\Lang;
use SslPlugin\Order\Installer;
use SslPlugin\Order\Renewal;
use SslPlugin\Order\Snapshot;
use SslPlugin\Store\Record;

/**
 * The one status a customer sees for a certificate: a short label, a colour and one sentence.
 */
final class Status
{
    private function __construct(public readonly string $label, public readonly string $tone, public readonly string $text)
    {
    }

    /** @param bool $renewing a new token for this website was already added and is on its way */
    public static function of(Record $record, bool $renewing = false): self
    {
        if (Renewal::retired($record)) {
            return new self(Lang::t('Replaced'), 'neutral', Lang::t('A newer order has taken over this website. This entry is kept for your records and can be removed.'));
        }
        if ($record->foreign !== null && $record->manage !== 'elsewhere') {
            return new self(Lang::t('Needs your decision'), 'warning', Lang::t('A newer certificate was issued for this order somewhere else, with a private key this server does not have.'));
        }
        if ($record->away !== null && $record->installed !== null && ($record->installed['sites'] ?? []) === [] && $record->stage === Snapshot::STAGE_ISSUED) {
            return new self(Lang::t('Not in use'), 'warning', Lang::t('The website uses another certificate now. This one is kept here and is not put back by itself.'));
        }
        if ($record->lastError !== '') {
            return new self(Lang::t('Needs attention'), 'warning', Lang::t($record->lastError)); // saved by the job in English: shown in the page's language where known
        }
        $installed = $record->installed !== null;

        return match ($record->stage) {
            Snapshot::STAGE_NEW     => new self(Lang::t('Not set up'), 'info', Lang::t('The token is accepted. Choose the website this certificate should protect.')),
            Snapshot::STAGE_PENDING => $installed
                ? new self(Lang::t('Replacing'), 'info', Lang::t('A new certificate is being issued. The current one stays in place until it is ready.'))
                : new self(Lang::t('In progress'), 'info', Lang::t('The certificate authority is checking the request.')),
            Snapshot::STAGE_ISSUED  => $record->manage === 'elsewhere'
                ? new self(Lang::t('Managed elsewhere'), 'neutral', $record->foreign !== null
                    ? Lang::t('Another system replaces this certificate. Its newest version is not installed here, because the private key is not on this server.')
                    : Lang::t('Another system replaces this certificate. This server installs each new version once its private key is in {panel}.', ['panel' => \SslPlugin\Panel\PanelName::get()]))
                : self::issued($record, $installed, $renewing),
            Snapshot::STAGE_ENDED   => new self(Lang::t('Ended'), 'danger', Lang::t('This certificate order was cancelled or has ended. Ask your hosting provider for a new token.')),
            default                 => new self(Lang::t('Unknown'), 'neutral', Lang::t('We could not read the state of this certificate.')),
        };
    }

    private static function issued(Record $record, bool $installed, bool $renewing): self
    {
        $level = $installed && !Installer::replacementWaits($record) ? Renewal::level($record) : '';
        if ($renewing && $installed) {
            return new self(Lang::t('Renewing'), 'info', Lang::t('A new order for this website is being set up. This certificate stays in place until the new one is installed.'));
        }
        if ($level === Renewal::LEVEL_ENDED) {
            return new self(Lang::t('Order ended'), 'danger', Lang::t('The order behind this certificate has ended. Renew it with your hosting provider to keep your website secure.'));
        }
        if ($level !== '') {
            return new self(Lang::t('Renew soon'), $level === Renewal::LEVEL_URGENT ? 'danger' : 'warning', Lang::t('The order behind this certificate ends on {date}. Renew it with your hosting provider to keep your website secure.', ['date' => View::date($record->orderEndsAt)]));
        }

        return match (true) {
            default => $installed && Installer::replacementWaits($record)
                ? new self(Lang::t('Replacing'), 'info', Lang::t('A new certificate is issued and is being installed. The current one stays in place until then.'))
                : ($installed
                ? new self(Lang::t('Active'), 'success', Lang::t('The certificate is installed and protects your website.'))
                : new self(Lang::t('Ready to install'), 'warning', Lang::t('The certificate is issued but not installed yet.'))),
        };
    }
}
