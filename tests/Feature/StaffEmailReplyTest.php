<?php

use App\Events\TicketOpened;
use App\Events\TicketReplied;
use App\Listeners\ApplyEmailTemplate;
use App\Mail\StaffReplyHeldMail;
use App\Mail\TicketOpenedMail;
use App\Mail\TicketReplyMail;
use App\Models\Admin;
use App\Models\AdminRole;
use App\Models\Client;
use App\Models\Contact;
use App\Models\EmailTemplate;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketMailLog;
use App\Models\TicketNote;
use App\Models\TicketReply;
use App\Services\Mail\StaffReplyBody;
use App\Services\Mail\StaffReplyToken;
use App\Services\TicketMailImportService;
use App\Support\TicketMailReferences;
use Illuminate\Mail\Events\MessageSent;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;

/*
 * Answering a ticket by replying to its notification email.
 *
 * Staff were already emailed about the tickets of their department; replying
 * to that email was either lost or opened a junk ticket. Each staff copy now
 * answers to an address signed for that one member of staff and that one
 * ticket, and mail arriving at it is published as their reply.
 *
 * The signature is the whole authorization. From: is spoofable and staff
 * addresses are public, so nothing here may come to depend on who a message
 * says it is from.
 */

function serAdmin(TicketDepartment $department, array $attributes = []): Admin
{
    return Admin::factory()->create(array_merge([
        'role_id' => AdminRole::factory()->fullAdmin()->create()->id,
        'username' => 'agent'.uniqid(),
        'email' => 'agent'.uniqid().'@staff.example.test',
        'is_disabled' => false,
        'ticket_notifications' => true,
        'support_departments' => [$department->id],
    ], $attributes));
}

function serTicket(TicketDepartment $department, array $attributes = []): Ticket
{
    return Ticket::create(array_merge([
        'tid' => (string) random_int(100000, 999999),
        'department_id' => $department->id,
        'client_id' => Client::factory()->create(['email' => 'aylin'.uniqid().'@example.test'])->id,
        'name' => 'Aylin Kaya',
        'email' => 'aylin@example.test',
        'title' => 'Mail delivery is failing',
        'message' => 'Nothing leaves the server.',
        'status' => 'Open',
        'priority' => 'medium',
        'last_reply' => now(),
    ], $attributes));
}

/** A staff member's reply as their mail client would send it: To the signed address, quoting our notification. */
function serReplyMail(string $to, Ticket $ticket, string $text, array $overrides = []): string
{
    $headers = array_merge([
        'Delivered-To' => $to,
        'From' => 'Jane Agent <jane@staff.example.test>',
        'To' => "Support <{$to}>",
        'Subject' => "Re: [Ticket #{$ticket->tid}] {$ticket->title}",
        'Message-ID' => '<'.uniqid().'@staff.example.test>',
        'Content-Type' => 'text/plain; charset=UTF-8',
    ], $overrides);

    $raw = '';
    foreach (array_filter($headers, fn ($value) => $value !== null) as $name => $value) {
        $raw .= "{$name}: {$value}\r\n";
    }

    return $raw."\r\n".$text."\r\n";
}

function serQuoted(string $text): string
{
    return $text."\n\nOn Thu, Dec 10, 2026 at 3:04 PM Support <support@pnlcs-test.com> wrote:\n\n"
        .'> '.StaffReplyBody::MARKER."\n> A new support ticket has been opened.\n> Nothing leaves the server.";
}

function serImport(string $raw): string
{
    return app(TicketMailImportService::class)->importRawMessage(test()->department, $raw);
}

/** @return list<TicketOpenedMail|TicketReplyMail> the queued copies of a ticket mail, by recipient address */
function serQueued(string $mailable): array
{
    $byAddress = [];
    Mail::assertQueued($mailable, function ($mail) use (&$byAddress) {
        $byAddress[$mail->to[0]['address']] = $mail;

        return true;
    });

    return $byAddress;
}

beforeEach(function () {
    Mail::fake();
    Setting::set('Email', 'office@example.test', 'general');
    Setting::set(StaffReplyToken::SETTING, '1');

    $this->department = TicketDepartment::factory()->create([
        'email' => 'support@pnlcs-test.com',
        'import_active' => true,
        // The live department accepts unknown senders, which is what makes a
        // refused staff reply dangerous to hand on: it would open a ticket.
        'import_allow_unknown' => true,
    ]);
    $this->admin = serAdmin($this->department);
    $this->ticket = serTicket($this->department);
    $this->replyTo = app(StaffReplyToken::class)->issue($this->admin, $this->ticket);
});

