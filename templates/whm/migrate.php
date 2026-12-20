<?php
/**
 * WHM: orders of the earlier version, AutoInstall SSL 3.x,, and moving them over.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var array{title:string,text:string,tone:string}|null $flash
 * @var array<int,array{account:string,domain:string,order:string,state:string,text:string}> $rows
 * @var array{movable:int,moved:int,other:int} $counts
 * @var bool $running  a look or a move is going on
 * @var string $action  look|run: what was done last
 * @var int $finishedAt
 * @var int $cleanedAt  when the files 3.x left behind were deleted (0: not yet)
 * @var bool $canTake  3.x has credentials for a mode that has none here
 * @var bool $missing  no reseller API credentials saved here at all
 */
$button = function (string $do, string $label, string $class = '') use ($e, $guard, $self): string {
    return '<form method="post" action="' . $e($self . '?page=migrate') . '">'
        . '<input type="hidden" name="' . $e($guard::FIELD) . '" value="' . $e($guard->token('migrate:' . $do)) . '">'
        . '<input type="hidden" name="do" value="' . $e($do) . '">'
        . '<button class="sp-btn' . ($class !== '' ? ' ' . $class : '') . '" type="submit">' . $e($label) . '</button></form>';
};
$tone  = ['movable' => 'info', 'moved' => 'success', 'replaced' => 'neutral', 'ended' => 'neutral', 'gone' => 'neutral', 'no_token' => 'warning', 'not_used' => 'warning', 'failed' => 'danger'];
$label = ['movable' => 'Ready', 'moved' => 'Moved', 'replaced' => 'Replaced', 'ended' => 'Ended', 'gone' => 'Skipped', 'no_token' => 'Needs token', 'not_used' => 'Not moved', 'failed' => 'Problem'];
?>
<a class="sp-back" href="<?= $e($self) ?>">&larr; Overview</a>
<div class="sp-head">
    <div>
        <h1 class="sp-title">Move from AutoInstall SSL 3.x</h1>
        <p class="sp-lead">This version took the place of AutoInstall SSL 3.x on this server. The orders 3.x looked after move over with the token it saved: the customer is not asked for anything, nothing is reissued and every website keeps its certificate. The move starts by itself when this version is installed and runs again every day for orders that could not move; until an order is moved, nothing renews or replaces its certificate.</p>
    </div>
</div>

<?php if ($flash !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>
<?php if ($running): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => $action === 'run' ? 'The move is running' : 'The accounts are being looked at', 'text' => 'Reload this page in a minute.']) ?>
<?php endif; ?>
<?php if ($missing): ?>
<?= $this->part('notice', ['tone' => 'warning', 'title' => 'No reseller API credentials are saved yet', 'text' => 'Orders with 54-character tokens can only be read with them. ' . ($canTake ? 'Take them over from version 3.x below, or enter them in Settings.' : 'Enter them in Settings first.')]) ?>
<?php endif; ?>

<div class="sp-card">
    <div class="sp-card__head"><h2 class="sp-subtitle">Orders</h2></div>
    <div class="sp-card__body sp-stack">
        <p class="sp-help sp-help--top">Looking changes nothing: it shows the orders of every account and whether each can move now. Moving takes a few seconds per order.</p>
<?php if (!$running): ?>
        <div class="sp-row">
            <?= $button('look', 'Look for orders') ?>
<?php if ($counts['movable'] > 0 || $rows === []): ?>
            <?= $button('run', $counts['movable'] > 0 ? 'Move ' . $counts['movable'] . ' order' . ($counts['movable'] === 1 ? '' : 's') : 'Move all orders', 'sp-btn--primary') ?>
<?php endif; ?>
        </div>
<?php endif; ?>
<?php if ($finishedAt > 0): ?>
        <p class="sp-help"><?= $action === 'run' ? 'Last move' : 'Last look' ?>: <?= $e(gmdate('j M Y, H:i', $finishedAt)) ?> UTC &middot; <?= (int)$counts['moved'] ?> moved, <?= (int)$counts['movable'] ?> ready, <?= (int)$counts['other'] ?> other.</p>
<?php endif; ?>
<?php if (($cleanedAt ?? 0) > 0): ?>
        <p class="sp-help">The files AutoInstall SSL 3.x left behind were deleted on <?= $e(gmdate('j M Y', $cleanedAt)) ?>: every order was moved or done with.</p>
<?php else: ?>
        <p class="sp-help">Once every order is moved or done with (not before 7 days, and at the latest 90 days after the first automatic move), the daily task deletes the files 3.x left behind (each account's 3.x list, its saved settings and key file).</p>
<?php endif; ?>
    </div>
</div>

<?php if ($canTake): ?>
<div class="sp-card">
    <div class="sp-card__head"><h2 class="sp-subtitle">Reseller API credentials</h2></div>
    <div class="sp-card__body sp-stack">
        <p class="sp-help sp-help--top">Version 3.x had reseller API credentials saved for a mode that has none here. Taking them over copies them into this version's root-only file; credentials saved here are never replaced.</p>
        <div class="sp-row"><?= $button('credentials', 'Take over the credentials') ?></div>
    </div>
</div>
<?php endif; ?>

<?php if ($rows !== []): ?>
<div class="sp-card sp-list--whm">
    <div class="sp-list__head" aria-hidden="true">
        <span>Account</span>
        <span>Domain</span>
        <span>Order</span>
        <span>Status</span>
        <span></span>
    </div>
    <ul>
<?php foreach ($rows as $row): ?>
        <li class="sp-list__row">
            <div class="sp-list__cell"><span class="sp-list__label">Account </span><strong><?= $e($row['account']) ?></strong></div>
            <div class="sp-list__cell"><?= $row['domain'] !== '' ? $e($row['domain']) : '<span class="sp-muted">&ndash;</span>' ?></div>
            <div class="sp-list__cell"><span class="sp-list__label">Order </span><?= $row['order'] !== '' ? $e($row['order']) : '<span class="sp-muted">&ndash;</span>' ?></div>
            <div class="sp-list__cell"><span class="sp-badge sp-badge--<?= $e($tone[$row['state']] ?? 'neutral') ?>"><?= $e($label[$row['state']] ?? 'Problem') ?></span></div>
            <div class="sp-list__cell"></div>
<?php if (!in_array($row['state'], ['moved', 'movable'], true) && $row['text'] !== ''): ?>
            <p class="sp-list__problem"><?= $e($row['text']) ?></p>
<?php endif; ?>
        </li>
<?php endforeach; ?>
    </ul>
</div>
<?php elseif ($finishedAt > 0): ?>
<div class="sp-card">
    <div class="sp-empty">
        <h2 class="sp-subtitle">No orders of version 3.x found</h2>
        <p class="sp-lead">No account on this server has an order list of AutoInstall SSL 3.x.</p>
    </div>
</div>
<?php endif; ?>

