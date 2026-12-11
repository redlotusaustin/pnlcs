<?php

namespace App\Mail;

use App\Models\Setting;
use App\Mail\Concerns\LocalizesToRecipient;
use App\Models\Ticket;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Attachment;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Support\Facades\Storage;
use Illuminate\Queue\SerializesModels;
use Illuminate\Contracts\Queue\ShouldQueue;

class TicketReplyMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;
    use LocalizesToRecipient;

    /**
     * The signed reply address of a staff copy (StaffReplyToken), null on
     * every other copy. Declared with its default rather than promoted in the
     * constructor: a job queued by a release that did not have it is restored
     * without running the constructor, and must find null here, not nothing.
     */
    public ?string $staffReplyTo = null;

    public function __construct(
        public Ticket $ticket,
        public string $replyMessage,
        public bool $isStaffReply = false,
        public ?int $replyId = null,
        ?string $staffReplyTo = null
    ) {
        $this->staffReplyTo = $staffReplyTo;
        $this->localizeTo($this->ticket);
    }

    /**
     * Departments carry their own support address; a reply that arrives from
     * the address the customer wrote to reads like part of the same thread.
     * Null when the department has none, so the global From applies.
     *
     * This sets the From header, and with no Sender or Return-Path header the
     * SMTP envelope sender with it, on every copy of the mail: the customer's
     * and the staff copies alike. A template from_email, applied later on
     * MessageSending, replaces it.
     */
    private function departmentFrom(): ?Address
    {
        $email = $this->ticket->department?->email;

        if (! $email || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return new Address($email, config('mail.from.name'));
    }

    /**
     * A staff copy answers to an address signed for that one member of staff
     * and this one ticket (StaffReplyToken), so their reply by email is
     * published as theirs. Every other copy keeps the ordinary reply address.
     *
     * @return list<Address>
     */
    private function staffReplyAddress(): array
    {
        return $this->staffReplyTo
            ? [new Address($this->staffReplyTo, config('mail.from.name'))]
            : [];
    }

    public function envelope(): Envelope
    {
        $tid = $this->ticket->tid ?? $this->ticket->id;

        $title = $this->ticket->title ?? $this->ticket->subject ?? '';

        // See TicketOpenedMail: the token the mail importer matches, the
        // customer's own words, and the "Re:" mail clients thread on.
        return new Envelope(subject: "Re: [Ticket #{$tid}] {$title}",
            from: $this->departmentFrom(),
            replyTo: $this->staffReplyAddress(),
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.ticket-reply',
            with: [
                'ticket' => $this->ticket,
                'replyMessage' => $this->replyMessage,
                'isStaffReply' => $this->isStaffReply,
                'companyName' => company_name(),
            ],
        );
    }

    /**
     * Files the staff member attached to this reply ride the email, so a
     * customer who reads by mail receives them without logging in. Inbound
     * attachments (on the customer's own messages) are not sent back: the
     * customer already has them.
     *
     * The reply is named by id rather than taken as "the latest staff reply":
     * this mail is queued, and by the time it is built a second reply may
     * exist, whose files would otherwise ride the first one's email.
     *
     * @return list<Attachment>
     */
    public function attachments(): array
    {
        if (! $this->isStaffReply || $this->replyId === null) {
            return [];
        }

        $reply = $this->ticket->replies()->find($this->replyId);

        return collect($reply?->attachmentPaths() ?? [])
            ->filter(fn (string $path) => Storage::disk('local')->exists($path))
            ->map(fn (string $path) => Attachment::fromStorageDisk('local', $path))
            ->values()
            ->all();
    }
}
