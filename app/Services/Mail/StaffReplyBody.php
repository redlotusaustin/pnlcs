<?php

namespace App\Services\Mail;

/**
 * Turns the text of a staff member's emailed reply into what the customer may
 * be shown: their own words, without the quoted notification under them.
 *
 * A staff reply is published to a customer, so an uncertain body is a leak
 * risk rather than an untidy one. Whenever this cannot say where the reply
 * ends, it reports the text as not safe and the importer files it as an
 * internal note instead. It never guesses towards publishing: text it would
 * have to drop from the middle of a reply, or a quoted mail header it cannot
 * be sure it removed, makes the whole reply a note.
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
    public const NOTE_TAG = '#note';

    /** How many of the lines under a "From:" line must be header lines too. */
    private const HEADER_BLOCK_MIN_FOLLOWERS = 2;

    /** How far under it they are looked for. */
    private const HEADER_BLOCK_REACH = 4;

    /** The longest run of lines a mail client's "On ... wrote:" line wraps into. */
    private const ATTRIBUTION_MAX_LINES = 3;

    /** "From: x", "Gesendet: x", "Wysłano: x" - a mail header line in any language. */
    private const HEADER_LINE = '/^\s*\p{L}[\p{L} .\-]{0,24}:\s+\S/u';

    /** "-----Original Message-----" and its translations: a caption between rules. */
    private const CAPTION_RULE = '/^\s*-{3,}\s*[^\s-][^-]*-{3,}\s*$/u';

    /** What an "On ... wrote:" line names that a sentence ending in a colon does not: an address, a time or a year. */
    private const ATTRIBUTION_DETAIL = '/<[^>\s]+@[^>\s]+>|\d{1,2}[:.]\d{2}|\b(?:19|20)\d{2}\b/';

    /** What a mail client writes in the plain text where an inline image sits. */
    public const IMAGE_PLACEHOLDER = '/^\s*\[(?:image|cid):[^\]]*\]\s*$/i';

    /**
     * $signatureStarts are the lines the sender's signature may open with:
     * the name on the staff account, the name the email was sent under, the
     * first line of the signature saved on the account. Mail clients that put
     * the signature above the quoted mail, without the "-- " line, leave
     * nothing else to tell it from the answer; a line that is exactly one of
     * those is where it starts.
     *
     * @param  list<string|null>|string|null  $signatureStarts
     * @return array{text: string, safe: bool, note: bool}
     *                                                     text: the reply with the trail removed;
     *                                                     safe: whether it may be shown to the customer;
     *                                                     note: whether the member of staff asked for an internal note.
     */
    public function clean(string $bodyText, array|string|null $signatureStarts = null): array
    {
        $lines = preg_split('/\R/', $bodyText) ?: [];

        $cut = $this->firstCut($lines);
        $kept = $cut === null ? $lines : $this->dropAttribution(array_slice($lines, 0, $cut));
        $kept = $this->dropSignature($kept, (array) $signatureStarts);

        $text = trim(implode("\n", $kept));
        $note = (bool) preg_match('/^#\s*notes?\b[:\s]*/i', $text, $tag);
        if ($note) {
            $text = trim(substr($text, strlen($tag[0])));
        }

        return [
            'text' => $text,
            'safe' => $cut !== null
                && $text !== ''
                && $this->onlyTrailBelow($lines, $cut)
                && ! $this->endsInQuotedHeader($kept)
                && ! preg_match(StaffReplyToken::TOKEN_PATTERN, $text),
            'note' => $note,
        ];
    }

    /**
     * Ends the reply at the first line that is exactly one of the lines the
     * sender's signature may open with (below at least one line of answer), and takes the image placeholders
     * standing right above it. Only exact, whole-line matches: a name inside
     * a sentence is part of the answer.
     *
     * @param  list<string>  $kept
     * @param  array<int, string|null>  $starts
     * @return list<string>
     */
    private function dropSignature(array $kept, array $starts): array
    {
        // Under three letters is no name to cut on ("Al", an empty field).
        $names = array_filter(
            array_map(fn (?string $start) => $this->normalizeName((string) $start), $starts),
            fn (string $name) => mb_strlen($name) >= 3,
        );
        if ($names === []) {
            return $kept;
        }

        $answered = false;
        foreach ($kept as $i => $line) {
            if ($answered && in_array($this->normalizeName($line), $names, true)) {
                $kept = array_slice($kept, 0, $i);
                while ($kept !== [] && (trim(end($kept)) === '' || preg_match(self::IMAGE_PLACEHOLDER, end($kept)))) {
                    array_pop($kept);
                }

                return $kept;
            }
            $answered = $answered || (trim($line) !== '' && ! preg_match(self::IMAGE_PLACEHOLDER, $line));
        }

        return $kept;
    }

    /** Lower case, single spaces, without the *bold* marks and trailing comma a mail client adds. */
    private function normalizeName(string $text): string
    {
        $text = trim(preg_replace('/\s+/u', ' ', $text) ?? '', " \t*_,");

        return mb_strtolower($text);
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
            if ($this->isMarker($line) || $this->startsQuotedMail($lines, $i)) {
                return $i;
            }
        }

        return null;
    }

    private function isMarker(string $line): bool
    {
        return stripos($line, self::MARKER) !== false;
    }

    /** @param  list<string>  $lines */
    private function startsQuotedMail(array $lines, int $i): bool
    {
        $line = $lines[$i];

        return str_starts_with($line, '>')                       // a quoted line
            || $this->isSignatureDelimiter($line)
            || (bool) preg_match(self::CAPTION_RULE, $line)      // -----Original Message-----
            || (bool) preg_match('/^\s*_{10,}\s*$/', $line)      // Outlook's rule above the quoted header
            || $this->startsHeaderBlock($lines, $i);
    }

    /** RFC 3676: "-- " alone on a line; everything under it is the signature. */
    private function isSignatureDelimiter(string $line): bool
    {
        return (bool) preg_match('/^-- ?$/', $line);
    }

    /**
     * Outlook quotes the original as a header block rather than with ">":
     * "From: ..." with "Sent: ...", "To: ...", "Subject: ..." under it. Only
     * the English "From:" opens one here; a block in another language is not
     * cut at but caught by endsInQuotedHeader(), because a staff member's own
     * "Host: ... / User: ... / Port: ..." list has the same shape and cutting
     * at it would publish half a reply.
     *
     * @param  list<string>  $lines
     */
    private function startsHeaderBlock(array $lines, int $i): bool
    {
        if (! preg_match('/^\s*From:\s+\S/i', $lines[$i])) {
            return false;
        }

        $followers = array_filter(
            array_slice($lines, $i + 1, self::HEADER_BLOCK_REACH),
            fn (string $next) => (bool) preg_match(self::HEADER_LINE, $next)
        );

        return count($followers) >= self::HEADER_BLOCK_MIN_FOLLOWERS;
    }

    /**
     * Is everything from the cut down to our marker (or to the end, when the
     * mail client dropped the marker) quoted mail? Words of the member of
     * staff's own down there - an answer typed between quoted lines, a second
     * paragraph under a quote - would be thrown away by the cut, and what is
     * published would be half a reply. Under a signature delimiter anything
     * goes: that is the signature.
     *
     * @param  list<string>  $lines
     */
    private function onlyTrailBelow(array $lines, int $cut): bool
    {
        if ($this->isMarker($lines[$cut]) || $this->isSignatureDelimiter($lines[$cut])) {
            return true;
        }

        foreach (array_slice($lines, $cut + 1) as $line) {
            if ($this->isMarker($line)) {
                return true;
            }

            $isTrail = trim($line) === ''
                || str_starts_with($line, '>')
                || preg_match(self::HEADER_LINE, $line)
                || preg_match(self::CAPTION_RULE, $line)
                || preg_match('/^\s*_{10,}\s*$/', $line);

            if (! $isTrail) {
                return false;
            }
        }

        return true;
    }

    /**
     * Does what is left end in something that looks like a quoted mail header
     * - two or more "Word: value" lines together, or a "wrote:" line naming an
     * address? That is a mail client's header block in a language the cut
     * does not know, sitting right above the marker; publishing it would show
     * the customer the staff member's own address.
     *
     * @param  list<string>  $kept
     */
    private function endsInQuotedHeader(array $kept): bool
    {
        $paragraph = $this->lastParagraph($kept);

        $headerLines = array_filter($paragraph, fn (string $line) => (bool) preg_match(self::HEADER_LINE, $line));

        return count($headerLines) >= 2
            || ($paragraph !== []
                && str_ends_with(rtrim(end($paragraph)), ':')
                && preg_match('/<[^>\s]+@[^>\s]+>/', implode(' ', $paragraph)));
    }

    /**
     * Drop the "On 10 Dec 2026, Support <support@...> wrote:" line a mail
     * client leaves above the quote. Recognised by shape, not by words, so it
     * works in any language: the last paragraph, a few lines at most, ending
     * in a colon and naming an address, a time or a year - which a staff
     * member's own "Please run these 2 commands:" does not.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function dropAttribution(array $lines): array
    {
        $paragraph = $this->lastParagraph($lines);

        $isAttribution = $paragraph !== []
            && count($paragraph) <= self::ATTRIBUTION_MAX_LINES
            && str_ends_with(rtrim(end($paragraph)), ':')
            && preg_match(self::ATTRIBUTION_DETAIL, implode(' ', $paragraph));

        if (! $isAttribution) {
            return $lines;
        }

        $end = count($lines);
        while ($end > 0 && trim($lines[$end - 1]) === '') {
            $end--;
        }

        return array_slice($lines, 0, $end - count($paragraph));
    }

    /**
     * The last run of non-blank lines.
     *
     * @param  list<string>  $lines
     * @return list<string>
     */
    private function lastParagraph(array $lines): array
    {
        $end = count($lines);
        while ($end > 0 && trim($lines[$end - 1]) === '') {
            $end--;
        }

        $start = $end;
        while ($start > 0 && trim($lines[$start - 1]) !== '') {
            $start--;
        }

        return array_slice($lines, $start, $end - $start);
    }
}
