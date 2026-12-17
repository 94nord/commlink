<?php

namespace App\Inbox\Email;

use App\Support\FrontendUrl;

/**
 * The HTML document every outgoing email is sent as: the message's own HTML
 * inside a body set in the web app's typeface, Instrument Sans.
 *
 * Only what is sent is wrapped; what is stored stays the message as written,
 * so the inbox shows it as it was composed and the wrapper can change
 * without touching history.
 *
 * The font is a webfont served from the web app (`web/public/fonts`). Apple
 * Mail, iOS Mail and some others load it; Gmail and Outlook ignore
 * `@font-face`, so the fallbacks are mail-safe system fonts rather than the
 * app's CSS keywords (`ui-sans-serif`, `system-ui`), which Outlook does not
 * know.
 */
final class EmailHtml
{
    public const FONT_STACK = "'Instrument Sans', -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif";

    public static function wrap(string $html): string
    {
        $font = fn (int $weight) => sprintf(
            "@font-face{font-family:'Instrument Sans';font-style:normal;font-weight:%d;src:url('%s') format('woff2');}",
            $weight,
            FrontendUrl::to("/fonts/instrument-sans-latin-{$weight}-normal.woff2"),
        );

        return '<!DOCTYPE html><html><head><meta charset="utf-8">'
            .'<meta name="viewport" content="width=device-width, initial-scale=1">'
            .'<style>'.$font(400).$font(600).'</style></head>'
            .'<body style="margin:0;padding:0"><div style="font-family:'.self::FONT_STACK.'">'
            .self::paragraphs($html)
            .'</div></body></html>';
    }

    /**
     * Paragraphs as the editor shows them: no margin, since every Enter is
     * a paragraph and a mail client's default 1em margin would put a gap
     * between every line — spacing is the paragraph's own line-height. An
     * empty paragraph is a blank line, and gets a `<br>` so it is not
     * collapsed to nothing. Inline, because Gmail and Outlook do not apply
     * a stylesheet's rules reliably.
     */
    private static function paragraphs(string $html): string
    {
        $html = preg_replace_callback('#<p\b([^>]*)>#i', function (array $match): string {
            if (preg_match('#\sstyle\s*=\s*"([^"]*)"#i', $match[1], $style) === 1) {
                return '<p'.str_replace($style[0], ' style="margin:0; '.$style[1].'"', $match[1]).'>';
            }

            return '<p'.$match[1].' style="margin:0">';
        }, $html) ?? $html;

        return preg_replace('#(<p\b[^>]*>)\s*(</p>)#i', '$1<br>$2', $html) ?? $html;
    }
}