// ---------------------------------------------------------------------------
// Outbound: who gets a signed reply address
// ---------------------------------------------------------------------------

it('signs the reply address of each staff copy of a new ticket, and of no other copy', function () {
    $colleague = serAdmin($this->department);

    event(new TicketOpened($this->ticket));

    $queued = serQueued(TicketOpenedMail::class);

    expect($queued[$this->admin->email]->staffReplyTo)->toBe($this->replyTo)
        ->and($queued[$colleague->email]->staffReplyTo)->toBe(app(StaffReplyToken::class)->issue($colleague, $this->ticket))
        ->and($queued[$colleague->email]->staffReplyTo)->not->toBe($this->replyTo)
        ->and($queued['office@example.test']->staffReplyTo)->toBeNull()
        ->and($queued['aylin@example.test']->staffReplyTo)->toBeNull();
});

it('signs the reply address of each staff copy of a customer reply, and of no other copy', function () {
    event(new TicketReplied($this->ticket, 'Still failing.', false));

    $queued = serQueued(TicketReplyMail::class);

    expect($queued[$this->admin->email]->staffReplyTo)->toBe($this->replyTo)
        ->and($queued['office@example.test']->staffReplyTo)->toBeNull();
});

it('puts the signed address in Reply-To', function () {
    $mail = new TicketReplyMail($this->ticket, 'Still failing.', false, staffReplyTo: $this->replyTo);

    $mail->assertHasReplyTo($this->replyTo);
    expect((new TicketReplyMail($this->ticket, 'Still failing.', false))->envelope()->replyTo)->toBe([]);
});

it('signs nothing while the feature is off, or for a department without an address', function () {
    Setting::set(StaffReplyToken::SETTING, '0');
    event(new TicketOpened($this->ticket));
    expect(serQueued(TicketOpenedMail::class)[$this->admin->email]->staffReplyTo)->toBeNull();

    Setting::set(StaffReplyToken::SETTING, '1');
    $this->department->update(['email' => null]);
    event(new TicketReplied($this->ticket->fresh(), 'Still failing.', false));
    expect(serQueued(TicketReplyMail::class)[$this->admin->email]->staffReplyTo)->toBeNull();
});

it('sends a staff copy to that member of staff alone, marked where the reply ends', function () {
    // Everything that copies ticket mail to somebody else is switched on: a
    // contact who takes support mail, the copy-everything address and the
    // template's own copy-to. Any of them would receive the signature.
    Mail::swap(new MailManager(app()));
    EmailTemplate::updateOrCreate(['name' => 'Support Ticket Reply', 'language' => 'en'], [
        'type' => 'support', 'subject' => '', 'message' => '', 'disabled' => false, 'custom' => false, 'copy_to' => 'archive@example.test',
    ]);
    Setting::set(ApplyEmailTemplate::COPY_SETTING, 'everything@example.test');
    Contact::factory()->create(['client_id' => $this->ticket->client_id, 'email' => 'colleague@example.test', 'support_emails' => true]);

    $sent = [];
    Event::listen(MessageSent::class, function (MessageSent $event) use (&$sent) {
        $sent[$event->message->getTo()[0]->getAddress()] = $event->message;
    });

    Mail::to($this->admin->email)->send(new TicketReplyMail($this->ticket, 'Still failing.', false, staffReplyTo: $this->replyTo));
    Mail::to('aylin@example.test')->send(new TicketReplyMail($this->ticket, 'We are on it.', true));

    $staff = $sent[$this->admin->email];
    expect($staff->getReplyTo()[0]->getAddress())->toBe($this->replyTo)
        ->and($staff->getCc())->toBe([])
        ->and($staff->getBcc())->toBe([])
        ->and($staff->getHtmlBody())->toMatch('/<body[^>]*>\s*<p[^>]*>'.preg_quote(StaffReplyBody::MARKER, '/').'/')
        ->and(ltrim($staff->getTextBody()))->toStartWith(StaffReplyBody::MARKER);

    // The customer's copy is untouched: no signature, no marker, its copies kept.
    $customer = $sent['aylin@example.test'];
    expect($customer->getReplyTo())->toBe([])
        ->and($customer->getHtmlBody())->not->toContain(StaffReplyBody::MARKER)
        ->and(array_map(fn ($a) => $a->getAddress(), $customer->getCc()))->toBe(['colleague@example.test'])
        ->and(array_map(fn ($a) => $a->getAddress(), $customer->getBcc()))->toEqualCanonicalizing(['everything@example.test', 'archive@example.test']);
});

