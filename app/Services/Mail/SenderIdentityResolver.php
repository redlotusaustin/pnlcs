<?php

namespace App\Services\Mail;

use App\Models\Setting;

/**
 * Decides which address a piece of imported mail is *attributed* to.
 *
 * A relay under DMARC p=reject cannot put the real submitter in From: - the
 * mail would fail DMARC - so it sends as its own authorized address and carries
 * the submitter in Reply-To. The redlotusaustin.com contact form does exactly
 * this, which is why every form lead used to land as "Eddie M
 * <admin@redlotusaustin.com>" (see MAIL_IMPORT_AUDIT_2026-12-01.md, finding 2).
 *
 * Reply-To is honored only for mail that came From one of our own configured
 * relay addresses, and only when the operator has switched the policy on -
 * spam sets Reply-To freely, and for ordinary client mail From is the correct
 * identity.
 *
 * SECURITY - attribution only. The address this returns must never be used to
 * authorize anything. From: is spoofable (the pipeline does not verify DKIM),
 * so a forged relay From plus a chosen Reply-To would otherwise let anyone
 * claim a client's identity and reply into that client's ticket thread.
 * TicketMailImportService therefore keeps using from_email for
 * senderMayReply() and spends this value only on a NEW ticket's name/email and
 * the spam rate-limit key - neither of which grants authority a guest sender
 * does not already have.
 */
class SenderIdentityResolver
{
    /**
     * @param  array{from_email: string, from_name: string, reply_to_email: string, reply_to_name: string}  $mail
     * @return array{email: string, name: string, used_reply_to: bool}
     */
    public function resolve(array $mail): array
    {
        $from = [
            'email' => $mail['from_email'],
            'name' => $mail['from_name'],
            'used_reply_to' => false,
        ];

        if (! (bool) Setting::get('TicketMailHonorReplyTo', 0)) {
            return $from;
        }

        $replyTo = strtolower(trim($mail['reply_to_email'] ?? ''));

        if ($replyTo === ''
            || $replyTo === $mail['from_email']
            || ! filter_var($replyTo, FILTER_VALIDATE_EMAIL)) {
            return $from;
        }

        if (! $this->isTrustedRelay($mail['from_email'])) {
            return $from;
        }

        return [
            'email' => $replyTo,
            'name' => $mail['reply_to_name'] !== '' ? $mail['reply_to_name'] : $mail['from_name'],
            'used_reply_to' => true,
        ];
    }

    /**
     * Is this From address one of our own relays? Entries are newline- or
     * comma-separated and may be a full address (form@example.com) or a bare
     * domain (example.com / @example.com), matched case-insensitively.
     */
    private function isTrustedRelay(string $fromEmail): bool
    {
        $domain = substr((string) strrchr($fromEmail, '@'), 1);

        foreach ($this->relayEntries() as $entry) {
            if (str_contains($entry, '@') && ! str_starts_with($entry, '@')) {
                if ($entry === $fromEmail) {
                    return true;
                }

                continue;
            }

            if ($domain !== '' && ltrim($entry, '@') === $domain) {
                return true;
            }
        }

        return false;
    }

    /** @return array<int, string> */
    private function relayEntries(): array
    {
        $raw = (string) Setting::get('TicketMailReplyToRelays', '');

        return array_values(array_filter(array_map(
            fn ($entry) => strtolower(trim($entry)),
            preg_split('/[\s,]+/', $raw) ?: []
        )));
    }
}
