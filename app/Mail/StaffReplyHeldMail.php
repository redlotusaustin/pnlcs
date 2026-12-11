<?php

namespace App\Mail;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

/**
 * Tells a member of staff that the reply they emailed was not published.
 *
 * A reply whose end cannot be told from the quoted trail is kept as an
 * internal note (StaffReplyBody). Without this the sender believes the
 * customer was answered. Always addressed to the address on the staff
 * account, never to the From: of the email that was held back.
 *
 * Carries the ticket's number and title rather than the ticket itself: with a
 * ticket on board ApplyEmailTemplate would take the customer for the reader
 * and switch to the customer's language. The subject leaves the number out, so
 * an answer to this notice is not threaded onto the ticket as a customer reply.
 */
class StaffReplyHeldMail extends Mailable implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public int $ticketId,
        public string $tid,
        public string $title,
        ?string $language = null,
    ) {
        if ($language !== null && $language !== '' && $language !== 'en') {
            $this->locale($language);
        }
    }

    public function envelope(): Envelope
    {
        return new Envelope(subject: __('email.staff_reply_held.subject', ['title' => $this->title]));
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.staff-reply-held',
            with: [
                'tid' => $this->tid,
                'title' => $this->title,
                'ticketUrl' => route('admin.tickets.show', $this->ticketId),
                'companyName' => company_name(),
            ],
        );
    }
}