// ---------------------------------------------------------------------------
// Inbound: a valid signature publishes a staff reply
// ---------------------------------------------------------------------------

it('publishes an emailed staff reply as that member of staff, and tells the customer only', function () {
    $outcome = serImport(serReplyMail($this->replyTo, $this->ticket, serQuoted('Restarted the mail service, it is delivering again.')));

    $reply = TicketReply::where('ticket_id', $this->ticket->id)->sole();

    expect($outcome)->toBe('replied')
        ->and($reply->admin)->toBe($this->admin->username)
        ->and($reply->message)->toBe('Restarted the mail service, it is delivering again.')
        ->and($this->ticket->fresh()->status)->toBe('Answered')
        ->and(TicketMailLog::latest('id')->first()->status)->toBe("staff_reply_added:{$this->ticket->tid}:a{$this->admin->id}");

    $queued = serQueued(TicketReplyMail::class);
    expect(array_keys($queued))->toBe(['aylin@example.test'])
        ->and($queued['aylin@example.test']->isStaffReply)->toBeTrue()
        ->and($queued['aylin@example.test']->replyMessage)->toBe('Restarted the mail service, it is delivering again.')
        ->and($queued['aylin@example.test']->staffReplyTo)->toBeNull();
});

it('goes by the signature, not by who the reply says it is from', function () {
    $outcome = serImport(serReplyMail($this->replyTo, $this->ticket, serQuoted('Sent from my other address.'), [
        'From' => 'Somebody Else <someone@elsewhere.example.test>',
    ]));

    expect($outcome)->toBe('replied')
        ->and(TicketReply::where('ticket_id', $this->ticket->id)->sole()->admin)->toBe($this->admin->username);
});

it('does not take a staff address in From for a staff reply', function () {
    $this->department->update(['import_allow_unknown' => false]);

    $outcome = serImport(serReplyMail('support@pnlcs-test.com', $this->ticket, serQuoted('Forged.'), [
        'From' => "Agent <{$this->admin->email}>",
    ]));

    expect($outcome)->toBe('rejected')
        ->and(TicketReply::where('ticket_id', $this->ticket->id)->count())->toBe(0)
        ->and($this->ticket->fresh()->status)->toBe('Open');
});

it('finds the ticket through the signature when the subject lost its number', function () {
    $outcome = serImport(serReplyMail($this->replyTo, $this->ticket, serQuoted('Fixed.'), ['Subject' => 'Re: your problem']));

    expect($outcome)->toBe('replied')
        ->and(TicketReply::where('ticket_id', $this->ticket->id)->sole()->message)->toBe('Fixed.');
});

it('keeps the attachments of an emailed staff reply', function () {
    Storage::fake('local');

    $raw = "Delivered-To: {$this->replyTo}\r\n"
        ."From: Jane Agent <jane@staff.example.test>\r\n"
        ."To: {$this->replyTo}\r\n"
        ."Subject: Re: [Ticket #{$this->ticket->tid}] Mail delivery is failing\r\n"
        ."Content-Type: multipart/mixed; boundary=\"OUTER\"\r\n\r\n"
        ."--OUTER\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n"
        .serQuoted('The log is attached.')."\r\n"
        ."--OUTER\r\nContent-Type: text/plain; name=\"mail.log\"\r\n"
        ."Content-Disposition: attachment; filename=\"mail.log\"\r\n"
        ."Content-Transfer-Encoding: base64\r\n\r\n"
        .chunk_split(base64_encode('status=sent'))."\r\n--OUTER--\r\n";

    expect(serImport($raw))->toBe('replied');

    $reply = TicketReply::where('ticket_id', $this->ticket->id)->sole();
    expect($reply->message)->toBe('The log is attached.')
        ->and($reply->attachment)->toStartWith("ticket-attachments/{$this->ticket->id}/")
        ->and(Storage::disk('local')->get($reply->attachment))->toBe('status=sent');
});

// ---------------------------------------------------------------------------
// Inbound: internal notes
// ---------------------------------------------------------------------------

