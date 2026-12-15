<?php

declare(strict_types=1);

namespace SslPlugin\View;

use SslPlugin\I18n\Lang;

/**
 * The account's activity log in words for the customer: what was done for which certificate, with the result.
 * Repeated routine checks of the same certificate in a row become one line ("12 times"), so the regular
 * background checks do not bury the events that matter.
 */
final class Activity
{
    public const TONE   = ['info' => 'success', 'warning' => 'warning', 'error' => 'danger'];

    /**
     * @param array<int,array<string,mixed>> $entries  newest first (ActivityLog entries)
     * @param array<string,array{id:string,name:string}> $certificates  masked token => the certificate it belongs to
     * @param string $onlyId  only this certificate's lines ('' = all)
     * @return array<int,array{t:int,first:int,times:int,level:string,result:string,tone:string,what:string,id:string,name:string,text:string,trace:string}>
     */
    public static function rows(array $entries, array $certificates, bool $problemsOnly = false, string $onlyId = '', int $max = 200): array
    {
        $rows = [];
        foreach ($entries as $entry) {
            $level = in_array($entry['level'] ?? '', ['info', 'warning', 'error'], true) ? (string)$entry['level'] : 'info';
            if ($problemsOnly && $level === 'info') {
                continue;
            }
            [$what, $token] = self::describe($entry);
            $cert = $certificates[$token] ?? null;
            if ($onlyId !== '' && ($cert['id'] ?? '') !== $onlyId) {
                continue;
            }
            $row = [
                't'      => (int)($entry['t'] ?? 0),
                'first'  => (int)($entry['t'] ?? 0),
                'times'  => 1,
                'level'  => $level,
                'result' => self::result($level),
                'tone'   => self::TONE[$level],
                'what'   => $what,
                'id'     => (string)($cert['id'] ?? ''),
                'name'   => (string)($cert['name'] ?? ''),
                'text'   => (string)($entry['text'] ?? ''),
                'trace'  => (string)($entry['trace'] ?? ''),
            ];
            $last = count($rows) - 1;
            // the same successful routine step for the same certificate, right after itself: one line
            if ($last >= 0 && $level === 'info' && $rows[$last]['level'] === 'info' && $rows[$last]['what'] === $what
                && $rows[$last]['id'] === $row['id'] && $row['text'] === '' && $rows[$last]['text'] === '') {
                $rows[$last]['times']++;
                $rows[$last]['first'] = $row['t'];
                continue;
            }
            if (count($rows) >= $max) {
                break;
            }
            $rows[] = $row;
        }

        return $rows;
    }

    /**
     * Words for one entry and the masked token it was about ('' for a note).
     *
     * @param array<string,mixed> $entry
     * @return array{0:string,1:string}
     */
    public static function describe(array $entry): array
    {
        if (($entry['kind'] ?? '') !== 'gateway') {
            return [(string)($entry['what'] ?? ''), ''];
        }
        $parts = explode(' ', (string)($entry['what'] ?? ''), 2);
        if (count($parts) === 2 && preg_match('~/tls/([^/]+)(/.*)?$~', $parts[1], $m)) {
            return [self::call($parts[0] . ' ' . ($m[2] ?? '')), $m[1]];
        }

        return [Lang::t('Contacted the certificate service'), ''];
    }

    /** What a Gateway call did, in the customer's language */
    public static function call(string $key): string
    {
        return match ($key) {
            'GET '                     => Lang::t('Checked the order'),
            'PUT '                     => Lang::t('Placed the order'),
            'POST '                    => Lang::t('Asked for a replacement certificate'),
            'GET /files'               => Lang::t('Fetched the certificate'),
            'PATCH /validation/change' => Lang::t('Changed how a name is proved'),
            'POST /validation/recheck' => Lang::t('Asked to check the proof again'),
            'POST /validation/resend'  => Lang::t('Sent the approval e-mail again'),
            default                    => Lang::t('Contacted the certificate service'),
        };
    }

    public static function result(string $level): string
    {
        return match ($level) {
            'warning' => Lang::t('Refused'),
            'error'   => Lang::t('Problem'),
            default   => Lang::t('Done'),
        };
    }
}
