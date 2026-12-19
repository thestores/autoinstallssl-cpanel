<?php

declare(strict_types=1);

namespace SslPlugin\Alert;

/**
 * The designed version of an alert mail: the same sentences as the plain text, laid out as a small card with the
 * hosting provider's logo and accent colour. Tables and inline styles only, because that is all mail programs agree
 * on. Every text is escaped; only the provider's own links (checked https addresses) become links.
 */
final class HtmlBody
{
    public const LOGO_ID = 'logo@sslplugin';
    private const ACCENT = '#2563eb';

    /**
     * @param string[] $paragraphs the message, one sentence group each
     * @param string[] $links      addresses that may become links where they appear in the text
     */
    public static function render(string $title, array $paragraphs, string $footer, string $brand = '', string $accent = '', bool $logo = false, array $links = []): string
    {
        $accent = preg_match('/^#[0-9a-f]{6}$/i', $accent) ? strtolower($accent) : self::ACCENT;
        $font   = "-apple-system,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";
        $head   = $logo
            ? '<img src="cid:' . self::LOGO_ID . '" alt="' . self::e($brand) . '" style="display:block;max-height:48px;max-width:240px;border:0">'
            : ($brand !== '' ? '<span style="font-size:17px;font-weight:600;color:#0f172a">' . self::e($brand) . '</span>' : '');
        $body = '';
        foreach ($paragraphs as $paragraph) {
            $body .= '<p style="margin:0 0 16px">' . self::linked($paragraph, $links) . '</p>';
        }

        return '<!DOCTYPE html><html><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<title>' . self::e($title) . '</title></head>'
            . '<body style="margin:0;padding:0;background:#f1f5f9">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="background:#f1f5f9"><tr><td align="center" style="padding:24px 12px">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" style="max-width:560px;background:#ffffff;border:1px solid #e2e8f0;border-radius:10px;border-top:4px solid ' . $accent . '">'
            . ($head !== '' ? '<tr><td style="padding:20px 28px 0">' . $head . '</td></tr>' : '')
            . '<tr><td style="padding:20px 28px 8px;font:15px/1.55 ' . $font . ';color:#1e293b">'
            . '<h1 style="margin:0 0 16px;font:600 19px/1.35 ' . $font . ';color:#0f172a">' . self::e($title) . '</h1>'
            . $body . '</td></tr>'
            . '<tr><td style="padding:14px 28px 20px;border-top:1px solid #e2e8f0;font:12px/1.5 ' . $font . ';color:#64748b">' . self::linked($footer, $links) . '</td></tr>'
            . '</table></td></tr></table></body></html>';
    }

    /** @param string[] $links */
    private static function linked(string $text, array $links): string
    {
        $html  = nl2br(self::e($text), false);
        $links = array_values(array_filter(array_unique($links), static fn (string $url): bool => preg_match('#^https://[^\s"\'<>]+$#', $url) === 1));
        usort($links, static fn (string $a, string $b): int => strlen($b) <=> strlen($a)); // a longer address first: one may start with another
        $marks = [];
        foreach ($links as $i => $url) {
            $safe              = self::e($url);
            $marks["\x00{$i}\x00"] = '<a href="' . $safe . '" style="color:#1d4fbc">' . $safe . '</a>';
            $html              = str_replace($safe, "\x00{$i}\x00", $html);
        }
        $html = strtr($html, $marks);

        return $html;
    }

    private static function e(string $text): string
    {
        return htmlspecialchars($text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
