<?php
/**
 * The account owner's own ACME subscription: connect it, see what it did per website, turn websites on or off.
 * @var callable $e
 * @var callable $t
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var bool $connected
 * @var string $server   the ACME server of the saved subscription
 * @var string $kidEnd   last characters of the EAB key ID (never the HMAC key)
 * @var array{directory:string,kid:string} $values
 * @var array<string,string> $errors
 * @var string $terms    terms the certificate authority wants accepted before the account is made ('' = none asked)
 * @var array<int,array<string,mixed>> $websites
 * @var array{title:string,text:string,tone:string}|null $flash
 */
$field = static function (string $name) use ($errors, $e): string {
    return isset($errors[$name]) ? ' sp-input--bad" aria-describedby="sp-err-' . $e($name) : '';
};
?>
<a class="sp-back" href="<?= $e($self) ?>">&larr; <?= $t('Certificates') ?></a>
<div class="sp-head">
    <div>
        <h1 class="sp-title"><?= $t('ACME subscription') ?></h1>
        <p class="sp-lead"><?= $t('Bought a certificate subscription that works with ACME? Connect it here and your websites get their certificates from it, renewed automatically.') ?></p>
    </div>
</div>

<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>

<?php if ($connected): ?>
<div class="sp-card">
    <div class="sp-card__body sp-stack">
        <p><?= $t('Connected to {server} (EAB key ID ending {end}).', ['server' => $server, 'end' => $kidEnd]) ?></p>
        <div class="sp-log"><table>
            <thead>
                <tr><th><?= $t('Website') ?></th><th><?= $t('Certificate') ?></th><th></th></tr>
            </thead>
            <tbody>
<?php foreach ($websites as $site): ?>
                <tr>
                    <td><strong><?= $e($site['website']) ?></strong>
<?php if ($site['left_out'] !== []): ?>
                        <p class="sp-help"><?php foreach ($site['left_out'] as $name => $why): ?><?= $e($name) ?>: <?= $why === 'refused' ? $t('not on the subscription') : $t('proof failed, tried again tomorrow') ?><br><?php endforeach; ?></p>
<?php endif; ?>
                    </td>
                    <td>
<?php if ($site['taken']): ?>
                        <?= $t('Has a certificate order of its own') ?>
<?php elseif (!$site['on']): ?>
                        <?= $t('Left out') ?>
<?php elseif ($site['not_after'] > 0): ?>
                        <?= $t('Valid until {date}', ['date' => \SslPlugin\View\View::date($site['not_after'])]) ?>
                        <p class="sp-help"><?= $e(implode(', ', $site['issued_names'])) ?></p>
<?php elseif ($site['problem'] !== ''): ?>
                        <span class="sp-error"><?= $e($site['problem']) ?></span>
<?php else: ?>
                        <?= $t('Requested in the next few minutes') ?>
<?php endif; ?>
                    </td>
                    <td>
<?php if (!$site['taken']): ?>
                        <form method="post" action="<?= $e($self . '?page=acme') ?>">
                            <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('acme')) ?>">
                            <input type="hidden" name="do" value="site">
                            <input type="hidden" name="website" value="<?= $e($site['website']) ?>">
                            <input type="hidden" name="on" value="<?= $site['on'] ? '0' : '1' ?>">
                            <button class="sp-btn" type="submit"><?= $site['on'] ? $t('Leave out') : $t('Include') ?></button>
                        </form>
<?php endif; ?>
                    </td>
                </tr>
<?php endforeach; ?>
            </tbody>
        </table></div>
        <p class="sp-help"><?= $t('Each website gets one certificate for its domain and www. Names that are not on the subscription are left out; add them to the subscription with your certificate seller and they are included within the hour.') ?></p>
    </div>
</div>
<form method="post" action="<?= $e($self . '?page=acme') ?>">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('acme')) ?>">
    <input type="hidden" name="do" value="remove">
    <button class="sp-btn" type="submit"><?= $t('Remove the subscription') ?></button>
</form>
<?php endif; ?>

<form method="post" action="<?= $e($self . '?page=acme') ?>" class="sp-stack sp-narrow" autocomplete="off">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('acme')) ?>">
    <input type="hidden" name="do" value="connect">
    <div class="sp-card">
        <div class="sp-card__body sp-stack">
            <h2 class="sp-subtitle"><?= $connected ? $t('Change the subscription') : $t('Connect a subscription') ?></h2>
            <p class="sp-help"><?= $t('Your certificate seller shows these three values on the subscription\'s page.') ?></p>
            <div>
                <label class="sp-label" for="sp-directory"><?= $t('ACME server address') ?></label>
                <input class="sp-input<?= $field('directory') ?>" id="sp-directory" name="directory" type="url" maxlength="300" value="<?= $e($values['directory']) ?>" placeholder="https://">
<?php if (isset($errors['directory'])): ?>
                <p class="sp-error" id="sp-err-directory" role="alert"><?= $e($errors['directory']) ?></p>
<?php endif; ?>
            </div>
            <div>
                <label class="sp-label" for="sp-kid"><?= $t('EAB key ID') ?></label>
                <input class="sp-input<?= $field('kid') ?>" id="sp-kid" name="kid" type="text" maxlength="200" value="<?= $e($values['kid']) ?>" spellcheck="false">
<?php if (isset($errors['kid'])): ?>
                <p class="sp-error" id="sp-err-kid" role="alert"><?= $e($errors['kid']) ?></p>
<?php endif; ?>
            </div>
            <div>
                <label class="sp-label" for="sp-hmac"><?= $t('EAB HMAC key') ?></label>
                <input class="sp-input<?= $field('hmac') ?>" id="sp-hmac" name="hmac" type="password" maxlength="400" value="" autocomplete="new-password" spellcheck="false">
<?php if (isset($errors['hmac'])): ?>
                <p class="sp-error" id="sp-err-hmac" role="alert"><?= $e($errors['hmac']) ?></p>
<?php endif; ?>
<?php if ($connected): ?>
                <p class="sp-help"><?= $t('Leave it empty to keep the saved key.') ?></p>
<?php endif; ?>
            </div>
<?php if ($terms !== ''): ?>
            <input type="hidden" name="terms" value="<?= $e($terms) ?>">
            <label class="sp-check">
                <input type="checkbox" name="accept" value="1">
                <span><?= $t('I accept the certificate authority\'s terms:') ?> <a href="<?= $e($terms) ?>" target="_blank" rel="noopener noreferrer"><?= $e($terms) ?></a></span>
            </label>
<?php if (isset($errors['accept'])): ?>
            <p class="sp-error" role="alert"><?= $e($errors['accept']) ?></p>
<?php else: ?>
            <p class="sp-help"><?= $t('The certificate authority asks you to accept its terms before the subscription can be used. Enter the HMAC key again and save.') ?></p>
<?php endif; ?>
<?php endif; ?>
        </div>
    </div>
    <div class="sp-form__actions">
        <button class="sp-btn sp-btn--primary" type="submit"><?= $t('Save and connect') ?></button>
        <a class="sp-btn" href="<?= $e($self) ?>"><?= $t('Back') ?></a>
    </div>
</form>
