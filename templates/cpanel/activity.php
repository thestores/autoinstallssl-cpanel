<?php
/**
 * What was done for the account's certificates, newest first.
 * @var callable $e
 * @var string $self
 * @var array<int,array{t:int,first:int,times:int,level:string,result:string,tone:string,what:string,id:string,name:string,text:string,trace:string}> $rows
 * @var bool $problems  only refusals and problems
 * @var string $id  one certificate ('' = all)
 * @var string $certName
 */
$base = ['page' => 'activity'] + ($id !== '' ? ['id' => $id] : []);
$when = static fn (int $time): string => \SslPlugin\View\View::stamp($time);
?>
<a class="sp-back" href="<?= $e($id !== '' ? $self . '?page=view&id=' . rawurlencode($id) : $self) ?>">&larr; <?= $id !== '' ? $t('Back to the certificate') : $t('Certificates') ?></a>
<div class="sp-head">
    <div>
        <h1 class="sp-title"><?= $id === '' ? $t('Activity') : $t('Activity: {name}', ['name' => $certName !== '' ? $certName : $tr('new certificate')]) ?></h1>
        <p class="sp-lead"><?= $t('What was done for your certificates, newest first. If something went wrong, the code in the last column helps support find it.') ?></p>
    </div>
</div>

<div class="sp-row sp-log-filter" role="group" aria-label="<?= $t('Show') ?>">
    <a class="sp-btn<?= !$problems ? ' sp-btn--primary' : '' ?>" href="<?= $e($self . '?' . http_build_query($base)) ?>"<?= !$problems ? ' aria-current="page"' : '' ?>><?= $t('Everything') ?></a>
    <a class="sp-btn<?= $problems ? ' sp-btn--primary' : '' ?>" href="<?= $e($self . '?' . http_build_query($base + ['problems' => '1'])) ?>"<?= $problems ? ' aria-current="page"' : '' ?>><?= $t('Only problems') ?></a>
<?php if ($id !== ''): ?>
    <a class="sp-btn" href="<?= $e($self . '?page=activity') ?>"><?= $t('All certificates') ?></a>
<?php endif; ?>
</div>

<?php if ($rows === []): ?>
<div class="sp-card">
    <div class="sp-empty">
        <h2 class="sp-subtitle"><?= $problems ? $t('No problems') : $t('Nothing yet') ?></h2>
        <p class="sp-lead"><?= $problems ? $t('Nothing was refused and nothing went wrong.') : $t('Steps appear here as soon as a certificate is added or checked.') ?></p>
    </div>
</div>
<?php else: ?>
<div class="sp-card sp-log">
    <table>
        <thead>
            <tr><th><?= $t('When') ?></th><th><?= $t('Result') ?></th><th><?= $t('What') ?></th><?= $id === '' ? '<th>' . $t('Certificate') . '</th>' : '' ?><th><?= $t('Code') ?></th></tr>
        </thead>
        <tbody>
<?php foreach ($rows as $row): ?>
            <tr>
                <td class="sp-log__time"><?= $e($when($row['t'])) ?></td>
                <td><span class="sp-badge sp-badge--<?= $e($row['tone']) ?>"><?= $e($row['result']) ?></span></td>
                <td>
                    <?= $e($row['what']) ?>
<?php if ($row['times'] > 1): ?>
                    <div class="sp-log__times"><?= $t('{n} times since {time}', ['n' => (int)$row['times'], 'time' => $when($row['first'])]) ?></div>
<?php endif; ?>
<?php if ($row['text'] !== ''): ?>
                    <div class="sp-log__text"><?= $e($row['text']) ?></div>
<?php endif; ?>
                </td>
<?php if ($id === ''): ?>
                <td><?php if ($row['id'] !== ''): ?><a href="<?= $e($self . '?page=view&id=' . rawurlencode($row['id'])) ?>"><?= ($row['name'] !== '' ? $e($row['name']) : $t('New certificate')) ?></a><?php endif; ?></td>
<?php endif; ?>
                <td class="sp-log__trace"><?= $row['level'] !== 'info' ? $e($row['trace']) : '' ?></td>
            </tr>
<?php endforeach; ?>
        </tbody>
    </table>
</div>
<?php endif; ?>
