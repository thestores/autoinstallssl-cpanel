<?php
/**
 * Add certificate, step 2: choose what to protect and how to prove ownership.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var string $id
 * @var array<int,array{name:string,type:string,root:string}> $domains
 * @var string[] $extraNames          names offered as extra names only (aliases, mail names); may be missing
 * @var array<string,mixed> $values   what is in the form now
 * @var array<string,string> $errors  field => message
 * @var array{title:string,text:string,code:string}|null $error
 * @var string[] $keyTypes
 * @var string $renewing  main name of the certificate this order renews, '' for a first order
 * @var array<string,int>|null $san  extra names the order includes {single, wildcard}; null = not known
 * @var array<string,mixed>|null $product  the product's rules where known: wildcard 'no' | 'yes' | 'only' | '',
 *                                           validation 'DV' | 'OV' | 'EV' | ''
 * @var array<int,array{name:string,text:string}> $warnings  found before sending: the customer confirms or changes the form
 * @var array<int,array{name:string,text:string}> $notes     found before sending, only told
 */
$val     = static fn (string $key): string => is_string($values[$key] ?? null) ? $values[$key] : '';
// the product says whether the main name may be a wildcard: 'no' hides the choice, 'only' makes it fixed
$wildRule = in_array($product['wildcard'] ?? '', ['no', 'yes', 'only'], true) ? (string)$product['wildcard'] : '';
$wildRule = $wildRule === 'yes' ? '' : $wildRule;
// OV / EV: the certificate names the organisation, and the certificate authority checks it
$orgCheck = in_array($product['validation'] ?? '', ['OV', 'EV'], true) ? (string)$product['validation'] : '';
$chosen  = $val('domain') !== '' ? $val('domain') : ($domains[0]['name'] ?? '');
$more    = is_array($values['more'] ?? null) ? $values['more'] : [];
$bad     = static fn (string $key): string => isset($errors[$key]) ? ' sp-input--bad' : '';
$problem = function (string $key) use ($errors, $e): string {
    return isset($errors[$key]) ? '<p class="sp-error" id="sp-err-' . $e($key) . '">' . $e($errors[$key]) . '</p>' : '';
};
$keyNames = ['rsa-2048' => $tr('RSA 2048 (works everywhere)'), 'rsa-4096' => 'RSA 4096', 'ecdsa-prime256v1' => $tr('ECDSA P-256 (smaller, faster)'), 'ecdsa-secp384r1' => 'ECDSA P-384'];
$extraCount = static fn (int $n): string => $n === 1 ? $tr('1 extra name') : $tr('{n} extra names', ['n' => $n]);
$action   = $self . '?page=configure&id=' . rawurlencode($id);
$san      = isset($san) && is_array($san) ? $san : null;
// extra names are offered when the order includes some, or when it is not known (then the authority decides)
$extras   = $san === null ? null : (int)($san['single'] ?? 0);
$extraNames = isset($extraNames) && is_array($extraNames) ? array_values(array_filter($extraNames, 'is_string')) : [];
// wildcard extra names (*.domain) only when the order says it includes some: each one covers every subdomain
$wildExtras = $san === null ? 0 : (int)($san['wildcard'] ?? 0);
$offerMore = (count($domains) > 1 || $extraNames !== []) && ($extras === null || $extras > 0);
$offerWild = $wildExtras > 0 && $domains !== [];
$wwwOn    = $val('www') === '1' || in_array('www.' . $chosen, $more, true);
$morePlain = array_values(array_filter($more, static fn ($n): bool => is_string($n) && !str_starts_with($n, '*.')));
$tooMany  = $extras !== null && count($morePlain) > $extras && !isset($errors['more']);
// the plain list shows the error about the names unless only the wildcard list is on the page
$showPlain = $offerMore || $morePlain !== [] || (isset($errors['more']) && !$offerWild);
?>
<a class="sp-back" href="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>">&larr; <?= $t('Back') ?></a>
<div class="sp-head">
    <div>
