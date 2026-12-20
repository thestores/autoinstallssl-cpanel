<?php

declare(strict_types=1);

namespace SslPlugin\View;

use SslPlugin\Order\Snapshot;
use SslPlugin\Store\Record;

/**
 * Names of the order that the installed certificate does not have. The certificate authority may issue without
 * a name it could not check (a www name with no address record is the usual case); visitors of that name then get
 * a browser warning, and only a replacement with the name helps.
 */
final class LeftOut
{
    /**
     * @param ?\Closure(string):bool $pointed whether a host name has an A, AAAA or CNAME record (tests replace it)
     * @return ?array{names:list<string>,pointed:bool} null when nothing is missing; pointed = at least one of
     *         the missing names has an address record
     */
    public static function of(Record $record, ?\Closure $pointed = null): ?array
    {
        $has = array_map(static fn ($n): string => strtolower((string)$n), (array)($record->installed['names'] ?? []));
        if ($has === [] || $record->stage !== Snapshot::STAGE_ISSUED) {
            return null;
        }
        $missing = [];
        foreach ($record->names as $name) {
            $name = strtolower(trim((string)$name));
            $dot  = strpos($name, '.');
            // covered by itself, or by a wildcard of the certificate one level above
            if ($name === '' || in_array($name, $has, true)
                || ($dot !== false && !str_starts_with($name, '*') && in_array('*' . substr($name, $dot), $has, true))) {
                continue;
            }
            $missing[] = $name;
        }
        if ($missing === []) {
            return null;
        }
        $pointed ??= static function (string $host): bool {
            try {
                return @checkdnsrr($host . '.', 'A') || @checkdnsrr($host . '.', 'AAAA') || @checkdnsrr($host . '.', 'CNAME');
            } catch (\Throwable) {
                return true; // unknown: do not claim that the name points nowhere
            }
        };
        $any = false;
        foreach ($missing as $name) {
            if ($pointed(ltrim($name, '*.'))) {
                $any = true;
                break;
            }
        }

        return ['names' => $missing, 'pointed' => $any];
    }
}
