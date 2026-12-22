<?php

declare(strict_types=1);

/**
 * cPanel side: the one page of the plugin. It only connects the parts and prints the result inside cPanel's frame;
 * what happens is decided in SslPlugin\Web\CpanelApp. Runs as the logged-in cPanel account.
 * Nothing here names the seller: the cPanel side is white-label.
 */

require '/usr/local/cpanel/php/cpanel.php';
require '/usr/local/cpanel/3rdparty/autoinstallssl/src/Autoload.php';

use SslPlugin\Config;
use SslPlugin\Cpanel\PageFrame;
use SslPlugin\Cpanel\UapiLive;
use SslPlugin\Gateway\Client;
use SslPlugin\Gateway\CurlTransport;
use SslPlugin\I18n\Lang;
use SslPlugin\Store\AccountStore;
use SslPlugin\Store\ServerId;
use SslPlugin\Support\ActivityLog;
use SslPlugin\Version;
use SslPlugin\View\View;
use SslPlugin\Web\AfterPost;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;

$cpanel = new CPANEL();
$uapi   = new UapiLive($cpanel);
Lang::fromAccount($uapi); // CP-24: the pages speak the account's cPanel language where a translation exists
$config = Config::load();
$guard  = FormGuard::fromEnvironment();
$view   = new View('/usr/local/cpanel/3rdparty/autoinstallssl/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]);
$frame  = new PageFrame($cpanel, \SslPlugin\Branding\Product::NAME, 'autoinstallssl', dirname(__DIR__));
$log    = null;

try {
    $account = posix_getpwuid(posix_geteuid());
    $store   = new AccountStore((string)($account['dir'] ?? ''), ServerId::current(), 20, ServerId::alsoThisServer());
    $log     = new ActivityLog($store->directory());
    $app     = new CpanelApp(
        $store,
        new Client(new CurlTransport(), $config->environment(), $log->gateway(...), \SslPlugin\Gateway\RelayBroker::forProcess($uapi)),
        $config,
        $guard,
        $view,
        $uapi,
        \SslPlugin\Cpanel\WebLook::fetch(...),
    );
    // a download is sent instead of a page: no cPanel frame around it, never kept by the browser or anything between
    $file = $app->download((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'), $_GET, $_POST);
    if ($file !== null) {
        header('Content-Type: ' . $file['type']);
        header('Content-Disposition: attachment; filename="' . $file['name'] . '"');
        header('Content-Length: ' . strlen($file['body']));
        header('Cache-Control: no-store, private');
        header('Pragma: no-cache');
        header('X-Content-Type-Options: nosniff');
        echo $file['body'];
        $cpanel->end();
        exit;
    }
    // Post/Redirect/Get: the page a form produced is shown by GET, so a reload never sends the form again
    $method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
    $after  = AfterPost::fromEnvironment($store->directory());
    $kept   = $method === 'GET' ? $after->take($_GET[AfterPost::PARAM] ?? null) : null;
    $query  = $_GET;
    unset($query[AfterPost::PARAM]);
    $content = $kept ?? $app->handle($method, $query, $_POST);
    if ($method === 'POST' && ($id = $after->keep($content)) !== '') {
        header('Location: ' . AfterPost::url(CpanelApp::SELF, $query, $id), true, 303);
        header('Cache-Control: no-store, private');
        $cpanel->end();
        exit;
    }
} catch (Throwable $e) {
    // never a blank page or a PHP error for the customer; the detail goes to cPanel's error log
    error_log('autoinstallssl: ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine());
    $log?->note('error', 'A page could not be shown (' . get_class($e) . ' in ' . basename($e->getFile()) . ':' . $e->getLine() . ')');
    $content = $view->render('cpanel/problem', ['title' => Lang::t('Something went wrong'), 'text' => Lang::t('The page could not be shown.'), 'code' => 'PAGE']);
}

// the stylesheet's address changes whenever the file does, so browsers never show a new page with an old look
$stamp  = (string)(@filemtime(__DIR__ . '/assets/sslplugin.css') ?: 0) . '.' . (string)(@filemtime(__DIR__ . '/assets/sslplugin.js') ?: 0);
$accent = $config->accentColour();
$brand  = $config->brandName();
$logo   = $config->logo();
$help   = $config->supportUrl();

\SslPlugin\Web\SecurityHeaders::send();
print $frame->header();
?>
<link rel="stylesheet" href="assets/sslplugin.css?v=<?= View::e(rawurlencode(Version::current() . '-' . $stamp)) ?>">
<div class="sp"<?= $accent !== '' ? ' style="--sp-accent:' . View::e($accent) . '"' : '' ?>>
<?php if ($logo !== ''): ?>
    <div class="sp-brand"><img src="<?= View::e($logo) ?>" alt="<?= View::e($brand !== '' ? $brand : 'Logo') ?>"></div>
<?php elseif ($brand !== ''): ?>
    <div class="sp-brand"><span><?= View::e($brand) ?></span></div>
<?php else: ?>
    <?= \SslPlugin\Branding\Product::banner(__DIR__ . '/assets') ?>

<?php endif; ?>
<?= $content ?>
<?php if ($help !== ''): ?>
    <p class="sp-small sp-muted sp-foot"><?= View::e(Lang::t('Need help?')) ?> <a href="<?= View::e($help) ?>" target="_blank" rel="noopener noreferrer"><?= View::e(Lang::t('Contact support')) ?></a></p>
<?php endif; ?>
</div>
<script src="assets/sslplugin.js?v=<?= View::e(rawurlencode(Version::current() . '-' . $stamp)) ?>" defer></script>
<?php
print $frame->footer();
$cpanel->end();
