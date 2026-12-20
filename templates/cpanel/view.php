<?php
/**
 * One certificate.
 * @var callable $e
 * @var string $self
 * @var \SslPlugin\Web\FormGuard $guard
 * @var string $id
 * @var string $title
 * @var \SslPlugin\View\Status $status
 * @var string $stage
 * @var array<int,array<string,mixed>> $names  name, proven, method, state (placed|manual|email|waiting|''), note, and file{name,content,url} or dns{host,type,value} or email
 * @var bool $checkable  the order waits for validation, so "Check again" makes sense
 * @var bool $installable  issued and not installed yet: show "Install now"
 * @var bool $installing  an install is running right now
 * @var array<string,mixed>|null $installed
 * @var bool $reissuable  an installed, current certificate: offer "Replace now"
 * @var bool $foreign  the order's newest certificate belongs to a private key that is not on this server
 * @var bool $elsewhere  the customer left replacing to another system
 * @var bool $takeover  a new certificate can be requested from here
 * @var string $renewsFrom  date from which it is replaced automatically, '' when not applicable
 * @var string $orderRef
 * @var string $added
 * @var int $checked
 * @var array{text:string,code:string}|null $stale
 * @var bool $removable
 * @var array<string,string>|null $flash
 * @var string|false $busy  the request still running or unconfirmed (enroll, reissue), false when none
 * @var array{level:string,ends:string,days:int,expires:string,url:string,successor:string}|null $renewal  the order ends soon (or has): what to tell
 * @var string|null $retiredBy  not null when a renewed order took over: its record ID ('' when that was removed)
 * @var array{id:string,name:string}|null $renews  the certificate this order renews, while that is still in place
 * @var string $orderEnds  date the order ends, '' when not known
 * @var string $orderTerm  the period the order was bought for ("2 years"), '' when not known
 * @var string $orgCheck  'OV' / 'EV' when the certificate authority also checks the organisation, '' otherwise
 * @var bool   $orgDone   the certificate authority has finished that check (known for some orders only)
 * @var bool $lastOne  the installed certificate runs to the end of the order
 * @var bool $downloadable  installed here: its files can be downloaded
 * @var array<string,bool>|null $redirects  the websites it is installed on, with the panel's HTTPS redirect on/off; null: not offered
 */
use SslPlugin\View\View;

$tones = ['success' => 'success', 'warning' => 'warning', 'danger' => 'danger', 'info' => 'info'];
// while something is under way the page reads itself again now and then (assets/sslplugin.js)
$live  = ($busy ?? false) !== false || ($installing ?? false) || $stage === 'pending';
?>
<?php if ($live): ?>
<div data-sp-live="60" data-sp-url="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>" hidden></div>
<?php endif; ?>
<a class="sp-back" href="<?= $e($self) ?>">&larr; <?= $t('Certificates') ?></a>
<div class="sp-head">
    <div>
        <div class="sp-row">
            <h1 class="sp-title"><?= $e($title) ?></h1>
            <?= $this->part('badge', ['status' => $status]) ?>
        </div>
        <p class="sp-lead"><?= $e($status->text) ?></p>
    </div>
    <a class="sp-btn" href="<?= $e($self . '?page=activity&id=' . rawurlencode($id)) ?>"><?= $t('Activity') ?></a>
</div>

<?php if (($flash ?? null) !== null): ?>
<?= $this->part('notice', $flash) ?>
<?php endif; ?>

