<?php

namespace App\Services;

use App\Contracts\MailboxClientInterface;
use App\Events\TicketOpened;
use App\Events\TicketReplied;
use App\Mail\StaffReplyHeldMail;
use App\Models\Admin;
use App\Models\Client;
use App\Models\Contact;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketMailLog;
use App\Models\TicketNote;
use App\Services\Mail\RawMessageParser;
use App\Services\Mail\SenderIdentityResolver;
use App\Services\Mail\StaffReplyBody;
use App\Services\Mail\StaffReplyToken;
use App\Support\TicketMailReferences;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Email → ticket pipeline (WHMCS mail import parity).
 *
 * Subject containing [Ticket #123456] appends a reply to that ticket, as does
 * an In-Reply-To/References header naming a Message-ID we wrote;
 * anything else opens a new ticket. Auto-replies and mail loops are
 * dropped, unknown senders are rejected unless the department allows them.
 *
 * Mail addressed to a signed staff reply address (StaffReplyToken) is a member
 * of staff answering a notification: published as their reply when the
 * signature holds, refused outright when it does not.
 */
class TicketMailImportService
{
    // The trailing lookahead makes the six digits a whole number. Without it
    // any longer digit run after the word Ticket - a foreign helpdesk
    // reference, an order or invoice number - matched on its first six
    // digits, so a subject carrying one attached the reply to the ticket that
    // happened to own those digits. The whitespace runs are possessive
    // because nothing that follows them can match a space: without that, a
    // subject padded with a long run of spaces enumerates the partitions of
    // that run and exhausts pcre.backtrack_limit.
    //
    // The second alternative is for translated templates. The shipped Polish
    // subjects read "[Zgłoszenie #551234]", which the word Ticket never
    // matched, so every reply to them opened a new ticket. A translated token
    // is accepted only in its full bracketed form: one word, "#", six digits.
    private const TID_PATTERN = '/(?|\[?\s*+Ticket\s*+(?:ID\s*+)?[:#]?\s*+#?\s*+(\d{6})(?!\d)\s*\]?|\[\s*+[^\s\d\[\]#]{2,40}\s*+#(\d{6})\s*+\])/i';

    private const MAX_ATTACHMENTS = 5;

    private const MAX_ATTACHMENT_BYTES = 5 * 1024 * 1024;

    private const ALLOWED_ATTACHMENT_EXT = ['jpg', 'jpeg', 'png', 'gif', 'pdf', 'txt', 'log', 'zip'];

    public function __construct(
        private MailboxClientInterface $mailbox,
        private RawMessageParser $parser,
        private TicketService $tickets,
        private SenderIdentityResolver $identity,
        private StaffReplyToken $staffTokens,
        private StaffReplyBody $staffBody,
    ) {}

    /**
     * Import every active department's mailbox.
     *
     * @return array<string, int> counters
     */
    public function importAll(): array
    {
        $totals = ['created' => 0, 'replied' => 0, 'rejected' => 0, 'skipped' => 0, 'errors' => 0];

        $departments = TicketDepartment::where('import_active', true)->get();

        foreach ($departments as $department) {
            $counters = $this->importDepartment($department);
            foreach ($counters as $key => $count) {
                $totals[$key] += $count;
            }
        }

        return $totals;
    }

    /** @return array<string, int> */
    public function importDepartment(TicketDepartment $department): array
    {
        $counters = ['created' => 0, 'replied' => 0, 'rejected' => 0, 'skipped' => 0, 'errors' => 0];

        try {
            $messages = $this->mailbox->fetchMessages($department);

            foreach ($messages as $message) {
                try {
                    $outcome = $this->importRawMessage($department, $message['raw']);
                    $counters[$outcome]++;
                    $this->mailbox->markProcessed($department, $message['uid']);
                } catch (\Throwable $e) {
                    $counters['errors']++;
                    Log::error('Mail import: message failed', [
                        'department_id' => $department->id, 'uid' => $message['uid'], 'error' => $e->getMessage(),
                    ]);
                    // Message intentionally NOT marked processed — retried next run.
                }
            }

            $department->update(['last_import_at' => now()]);
        } finally {
            $this->mailbox->disconnect();
        }

        return $counters;
    }

    /**
     * Import one raw MIME message. Returns the outcome counter key:
     * created | replied | rejected | skipped.
     */
    public function importRawMessage(TicketDepartment $department, string $raw): string
    {
        $mail = $this->parser->parse($raw);

        // Loop / auto-reply protection. Our own ticket notifications arrive back
        // in the support mailbox carrying a "[Ticket #NNNNNN]" subject, so
        // without this they would append a reply to the ticket that sent them.
        if ($mail['auto_submitted']
            || $mail['from_email'] === ''
            || preg_match('/mailer-daemon|postmaster@|no-?reply@/i', $mail['from_email'])
            || $this->isOwnMail($mail, $department)) {
            $this->log($department, $mail, 'skipped_auto');

            return 'skipped';
        }

        $client = Client::whereRaw('LOWER(email) = ?', [$mail['from_email']])->first();
        $subject = $mail['subject'] !== '' ? $mail['subject'] : '(no subject)';
        $body = $mail['body_text'] !== '' ? $mail['body_text'] : '(empty message)';

        // Reply to an existing ticket? The subject token first, then the
        // threading headers: a mail client that dropped "[Ticket #551234]"
        // still names our own Message-ID in In-Reply-To/References.
        $tid = self::tidInSubject($subject)
            ?? TicketMailReferences::ticketIdFrom($mail['in_reply_to'] ?? null, $mail['references'] ?? null);

        // Addressed to a signed staff reply address? Then it is a member of
        // staff answering a notification, or somebody pretending to be - and
        // either way it is settled here. Before any look at who it is From.
        $staffToken = $this->staffTokens->extract($mail['headers'] ?? []);
        if ($staffToken !== null) {
            return $this->importStaffReply($department, $mail, $staffToken, $tid, $body);
        }

        if ($tid !== null) {
            $ticket = Ticket::where('tid', $tid)->first();

            if ($ticket && $this->senderMayReply($ticket, $client, $mail['from_email'])) {
                $attachment = $this->storeAttachments($ticket, $mail['attachments']);

                $reply = $this->tickets->addReply($ticket, [
                    'client_id' => $ticket->client_id,
                    'message' => $body,
                ]);
                if ($attachment) {
                    $reply->update(['attachment' => $attachment]);
                }

                event(new TicketReplied($ticket->fresh(), $body, false));
                $this->log($department, $mail, "reply_added:{$ticket->tid}");

                return 'replied';
            }
            // Unknown/foreign tid → fall through and treat as a new ticket request.
        }

        if (! $client && ! $department->import_allow_unknown) {
            $this->log($department, $mail, 'rejected_unknown');

            return 'rejected';
        }

        $spam = app(TicketSpamService::class);

        // Who the mail is *from* decided authorization above. Who it is *about*
        // decides attribution here: a relay under DMARC p=reject carries the
        // real submitter in Reply-To (audit finding 2). Attribution only - see
        // SenderIdentityResolver. client_id stays keyed to the From lookup, so
        // a Reply-To can never attach a ticket to a real client account.
        $sender = $this->identity->resolve($mail);

        // Our own MX already scored this message; honoring that verdict is the
        // cheapest gate we have (audit finding 5). New tickets only - a reply
        // has to clear senderMayReply() first, so dropping a known client's
        // reply on a header costs more than it saves.
        //
        // Exempt mail from a configured relay. rspamd's SPOOF_REPLYTO fires on
        // *any* relayed form lead - it only stands down when the header From
        // equals the To address, which a form mailing support@ can never
        // satisfy - and it alone carries 6.00 of a 5.00 threshold. Honoring
        // that verdict here would reject every genuine lead, not spam: the
        // incident message scored 6.20, of which 6.30 was this rule plus
        // FORGED_SENDER and the remaining content scored -0.10. Keyword and
        // rate-limit filters below still apply to relayed mail.
        if (! $sender['used_reply_to'] && $spam->isFlaggedByMx($mail['headers'] ?? [])) {
            $this->log($department, $mail, 'rejected_mx_spam');

            return 'rejected';
        }

        // Mail is where the spam arrives. The screen that configures the
        // filters was only ever consulted on the logged-in ticket form. Keyed
        // on the resolved address so form leads no longer share one rate-limit
        // bucket and silently drop after the fifth in an hour (finding 4).
        if ($spam->isSpam($sender['email'], $subject, $body)) {
            $this->log($department, $mail, 'rejected_spam');

            return 'rejected';
        }

        $ticket = $this->tickets->createTicket([
            'department_id' => $department->id,
            'client_id' => $client?->id,
            'name' => $sender['name'] ?: ($client ? trim($client->first_name.' '.$client->last_name) : $sender['email']),
            'email' => $sender['email'],
            'title' => Str::limit($subject, 250, ''),
            'message' => $body,
            'priority' => 'medium',
        ]);

        $attachment = $this->storeAttachments($ticket, $mail['attachments']);
        if ($attachment) {
            $ticket->update(['attachment' => $attachment]);
        }

        event(new TicketOpened($ticket->fresh(), false));
        $this->log($department, $mail, "ticket_created:{$ticket->tid}", $sender['email']);

        return 'created';
    }

    /**
     * The ticket id this subject threads a reply onto, or null for none.
     *
     * A failed match is not the same as no ticket id: preg_match returns
     * false when it gives up on a subject, and treating that as "no ticket
     * id" would open a new ticket without a trace of why. Log it instead.
     */
    private static function tidInSubject(string $subject): ?string
    {
        $hit = preg_match(self::TID_PATTERN, $subject, $m);

        if ($hit === false) {
            Log::warning('Mail import: subject match aborted', ['error' => preg_last_error_msg()]);

            return null;
        }

        return $hit === 1 ? $m[1] : null;
    }

    /**
     * Would a reply carrying this subject be matched back to its ticket?
     *
     * Shared with the email template form so the warning it shows and the
     * match the importer actually makes cannot drift apart.
     */
    public static function threadsInSubject(string $subject): bool
    {
        return self::tidInSubject($subject) !== null;
    }

    /**
     * A message addressed to a signed staff reply address. Always final:
     * replied or rejected, never handed on to the customer-reply or new-ticket
     * paths. A department that accepts unknown senders would otherwise open a
     * ticket from the refused mail and alert every member of staff, and a
     * refused staff reply filed as the customer's would put staff words in the
     * customer's mouth.
     *
     * SECURITY - the signature authorizes; From: is not consulted. The ticket
     * is the one the signature names, and a subject or thread that points at a
     * different one is a refusal, not a tie to break.
     *
     * @param  array{admin_id: int, tid: string, sig: string}  $token
     * @param  string|null  $threadTid  the ticket the subject or threading headers name, if any
     */
    private function importStaffReply(TicketDepartment $department, array $mail, array $token, ?string $threadTid, string $body): string
    {
        $ticket = Ticket::where('tid', $token['tid'])->first();
        $admin = $ticket ? $this->staffTokens->verify($mail['headers'] ?? [], $ticket) : null;

        // A closed ticket takes no emailed staff reply: that is what bounds
        // how long a forwarded or stolen notification stays useful.
        if (! $admin
            || ($threadTid !== null && $threadTid !== $token['tid'])
            || strcasecmp((string) $ticket->status, 'Closed') === 0) {
            $this->log($department, $mail, "rejected_staff_token:{$token['tid']}");

            return 'rejected';
        }

        $reply = $this->staffBody->clean($body, $this->signatureStarts($admin, $mail));
        $attachments = $this->filesOfReply($mail['attachments'] ?? [], $reply['text']);

        // Asked for with "#note", or a body whose quoted trail could not be
        // told from the answer: kept for colleagues, shown to no customer.
        // The whole text when nothing clean is left, so no words are lost.
        if ($reply['note'] || ! $reply['safe']) {
            // Notes carry no files. Say so in the note rather than lose them
            // without a word: the sender still has the originals.
            $files = count($attachments);

            TicketNote::create([
                'ticket_id' => $ticket->id,
                'admin' => $admin->username,
                'message' => ($reply['text'] !== '' ? $reply['text'] : $body)
                    .($files > 0 ? "\n\n[{$files} attachment(s) on this email were not kept.]" : ''),
            ]);

            // A note that was not asked for is a reply that did not go out.
            if (! $reply['note']) {
                $this->tellStaffReplyWasHeld($admin, $ticket);
            }
            $this->log($department, $mail, ($reply['note'] ? 'staff_note_added' : 'staff_reply_held').":{$ticket->tid}:a{$admin->id}");

            return 'replied';
        }

        $attachment = $this->storeAttachments($ticket, $attachments);

        $posted = $this->tickets->addReply($ticket, [
            'admin' => $admin->username,
            'message' => $reply['text'],
        ]);
        if ($attachment) {
            $posted->update(['attachment' => $attachment]);
        }

        // isStaffReply: the customer is emailed, the department's staff are not.
        // The reply's id, so the files that came with it ride that email.
        event(new TicketReplied($ticket->fresh(), $reply['text'], true, $posted->id));
        $this->log($department, $mail, "staff_reply_added:{$ticket->tid}:a{$admin->id}");

        return 'replied';
    }

    /**
     * The lines this member of staff's email signature may open with: their
     * name on the account, the name the email was sent under, and the first
     * line of the signature saved on the account. The From: name is used for
     * this alone - it can shorten the sender's own reply and nothing else.
     *
     * @return list<string>
     */
    private function signatureStarts(Admin $admin, array $mail): array
    {
        $saved = strtok(ltrim(strip_tags((string) $admin->signature)), "\r\n");

        return array_values(array_filter([
            $admin->full_name,
            (string) ($mail['from_name'] ?? ''),
            $saved === false ? '' : $saved,
        ], fn (string $start) => trim($start) !== ''));
    }

    /**
     * The files that belong to an emailed staff reply. An inline image is
     * kept only while the reply still shows where an image sits: once the
     * signature is cut away, its logo is not a file the customer was sent.
     *
     * @param  array<int, array{filename: string, mime: string, content: string, inline?: bool}>  $attachments
     * @return array<int, array{filename: string, mime: string, content: string, inline?: bool}>
     */
    private function filesOfReply(array $attachments, string $replyText): array
    {
        $showsImage = (bool) preg_match('/\[(?:image|cid):[^\]]*\]/i', $replyText);

        return array_values(array_filter($attachments, fn (array $file) => $showsImage || ! ($file['inline'] ?? false)));
    }

    /**
     * Tell the member of staff that their emailed reply was kept as a note
     * and reached no customer. Goes to the address on their staff account,
     * never to the From: of the email - the token says who they are, the
     * envelope does not. A failure to queue it must not lose the note.
     */
    private function tellStaffReplyWasHeld(Admin $admin, Ticket $ticket): void
    {
        if (! filter_var((string) $admin->email, FILTER_VALIDATE_EMAIL)) {
            Log::warning('Held staff reply: no usable address to tell the sender.', ['admin' => $admin->id, 'ticket' => $ticket->tid]);

            return;
        }

        try {
            Mail::to($admin->email)->queue(new StaffReplyHeldMail(
                (int) $ticket->id, (string) $ticket->tid, (string) $ticket->title, $admin->language ?: null,
            ));
        } catch (\Throwable $e) {
            Log::error('Held staff reply: the notice could not be queued.', ['admin' => $admin->id, 'ticket' => $ticket->tid, 'error' => $e->getMessage()]);
        }
    }

    /**
     * Is this message one we sent? Matches the deterministic Message-ID we mint
     * for ticket mail, the header we stamp beside it, and the department's own
     * addresses.
     *
     * Intentionally does NOT treat "From our own domain" as a loop: the
     * contact form sends as an address on our domain, and skipping that would
     * discard every form lead.
     */
    private function isOwnMail(array $mail, TicketDepartment $department): bool
    {
        if (TicketMailReferences::isOwnMessageId($mail['message_id'] ?? null)) {
            return true;
        }

        $ownHeader = strtolower(TicketMailReferences::OWN_MAIL_HEADER);
        if (trim((string) ($mail['headers'][$ownHeader] ?? '')) !== '') {
            return true;
        }

        foreach ([$department->email, $department->import_username] as $ours) {
            if ($ours && strcasecmp($mail['from_email'], (string) $ours) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * A reply is accepted when the sender owns the ticket (same client) or
     * the sender address matches the ticket's email.
     */
    private function senderMayReply(Ticket $ticket, ?Client $client, string $fromEmail): bool
    {
        if ($client && $ticket->client_id && $ticket->client_id === $client->id) {
            return true;
        }

        if (strcasecmp((string) $ticket->email, $fromEmail) === 0) {
            return true;
        }

        // A colleague on the same account: support mail is copied to the
        // contacts who asked for it, and an answer from one of them belongs on
        // the thread rather than in a ticket of its own.
        return $ticket->client_id
            && Contact::where('client_id', $ticket->client_id)
                ->whereRaw('LOWER(email) = ?', [strtolower($fromEmail)])
                ->exists();
    }

    /**
     * Store safe attachments under ticket-attachments/{id}; returns the
     * comma-separated path list (matches TicketController convention).
     */
    private function storeAttachments(Ticket $ticket, array $attachments): ?string
    {
        $stored = [];

        foreach (array_slice($attachments, 0, self::MAX_ATTACHMENTS) as $attachment) {
            $ext = strtolower(pathinfo($attachment['filename'], PATHINFO_EXTENSION));
            if (! in_array($ext, self::ALLOWED_ATTACHMENT_EXT, true)) {
                continue;
            }
            if (strlen($attachment['content']) > self::MAX_ATTACHMENT_BYTES || $attachment['content'] === '') {
                continue;
            }

            $safeName = Str::random(20).'.'.$ext;
            $path = "ticket-attachments/{$ticket->id}/{$safeName}";
            Storage::disk('local')->put($path, $attachment['content']);
            $stored[] = $path;
        }

        return $stored ? implode(',', $stored) : null;
    }

    /**
     * @param  string|null  $email  the resolved sender, when it differs from
     *                              From - so the log names the real lead.
     */
    private function log(TicketDepartment $department, array $mail, string $status, ?string $email = null): void
    {
        try {
            TicketMailLog::create([
                'date' => now(),
                'to' => $department->email ?: $department->import_username,
                'name' => Str::limit((string) $mail['from_name'], 250, ''),
                'email' => Str::limit($email ?? (string) $mail['from_email'], 250, ''),
                'subject' => Str::limit((string) $mail['subject'], 250, ''),
                'message' => Str::limit((string) $mail['body_text'], 5000),
                'status' => $status,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Mail import: log write failed: '.$e->getMessage());
        }
    }
}