<?php if (($renewing ?? '') !== ''): ?>
        <p class="sp-step"><?= $t('Renew certificate') ?> &middot; <?= $t('Step {n} of {all}', ['n' => 2, 'all' => 2]) ?></p>
        <h1 class="sp-title"><?= $t('Check the settings') ?></h1>
        <p class="sp-lead"><?= $th('We filled in how {name} is set up now. Change what you like, then send. The current certificate stays in place until the new one is installed.', ['name' => '<strong>' . $e($renewing) . '</strong>']) ?></p>
<?php else: ?>
        <p class="sp-step"><?= $t('Add certificate') ?> &middot; <?= $t('Step {n} of {all}', ['n' => 2, 'all' => 2]) ?></p>
        <h1 class="sp-title"><?= $t('Choose what to protect') ?></h1>
        <p class="sp-lead"><?= $t('Pick the website, tell us who to contact, and we do the rest.') ?></p>
<?php endif; ?>
    </div>
</div>

<?php if ($error !== null): ?>
<?= $this->part('notice', ['tone' => 'danger'] + $error) ?>
<?php endif; ?>

<?php if ($tooMany): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => $tr('Fewer extra names in this order'), 'text' => ($extras === 0 ? $tr('This order protects one domain, the current certificate has {n} extra names.', ['n' => count($morePlain)]) : $tr('This order includes {extra}, the current certificate has {n}.', ['extra' => $extraCount($extras), 'n' => count($morePlain)])) . ' ' . $tr('Please untick the names you no longer need under More options.')]) ?>
<?php endif; ?>

<?php if (($warnings ?? []) !== []): ?>
<div class="sp-notice sp-notice--warning" role="alert">
        <p class="sp-notice__title"><?= $t('Nothing was sent yet: please check first') ?></p>
        <p class="sp-notice__text"><?= $t('We looked at your domain the way the certificate authority will. The order would probably get stuck:') ?></p>
        <ul class="sp-bullets">
<?php foreach ($warnings as $w): ?>
            <li><?= $e($w['text']) ?></li>
<?php endforeach; ?>
<?php foreach (($notes ?? []) as $n): ?>
            <li class="sp-muted"><?= $e($n['text']) ?></li>
<?php endforeach; ?>
        </ul>
        <p class="sp-notice__text"><?= $t('Fix it and send the form again, or tick "Place the order anyway" below. A change in DNS made a moment ago can take a while (up to the record\'s lifetime) to be seen here.') ?></p>
</div>
<?php endif; ?>

<?php if ($domains === []): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => $tr('This account has no domains yet'), 'text' => $tr('Add a domain in {panel} first, then come back to this page.', ['panel' => \SslPlugin\Panel\PanelName::get()])]) ?>
<?php else: ?>
<form method="post" action="<?= $e($action) ?>" class="sp-stack sp-narrow" autocomplete="on">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('configure:' . $id)) ?>">

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('Domain') ?></h2></div>
        <div class="sp-card__body">
            <p class="sp-help sp-help--top"><?= $t('Pick one of this account\'s domains.') ?></p>
            <?= $problem('domain') ?>
            <ul class="sp-choices<?= count($domains) > 8 ? ' sp-choices--scroll' : '' ?>">
<?php foreach ($domains as $domain): ?>
                <li>
                    <label class="sp-choice">
                        <input type="radio" name="domain" value="<?= $e($domain['name']) ?>"<?= $domain['name'] === $chosen ? ' checked' : '' ?> required>
                        <span class="sp-choice__main"><?= $e($domain['name']) ?></span>
<?php if ($domain['type'] === 'main_domain'): ?>
                        <span class="sp-tag"><?= $t('Main domain') ?></span>
<?php endif; ?>
                    </label>
                </li>
<?php endforeach; ?>
            </ul>