<?php if (($retiredBy ?? null) !== null): ?>
<?= $this->part('notice', [
    'tone'   => 'info',
    'title'  => $tr('A newer order has taken over'),
    'text'   => $tr('Your website now uses the certificate of a newer order. This entry does nothing any more and can be removed.'),
    'action' => $retiredBy !== '' ? '<a class="sp-btn" href="' . $e($self . '?page=view&id=' . rawurlencode($retiredBy)) . '">' . $t('Open the current certificate') . '</a>' : '',
]) ?>
<?php elseif (($renewal ?? null) !== null && $renewal['successor'] !== ''): ?>
<?= $this->part('notice', [
    'tone'   => 'info',
    'title'  => $tr('The renewal is on its way'),
    'text'   => $tr('A new order for this website was added. This certificate stays in place until the new one is installed.'),
    'action' => '<a class="sp-btn" href="' . $e($self . '?page=view&id=' . rawurlencode($renewal['successor'])) . '">' . $t('Open the new order') . '</a>',
]) ?>
<?php elseif (($renewal ?? null) !== null): ?>
<?php
$renewTone  = ['notice' => 'info', 'warning' => 'warning', 'urgent' => 'danger', 'ended' => 'danger'][$renewal['level']] ?? 'info';
$renewTitle = match (true) {
    $renewal['level'] === 'ended' => $tr('This order ended on {date}', ['date' => $renewal['ends']]),
    $renewal['days'] === 0        => $tr('This order ends on {date} (today)', ['date' => $renewal['ends']]),
    $renewal['days'] === 1        => $tr('This order ends on {date} (in 1 day)', ['date' => $renewal['ends']]),
    default                       => $tr('This order ends on {date} (in {n} days)', ['date' => $renewal['ends'], 'n' => (int)$renewal['days']]),
};
$renewText  = match (true) {
        $renewal['level'] === 'ended' && $renewal['expires'] !== '' => $tr('The certificate can no longer be replaced and expires on {date}. After that visitors see a security warning.', ['date' => $renewal['expires']]),
        $renewal['level'] === 'ended'                               => $tr('The certificate can no longer be replaced. After that visitors see a security warning.'),
        $renewal['expires'] !== ''                                  => $tr('Until then we replace the certificate for you. After that day it can no longer be replaced, and visitors see a security warning once it expires ({date}).', ['date' => $renewal['expires']]),
        default                                                     => $tr('Until then we replace the certificate for you. After that day it can no longer be replaced, and visitors see a security warning once it expires.'),
    }
    . ' ' . ($renewal['url'] === '' ? $tr('Renew the order with your hosting provider, then add the new token here.') : $tr('Renew the order with your hosting provider using the button below, then add the new token here.'))
    . ' ' . $tr('We set the new certificate up with the same settings; the current one stays in place meanwhile.');
$renewBtns  = ($renewal['url'] !== '' ? '<a class="sp-btn sp-btn--primary" href="' . $e($renewal['url']) . '" target="_blank" rel="noopener noreferrer">' . $t('Renew') . '</a> ' : '')
    . '<a class="sp-btn' . ($renewal['url'] === '' ? ' sp-btn--primary' : '') . '" href="' . $e($self . '?page=renew&id=' . rawurlencode($id)) . '">' . $t('I have a new token') . '</a>';
?>
<?= $this->part('notice', ['tone' => $renewTone, 'title' => $renewTitle, 'text' => $renewText, 'action' => $renewBtns]) ?>
<?php endif; ?>
<?php if (($renews ?? null) !== null): ?>
<?= $this->part('notice', [
    'tone'  => 'info',
    'title' => $renews['name'] !== '' ? $tr('This order renews {name}', ['name' => $renews['name']]) : $tr('This order renews a certificate on your list'),
    'text'  => $tr('The current certificate stays on your website until this one is issued and installed.'),
]) ?>
<?php endif; ?>

<?php if (($busy ?? false) === 'reissue'): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => $tr('The replacement is still being confirmed'), 'text' => $tr('We are waiting to hear whether the request for a new certificate arrived. Your website keeps using the current certificate. This page updates by itself; please do not request another one meanwhile.')]) ?>
<?php elseif ($busy ?? false): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => $tr('Set-up is still being confirmed'), 'text' => $tr('We are waiting to hear whether the order was placed. This page updates by itself; please do not start again meanwhile.')]) ?>
<?php elseif ($stage === 'new'): ?>
<div class="sp-card">
    <div class="sp-card__body sp-row sp-row--between">
        <div>
            <p><strong><?= $t('Next: choose the website this certificate protects.') ?></strong></p>
            <p class="sp-small sp-muted"><?= $t('It takes about a minute. We create the key, place the order and prove ownership for you.') ?></p>
        </div>
        <a class="sp-btn sp-btn--primary" href="<?= $e($self . '?page=configure&id=' . rawurlencode($id)) ?>"><?= $t('Choose what to protect') ?></a>
    </div>
