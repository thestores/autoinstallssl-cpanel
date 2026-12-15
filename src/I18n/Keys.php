<?php

declare(strict_types=1);

namespace SslPlugin\I18n;

/**
 * Finds every text the cPanel pages translate (CP-24): the literals in Lang::t(...), and in the template helpers
 * $t(...), $th(...) and $tr(...), plus Lang::t(self::NAME) where NAME is a string constant of the same file.
 * Used by the tests (each language file must cover exactly these keys) and by tools/i18n.php.
 */
final class Keys
{
    /** Folders and files of the cPanel side, relative to the plugin root */
    public const PLACES = ['src', 'templates/cpanel', 'templates/parts', 'pages/cpanel'];

    /** month names come from Lang::month() */
    public const MONTHS = ['month:Jan', 'month:Feb', 'month:Mar', 'month:Apr', 'month:May', 'month:Jun', 'month:Jul', 'month:Aug', 'month:Sep', 'month:Oct', 'month:Nov', 'month:Dec'];

    private const LITERAL = "'((?:[^'\\\\]|\\\\.)*)'";

    /**
     * @return array<string,string[]> key => files it is used in
     */
    public static function find(string $root): array
    {
        $keys = [];
        foreach (self::files($root) as $file) {
            $code = (string)file_get_contents($file);
            $rel  = substr($file, strlen($root) + 1);
            $hits = [];
            if (preg_match_all('/(?:Lang::t|\$t|\$th|\$tr)\(\s*' . self::LITERAL . '/', $code, $m)) {
                $hits = array_map([self::class, 'unquote'], $m[1]);
            }
            if (preg_match_all('/Lang::t\(\s*self::([A-Z_]+)\s*[,)]/', $code, $c)) {
                foreach ($c[1] as $name) {
                    if (preg_match('/const ' . $name . '\s*=\s*' . self::LITERAL . '\s*;/', $code, $d)) {
                        $hits[] = self::unquote($d[1]);
                    }
                }
            }
            foreach ($hits as $key) {
                $keys[$key][] = $rel;
            }
        }
        foreach (self::MONTHS as $month) {
            $keys[$month][] = 'src/I18n/Lang.php';
        }
        ksort($keys);

        return array_map(static fn (array $files): array => array_values(array_unique($files)), $keys);
    }

    /** @return string[] the {placeholders} of a text, sorted */
    public static function placeholders(string $text): array
    {
        preg_match_all('/\{[^{}]+\}/', $text, $m);
        $names = array_values(array_unique($m[0]));
        sort($names);

        return $names;
    }

    private static function unquote(string $literal): string
    {
        return str_replace(["\\'", '\\\\'], ["'", '\\'], $literal);
    }

    /** @return string[] */
    private static function files(string $root): array
    {
        $out = [];
        foreach (self::PLACES as $place) {
            $dir = $root . '/' . $place;
            if (!is_dir($dir)) {
                continue;
            }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $file) {
                if ($file->isFile() && str_ends_with($file->getFilename(), '.php')) {
                    $out[] = str_replace('\\', '/', $file->getPathname());
                }
            }
        }
        sort($out);

        return $out;
    }
}