it('files a reply that starts with #note as an internal note and emails nobody', function () {
    $outcome = serImport(serReplyMail($this->replyTo, $this->ticket, serQuoted("#note\nCustomer phoned, waiting on the registrar.")));

    $note = TicketNote::where('ticket_id', $this->ticket->id)->sole();

    expect($outcome)->toBe('replied')
        ->and($note->admin)->toBe($this->admin->username)
        ->and($note->message)->toBe('Customer phoned, waiting on the registrar.')
        ->and(TicketReply::where('ticket_id', $this->ticket->id)->count())->toBe(0)
        ->and($this->ticket->fresh()->status)->toBe('Open')
        ->and(TicketMailLog::latest('id')->first()->status)->toBe("staff_note_added:{$this->ticket->tid}:a{$this->admin->id}");

    Mail::assertNothingQueued();
});

it('keeps a reply it cannot clean as an internal note instead of showing it to the customer', function () {
    $body = "Fixed.\n\nAcme Hosting\nA new support ticket has been opened.\nNothing leaves the server.";

    $outcome = serImport(serReplyMail($this->replyTo, $this->ticket, $body));

    expect($outcome)->toBe('replied')
        ->and(TicketNote::where('ticket_id', $this->ticket->id)->sole()->message)->toBe($body)
        ->and(TicketReply::where('ticket_id', $this->ticket->id)->count())->toBe(0);

    // The customer hears nothing; only the sender is told.
    Mail::assertNotQueued(TicketReplyMail::class);
    Mail::assertQueuedCount(1);
});

// ---------------------------------------------------------------------------
// Inbound: a token that does not hold is refused, and goes no further
// ---------------------------------------------------------------------------

it('refuses a reply whose token does not hold: nothing posted, no ticket opened', function (Closure $mail) {
    $raw = $mail();
    $tickets = Ticket::count();

    $outcome = serImport($raw);

    expect($outcome)->toBe('rejected')
        ->and(Ticket::count())->toBe($tickets)
        ->and(TicketReply::count())->toBe(0)
        ->and(TicketNote::count())->toBe(0)
        ->and($this->ticket->fresh()->status)->toBe($this->ticket->status)
        ->and(TicketMailLog::latest('id')->first()->status)->toStartWith('rejected_staff_token:');

    Mail::assertNothingQueued();
})->with([
    'a tampered signature' => [fn () => serReplyMail(
        preg_replace('/[0-9a-f]{4}@/', 'zzzz@', test()->replyTo), test()->ticket, serQuoted('Forged.')
    )],
    'a truncated signature' => [fn () => serReplyMail(
        preg_replace('/[0-9a-f]{8}@/', '@', test()->replyTo), test()->ticket, serQuoted('Mangled.')
    )],
    'a guessed signature under a staff From' => [fn () => serReplyMail(
        'support+a'.test()->admin->id.'.'.test()->ticket->tid.'.deadbeefdeadbeef@pnlcs-test.com', test()->ticket, serQuoted('Forged.'),
        ['From' => 'Agent <'.test()->admin->email.'>']
    )],
    'a signature for a member of staff who does not exist' => [fn () => serReplyMail(
        'support+a999999.'.test()->ticket->tid.'.deadbeefdeadbeef@pnlcs-test.com', test()->ticket, serQuoted('Forged.')
    )],
    'a ticket number that does not exist' => [fn () => serReplyMail(
        'support+a'.test()->admin->id.'.000001.deadbeefdeadbeef@pnlcs-test.com', test()->ticket, serQuoted('Forged.'), ['Subject' => 'Hello']
    )],
    'a valid token under the subject of another ticket' => [function () {
        $other = serTicket(test()->department);

        return serReplyMail(test()->replyTo, $other, serQuoted('Wrong thread.'));
    }],
    'a disabled member of staff' => [function () {
        test()->admin->update(['is_disabled' => true]);

        return serReplyMail(test()->replyTo, test()->ticket, serQuoted('I left last month.'));
    }],
    'a closed ticket' => [function () {
        test()->ticket->update(['status' => 'Closed']);
        test()->ticket->refresh();

        return serReplyMail(test()->replyTo, test()->ticket, serQuoted('One more thing.'));
    }],
    'the feature switched off after the notification went out' => [function () {
        Setting::set(StaffReplyToken::SETTING, '0');

        return serReplyMail(test()->replyTo, test()->ticket, serQuoted('Too late.'));
    }],
]);

// ---------------------------------------------------------------------------
// Mail without a token is handled exactly as before
// ---------------------------------------------------------------------------