</div>
<?php elseif ($installing ?? false): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => $tr('The certificate is being installed'), 'text' => $tr('This page updates by itself in a minute or two.')]) ?>
<?php elseif ($installable ?? false): ?>
<div class="sp-card">
    <div class="sp-card__body sp-row sp-row--between">
        <div>
            <p><strong><?= $t('The certificate is issued and ready.') ?></strong></p>
            <p class="sp-small sp-muted"><?= $t('Installing puts it on your website. If anything goes wrong, the certificate that is there now is put back.') ?></p>
        </div>
        <form method="post" action="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>">
            <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('install:' . $id)) ?>">
            <input type="hidden" name="do" value="install">
            <button class="sp-btn sp-btn--primary" type="submit"><?= $t('Install now') ?></button>
        </form>
    </div>
</div>
<?php endif; ?>

<?php if (($orgCheck ?? '') !== '' && $stage === 'pending' && ($orgDone ?? false)): ?>
<?= $this->part('notice', ['tone' => 'success', 'title' => $tr('The organisation is confirmed'), 'text' => $tr('The certificate authority has finished checking your organisation. The certificate is issued once every domain name is proven too.')]) ?>
<?php elseif (($orgCheck ?? '') !== '' && $stage === 'pending'): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => $tr('The organisation is being checked'), 'text' => $tr('Besides the domain names, the certificate authority checks your organisation in official registers and may call its phone number or write to the contact. This usually takes one to three days, a few more for EV. Please answer them; nothing else is needed here.')]) ?>
<?php endif; ?>

<?php if (($leftOut ?? null) !== null): ?>
<?= $this->part('notice', [
    'tone'  => 'warning',
    'title' => $tr('Not in this certificate: {names}', ['names' => implode(', ', $leftOut['names'])]),
    'text'  => $leftOut['pointed']
        ? $tr('The certificate authority issued the certificate without it. Visitors who open that address get a browser warning. Use Replace now below to ask for a certificate that has it.')
        : $tr('The certificate authority could not check this address, because it does not point to any server (it has no A, AAAA or CNAME record), so the certificate was issued without it. Visitors who open that address get a browser warning. If you use the address, point it to this server and then use Replace now below to get a certificate that has it.'),
]) ?>
<?php endif; ?>

<?php if ($stale !== null): ?>
<?= $this->part('notice', [
    'tone'  => 'warning',
    'title' => $tr('This page shows what we knew at the last check'),
    'text'  => $stale['text'],
    'code'  => $stale['code'],
]) ?>
<?php endif; ?>

<div class="sp-grid sp-grid--2">
    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('Covered names') ?></h2></div>
        <div class="sp-card__body">
<?php if ($names === []): ?>
            <p class="sp-muted sp-small"><?= $t('No website is chosen yet.') ?></p>
<?php else: ?>
            <ul class="sp-names">
<?php foreach ($names as $name): ?>
                <li>
                    <span class="sp-names__name"><?= $e($name['name']) ?></span>
<?php if ($name['proven'] === true): ?>
                    <span class="sp-badge sp-badge--success"><?= $t('Proven') ?></span>
<?php elseif ($name['state'] === 'placed'): ?>
                    <span class="sp-badge sp-badge--info"><?= $t('Proof in place') ?></span>
<?php elseif ($name['state'] === 'manual'): ?>
                    <span class="sp-badge sp-badge--warning"><?= $t('Needs your action') ?></span>
<?php elseif ($name['state'] === 'email'): ?>
                    <span class="sp-badge sp-badge--warning"><?= $t('Check your e-mail') ?></span>
<?php elseif ($name['proven'] === false && $stage !== 'issued'): ?>
                    <span class="sp-badge sp-badge--info"><?= $t('Waiting for proof') ?></span>
<?php endif; ?>
<?php if ($name['proven'] !== true && $name['state'] === 'placed'): ?>
                    <div class="sp-proof">
                        <p><?= isset($name['dns'])
                            ? $t('We added the validation record to the DNS of this domain. The certificate authority reads it within a few minutes.')
                            : $t('We placed the validation file on this website. The certificate authority reads it within a few minutes.') ?></p>
<?php if ($name['note'] !== ''): ?>
                        <p class="sp-proof__warn"><?= $e($tr($name['note'])) ?></p>
