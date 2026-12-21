<?php
/**
 * WHM: server-wide settings.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var array<string,string> $values  environment, brand_name, accent_colour, support_url, renewal_url
 * @var array<string,string> $errors  field => message
 * @var array<string,string>|null $flash
 * @var string $version
 * @var string $logoUri  the saved logo as an img src, '' when there is none
 * @var array<string,string> $credentialHints   production|sandbox => "code / key ending 1234", '' = none saved
 * @var array<string,string> $credentialCodes   production|sandbox => the saved Partner Code
 * @var array<string,string> $credentialErrors  field => message
 * @var string $acmeHint  the saved ACME subscription (server + end of the key ID), '' when none
 * @var array<string,string> $acmeValues  acme_directory, acme_kid, acme_caa as shown in the form
 * @var array<string,string> $acmeErrors  field => message
 * @var bool $acmeProvider  the AutoSSL provider is installed
 * @var bool $acmeActive  AutoSSL uses it
 */
$bad     = static fn (string $key): string => isset($errors[$key]) ? ' sp-input--bad' : '';
$problem = static fn (string $key): string => isset($errors[$key]) ? '<p class="sp-error">' . $e($errors[$key]) . '</p>' : '';
?>
<a class="sp-back" href="<?= $e($self) ?>">&larr; Overview</a>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Settings</h1>
        <p class="sp-lead">These apply to every cPanel account on this server.</p>
    </div>
</div>

<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>

<form method="post" action="<?= $e($self . '?page=settings') ?>" class="sp-stack sp-narrow">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('credentials')) ?>">
    <input type="hidden" name="do" value="credentials">
    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Reseller API credentials</h2></div>
        <div class="sp-card__body sp-stack">
            <p class="sp-help sp-help--top">Needed for the 54-character certificate tokens: they no longer work on their own, so every call for such a token is made by this server with your reseller Partner Code and API key (from the API settings of your reseller account). The customer's token is still checked against its order first, and an account can only reach its own orders. The key is kept readable by root only, is never shown again and never reaches a cPanel account. The 64-character tokens need nothing here.</p>
<?php foreach (['production' => ['Live', 'For real certificates.'], 'sandbox' => ['Test', 'Only used while Test mode below is on.']] as $mode => [$label, $note]):
    $codeField = 'tss_code_' . $mode;
    $keyField  = 'tss_key_' . $mode;
    $hint      = (string)($credentialHints[$mode] ?? '');
    $codeBad   = isset($credentialErrors[$codeField]) ? ' sp-input--bad' : '';
    $keyBad    = isset($credentialErrors[$keyField]) ? ' sp-input--bad' : '';
?>
            <fieldset class="sp-stack">
                <legend class="sp-label"><?= $e($label) ?> <span class="sp-muted sp-small"><?= $e($hint !== '' ? '(saved: ' . $hint . ')' : '(none saved)') ?></span></legend>
                <p class="sp-help"><?= $e($note) ?></p>
                <div>
                    <label class="sp-label" for="sp-<?= $e($codeField) ?>">Partner Code</label>
                    <input class="sp-input<?= $codeBad ?>" id="sp-<?= $e($codeField) ?>" name="<?= $e($codeField) ?>" type="text" maxlength="64" autocomplete="off" value="<?= $e((string)($credentialCodes[$mode] ?? '')) ?>">
<?php if (isset($credentialErrors[$codeField])): ?>
                    <p class="sp-error"><?= $e($credentialErrors[$codeField]) ?></p>
<?php endif; ?>
                </div>
                <div>
                    <label class="sp-label" for="sp-<?= $e($keyField) ?>">API key</label>
                    <input class="sp-input<?= $keyBad ?>" id="sp-<?= $e($keyField) ?>" name="<?= $e($keyField) ?>" type="password" maxlength="200" autocomplete="new-password" value="" placeholder="<?= $e($hint !== '' ? 'Leave empty to keep the saved key' : '') ?>">
<?php if (isset($credentialErrors[$keyField])): ?>
                    <p class="sp-error"><?= $e($credentialErrors[$keyField]) ?></p>
<?php endif; ?>
                </div>
<?php if ($hint !== ''): ?>
                <label class="sp-check">
                    <input type="checkbox" name="tss_remove_<?= $e($mode) ?>" value="1">
                    <span>Remove these credentials</span>
                </label>
<?php endif; ?>
            </fieldset>
<?php endforeach; ?>
            <div class="sp-form__actions">
                <button class="sp-btn sp-btn--primary" type="submit">Save and try the credentials</button>
            </div>
        </div>
    </div>
</form>

<form method="post" action="<?= $e($self . '?page=settings') ?>" class="sp-stack sp-narrow">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('acme')) ?>">
    <input type="hidden" name="do" value="acme">
    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">ACME subscription for AutoSSL</h2></div>
        <div class="sp-card__body sp-stack">
            <p class="sp-help sp-help--top">With an ACME subscription, AutoSSL can get its certificates from your certificate service instead of Let's Encrypt, for every account on this server. Enter the ACME server address and the EAB keys that came with the subscription, then choose "AutoInstall SSL (ACME)" as the provider in WHM &gt; SSL/TLS &gt; Manage AutoSSL. Names that are not on the subscription are left out and listed in the AutoSSL log; nothing is ever bought. A certificate bought with a token is not replaced while it is valid. The HMAC key is kept readable by root only and is never shown again.</p>