it('still files a customer reply by email as the customer, and tells the staff', function () {
    $outcome = serImport(serReplyMail('support@pnlcs-test.com', $this->ticket, 'Still failing.', [
        'From' => 'Aylin Kaya <aylin@example.test>',
    ]));

    $reply = TicketReply::where('ticket_id', $this->ticket->id)->sole();

    expect($outcome)->toBe('replied')
        ->and($reply->admin)->toBeEmpty()
        ->and($reply->client_id)->toBe($this->ticket->client_id)
        ->and($this->ticket->fresh()->status)->toBe('Customer-Reply')
        ->and(TicketMailLog::latest('id')->first()->status)->toBe("reply_added:{$this->ticket->tid}");

    $queued = serQueued(TicketReplyMail::class);
    expect(array_keys($queued))->toEqualCanonicalizing(['office@example.test', $this->admin->email])
        ->and($queued[$this->admin->email]->isStaffReply)->toBeFalse();
});

it('still opens a ticket for an unknown sender who wrote to the plain address', function () {
    $tickets = Ticket::count();

    $outcome = serImport(serReplyMail('support@pnlcs-test.com', $this->ticket, 'Do you sell hosting?', [
        'From' => 'New Lead <lead@elsewhere.example.test>',
        'Subject' => 'A question',
    ]));

    expect($outcome)->toBe('created')
        ->and(Ticket::count())->toBe($tickets + 1);
});

it('does not mistake a plus address of the sender\'s own for a token', function () {
    $outcome = serImport(serReplyMail('support+billing@pnlcs-test.com', $this->ticket, 'Still failing.', [
        'From' => 'Aylin Kaya <aylin@example.test>',
    ]));

    expect($outcome)->toBe('replied')
        ->and(TicketReply::where('ticket_id', $this->ticket->id)->sole()->client_id)->toBe($this->ticket->client_id);
});

// ---------------------------------------------------------------------------
// The switch on the settings screen
// ---------------------------------------------------------------------------

it('is off until an operator switches it on', function () {
    Setting::where('setting', StaffReplyToken::SETTING)->delete();

    expect(app(StaffReplyToken::class)->enabled())->toBeFalse()
        ->and(app(StaffReplyToken::class)->issue($this->admin, $this->ticket))->toBeNull();
});

it('is switched on and off from the mail settings', function () {
    Setting::where('setting', StaffReplyToken::SETTING)->delete();
    $actor = serAdmin($this->department);

    $this->actingAs($actor, 'admin')->get(route('admin.settings.general'))
        ->assertOk()
        ->assertSee(__('admin.settings.ticket_staff_email_reply'))
        ->assertSee('name="'.StaffReplyToken::SETTING.'" value="1" >', escape: false);

    $this->actingAs($actor, 'admin')->post(route('admin.settings.general.update'), [StaffReplyToken::SETTING => '1'])
        ->assertSessionHasNoErrors();
    expect(app(StaffReplyToken::class)->enabled())->toBeTrue();

    $this->actingAs($actor, 'admin')->get(route('admin.settings.general'))
        ->assertSee('name="'.StaffReplyToken::SETTING.'" value="1" checked>', escape: false);

    $this->actingAs($actor, 'admin')->post(route('admin.settings.general.update'), [StaffReplyToken::SETTING => '0'])
        ->assertSessionHasNoErrors();
    expect(app(StaffReplyToken::class)->enabled())->toBeFalse();

    $this->actingAs($actor, 'admin')->post(route('admin.settings.general.update'), [StaffReplyToken::SETTING => 'yes'])
        ->assertSessionHasErrors(StaffReplyToken::SETTING);
});

// ---------------------------------------------------------------------------
// Who may answer is asked again when the reply arrives
// ---------------------------------------------------------------------------

it('refuses the reply of staff taken off the department after the notification went out', function () {
    $this->admin->update(['support_departments' => []]);
    $tickets = Ticket::count();

    $outcome = serImport(serReplyMail($this->replyTo, $this->ticket, serQuoted('I moved to billing last week.')));

    expect($outcome)->toBe('rejected')
        ->and(Ticket::count())->toBe($tickets)
        ->and(TicketReply::count())->toBe(0)
        ->and(TicketMailLog::latest('id')->first()->status)->toBe("rejected_staff_token:{$this->ticket->tid}");

    Mail::assertNothingQueued();
});

it('refuses the reply of staff whose role no longer lets them answer tickets', function () {
    $this->admin->update(['role_id' => AdminRole::factory()->create(['is_full_admin' => false, 'permissions' => ['list_tickets']])->id]);

    expect(serImport(serReplyMail($this->replyTo, $this->ticket, serQuoted('Read-only now.'))))->toBe('rejected')
        ->and(TicketReply::count())->toBe(0);
});

