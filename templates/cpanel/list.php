<?php
/**
 * The account's certificates.
 * @var callable $e
 * @var string $self
 * @var array<int,array{id:string,name:string,more:int,status:\SslPlugin\View\Status,problem:string,expires:string,added:string}> $rows
 * @var array{title:string,text:string,tone:string}|null $flash
 * @var bool $moved  the data was written on another server and is not confirmed for this one yet
 * @var \SslPlugin\Web\FormGuard $guard
 */
$addUrl = $self . '?page=add';
?>
<div class="sp-head">
    <div>
        <h1 class="sp-title"><?= $t('Certificates') ?></h1>
        <p class="sp-lead"><?= $t('Certificates keep your websites secure (https). We renew and replace them for you.') ?></p>
    </div>
    <div class="sp-row">
        <a class="sp-btn" href="<?= $e($self . '?page=activity') ?>"><?= $t('Activity') ?></a>
        <a class="sp-btn" href="<?= $e($self . '?page=alerts') ?>"><?= $t('E-mail alerts') ?></a>
<?php if (!empty($acmeOffered)): ?>
        <a class="sp-btn" href="<?= $e($self . '?page=acme') ?>"><?= $t('ACME subscription') ?></a>
<?php endif; ?>
<?php if ($rows !== []): ?>
        <a class="sp-btn sp-btn--primary" href="<?= $e($addUrl) ?>"><?= $t('+ Add certificate') ?></a>
<?php endif; ?>
    </div>
</div>

<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>

<?php if (($attention ?? []) !== []): ?>
<div class="sp-notice sp-notice--warning" role="alert">
    <p class="sp-notice__title"><?= $t('Needs your attention') ?></p>
    <ul class="sp-bullets">
<?php foreach ($attention as $item): ?>
        <li><a href="<?= $e($self . '?page=view&id=' . rawurlencode($item['id'])) ?>"><?= $e($item['title']) ?></a><?php if ($item['text'] !== ''): ?><br><span class="sp-small"><?= $e($item['text']) ?></span><?php endif; ?></li>
<?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>

<?php if ($moved): ?>
<?= $this->part('notice', [
    'tone'  => 'warning',
    'title' => $tr('This account was moved from another server'),
    'text'  => $tr('Your certificates are listed, but nothing is checked, replaced or installed until you confirm that this server should look after them. If the old server is still running with this account, leave it to the old one: two servers replacing the same certificate cancel each other out.'),
]) ?>
<form method="post" action="<?= $e($self) ?>" class="sp-form__actions">
    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('claim')) ?>">
    <input type="hidden" name="do" value="claim">
    <button class="sp-btn sp-btn--primary" type="submit"><?= $t('Manage them on this server') ?></button>
</form>
<?php endif; ?>

<?php if ($rows === []): ?>
<div class="sp-card">
    <div class="sp-empty">
        <h2 class="sp-subtitle"><?= $t('Secure your first website') ?></h2>
        <p class="sp-lead"><?= $t('You have no certificates yet. Adding one takes about a minute.') ?></p>
        <ol class="sp-steps">
            <li>
                <span class="sp-steps__n" aria-hidden="true">1</span>
                <div>
                    <p class="sp-steps__t"><?= $t('Paste your token') ?></p>
                    <p class="sp-steps__d"><?= $t('The code you received from your hosting provider after purchase.') ?></p>
                </div>
            </li>
            <li>
                <span class="sp-steps__n" aria-hidden="true">2</span>
                <div>
                    <p class="sp-steps__t"><?= $t('Choose the domain') ?></p>
                    <p class="sp-steps__d"><?= $t('Pick which of your websites the certificate should protect.') ?></p>
                </div>
            </li>
            <li>
                <span class="sp-steps__n" aria-hidden="true">3</span>
                <div>
                    <p class="sp-steps__t"><?= $t('Done') ?></p>
                    <p class="sp-steps__d"><?= $t('We set everything up and keep it renewed. No technical steps for you.') ?></p>
                </div>
            </li>
        </ol>
        <a class="sp-btn sp-btn--primary" href="<?= $e($addUrl) ?>"><?= $t('+ Add certificate') ?></a>
    </div>
</div>
<?php else: ?>
<div class="sp-card">
    <div class="sp-list__head" aria-hidden="true">
        <span><?= $t('Domain') ?></span>
        <span><?= $t('Status') ?></span>
        <span><?= $t('Certificate expires') ?></span>
        <span><?= $t('Added') ?></span>
    </div>
    <ul>
<?php foreach ($rows as $row): ?>
        <li class="sp-list__row">
            <div class="sp-list__cell">
                <a class="sp-list__name" href="<?= $e($self . '?page=view&id=' . rawurlencode($row['id'])) ?>"><?= ($row['name'] !== '' ? $e($row['name']) : $t('New certificate')) ?></a>
<?php if ($row['more'] > 0): ?>
                <div class="sp-list__sub"><span><?= $row['more'] === 1 ? $t('+1 more name') : $t('+{n} more names', ['n' => (int)$row['more']]) ?></span></div>
<?php elseif ($row['name'] === ''): ?>
                <div class="sp-list__sub"><span><?= $t('No website chosen yet') ?></span></div>
<?php endif; ?>
            </div>
            <div class="sp-list__cell"><?= $this->part('badge', ['status' => $row['status']]) ?></div>
            <div class="sp-list__cell"><span class="sp-list__label"><?= $t('Expires') ?> </span><?= $row['expires'] !== '' ? $e($row['expires']) : '<span class="sp-muted">' . $t('Not issued yet') . '</span>' ?><?php if (($row['ends'] ?? '') !== ''): ?><div class="sp-list__sub"><span><?= $e($row['ends']) ?></span></div><?php endif; ?></div>
            <div class="sp-list__cell"><span class="sp-list__label"><?= $t('Added') ?> </span><?= $e($row['added']) ?></div>
<?php if ($row['problem'] !== ''): ?>
            <p class="sp-list__problem"><?= $e($row['problem']) ?></p>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
</div>
<?php endif; ?>