<?php endif; ?>
<?php if (isset($name['file'])): ?>
                        <p class="sp-proof__code"><?= $e($name['file']['url']) ?></p>
<?php endif; ?>
                    </div>
<?php elseif ($name['proven'] !== true && $name['state'] === 'manual'): ?>
                    <div class="sp-proof">
                        <p class="sp-proof__warn"><?= $e($tr($name['note'])) ?></p>
<?php if (isset($name['dns'])): ?>
                        <p><?= $th('Add this record to the DNS of the domain, then press {button}:', ['button' => '<strong>' . $t('Check again') . '</strong>']) ?></p>
                        <dl class="sp-facts sp-proof__facts">
                            <dt><?= $t('Type') ?></dt><dd><?= $e($name['dns']['type']) ?></dd>
                            <dt><?= $t('Name') ?></dt><dd class="sp-proof__code"><?= $e($name['dns']['host']) ?></dd>
                            <dt><?= $t('Value') ?></dt><dd class="sp-proof__code"><?= $e($name['dns']['value']) ?></dd>
                        </dl>
<?php elseif (isset($name['file'])): ?>
                        <p><?= $th('Create this file on the website, then press {button}:', ['button' => '<strong>' . $t('Check again') . '</strong>']) ?></p>
                        <dl class="sp-facts sp-proof__facts">
                            <dt><?= $t('Address') ?></dt><dd class="sp-proof__code"><?= $e($name['file']['url']) ?></dd>
                            <dt><?= $t('Content') ?></dt><dd class="sp-proof__code"><?= nl2br($e($name['file']['content'])) ?></dd>
                        </dl>
<?php endif; ?>
                    </div>
<?php elseif ($name['proven'] !== true && $name['state'] === 'email'): ?>
                    <div class="sp-proof">
<?php if (($name['note'] ?? '') !== ''): ?>
                        <p class="sp-proof__warn"><?= $e($tr($name['note'])) ?></p>
<?php endif; ?>
                        <p><?= ($name['email'] ?? '') !== '' ? $t('An approval e-mail was sent to {address}.', ['address' => $name['email']]) : $t('An approval e-mail was sent.') ?> <?= $t('Open it and follow the link to approve the certificate.') ?></p>
                    </div>
<?php endif; ?>
<?php if (($checkable ?? false) && $name['proven'] !== true): ?>
                    <p class="sp-small"><a href="<?= $e($self . '?page=proof&id=' . rawurlencode($id) . '&name=' . rawurlencode($name['name'])) ?>"><?= $t('Use another way to prove this name') ?></a></p>
<?php endif; ?>
                </li>
<?php endforeach; ?>
            </ul>
<?php endif; ?>
<?php if (($checkable ?? false) && $names !== []): ?>
            <form method="post" action="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>" class="sp-form__actions">
                <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('check:' . $id)) ?>">
                <input type="hidden" name="do" value="check">
                <button class="sp-btn" type="submit"><?= $t('Check again') ?></button>
                <span class="sp-small sp-muted"><?= $t('Asks the certificate authority to look at the proof now.') ?></span>
            </form>
<?php if (in_array('email', array_column($names, 'state'), true)): ?>
            <form method="post" action="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>" class="sp-form__actions">
                <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('resend:' . $id)) ?>">
                <input type="hidden" name="do" value="resend">
                <button class="sp-btn" type="submit"><?= $t('Send the approval e-mail again') ?></button>
            </form>
<?php endif; ?>
<?php endif; ?>
        </div>
    </div>

    <div class="sp-card">
        <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('Details') ?></h2></div>
        <div class="sp-card__body">
            <dl class="sp-facts">
<?php if ($installed !== null): ?>
                <dt><?= $t('Issued') ?></dt>
                <dd><?= $e(View::date($installed['not_before'] ?? null)) ?></dd>
                <dt><?= $t('Expires') ?></dt>
                <dd><?= $e(View::date($installed['not_after'] ?? null)) ?></dd>
<?php if (($renewsFrom ?? '') !== ''): ?>
                <dt><?= $t('Replaced automatically') ?></dt>
                <dd><?= $t('From {date}', ['date' => $renewsFrom]) ?></dd>