<?php if ($wildRule === 'only'): ?>
            <p class="sp-help"><?= $th('This certificate is a {wildcard}: it protects every subdomain of the chosen domain (*.domain). A wildcard is always proven with a DNS record.', ['wildcard' => '<strong>' . $t('wildcard') . '</strong>']) ?></p>
<?php elseif ($extras !== null && $extras > 0): ?>
            <label class="sp-check">
                <input type="checkbox" name="www" value="1"<?= $wwwOn ? ' checked' : '' ?>>
                <span><?= $th('Also protect the {www} address of the domain', ['www' => '<strong>www.</strong>']) ?></span>
            </label>
            <p class="sp-help"><?= $t('Your order includes {extra} besides the domain; the www. address uses one of them.', ['extra' => $extraCount($extras)]) ?><?= !$offerMore ? ' ' . $t('This account has no other domains to add.') : '' ?></p>
<?php else: ?>
            <p class="sp-help"><?= $th('The {www} address of the domain is included automatically.', ['www' => '<strong>www.</strong>']) ?><?= $extras === 0 ? ' ' . $t('Your certificate protects this one domain.') : '' ?></p>
<?php endif; ?>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('Contact') ?></h2></div>
        <div class="sp-card__body">
            <p class="sp-help sp-help--top"><?= $t('The certificate authority needs a contact person. We write only if something needs your attention.') ?></p>
            <div class="sp-fields">
                <div>
                    <label class="sp-label" for="sp-first"><?= $t('First name') ?></label>
                    <input class="sp-input<?= $bad('first_name') ?>" id="sp-first" name="first_name" type="text" maxlength="60" autocomplete="given-name" required value="<?= $e($val('first_name')) ?>">
                    <?= $problem('first_name') ?>
                </div>
                <div>
                    <label class="sp-label" for="sp-last"><?= $t('Last name') ?></label>
                    <input class="sp-input<?= $bad('last_name') ?>" id="sp-last" name="last_name" type="text" maxlength="60" autocomplete="family-name" required value="<?= $e($val('last_name')) ?>">
                    <?= $problem('last_name') ?>
                </div>
                <div>
                    <label class="sp-label" for="sp-email"><?= $t('E-mail address') ?></label>
                    <input class="sp-input<?= $bad('email') ?>" id="sp-email" name="email" type="email" maxlength="200" autocomplete="email" required value="<?= $e($val('email')) ?>">
                    <?= $problem('email') ?>
                </div>
                <div>
                    <label class="sp-label" for="sp-phone"><?= $t('Phone') ?></label>
                    <input class="sp-input<?= $bad('phone') ?>" id="sp-phone" name="phone" type="tel" maxlength="20" autocomplete="tel" required placeholder="+37120000000" value="<?= $e($val('phone')) ?>">
                    <?= $problem('phone') ?>
                </div>
            </div>
        </div>
    </div>

<?php if ($orgCheck !== ''): ?>
    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('Organisation') ?></h2></div>
        <div class="sp-card__body">
            <p class="sp-help sp-help--top"><?= $orgCheck === 'EV' ? $t('This certificate shows your organisation\'s name. The certificate authority checks the organisation in official registers and calls its phone number before issuing, which usually takes a few days. Enter the details exactly as registered.') : $t('This certificate shows your organisation\'s name. The certificate authority checks the organisation in official registers and may call its phone number before issuing, which usually takes one to three days. Enter the details exactly as registered.') ?></p>
            <div class="sp-fields">
