<?php
/**
 * Replace a certificate now: says what will happen and asks for a clear yes.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var string $id
 * @var string $title
 * @var string[] $names
 * @var array<string,mixed>|null $installed
 * @var string $renewsFrom  date the plugin would replace it on its own, '' when unknown
 * @var bool $takeover  the order's certificate was replaced somewhere else and this server takes it back
 * @var array{title:string,text:string,code:string}|null $error
 * @var bool $offerNames  the extra names can be changed (the order's limits are known)
 * @var string $main  the main name, never changed by a replacement
 * @var array<string,int>|null $san  extra names the order includes {single, wildcard}
 * @var string[] $current  extra names on the certificate now
 * @var string[] $more  extra names ticked on the form
 * @var string[] $choices  names that can be ticked
 * @var array<string,string> $errors
 * @var array<int,array{name:string,text:string}> $warnings  found before sending: the customer confirms or changes the form
 * @var array<int,array{name:string,text:string}> $notes
 */
use SslPlugin\View\View;

$back = $self . '?page=view&id=' . rawurlencode($id);
?>
<a class="sp-back" href="<?= $e($back) ?>">&larr; <?= $t('Back') ?></a>
<div class="sp-head">
    <div>
        <h1 class="sp-title"><?= ($takeover ?? false) ? $t('Take over this certificate') : $t('Replace this certificate now') ?></h1>
        <p class="sp-lead"><?= $e($title) ?></p>
    </div>
</div>

<?php if ($error !== null): ?>
<?= $this->part('notice', ['tone' => 'danger'] + $error) ?>
<?php endif; ?>
<?php
$offerNames = $offerNames ?? false;
$more       = $more ?? [];
$current    = $current ?? [];
$errors     = $errors ?? [];
$warnings   = $warnings ?? [];
$single     = (int)(($san ?? [])['single'] ?? 0);
$wild       = (int)(($san ?? [])['wildcard'] ?? 0);
?>
<?php if ($warnings !== []): ?>
<div class="sp-notice sp-notice--warning" role="alert">
    <div>
        <p class="sp-notice__title"><?= $t('Nothing was sent yet: please check first') ?></p>
        <p class="sp-notice__text"><?= $t('We looked at the new names the way the certificate authority will. The new certificate would probably get stuck:') ?></p>
        <ul class="sp-bullets">
<?php foreach ($warnings as $w): ?>
            <li><?= $e($w['text']) ?></li>
<?php endforeach; ?>
<?php foreach (($notes ?? []) as $n): ?>
            <li class="sp-muted"><?= $e($n['text']) ?></li>
<?php endforeach; ?>
        </ul>
        <p class="sp-notice__text"><?= $t('Fix it and send the form again, untick the name, or tick "Request it anyway" below.') ?></p>
    </div>
</div>
<?php endif; ?>

<form method="post" action="<?= $e($self . '?page=reissue&id=' . rawurlencode($id)) ?>" class="sp-stack sp-narrow">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('reissue:' . $id)) ?>">

<?php if ($takeover ?? false): ?>
    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('This server takes the certificate back') ?></h2></div>
        <div class="sp-card__body sp-stack">
            <p><?= $t('A new certificate is requested with a private key of this server, and from then on this server replaces it before it expires. Do this only if the other system should stop: the certificate it holds may be cancelled once the new one is issued.') ?></p>
            <dl class="sp-facts">
                <dt><?= $t('Covers') ?></dt>
                <dd><?= $e(implode(', ', $names)) ?></dd>
            </dl>
        </div>
    </div>
<?php else: ?>
    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('You usually do not need this') ?></h2></div>
        <div class="sp-card__body sp-stack">
            <p><?= $renewsFrom !== '' ? $th('This certificate is replaced automatically before it expires, from {date}.', ['date' => '<strong>' . $e($renewsFrom) . '</strong>']) : $t('This certificate is replaced automatically before it expires.') ?> <?= $t('Replace it by hand only when you need a new one right away, for example because its private key may have been seen by someone else.') ?></p>
            <dl class="sp-facts">
                <dt><?= $t('Covers') ?></dt>
                <dd><?= $e(implode(', ', $names)) ?></dd>
                <dt><?= $t('Current certificate expires') ?></dt>
                <dd><?= $e(View::date($installed['not_after'] ?? null)) ?></dd>
            </dl>
        </div>
    </div>
<?php endif; ?>

<?php $kept = !empty($namesKept); ?>
<?php if ($kept && !$offerNames): ?>
    <p class="sp-help"><?= $t('The new certificate covers the same names as now. Names on this certificate cannot be removed or swapped; to add a name, add more names to the order first.') ?></p>
<?php endif; ?>
<?php if ($offerNames): ?>
    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('Names on the new certificate') ?></h2></div>
        <div class="sp-card__body sp-stack">
            <input type="hidden" name="names_shown" value="1">
