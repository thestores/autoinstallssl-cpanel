<?php

declare(strict_types=1);

namespace SslPlugin\I18n;

/**
 * The language of the cPanel pages (CP-24). Texts are written in English in the code and the templates, and that
 * English text is also the key: locales/<code>.php maps it to the translation. A text without a translation is
 * shown in English, so a missing entry never breaks a page.
 *
 * Values inside a text are named placeholders, {name}, filled after the translation, so a translation may move them.
 * The language follows the cPanel account's own setting (Locale::get_attributes), as the 3.x plugin did; only the
 * part before "_" counts ("fr_ca" uses fr.php). WHM pages, the job and e-mails stay in English.
 */
final class Lang
{
    public const DEFAULT = 'en';

    /** @var array<string,string> */
    private static array $texts = [];
    private static string $code = self::DEFAULT;

    /** The languages a file exists for, English included */
    public static function available(): array
    {
        $codes = [self::DEFAULT];
        foreach (glob(self::directory() . '/*.php') ?: [] as $file) {
            $codes[] = basename($file, '.php');
        }

        return array_values(array_unique($codes));
    }

    public static function directory(): string
    {
        return dirname(__DIR__, 2) . '/locales';
    }

    /** Switches to a language by its cPanel locale code; an unknown one (or English) means English */
    public static function use(string $locale): void
    {
        $code = strtolower((string)preg_replace('/[_-].*$/', '', trim($locale)));
        self::$code  = self::DEFAULT;
        self::$texts = [];
        if ($code === self::DEFAULT || !preg_match('/^[a-z]{2,3}$/', $code)) {
            return;
        }
        $file = self::directory() . '/' . $code . '.php';
        if (!is_file($file)) {
            return;
        }
        $texts = require $file;
        if (is_array($texts)) {
            self::$texts = array_filter($texts, static fn ($v, $k): bool => is_string($k) && is_string($v) && $v !== '', ARRAY_FILTER_USE_BOTH);
            self::$code  = $code;
        }
    }

    /** The account's own language in cPanel (what the 3.x plugin read too); English when it cannot be read */
    public static function fromAccount(\SslPlugin\Cpanel\Uapi $uapi): void
    {
        try {
            $data = $uapi->call('Locale', 'get_attributes');
        } catch (\Throwable $e) {
            $data = null;
        }
        self::use(is_array($data) && is_string($data['locale'] ?? null) ? $data['locale'] : self::DEFAULT);
    }

    public static function code(): string
    {
        return self::$code;
    }

    /**
     * The text in the current language, with {name} placeholders filled
     *
     * @param array<string,string|int|float> $values
     */
    public static function t(string $text, array $values = []): string
    {
        $out = self::$texts[$text] ?? $text;
        if ($values !== []) {
            $pairs = [];
            foreach ($values as $name => $value) {
                $pairs['{' . $name . '}'] = (string)$value;
            }
            $out = strtr($out, $pairs);
        }

        return $out;
    }

    /** Short month name (1-12) in the current language */
    public static function month(int $month): string
    {
        $en = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'][max(1, min(12, $month)) - 1];

        return self::$texts['month:' . $en] ?? $en;
    }
}
