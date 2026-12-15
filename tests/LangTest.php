<?php

declare(strict_types=1);

use SslPlugin\Cpanel\UapiException;
use SslPlugin\I18n\Keys;
use SslPlugin\I18n\Lang;
use SslPlugin\View\Status;
use SslPlugin\View\View;
use SslPlugin\Web\CpanelApp;
use SslPlugin\Web\FormGuard;
use SslPlugin\Store\Record;

// CP-24: the cPanel pages in the account's language; every text has its translation, nothing is left behind
$root  = dirname(__DIR__);
$guard = new FormGuard('/cpsess1234567890', 'alice');
// the language is process-wide: every test leaves English behind for the others
$inFrench = static function (callable $test): void {
    Lang::use('fr');
    try {
        $test();
    } finally {
        Lang::use('en');
    }
};

return [
    'lang: every text of the cPanel pages is in each language file, and nothing unused' => static function () use ($root): void {
        $keys = array_keys(Keys::find($root));
        check(count($keys) > 500, 'the texts are found (' . count($keys) . ')');
        check(!in_array('', $keys, true), 'no empty text');
        foreach (Lang::available() as $code) {
            if ($code === Lang::DEFAULT) {
                continue;
            }
            $texts = require $root . '/locales/' . $code . '.php';
            same([], array_values(array_diff($keys, array_keys($texts))), $code . ': no text without a translation (tools/i18n.php ' . $code . ')');
            same([], array_values(array_diff(array_keys($texts), $keys)), $code . ': no translation of a text that is gone');
            foreach ($texts as $english => $translated) {
                same(Keys::placeholders($english), Keys::placeholders($translated), $code . ': the same placeholders in "' . $english . '"');
                check(trim($translated) !== '', $code . ': not empty: "' . $english . '"');
            }
        }
        check(in_array('fr', Lang::available(), true), 'French is there, as in the 3.x plugin');
    },
    'lang: the account language picks the file; anything else is English' => static function (): void {
        foreach (['fr' => 'fr', 'fr_ca' => 'fr', 'fr-FR' => 'fr', 'en' => 'en', 'de' => 'en', '../../etc/passwd' => 'en', '' => 'en', 'i_cpanel_snowmen' => 'en'] as $locale => $code) {
            Lang::use($locale);
            same($code, Lang::code(), 'locale "' . $locale . '"');
        }
        Lang::use('fr');
        same('Certificats', Lang::t('Certificates'));
        same('Étape 1 sur 2', Lang::t('Step {n} of {all}', ['n' => 1, 'all' => 2]), 'placeholders filled after translating');
        same('A text nobody translated', Lang::t('A text nobody translated'), 'unknown text stays English');
        same('15 déc. 2026', View::date(gmmktime(12, 0, 0, 12, 15, 2026)), 'month names');
        same('2 ans', View::term(24));
        Lang::use('en');
        same('15 Dec 2026', View::date(gmmktime(12, 0, 0, 12, 15, 2026)));
        same('2 years', View::term(24));
        same('Step 1 of 2', Lang::t('Step {n} of {all}', ['n' => 1, 'all' => 2]));
    },
    'lang: read from cPanel (Locale::get_attributes); a failure means English' => static function (): void {
        Lang::fromAccount(new FakeUapi(['Locale::get_attributes' => ['locale' => 'fr']]));
        same('fr', Lang::code());
        Lang::fromAccount(new FakeUapi(['Locale::get_attributes' => new UapiException('Locale::get_attributes', [], 'no')]));
        same('en', Lang::code(), 'failure');
        Lang::fromAccount(new FakeUapi([]));
        same('en', Lang::code(), 'no answer');
    },
    'lang: a page in French, escaped, with the customer data untouched' => static function () use ($root, $guard, $inFrench): void {
        $inFrench(static function () use ($root, $guard): void {
            $view = new View($root . '/templates', ['self' => CpanelApp::SELF, 'guard' => $guard]);
            $html = $view->render('cpanel/list', ['rows' => [], 'flash' => null, 'moved' => false, 'attention' => []]);
            check(str_contains($html, 'Sécurisez votre premier site web'), 'empty list in French');
            check(str_contains($html, '+ Ajouter un certificat'), 'button in French');
            check(!str_contains($html, 'Secure your first website'), 'no English left on it');
            $html = $view->render('cpanel/add', ['pasted' => '', 'error' => null, 'accepted' => ['id' => 'abcd', 'status' => null, 'names' => ['<b>x</b>.tld', 'y.tld']], 'existing' => null]);
            check(str_contains($html, 'Ce certificat couvre déjà <strong>&lt;b&gt;x&lt;/b&gt;.tld</strong> et 1 autre nom.'), 'a value inside a translated text is escaped');
            $record        = Record::create();
            $record->stage = 'new';
            same('Non configuré', Status::of($record)->label, 'status label');
            $record->lastError = 'The certificate files could not be read.';
            same('Les fichiers du certificat n\'ont pas pu être lus.', Lang::t($record->lastError), 'an error the job saved in English is shown in French');
        });
    },
];