<?php foreach ([
    ['org_name', $tr('Legal name of the organisation'), 64, 'organization', true],
    ['org_address', $tr('Street address'), 100, 'address-line1', true],
    ['org_address2', $tr('Address line 2 (optional)'), 100, 'address-line2', false],
    ['org_city', $tr('City'), 100, 'address-level2', true],
    ['org_region', $tr('State, province or region'), 100, 'address-level1', true],
    ['org_postal', $tr('Postal code'), 20, 'postal-code', true],
    ['org_country', $tr('Country code (two letters, for example DE)'), 2, 'country', true],
    ['org_phone', $tr('Organisation phone (optional: the contact\'s phone is used)'), 20, 'tel', false],
] as [$field, $label, $max, $auto, $required]): ?>
                <div>
                    <label class="sp-label" for="sp-<?= $e($field) ?>"><?= $e($label) ?></label>
                    <input class="sp-input<?= $bad($field) ?>" id="sp-<?= $e($field) ?>" name="<?= $e($field) ?>" type="<?= $field === 'org_phone' ? 'tel' : 'text' ?>" maxlength="<?= (int)$max ?>" autocomplete="<?= $e($auto) ?>"<?= $required ? ' required' : '' ?><?= $field === 'org_country' ? ' pattern="[A-Za-z]{2}"' : '' ?> value="<?= $e($val($field)) ?>">
                    <?= $problem($field) ?>
                </div>
<?php endforeach; ?>
            </div>
        </div>
    </div>
<?php endif; ?>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('How to prove you own the domain') ?></h2></div>
        <div class="sp-card__body">
            <p class="sp-help sp-help--top"><?= $t('The certificate authority must confirm the domain is yours before issuing. This is called validation.') ?></p>
            <?= $problem('proof') ?>
            <ul class="sp-choices">
                <li>
                    <label class="sp-choice sp-choice--tall">
                        <input type="radio" name="proof" value="auto"<?= $val('proof') === 'auto' || $val('proof') === '' ? ' checked' : '' ?>>
                        <span class="sp-choice__main"><?= $t('Automatic') ?> <span class="sp-tag"><?= $t('Recommended') ?></span>
                            <span class="sp-choice__text"><?= $t('We place the proof for you. Works when the domain\'s website or DNS is on this server.') ?></span></span>
                    </label>
                </li>
                <li>
                    <label class="sp-choice sp-choice--tall">
                        <input type="radio" name="proof" value="http"<?= $val('proof') === 'http' ? ' checked' : '' ?>>
                        <span class="sp-choice__main"><?= $t('File on the website') ?>
                            <span class="sp-choice__text"><?= $t('A small text file is placed on your website.') ?></span></span>
                    </label>
                </li>
                <li>
                    <label class="sp-choice sp-choice--tall">
                        <input type="radio" name="proof" value="dns"<?= $val('proof') === 'dns' ? ' checked' : '' ?>>
                        <span class="sp-choice__main"><?= $t('DNS record') ?>
                            <span class="sp-choice__text"><?= $t('A record is added to your domain\'s DNS. If your DNS is hosted elsewhere, you add it yourself.') ?></span></span>
                    </label>
                </li>
            </ul>
        </div>
    </div>

    <details class="sp-card sp-more"<?= ($more !== [] || $val('wildcard') === '1' || isset($errors['more']) || $tooMany || isset($errors['key_type']) || ($val('key_type') !== '' && $val('key_type') !== 'rsa-2048')) ? ' open' : '' ?>>
        <summary class="sp-card__head"><h2 class="sp-subtitle"><?= $t('More options') ?></h2><span class="sp-muted sp-small"><?= $wildRule !== '' ? ($offerMore || $offerWild ? $t('Extra names, key type') : $t('Key type')) : ($offerMore || $offerWild ? $t('Wildcard, extra names, key type') : $t('Wildcard, key type')) ?></span></summary>
        <div class="sp-card__body sp-stack">
<?php if ($wildRule === ''): ?>
            <div>
                <label class="sp-check">
                    <input type="checkbox" name="wildcard" value="1"<?= $val('wildcard') === '1' ? ' checked' : '' ?>>
                    <span><?= $th('My certificate is a {wildcard}: protect every subdomain of the chosen domain (*.domain)', ['wildcard' => '<strong>' . $t('wildcard') . '</strong>']) ?></span>
                </label>
                <p class="sp-help"><?= $t('Only for wildcard products. A wildcard is always proven with a DNS record.') ?></p>
            </div>