<?php elseif (($lastOne ?? false) && ($retiredBy ?? null) === null): ?>
                <dt><?= $t('Replaced automatically') ?></dt>
                <dd><?= $t('No: it is the last one of this order') ?></dd>
<?php endif; ?>
<?php if (is_array($installed['sites'] ?? null) && $installed['sites'] !== [] && ($retiredBy ?? null) === null): ?>
                <dt><?= $t('Installed on') ?></dt>
                <dd><?= $e(implode(', ', array_map('strval', $installed['sites']))) ?></dd>
<?php endif; ?>
<?php endif; ?>
                <dt><?= $t('Added') ?></dt>
                <dd><?= $e($added) ?></dd>
<?php if ($checked > 0): ?>
                <dt><?= $t('Last checked') ?></dt>
                <dd data-sp-volatile><?= $e(View::stamp($checked)) ?></dd>
<?php endif; ?>
<?php if (($orderTerm ?? '') !== ''): ?>
                <dt><?= $t('Order period') ?></dt>
                <dd><?= $e($orderTerm) ?></dd>
<?php endif; ?>
<?php if (($orderEnds ?? '') !== ''): ?>
                <dt><?= $t('Order ends') ?></dt>
                <dd><?= $e($orderEnds) ?></dd>
<?php endif; ?>
<?php if ($orderRef !== ''): ?>
                <dt><?= $t('Order reference') ?></dt>
                <dd><?= $e($orderRef) ?></dd>
<?php endif; ?>
            </dl>
        </div>
    </div>
</div>

<?php
$here   = $self . '?page=view&id=' . rawurlencode($id);
$button = function (string $do, string $label, string $class = '') use ($e, $guard, $id, $here): string {
    return '<form method="post" action="' . $e($here) . '">'
        . '<input type="hidden" name="' . $e($guard::FIELD) . '" value="' . $e($guard->token($do . ':' . $id)) . '">'
        . '<input type="hidden" name="do" value="' . $e($do) . '">'
        . '<button class="sp-btn' . ($class !== '' ? ' ' . $e($class) : '') . '" type="submit">' . $e($label) . '</button></form>';
};
$redirectForm = function (string $site, bool $on) use ($e, $t, $guard, $id, $here): string {
    return '<form method="post" action="' . $e($here) . '">'
        . '<input type="hidden" name="' . $e($guard::FIELD) . '" value="' . $e($guard->token('redirect:' . $id)) . '">'
        . '<input type="hidden" name="do" value="redirect"><input type="hidden" name="site" value="' . $e($site) . '">'
        . '<input type="hidden" name="to" value="' . ($on ? 'on' : 'off') . '">'
        . '<button class="sp-btn' . ($on ? ' sp-btn--primary' : '') . '" type="submit">' . ($on ? $t('Redirect visitors to HTTPS') : $t('Switch the redirect off')) . '</button></form>';
};
?>
<?php if (($redirects ?? null) !== null && $redirects !== []): ?>
<div class="sp-card" id="sp-https" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('HTTPS for visitors') ?></h2></div>
    <div class="sp-card__body sp-stack">
        <p><?= $t('The certificate makes HTTPS possible; the redirect makes visitors use it. It is a setting of the website in {panel} and can also be changed on its Domains page.', ['panel' => \SslPlugin\Panel\PanelName::get()]) ?></p>
<?php foreach ($redirects as $site => $on): ?>
        <div class="sp-row sp-row--between">
            <div>
                <strong><?= $e((string)$site) ?></strong>
                <div class="sp-small sp-muted"><?= $th('Redirect from HTTP to HTTPS: {state}', ['state' => '<strong>' . ($on ? $t('on') : $t('off')) . '</strong>']) ?></div>
            </div>
            <?= $redirectForm((string)$site, !$on) ?>
        </div>
<?php endforeach; ?>
        <p class="sp-small sp-muted"><?= $t('A visitor who opens the http:// address is sent to https://. Validation files stay reachable over http://, so future certificates can still be proven. Switch it on when every page of the website works over HTTPS.') ?></p>
    </div>
</div>
<?php endif; ?>
<?php if (($away ?? []) !== []): ?>
<div class="sp-card" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('Another certificate is in use') ?></h2></div>
    <div class="sp-card__body sp-stack">
        <ul class="sp-bullets">
