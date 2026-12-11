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

    public function __construct(
        public Ticket $ticket,
        public string $replyMessage,
        public bool $isStaffReply = false,
        public ?string $staffReplyTo = null
    ) {
        $this->localizeTo($this->ticket);
    }

        /**
     * Departments carry their own support address; a reply that arrives from
     * the address the customer wrote to reads like part of the same thread.
     * Null when the department has none, so the global From applies.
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
     * A file the staff member attached to this reply rides the email, so a
     * customer who answers by mail still receives it. Inbound attachments
     * (on the customer's own messages) are not re-sent: the customer already
     * has them.
     *
     * @return list<\Illuminate\Mail\Mailables\Attachment>
     */
    public function attachments(): array
    {
        $attachment = $this->isStaffReply
            ? $this->ticket->replies->filter(fn ($reply) => $reply->admin !== null)->last()?->attachment
            : null;

        if (! $attachment || ! Storage::disk('local')->exists($attachment)) {
            return [];
        }

        return [
            Attachment::fromStorageDisk('local', $attachment),
        ];
    }
}