it('still notifies staff who may not answer tickets, without a signed address', function () {
    $viewer = serAdmin($this->department, [
        'role_id' => AdminRole::factory()->create(['is_full_admin' => false, 'permissions' => ['list_tickets']])->id,
    ]);

    event(new TicketOpened($this->ticket));

    $queued = serQueued(TicketOpenedMail::class);
    expect($queued[$viewer->email]->staffReplyTo)->toBeNull()
        ->and($queued[$this->admin->email]->staffReplyTo)->toBe($this->replyTo);
});

// ---------------------------------------------------------------------------
// Edges the review found
// ---------------------------------------------------------------------------

it('protects and marks the staff copy of a new-ticket mail as well', function () {
    Mail::swap(new MailManager(app()));
    Setting::set(ApplyEmailTemplate::COPY_SETTING, 'everything@example.test');

    $sent = [];
    Event::listen(MessageSent::class, function (MessageSent $event) use (&$sent) {
        $sent[] = $event->message;
    });

    Mail::to($this->admin->email)->send(new TicketOpenedMail($this->ticket, true, staffReplyTo: $this->replyTo));

    expect($sent)->toHaveCount(1)
        ->and($sent[0]->getReplyTo()[0]->getAddress())->toBe($this->replyTo)
        ->and($sent[0]->getBcc())->toBe([])
        ->and(substr_count($sent[0]->getHtmlBody(), StaffReplyBody::MARKER))->toBe(1)
        ->and(substr_count($sent[0]->getTextBody(), StaffReplyBody::MARKER))->toBe(1);
});

it('restores a ticket mail queued before this release', function () {
    // Unserializing skips the constructor; the property must still be there.
    foreach ([TicketOpenedMail::class, TicketReplyMail::class] as $class) {
        $restored = (new ReflectionClass($class))->newInstanceWithoutConstructor();

        expect($restored->staffReplyTo)->toBeNull();
    }
});

it('sends the customer every file of an emailed staff reply', function () {
    Storage::fake('local');
    Storage::disk('local')->put("ticket-attachments/{$this->ticket->id}/a.log", 'one');
    Storage::disk('local')->put("ticket-attachments/{$this->ticket->id}/b.log", 'two');

    $reply = TicketReply::create([
        'ticket_id' => $this->ticket->id,
        'admin' => $this->admin->username,
        'message' => 'Both logs attached.',
        'attachment' => "ticket-attachments/{$this->ticket->id}/a.log,ticket-attachments/{$this->ticket->id}/b.log",
    ]);

    expect((new TicketReplyMail($this->ticket->fresh(), 'Both logs attached.', true, $reply->id))->attachments())->toHaveCount(2);
});

it('says so in the note when a note-bound email carried files', function () {
    $raw = "Delivered-To: {$this->replyTo}\r\n"
        ."From: Jane Agent <jane@staff.example.test>\r\n"
        ."To: {$this->replyTo}\r\n"
        ."Subject: Re: [Ticket #{$this->ticket->tid}] Mail delivery is failing\r\n"
        ."Content-Type: multipart/mixed; boundary=\"OUTER\"\r\n\r\n"
        ."--OUTER\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n"
        .serQuoted("#note\nSee the log.")."\r\n"
        ."--OUTER\r\nContent-Type: text/plain; name=\"mail.log\"\r\n"
        ."Content-Disposition: attachment; filename=\"mail.log\"\r\n"
        ."Content-Transfer-Encoding: base64\r\n\r\n"
        .chunk_split(base64_encode('status=sent'))."\r\n--OUTER--\r\n";

    expect(serImport($raw))->toBe('replied')
        ->and(TicketNote::where('ticket_id', $this->ticket->id)->sole()->message)
        ->toBe("See the log.\n\n[1 attachment(s) on this email were not kept.]");
});

it('files a customer mail copied to somebody\'s own plus address as before', function () {
    $outcome = serImport(serReplyMail('support@pnlcs-test.com', $this->ticket, 'Still failing.', [
        'From' => 'Aylin Kaya <aylin@example.test>',
        'Cc' => 'ops+a2026.12@corp.example.test',
    ]));

    expect($outcome)->toBe('replied')
        ->and(TicketReply::where('ticket_id', $this->ticket->id)->sole()->client_id)->toBe($this->ticket->client_id);
});

