<?php

declare(strict_types=1);

namespace SslPlugin\Alert;

/**
 * Hands the mail to the server's own mail system, as the cPanel account the job runs as. Nothing leaves through a
 * third party, and the hosting provider's mail rules (limits, signing, relays) apply as for any mail of the account.
 */
final class SendmailMailer implements HtmlMailer
{
    public function __construct(
        /** shown as the sender's name; the address is the account's own on this server */
        private readonly string $fromName = '',
        private readonly string $binary = '/usr/sbin/sendmail',
        /**
         * the sender's address, for a panel whose job runs as a system user nobody can write to (Plesk);
         * empty = the user the job runs as, on this server
         */
        private readonly string $fromAddress = '',
    ) {
    }

    public function send(string $to, string $subject, string $body, array $copies = []): bool
    {
        return $this->deliver($to, $subject, $copies, ['Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: 8bit'], self::text($body));
    }

    public function sendHtml(string $to, string $subject, string $text, string $html, array $copies = [], array $images = []): bool
    {
        $mark   = bin2hex(random_bytes(12));
        $alt    = 'alt-' . $mark;
        $part   = self::part($alt, ['Content-Type: text/plain; charset=UTF-8', 'Content-Transfer-Encoding: 8bit'], self::text($text) . "\n")
            . self::part($alt, ['Content-Type: text/html; charset=UTF-8', 'Content-Transfer-Encoding: base64'], chunk_split(base64_encode($html), 76, "\n"))
            . '--' . $alt . "--\n";
        $images = array_filter($images, static fn ($image, $id): bool => is_string($id) && preg_match('/^[a-z0-9.@-]{1,64}$/i', $id) === 1
            && is_array($image) && preg_match('#^image/(png|jpeg|gif)$#', (string)($image['type'] ?? '')) === 1 && (string)($image['bytes'] ?? '') !== '', ARRAY_FILTER_USE_BOTH);
        if ($images === []) {
            return $this->deliver($to, $subject, $copies, ['Content-Type: multipart/alternative; boundary="' . $alt . '"'], $part);
        }
        // the pictures go next to the two texts, so mail programs show them inside the HTML and not as attachments
        $rel  = 'rel-' . $mark;
        $body = self::part($rel, ['Content-Type: multipart/alternative; boundary="' . $alt . '"'], $part);
        foreach ($images as $id => $image) {
            $body .= self::part($rel, ['Content-Type: ' . $image['type'], 'Content-Transfer-Encoding: base64', 'Content-ID: <' . $id . '>', 'Content-Disposition: inline'],
                chunk_split(base64_encode((string)$image['bytes']), 76, "\n"));
        }
        $body .= '--' . $rel . "--\n";

        return $this->deliver($to, $subject, $copies, ['Content-Type: multipart/related; boundary="' . $rel . '"'], $body);
    }

    /** @param string[] $copies @param string[] $content the headers that say what the body is */
    private function deliver(string $to, string $subject, array $copies, array $content, string $body): bool
    {
        $to     = self::address($to);
        $copies = array_values(array_filter(array_map([self::class, 'address'], $copies), static fn (string $a): bool => $a !== '' && $a !== $to));
        if ($to === '' || !is_executable($this->binary)) {
            return false;
        }
        $user = function_exists('posix_getpwuid') ? (string)(posix_getpwuid(posix_geteuid())['name'] ?? '') : '';
        $host = (string)gethostname();
        $from = preg_match('/^[a-z0-9._-]+$/i', $user) && preg_match('/^[a-z0-9.-]+$/i', $host) ? $user . '@' . $host : '';
        $own  = self::address($this->fromAddress);
        $from = $own !== '' ? $own : $from;

        $headers = ['To: ' . $to];
        if ($copies !== []) {
            $headers[] = 'Cc: ' . implode(', ', $copies);
        }
        if ($from !== '') {
            $name      = self::line($this->fromName);
            $headers[] = 'From: ' . ($name !== '' ? self::encode($name) . ' <' . $from . '>' : $from);
        }
        $headers[] = 'Subject: ' . self::encode(self::line($subject));
        $headers[] = 'MIME-Version: 1.0';
        foreach ($content as $header) {
            $headers[] = $header;
        }
        $headers[] = 'Auto-Submitted: auto-generated';
        $headers[] = 'X-Auto-Response-Suppress: All';

        $message = implode("\n", $headers) . "\n\n" . $body . "\n";
        // with an address of its own the mail also bounces to it, not to the system user
        $command = $own !== '' ? [$this->binary, '-t', '-i', '-f', $own] : [$this->binary, '-t', '-i'];
        $process = @proc_open($command, [0 => ['pipe', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', '/dev/null', 'w']], $pipes);
        if (!is_resource($process)) {
            return false;
        }
        fwrite($pipes[0], $message);
        fclose($pipes[0]);

        return proc_close($process) === 0;
    }

    /** @param string[] $headers */
    private static function part(string $boundary, array $headers, string $content): string
    {
        return '--' . $boundary . "\n" . implode("\n", $headers) . "\n\n" . $content;
    }

    private static function text(string $body): string
    {
        return str_replace(["\r\n", "\r"], "\n", $body);
    }

    /** One checked address, or '' when the text is not one. Line breaks can never reach a header. */
    public static function address(string $text): string
    {
        $text = trim($text);

        return strlen($text) <= 200 && !preg_match('/[\r\n,;<>"\s]/', $text) && filter_var($text, FILTER_VALIDATE_EMAIL) !== false ? $text : '';
    }

    private static function line(string $text): string
    {
        return trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $text));
    }

    private static function encode(string $text): string
    {
        if (preg_match('/^[\x20-\x7e]*$/', $text) && !preg_match('/[<>"@,;:\\\\]/', $text)) {
            return $text;
        }

        // RFC 2047: an encoded word is at most 75 characters, so the text goes in pieces of whole characters
        // (45 bytes give 60 characters of base64), one per folded line
        $words = [];
        $piece = '';
        foreach (mb_str_split($text, 1, 'UTF-8') as $char) {
            if ($piece !== '' && strlen($piece . $char) > 45) {
                $words[] = '=?UTF-8?B?' . base64_encode($piece) . '?=';
                $piece   = '';
            }
            $piece .= $char;
        }
        $words[] = '=?UTF-8?B?' . base64_encode($piece) . '?=';

        return implode("\n ", $words);
    }
}
