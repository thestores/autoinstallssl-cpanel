<?php

declare(strict_types=1);

namespace SslPlugin\Alert;

/**
 * A mailer that can also send a designed e-mail: an HTML part, the plain text as its twin for mail programs that
 * show no HTML, and pictures the HTML shows by Content-ID. Panels whose mailer cannot do this keep sending plain
 * text through Mailer::send.
 */
interface HtmlMailer extends Mailer
{
    /**
     * @param string[] $copies further recipients, already checked addresses
     * @param array<string,array{type:string,bytes:string}> $images by Content-ID, as the HTML refers to them (cid:...)
     */
    public function sendHtml(string $to, string $subject, string $text, string $html, array $copies = [], array $images = []): bool;
}