// ---------------------------------------------------------------------------
// A reply held back as a note tells its sender
// ---------------------------------------------------------------------------

it('tells the member of staff, at their account address, that a held reply was not sent', function () {
    $raw = serReplyMail($this->replyTo, $this->ticket, 'Restarted the queue, all good now.', [
        'From' => 'Somebody Else <elsewhere@other.example.test>',
    ]);

    expect(serImport($raw))->toBe('replied')
        ->and(TicketNote::where('ticket_id', $this->ticket->id)->count())->toBe(1)
        ->and(TicketReply::where('ticket_id', $this->ticket->id)->count())->toBe(0)
        ->and(TicketMailLog::latest('id')->first()->status)->toBe("staff_reply_held:{$this->ticket->tid}:a{$this->admin->id}");

    Mail::assertQueued(StaffReplyHeldMail::class, fn (StaffReplyHeldMail $mail) => $mail->hasTo($this->admin->email)
        && ! $mail->hasTo('elsewhere@other.example.test')
        && $mail->tid === (string) $this->ticket->tid);
    Mail::assertQueuedCount(1);
});

it('writes the notice so that an answer to it is not threaded onto the ticket', function () {
    $mail = new StaffReplyHeldMail($this->ticket->id, (string) $this->ticket->tid, $this->ticket->title);
    $html = $mail->render();

    expect($mail->envelope()->subject)->toContain($this->ticket->title)
        ->not->toContain((string) $this->ticket->tid)
        ->and($html)->toContain('#'.$this->ticket->tid)
        ->toContain(route('admin.tickets.show', $this->ticket->id))
        ->not->toMatch(StaffReplyToken::TOKEN_PATTERN);
});

it('writes the notice in the language of the member of staff', function () {
    $mail = new StaffReplyHeldMail($this->ticket->id, (string) $this->ticket->tid, 'Titel', 'de');

    expect($mail->locale)->toBe('de')
        ->and(trans('email.staff_reply_held.subject', ['title' => 'Titel'], 'de'))->toStartWith('Ihre Antwort');
});

it('does not send the notice when staff has no usable address', function () {
    $this->admin->forceFill(['email' => 'not-an-address'])->saveQuietly();

    expect(serImport(serReplyMail($this->replyTo, $this->ticket, 'No cut anywhere.')))->toBe('replied')
        ->and(TicketNote::where('ticket_id', $this->ticket->id)->count())->toBe(1);

    Mail::assertNothingQueued();
});

// ---------------------------------------------------------------------------
// Ticket mail carries our Message-ID (the listener read the wrong key)
// ---------------------------------------------------------------------------

it('stamps ticket mail with its own Message-ID and loop header, one id per recipient', function () {
    Mail::swap(new MailManager(app()));

    $sent = [];
    Event::listen(MessageSent::class, function (MessageSent $event) use (&$sent) {
        $sent[] = $event->message;
    });

    Mail::to('customer@example.test')->send(new TicketOpenedMail($this->ticket));
    Mail::to($this->admin->email)->send(new TicketOpenedMail($this->ticket, true, staffReplyTo: $this->replyTo));

    $ids = array_map(fn ($message) => $message->getHeaders()->get('Message-ID')->getBodyAsString(), $sent);
    $host = preg_quote(parse_url((string) config('app.url'), PHP_URL_HOST), '/');

    expect($ids)->toHaveCount(2)
        ->and($ids[0])->toMatch("/^<ticket-{$this->ticket->tid}-r0\\.[0-9a-f]{8}@{$host}>$/")
        ->and($ids[1])->not->toBe($ids[0])
        ->and(TicketMailReferences::isOwnMessageId($ids[0]))->toBeTrue()
        ->and(TicketMailReferences::ticketIdFrom($ids[1]))->toBe((string) $this->ticket->tid)
        ->and($sent[0]->getHeaders()->get(TicketMailReferences::OWN_MAIL_HEADER)->getBodyAsString())->toBe('1');
});

it('threads a staff reply by our Message-ID and skips our own mail coming back', function () {
    $ours = TicketMailReferences::messageIdFor($this->ticket, 0, $this->admin->email);

    $reply = serReplyMail($this->replyTo, $this->ticket, serQuoted('Fixed.'), ['Subject' => 'Re: no number here', 'In-Reply-To' => $ours]);
    $loop = serReplyMail('support@pnlcs-test.com', $this->ticket, 'notification body', ['Message-ID' => $ours]);

    expect(serImport($reply))->toBe('replied')
        ->and(TicketReply::where('ticket_id', $this->ticket->id)->sole()->admin)->toBe($this->admin->username)
        ->and(serImport($loop))->toBe('skipped');
});

