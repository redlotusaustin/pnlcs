<?php

namespace App\Services\Mail;

/**
 * Turns the text of a staff member's emailed reply into what the customer may
 * be shown: their own words, without the quoted notification under them.
 *
 * A staff reply is published to a customer, so an uncertain body is a leak
 * risk rather than an untidy one. Whenever this cannot say where the reply
 * ends, it reports the text as not safe and the importer files it as an
 * internal note instead.
 */
class StaffReplyBody
{
    /**
     * Printed at the top of every staff notification. Not translated, on
     * purpose: it is the token the reply is cut at, like "[Ticket #123456]" in
     * the subject, and a mail in any language must cut in the same place.
     */
    public const MARKER = '--- Reply above this line ---';

    /** First line of a reply that is meant for colleagues only. */
    private const NOTE_TAG = '#note';

    /** How far below an Outlook "From:" line its "Sent:" line may sit. */
    private const HEADER_BLOCK_REACH = 4;

    /** The longest run of lines a mail client's "On ... wrote:" line wraps into. */
    private const ATTRIBUTION_MAX_LINES = 3;

    /**
     * @return array{text: string, safe: bool, note: bool}
     *                                                     text: the reply with the trail removed;
     *                                                     safe: whether it may be shown to the customer;
     *                                                     note: whether the member of staff asked for an internal note.
     */
    public function clean(string $bodyText): array
    {
        $lines = preg_split('/\R/', $bodyText) ?: [];

        $cut = $this->firstCut($lines);
        if ($cut !== null) {
            $lines = $this->dropAttribution(array_slice($lines, 0, $cut));
        }

        $text = trim(implode("\n", $lines));
        $note = (bool) preg_match('/^'.preg_quote(self::NOTE_TAG, '/').'\b[ \t]*/i', $text, $tag);
        if ($note) {
            $text = trim(substr($text, strlen($tag[0])));
        }

        return [
            'text' => $text,
            'safe' => $cut !== null && $text !== '' && ! preg_match(StaffReplyToken::TOKEN_PATTERN, $text),
            'note' => $note,
        ];
    }

    /**
     * The line the quoted trail starts on: our marker, or failing that the
     * first thing a mail client puts above quoted mail. The earliest wins, so
     * a quote prefix or header block above the marker goes too.
     *
     * @param  list<string>  $lines
     */
    private function firstCut(array $lines): ?int
    {
        foreach ($lines as $i => $line) {
            if (stripos($line, self::MARKER) !== false || $this->startsQuotedMail($lines, $i)) {
                return $i;
            }
        }

        return null;
    }

    /** @param  list<string>  $lines */
    private function startsQuotedMail(array $lines, int $i): bool
    {
        $line = $lines[$i];

        return str_starts_with($line, '>')                                 // a quoted line
            || (bool) preg_match('/^-- ?$/', $line)                        // RFC 3676 signature delimiter
            || (bool) preg_match('/^\s*-{2,}\s*Original Message\s*-{2,}\s*$/i', $line)
            || (bool) preg_match('/^\s*_{10,}\s*$/', $line)                // Outlook's rule above the quoted header
            || $this->startsHeaderBlock($lines, $i);
    }

    /**
     * Outlook quotes the original as a header block rather than with ">":
     * "From: ..." followed closely by "Sent: ...".
     *
     * @param  list<string>  $lines
     */
    private function startsHeaderBlock(array $lines, int $i): bool
    {
        if (! preg_match('/^\s*From:\s+\S/i', $lines[$i])) {
            return false;
        }

        foreach (array_slice($lines, $i + 1, self::HEADER_BLOCK_REACH) as $next) {
            if (preg_match('/^\s*(Sent|Date):\s+\S/i', $next)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Drop the "On 10 Dec 2026, Support <support@...> wrote:" line a mail
     * client leaves above the quote. Recognised by shape, not by words, so it
     * works in any language: the last paragraph, a few lines at most, naming a
     * date and ending in a colon.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function dropAttribution(array $lines): array
    {
        while ($lines !== [] && trim(end($lines)) === '') {
            array_pop($lines);
        }

        $start = count($lines);
        while ($start > 0 && trim($lines[$start - 1]) !== '') {
            $start--;
        }

        $paragraph = array_slice($lines, $start);
        $isAttribution = $paragraph !== []
            && count($paragraph) <= self::ATTRIBUTION_MAX_LINES
            && str_ends_with(rtrim(end($paragraph)), ':')
            && preg_match('/\d/', implode(' ', $paragraph));

        return $isAttribution ? array_slice($lines, 0, $start) : $lines;
    }
}