<?php endif; ?>
<?php if ($showPlain): ?>
            <div>
                <p class="sp-label"><?= $extras !== null && $extras > 0 ? $t('Extra names (up to {n})', ['n' => $extras]) : $t('Extra names') ?></p>
                <p class="sp-help sp-help--top"><?= $extras !== null && $extras > 0 ? $t('Your certificate includes {extra} besides the domain above.', ['extra' => $extraCount($extras)]) : $t('Only if your certificate covers more than one name.') ?></p>
                <?= $problem('more') ?>
                <ul class="sp-choices sp-choices--scroll">
<?php foreach ($domains as $domain): ?>
                    <li>
                        <label class="sp-choice">
                            <input type="checkbox" name="more[]" value="<?= $e($domain['name']) ?>"<?= in_array($domain['name'], $more, true) ? ' checked' : '' ?>>
                            <span class="sp-choice__main"><?= $e($domain['name']) ?></span>
                        </label>
                    </li>
<?php endforeach; ?>
<?php foreach ($extraNames as $extraName): ?>
                    <li>
                        <label class="sp-choice">
                            <input type="checkbox" name="more[]" value="<?= $e($extraName) ?>"<?= in_array($extraName, $more, true) ? ' checked' : '' ?>>
                            <span class="sp-choice__main"><?= $e($extraName) ?></span>
                        </label>
                    </li>
<?php endforeach; ?>
                </ul>
            </div>
<?php endif; ?>
<?php if ($offerWild): ?>
            <div>
                <p class="sp-label"><?= $t('Extra wildcard names (up to {n})', ['n' => $wildExtras]) ?></p>
                <p class="sp-help sp-help--top"><?= $wildExtras === 1 ? $t('Your order also includes 1 extra wildcard name. It protects every subdomain of the domain and is always proven with a DNS record.') : $t('Your order also includes {n} extra wildcard names. Each one protects every subdomain of its domain and is always proven with a DNS record.', ['n' => $wildExtras]) ?></p>
<?php if (!$showPlain): ?>
                <?= $problem('more') ?>
<?php endif; ?>
                <ul class="sp-choices sp-choices--scroll">
<?php foreach ($domains as $domain): ?>
<?php $wildName = '*.' . $domain['name']; ?>
                    <li>
                        <label class="sp-choice">
                            <input type="checkbox" name="more[]" value="<?= $e($wildName) ?>"<?= in_array($wildName, $more, true) ? ' checked' : '' ?>>
                            <span class="sp-choice__main"><?= $e($wildName) ?></span>
                        </label>
                    </li>
<?php endforeach; ?>
                </ul>
            </div>
<?php endif; ?>
            <div>
                <label class="sp-label" for="sp-key"><?= $t('Key type') ?></label>
                <select class="sp-input sp-input--select<?= $bad('key_type') ?>" id="sp-key" name="key_type">
<?php foreach ($keyTypes as $type): ?>
                    <option value="<?= $e($type) ?>"<?= ($val('key_type') ?: 'rsa-2048') === $type ? ' selected' : '' ?>><?= $e($keyNames[$type] ?? $type) ?></option>
<?php endforeach; ?>
                </select>
                <?= $problem('key_type') ?>
                <p class="sp-help"><?= $t('A new private key is created for this certificate and kept in {panel}.', ['panel' => \SslPlugin\Panel\PanelName::get()]) ?></p>
            </div>
        </div>
    </details>

<?php if (($warnings ?? []) !== []): ?>
    <label class="sp-check">
        <input type="checkbox" name="anyway" value="1">
        <span><?= $t('Place the order anyway: I know about the points above') ?></span>
    </label>
<?php endif; ?>
    <div class="sp-form__actions">
        <button class="sp-btn sp-btn--primary" type="submit"><?= $t('Issue certificate') ?></button>
        <a class="sp-btn" href="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>"><?= $t('Back') ?></a>
    </div>
</form>
<?php endif; ?>
