<?php

namespace App\Listeners;

use App\Services\Mail\StaffReplyBody;
use Illuminate\Mail\Events\MessageSending;

/**
 * A staff copy of a ticket email answers to an address signed for one member
 * of staff (StaffReplyToken): whoever holds that address can publish a reply
 * to the customer in their name. So this copy goes to that member of staff
 * and nobody else, and says where their reply ends.
 *
 * Registered twice (EventServiceProvider). Once straight after
 * ApplyEmailTemplate, which copies ticket mail to the customer's contacts and
 * to the operator's copy-to addresses - right for the customer's copy, a
 * handed-over signature on this one - and before the text part is made from
 * the HTML, so the marker is in both. And once more as the last listener,
 * after the addons' pre-send hook, so a copy added there comes off as well.
 * Running twice changes nothing: the marker is only placed where it is not.
 */
class ProtectStaffReplyMail
{
    public function handle(MessageSending $event): void
    {
        if (empty($event->data['staffReplyTo'])) {
            return;
        }

        $event->message->getHeaders()->remove('Cc');
        $event->message->getHeaders()->remove('Bcc');

        $this->markWhereTheReplyEnds($event);
    }

    /**
     * Put the reply marker first in the body. The importer cuts an emailed
     * reply at it (StaffReplyBody), so everything our notification said stays
     * out of what the customer is shown. Added here rather than in the views
     * because an operator's own template replaces the view entirely.
     */
    private function markWhereTheReplyEnds(MessageSending $event): void
    {
        $message = $event->message;
        $hint = __('email.ticket_reply.staff_reply_hint', ['tag' => StaffReplyBody::NOTE_TAG]);

        $html = $message->getHtmlBody();
        if (is_string($html) && $html !== '' && ! str_contains($html, StaffReplyBody::MARKER)) {
            $block = view('emails.partials.staff-reply-marker', ['marker' => StaffReplyBody::MARKER, 'hint' => $hint])->render();
            $marked = preg_replace('/<body\b[^>]*>/i', '$0'.addcslashes($block, '\\$'), $html, 1, $placed);
            $message->html($placed ? $marked : $block.$html);
        }

        $text = $message->getTextBody();
        if (is_string($text) && $text !== '' && ! str_contains($text, StaffReplyBody::MARKER)) {
            $message->text(StaffReplyBody::MARKER."\n".$hint."\n\n".$text);
        }
    }
}