<?php if (empty($acmeProvider)): ?>
            <p class="sp-help"><strong>Not available here:</strong> AutoSSL providers cannot be added on this server: cPanel's Let's Encrypt provider, which this one builds on, is not installed.</p>
<?php endif; ?>
            <p class="sp-help">Now: <?= $e(($acmeHint ?? '') !== '' ? 'saved (' . $acmeHint . ')' : 'no subscription saved') ?><?= !empty($acmeActive) ? $e(' - AutoSSL uses it.') : $e(' - AutoSSL does not use it.') ?></p>
<?php foreach (['acme_directory' => ['ACME server address', 'text', 300, 'https://'], 'acme_kid' => ['EAB key ID', 'text', 200, ''], 'acme_hmac' => ['EAB HMAC key', 'password', 400, ''], 'acme_caa' => ['CAA domain of the certificate authority (optional)', 'text', 253, 'sectigo.com']] as $field => [$label, $type, $max, $placeholder]):
    $acmeBad = isset($acmeErrors[$field]) ? ' sp-input--bad' : '';
    $acmeValue = $type === 'password' ? '' : (string)($acmeValues[$field] ?? '');
    if ($type === 'password' && ($acmeHint ?? '') !== '') {
        $placeholder = 'Leave empty to keep the saved key';
    }
?>
            <div>
                <label class="sp-label" for="sp-<?= $e($field) ?>"><?= $e($label) ?></label>
                <input class="sp-input<?= $acmeBad ?>" id="sp-<?= $e($field) ?>" name="<?= $e($field) ?>" type="<?= $e($type) ?>" maxlength="<?= (int)$max ?>" autocomplete="<?= $type === 'password' ? 'new-password' : 'off' ?>" spellcheck="false" value="<?= $e($acmeValue) ?>" placeholder="<?= $e($placeholder) ?>">
<?php if ($field === 'acme_caa'): ?>
                <p class="sp-help">AutoSSL leaves out domains whose CAA record does not allow this authority. Leave it empty when the ACME server belongs to the authority itself (such as acme.sectigo.com); enter it when the server is your seller's, for example sectigo.com or digicert.com.</p>
<?php endif; ?>
<?php if (isset($acmeErrors[$field])): ?>
                <p class="sp-error"><?= $e($acmeErrors[$field]) ?></p>
<?php endif; ?>
            </div>
<?php endforeach; ?>
<?php if (($acmeHint ?? '') !== ''): ?>
            <label class="sp-check">
                <input type="checkbox" name="acme_remove" value="1">
                <span>Remove this subscription</span>
            </label>
<?php endif; ?>
            <div class="sp-form__actions">
                <button class="sp-btn sp-btn--primary" type="submit">Save and check the address</button>
            </div>
        </div>
    </div>
</form>

<form method="post" action="<?= $e($self . '?page=settings') ?>" enctype="multipart/form-data" class="sp-stack sp-narrow">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('settings')) ?>">

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">How your customers see it</h2></div>
        <div class="sp-card__body sp-stack">
            <p class="sp-help sp-help--top">The pages in cPanel carry no seller name. Whatever you set here is all the branding a customer sees.</p>
            <div>
                <label class="sp-label" for="sp-brand">Name shown above the pages</label>
                <input class="sp-input<?= $bad('brand_name') ?>" id="sp-brand" name="brand_name" type="text" maxlength="60" value="<?= $e($values['brand_name']) ?>" placeholder="Your company name">
                <?= $problem('brand_name') ?>
                <p class="sp-help">Optional. Also used in the alert e-mails and in the names of the private keys the module creates.</p>
            </div>
            <div>
                <label class="sp-label" for="sp-logo">Logo</label>
<?php if (($logoUri ?? '') !== ''): ?>
                <div class="sp-logo-now"><img src="<?= $e($logoUri) ?>" alt="Your logo"></div>
                <label class="sp-check">
                    <input type="checkbox" name="logo_remove" value="1">
                    <span>Remove this logo</span>
                </label>
