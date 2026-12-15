<?php

declare(strict_types=1);

namespace SslPlugin\View;

use SslPlugin\I18n\Lang;

/**
 * Renders the plain PHP templates in templates/. Inside a template:
 *   $e($text)              escaped text, the only way text is printed
 *   $t(text, values)          a text in the customer's language (CP-24), escaped; $th the same with HTML values;
 *                          $tr unescaped, for values handed to a part (which escapes them)
 *   $this->part('name', [...])   another template
 * Templates get data, never services: nothing in them talks to the Gateway, cPanel or the store.
 */
final class View
{
    /** @param array<string,mixed> $shared values every template sees (links, form guard, branding) */
    public function __construct(private readonly string $root, private array $shared = [])
    {
    }

    public static function e(mixed $text): string
    {
        return htmlspecialchars((string)$text, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /** @param array<string,mixed> $data */
    public function render(string $template, array $data = []): string
    {
        if (!preg_match('#^[a-z0-9_/-]+$#', $template)) {
            throw new \InvalidArgumentException('Bad template name.');
        }
        $file = $this->root . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException('Template not found: ' . $template);
        }

        return (function (string $__file, array $__data): string {
            extract($__data, EXTR_SKIP);
            $e = static fn (mixed $text): string => View::e($text);
            // $t: a text in the customer's language, escaped; $th: the same with values that are already HTML
            $t  = static fn (string $text, array $values = []): string => View::e(Lang::t($text, $values));
            $tr = static fn (string $text, array $values = []): string => Lang::t($text, $values); // raw: for parts, which escape
            $th = static fn (string $text, array $values = []): string => strtr(View::e(Lang::t($text)), array_combine(array_map(static fn ($k): string => '{' . $k . '}', array_keys($values)), array_map('strval', array_values($values))) ?: []);
            ob_start();
            try {
                require $__file;
            } catch (\Throwable $error) {
                ob_end_clean();
                throw $error;
            }

            return (string)ob_get_clean();
        })->call($this, $file, $data + $this->shared);
    }

    /** @param array<string,mixed> $data */
    public function part(string $template, array $data = []): string
    {
        return $this->render('parts/' . $template, $data);
    }

    /** Day Month Year, the way the customer reads a date; '' for no date. */
    /** A period in months as people say it: "1 year", "2 years", "18 months"; '' when not known */
    public static function term(int $months): string
    {
        return match (true) {
            $months <= 0       => '',
            $months === 12     => Lang::t('{n} year', ['n' => 1]),
            $months % 12 === 0 => Lang::t('{n} years', ['n' => $months / 12]),
            $months === 1      => Lang::t('{n} month', ['n' => 1]),
            default            => Lang::t('{n} months', ['n' => $months]),
        };
    }

    public static function date(int|string|null $time): string
    {
        if ($time === null || $time === '' || $time === 0) {
            return '';
        }
        $stamp = is_int($time) ? $time : strtotime($time);

        return $stamp ? gmdate('j', $stamp) . ' ' . Lang::month((int)gmdate('n', $stamp)) . ' ' . gmdate('Y', $stamp) : '';
    }

    /** Date and time to the minute, in UTC: "15 Dec 2026, 06:02 UTC" */
    public static function stamp(int $time): string
    {
        return $time > 0 ? self::date($time) . ', ' . gmdate('H:i', $time) . ' UTC' : '';
    }
}
