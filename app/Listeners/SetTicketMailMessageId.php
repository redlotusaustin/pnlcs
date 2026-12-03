<?php

namespace App\Listeners;

use App\Mail\TicketOpenedMail;
use App\Mail\TicketReplyMail;
use App\Support\TicketMailReferences;
use Illuminate\Mail\Events\MessageSending;

/**
 * Ticket mail carries a deterministic Message-ID (<ticket-551234-r2@host>),
 * built from the ticket number and the reply's position in the thread. A
 * reply whose mail client dropped the "[Ticket #…]" subject then still names
 * our id in In-Reply-To/References, and the importer can thread it
 * (TicketMailReferences::ticketIdFrom()). Set here, on MessageSending, so
 * nothing closure-shaped rides inside a queued mailable.
 */
class SetTicketMailMessageId
{
    public function handle(MessageSending $event): void
    {
        $mailable = $event->data['laravel_mailable'] ?? null;
        $ticket = $event->data['ticket'] ?? null;

        if (! in_array($mailable, [TicketOpenedMail::class, TicketReplyMail::class], true) || ! $ticket) {
            return;
        }

        $sequence = $mailable === TicketOpenedMail::class
            ? 0
            : max(1, $ticket->replies()->count());

        $event->message->getHeaders()->remove('Message-ID');
        // IdHeader adds the angle brackets itself.
        $event->message->getHeaders()->addIdHeader('Message-ID', trim(TicketMailReferences::messageIdFor($ticket, $sequence), '<>'));

        // Second loop signal, for relays that rewrite Message-ID: this mail is
        // ours, so the importer must never ticket it (audit finding 3).
        $event->message->getHeaders()->remove(TicketMailReferences::OWN_MAIL_HEADER);
        $event->message->getHeaders()->addTextHeader(TicketMailReferences::OWN_MAIL_HEADER, '1');
    }
}