<?php endif; ?>
                <input class="sp-file<?= $bad('logo') ?>" id="sp-logo" name="logo" type="file" accept=".png,.jpg,.jpeg,.webp,image/png,image/jpeg,image/webp">
                <?= $problem('logo') ?>
                <p class="sp-help">Optional. PNG, JPG or WebP, up to 1 MB; no SVG. Shown above the pages in place of the name, about 48 pixels high, so a wide logo works best. It is made smaller for you.</p>
            </div>
            <div>
                <label class="sp-label" for="sp-accent">Accent colour</label>
                <input class="sp-input sp-input--short<?= $bad('accent_colour') ?>" id="sp-accent" name="accent_colour" type="text" maxlength="7" value="<?= $e($values['accent_colour']) ?>" placeholder="#2563eb">
                <?= $problem('accent_colour') ?>
                <p class="sp-help">Buttons and links. Leave empty for the default blue.</p>
            </div>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Links</h2></div>
        <div class="sp-card__body sp-stack">
            <div>
                <label class="sp-label" for="sp-support">Support page</label>
                <input class="sp-input<?= $bad('support_url') ?>" id="sp-support" name="support_url" type="url" maxlength="300" value="<?= $e($values['support_url']) ?>" placeholder="https://">
                <?= $problem('support_url') ?>
                <p class="sp-help">Where a customer goes when something needs your help.</p>
            </div>
            <div>
                <label class="sp-label" for="sp-renew">Renewal page</label>
                <input class="sp-input<?= $bad('renewal_url') ?>" id="sp-renew" name="renewal_url" type="url" maxlength="300" value="<?= $e($values['renewal_url']) ?>" placeholder="https://">
                <?= $problem('renewal_url') ?>
                <p class="sp-help">Where a customer buys the next period of a certificate, for example your client area.</p>
            </div>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">E-mail alerts</h2></div>
        <div class="sp-card__body sp-stack">
            <input type="hidden" name="alerts_shown" value="1">
            <div>
                <label class="sp-check">
                    <input type="checkbox" name="alerts" value="on"<?= ($values['alerts'] ?? 'on') !== 'off' ? ' checked' : '' ?>>
                    <span>Tell the account owner by e-mail when a certificate <strong>needs them</strong></span>
                </label>
                <p class="sp-help">Sent to the contact address of the cPanel account (or the address the owner chose on their E-mail alerts page), through this server's own mail system: an order that ends soon, validation that waits for more than a day, an install or replacement that keeps failing, a certificate about to expire. Each occasion is sent once. The mails carry your name from above and no seller name.</p>
            </div>
            <div>
                <label class="sp-label" for="sp-copy">Send a copy to</label>
                <input class="sp-input<?= $bad('alert_copy') ?>" id="sp-copy" name="alert_copy" type="email" maxlength="200" value="<?= $e($values['alert_copy'] ?? '') ?>" placeholder="ssl@your-company.tld">
                <?= $problem('alert_copy') ?>
                <p class="sp-help">Optional. Your own address, to see what your customers are told, for example to offer the renewal.</p>
            </div>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Validation</h2></div>
        <div class="sp-card__body sp-stack">
            <p class="sp-help sp-help--top">A file on the website or a DNS record proves a domain. When a DNS record is not confirmed by the certificate authority in time, the name is changed to an approval e-mail (to admin@ the domain) and the customer is told. A file is never changed by itself.</p>
            <div>
                <label class="sp-label" for="sp-dns-hours">Change a DNS record to an approval e-mail after (hours)</label>
                <input class="sp-input sp-input--short<?= $bad('dns_email_hours') ?>" id="sp-dns-hours" name="dns_email_hours" type="number" min="0" max="72" step="1" value="<?= $e($values['dns_email_hours'] ?? '8') ?>">
                <?= $problem('dns_email_hours') ?>
                <p class="sp-help">8 by default. 0 = never.</p>
            </div>
            <div>
                <label class="sp-label" for="sp-wild-minutes">The same for a wildcard name, after (minutes)</label>
                <input class="sp-input sp-input--short<?= $bad('wildcard_dns_email_minutes') ?>" id="sp-wild-minutes" name="wildcard_dns_email_minutes" type="number" min="0" max="4320" step="1" value="<?= $e($values['wildcard_dns_email_minutes'] ?? '65') ?>">
                <?= $problem('wildcard_dns_email_minutes') ?>
                <p class="sp-help">65 by default. 0 = never. A wildcard name cannot be proven with a file, so it gets less time.</p>
            </div>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Updates</h2></div>
        <div class="sp-card__body">
            <input type="hidden" name="updates_shown" value="1">
            <label class="sp-check">
                <input type="checkbox" name="updates" value="auto"<?= ($values['updates'] ?? 'notify') === 'auto' ? ' checked' : '' ?>>
                <span>Install new versions <strong>automatically</strong></span>
            </label>
            <p class="sp-help">The module looks for a new version once a day. Off: a new version is only shown on the <a href="<?= $e($self . '?page=update') ?>">Updates</a> page, where you install it. Every version is checked against the publisher's signature before it is installed, and the previous version is kept so you can go back.</p>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle">Test mode</h2></div>
        <div class="sp-card__body">
            <label class="sp-check">
                <input type="checkbox" name="environment" value="sandbox"<?= $values['environment'] === 'sandbox' ? ' checked' : '' ?>>
                <span>Use the <strong>test environment</strong> for tokens that have one</span>
            </label>
            <p class="sp-help">For trying the module out. Test certificates are not trusted by browsers. Keep it off on a server with real customers.</p>
        </div>
    </div>

    <div class="sp-form__actions">
        <button class="sp-btn sp-btn--primary" type="submit">Save settings</button>
        <a class="sp-btn" href="<?= $e($self) ?>">Back</a>
    </div>
</form>

<p class="sp-small sp-muted sp-foot">Version <?= $e($version) ?></p>