<?php if ($kept): ?>
            <p><?= ($single === 1 ? $th('{main} stays the main name, and the names on the certificate now stay on it. Your order includes 1 extra name: you can add names up to that number.', ['main' => '<strong>' . $e($main) . '</strong>']) : $th('{main} stays the main name, and the names on the certificate now stay on it. Your order includes {n} extra names: you can add names up to that number.', ['main' => '<strong>' . $e($main) . '</strong>', 'n' => $single])) ?></p>
<?php else: ?>
            <p><?= $th('{main} stays the main name.', ['main' => '<strong>' . $e($main) . '</strong>']) ?> <?= $single > 0 ? ($single === 1 ? $t('Your order includes 1 extra name: add or remove them here.') : $t('Your order includes {n} extra names: add or remove them here.', ['n' => $single])) : $t('Your order includes no extra names: untick the ones you no longer need.') ?></p>
<?php endif; ?>
<?php if ($wild > 0): ?>
            <p class="sp-help"><?= $wild === 1 ? $t('Your order also includes 1 extra wildcard name. It protects every subdomain of the domain and is always proven with a DNS record.') : $t('Your order also includes {n} extra wildcard names. Each one protects every subdomain of its domain and is always proven with a DNS record.', ['n' => $wild]) ?></p>
<?php endif; ?>
<?php if (isset($errors['more'])): ?>
            <p class="sp-error" role="alert"><?= $e($errors['more']) ?></p>
<?php endif; ?>
<?php if ($choices === []): ?>
            <p class="sp-muted"><?= $t('This account has no other domains to add.') ?></p>
<?php else: ?>
            <ul class="sp-choices sp-choices--scroll">
<?php foreach ($choices as $name): ?>
                <li>
                    <label class="sp-choice">
<?php if ($kept && in_array($name, $current, true)): ?>
                        <input type="checkbox" checked disabled>
                        <input type="hidden" name="more[]" value="<?= $e($name) ?>">
<?php else: ?>
                        <input type="checkbox" name="more[]" value="<?= $e($name) ?>"<?= in_array($name, $more, true) ? ' checked' : '' ?>>
<?php endif; ?>
                        <span class="sp-choice__main"><?= $e($name) ?></span>
<?php if (in_array($name, $current, true)): ?>
                        <span class="sp-muted sp-small"><?= $t('on the certificate now') ?></span>
<?php endif; ?>
                    </label>
                </li>
<?php endforeach; ?>
            </ul>
<?php endif; ?>
<?php if ($kept): ?>
            <p class="sp-help"><?= $t('A name you add is proven before the new certificate is issued.') ?></p>
<?php elseif (\SslPlugin\Panel\PanelName::get() === 'cPanel'): ?>
            <p class="sp-help"><?= $t('A name you add is proven before the new certificate is issued. A website whose name you remove gets a free certificate from cPanel (AutoSSL) once the new one is installed, where your account has it; otherwise it keeps the current certificate until that one ends.') ?></p>
<?php else: ?>
            <p class="sp-help"><?= $t('A name you add is proven before the new certificate is issued. A website whose name you remove keeps the current certificate until that one ends.') ?></p>
<?php endif; ?>
        </div>
    </div>
<?php endif; ?>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('What happens') ?></h2></div>
        <div class="sp-card__body sp-stack">
            <ul class="sp-bullets">
                <li><?= $offerNames ? $t('A new private key is created and a new certificate is requested for the names above.') : $t('A new private key is created and a new certificate is requested for the same names.') ?></li>
                <li><?= $t('The certificate authority checks again that the domain is yours. We place the proof for you where we can; this usually takes a few minutes.') ?></li>
                <li><?= $t('Your website keeps using the current certificate until the new one is ready, then it is swapped in automatically.') ?></li>
                <li><?= $t('The certificate authority may cancel the current certificate some time after the new one is issued. If you also use it somewhere else, such as on another server, install the new one there too.') ?></li>
            </ul>
<?php if ($warnings !== []): ?>
            <label class="sp-check">
                <input type="checkbox" name="anyway" value="1">
                <span><?= $t('Request it anyway: I know about the points above') ?></span>
            </label>
<?php endif; ?>
            <label class="sp-check">
                <input type="checkbox" name="confirm" value="1" required>
                <span><?= $t('I understand, and I want a new certificate now') ?></span>
            </label>
        </div>
    </div>

    <div class="sp-form__actions">
        <button class="sp-btn sp-btn--primary" type="submit"><?= ($takeover ?? false) ? $t('Take over here') : $t('Replace certificate') ?></button>
        <a class="sp-btn" href="<?= $e($back) ?>"><?= ($takeover ?? false) ? $t('Not now') : $t('Keep the current one') ?></a>
    </div>
</form>