it('leaves other mail without a ticket Message-ID', function () {
    Mail::swap(new MailManager(app()));

    $sent = [];
    Event::listen(MessageSent::class, function (MessageSent $event) use (&$sent) {
        $sent[] = $event->message;
    });

    Mail::to($this->admin->email)->send(new StaffReplyHeldMail($this->ticket->id, (string) $this->ticket->tid, $this->ticket->title));

    expect($sent[0]->getHeaders()->has(TicketMailReferences::OWN_MAIL_HEADER))->toBeFalse()
        ->and($sent[0]->getHeaders()->get('Message-ID')?->getBodyAsString() ?? '')->not->toContain('ticket-');
});

// ---------------------------------------------------------------------------
// The sender's signature and its logo stay out of the published reply
// ---------------------------------------------------------------------------

function serMultipart(string $to, Ticket $ticket, string $text, array $parts): string
{
    $raw = "Delivered-To: {$to}\r\nFrom: Jane Agent <jane@staff.example.test>\r\nTo: {$to}\r\n"
        ."Subject: Re: [Ticket #{$ticket->tid}] Mail delivery is failing\r\n"
        ."Content-Type: multipart/related; boundary=\"OUTER\"\r\n\r\n"
        ."--OUTER\r\nContent-Type: text/plain; charset=UTF-8\r\n\r\n".$text."\r\n";

    foreach ($parts as $headers) {
        $raw .= "--OUTER\r\n".$headers."Content-Transfer-Encoding: base64\r\n\r\n".chunk_split(base64_encode('binary'))."\r\n";
    }

    return $raw."--OUTER--\r\n";
}

it('publishes an emailed reply without the sender\'s signature or its logo', function () {
    Storage::fake('local');
    $name = $this->admin->full_name;

    $raw = serMultipart($this->replyTo, $this->ticket, serQuoted("Restarted the service.\n\n[image: Photo]\n\n{$name}\n\nCEO\n\nAcme Hosting"), [
        "Content-Type: image/png; name=\"photo.png\"\r\nContent-Disposition: inline; filename=\"photo.png\"\r\nContent-ID: <ii_logo>\r\n",
        "Content-Type: text/plain; name=\"mail.log\"\r\nContent-Disposition: attachment; filename=\"mail.log\"\r\n",
    ]);

    expect(serImport($raw))->toBe('replied');

    $reply = TicketReply::where('ticket_id', $this->ticket->id)->sole();

    expect($reply->message)->toBe('Restarted the service.')
        // Stored under a random name: one file, the log, and no image.
        ->and($reply->attachment)->toEndWith('.log')
        ->not->toContain(',')
        ->not->toContain('.png');
});

it('keeps an inline image the reply itself shows', function () {
    Storage::fake('local');

    $raw = serMultipart($this->replyTo, $this->ticket, serQuoted("See the screenshot:\n[image: screen.png]\nThat is the setting."), [
        "Content-Type: image/png; name=\"screen.png\"\r\nContent-Disposition: inline; filename=\"screen.png\"\r\nContent-ID: <ii_screen>\r\n",
    ]);

    expect(serImport($raw))->toBe('replied')
        ->and(TicketReply::where('ticket_id', $this->ticket->id)->sole()->attachment)->toEndWith('.png');
});

it('cuts a signature that opens with the name the email was sent under', function () {
    $raw = serReplyMail($this->replyTo, $this->ticket, serQuoted("Restarted.\n\nJ. Q. Agent\nSupport Lead"), [
        'From' => '"J. Q. Agent" <jane@staff.example.test>',
    ]);

    expect(serImport($raw))->toBe('replied')
        ->and(TicketReply::where('ticket_id', $this->ticket->id)->sole()->message)->toBe('Restarted.');
});

it('cuts a signature that opens with the first line of the one saved on the account', function () {
    $this->admin->update(['signature' => "Kind regards from the helpdesk\nAcme Hosting"]);

    $raw = serReplyMail($this->replyTo, $this->ticket, serQuoted("Restarted.\n\nKind regards from the helpdesk\nAcme Hosting\n555 0100"));

    expect(serImport($raw))->toBe('replied')
        ->and(TicketReply::where('ticket_id', $this->ticket->id)->sole()->message)->toBe('Restarted.');
});