<?php foreach ($away as $site => $other): ?>
            <li><?= $th('{site} uses another certificate now', ['site' => '<strong>' . $e((string)$site) . '</strong>']) ?><?= (string)($other['issuer'] ?? '') !== '' ? $t(', issued by {issuer}', ['issuer' => (string)$other['issuer']]) : '' ?><?= (int)($other['not_after'] ?? 0) > 0 ? $t(', valid until {date}', ['date' => View::date((int)$other['not_after'])]) : '' ?>.</li>
<?php endforeach; ?>
        </ul>
        <p class="sp-small sp-muted"><?= $t('It was put there in {panel} after this one, so this certificate is not put back by itself. It stays on this list and is kept up to date.', ['panel' => \SslPlugin\Panel\PanelName::get()]) ?></p>
        <div class="sp-row">
            <?= $button('takeback', $tr('Put this certificate back'), 'sp-btn--primary') ?>
        </div>
    </div>
</div>
<?php endif; ?>
<?php foreach (($hints ?? []) as $hint): ?>
<?= $this->part('notice', ['tone' => 'info', 'title' => (string)($hint['title'] ?? ''), 'text' => (string)($hint['text'] ?? '')]) ?>
<?php endforeach; ?>
<?php if (($foreign ?? false) && !($elsewhere ?? false)): ?>
<div class="sp-card" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('This certificate was replaced somewhere else') ?></h2></div>
    <div class="sp-card__body sp-stack">
        <p><?= $t('A newer certificate exists for this order, made with a private key this server does not have, for example in your provider\'s client area or on another server.') ?> <?= $installed !== null ? $t('Nothing was changed on your website: it keeps the certificate it has.') : $t('Nothing was changed on your website.') ?></p>
        <ul class="sp-bullets">
            <li><?= $th('{Take over here} requests a new certificate with a key of this server. The one made elsewhere may stop working some time later.', ['Take over here' => '<strong>' . $t('Take over here') . '</strong>']) ?></li>
            <li><?= $th('{I uploaded the key}: add the private key in {panel} {place}, then let us look again.', ['I uploaded the key' => '<strong>' . $t('I uploaded the key') . '</strong>', 'panel' => $e(\SslPlugin\Panel\PanelName::get()), 'place' => $e(\SslPlugin\Panel\PanelName::keyPlace())]) ?></li>
            <li><?= $th('{Leave it to the other system}: this server stops replacing the certificate and only installs a new version once its key is here.', ['Leave it to the other system' => '<strong>' . $t('Leave it to the other system') . '</strong>']) ?></li>
        </ul>
        <div class="sp-row">
<?php if ($takeover ?? false): ?>
            <a class="sp-btn sp-btn--primary" href="<?= $e($self . '?page=reissue&id=' . rawurlencode($id)) ?>"><?= $t('Take over here') ?>&hellip;</a>
<?php endif; ?>
            <?= $button('install', $tr('I uploaded the key, look again')) ?>
            <?= $button('elsewhere', $tr('Leave it to the other system')) ?>
        </div>
    </div>
</div>
<?php elseif ($elsewhere ?? false): ?>
<div class="sp-card" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('Replaced by another system') ?></h2></div>
    <div class="sp-card__body sp-stack">
        <p class="sp-small sp-muted"><?= $t('This server does not replace this certificate. We look once a day for a new version and install it when its private key is in {panel} ({place}).', ['panel' => \SslPlugin\Panel\PanelName::get(), 'place' => \SslPlugin\Panel\PanelName::keyPlace()]) ?></p>
        <div class="sp-row">
<?php if ($foreign ?? false): ?>
            <?= $button('install', $tr('I uploaded the key, look again')) ?>
<?php endif; ?>
<?php if ($takeover ?? false): ?>
            <a class="sp-btn" href="<?= $e($self . '?page=reissue&id=' . rawurlencode($id)) ?>"><?= $t('Manage it here instead') ?>&hellip;</a>
<?php endif; ?>
        </div>
    </div>
</div>
<?php endif; ?>

<?php if ($downloadable ?? false): ?>
<?php
$get  = $self . '?page=download&id=' . rawurlencode($id);
$file = function (string $format, string $label) use ($e, $guard, $id, $get): string {
    return '<form method="post" action="' . $e($get) . '">'
        . '<input type="hidden" name="' . $e($guard::FIELD) . '" value="' . $e($guard->token('download:' . $id)) . '">'
        . '<input type="hidden" name="format" value="' . $e($format) . '">'
        . '<button class="sp-btn" type="submit">' . $e($label) . '</button></form>';
};
?>
<div class="sp-card" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('Download') ?></h2></div>
    <div class="sp-card__body sp-stack">
        <p class="sp-small sp-muted"><?= $t('For using this certificate somewhere else as well, for example on another server or a load balancer. Your website here needs none of these files.') ?></p>
        <div class="sp-row">
            <?= $file('certificate', $tr('Certificate (.crt)')) ?>
            <?= $file('chain', $tr('Intermediate certificates')) ?>
            <?= $file('fullchain', $tr('Certificate with intermediates')) ?>
        </div>
        <details class="sp-confirm">
            <summary class="sp-btn"><?= $t('With the private key') ?>&hellip;</summary>
            <div class="sp-stack" style="margin-top:12px">
                <p class="sp-small sp-muted"><?= $t('Whoever has the private key can pretend to be your website. Download it only when another system needs it, and keep the file safe.') ?></p>
                <div class="sp-row">
                    <?= $file('key', $tr('Private key (.key)')) ?>
                </div>
                <form method="post" action="<?= $e($get) ?>" class="sp-row" autocomplete="off">
                    <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('download:' . $id)) ?>">
                    <input type="hidden" name="format" value="pfx">
                    <label class="sp-small" for="sp-pfx"><?= $t('PFX file (certificate, intermediates and key in one, for Windows), protected with a password you choose:') ?></label>
                    <input class="sp-input sp-input--medium" id="sp-pfx" name="password" type="password" minlength="8" maxlength="128" required autocomplete="new-password" placeholder="<?= $t('At least 8 characters') ?>">
                    <button class="sp-btn" type="submit"><?= $t('PFX file (.pfx)') ?></button>
                </form>
            </div>
        </details>
    </div>
</div>
<?php endif; ?>

<?php if ($reissuable ?? false): ?>
<div class="sp-card" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('Replace now') ?></h2></div>
    <div class="sp-card__body sp-row sp-row--between">
        <p class="sp-small sp-muted"><?= ($lastOne ?? false) ? $t('Use this only when you need a new certificate right away. It will not last longer than the current one: the order has to be renewed for that.') : $t('This certificate is replaced automatically before it expires. Use this only when you need a new one right away.') ?></p>
        <a class="sp-btn" href="<?= $e($self . '?page=reissue&id=' . rawurlencode($id)) ?>"><?= $t('Replace certificate') ?>&hellip;</a>
    </div>
</div>
<?php endif; ?>

<?php if ($removable && !($busy ?? false)): ?>
<div class="sp-card" style="margin-top:16px">
    <div class="sp-card__head"><h2 class="sp-subtitle"><?= $t('Remove from this list') ?></h2></div>
    <div class="sp-card__body">
        <p class="sp-small sp-muted"><?= ($retiredBy ?? null) !== null ? $t('A newer order protects the website now, so removing only takes this entry off the list. Nothing changes on your website.') : $t('Nothing is installed yet, so removing only takes the certificate off this list. The token stays valid and can be added again.') ?></p>
        <details class="sp-confirm sp-form__actions">
            <summary class="sp-btn sp-btn--danger"><?= $t('Remove') ?></summary>
            <form method="post" action="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>" class="sp-row">
                <input type="hidden" name="<?= $e($guard::FIELD) ?>" value="<?= $e($guard->token('remove:' . $id)) ?>">
                <input type="hidden" name="do" value="remove">
                <span class="sp-small"><?= $t('Remove {name} from your list?', ['name' => $title]) ?></span>
                <button class="sp-btn sp-btn--danger" type="submit"><?= $t('Yes, remove') ?></button>
                <a class="sp-btn" href="<?= $e($self . '?page=view&id=' . rawurlencode($id)) ?>"><?= $t('Keep it') ?></a>
            </form>
        </details>
    </div>
</div>
<?php endif; ?>
