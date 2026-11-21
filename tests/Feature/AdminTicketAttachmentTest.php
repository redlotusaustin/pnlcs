<?php

use App\Models\Admin;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use Illuminate\Support\Facades\Storage;

/*
 * The mail importer stores inbound attachments, and the client area can
 * download them - but the admin ticket page rendered nothing and had no
 * download route, so staff could not see what a customer had emailed in.
 * The admin view now shows the chip and the route serves the file under
 * the view_tickets permission, like the ticket page itself.
 */

function attachmentTicket(): Ticket
{
    $client = Client::factory()->create();
    $department = TicketDepartment::create(['name' => 'Attach '.uniqid(), 'hidden' => false]);

    return Ticket::create([
        'client_id' => $client->id,
        'department_id' => $department->id,
        'title' => 'attachment test',
        'message' => 'see the attached log',
        'tid' => (string) random_int(100000, 999999),
        'status' => 'open',
        'priority' => 'low',
        'name' => $client->first_name,
        'email' => 'customer@example.test',
    ]);
}

// A fake disk: these write under ticket-attachments/, and on a real one the
// clean-up would be deleting an installation's own files.
beforeEach(fn () => Storage::fake('local'));

test('staff can download a ticket attachment from the admin view', function () {
    $admin = Admin::factory()->create();
    $ticket = attachmentTicket();

    Storage::disk('local')->put("ticket-attachments/{$ticket->id}/emailed-log.txt", 'the emailed log');
    $ticket->update(['attachment' => "ticket-attachments/{$ticket->id}/emailed-log.txt"]);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.show', $ticket))
        ->assertOk()
        ->assertSee(__('admin.tickets.download_attachment'))
        ->assertSee(route('admin.tickets.attachment', $ticket));

    $response = $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.attachment', $ticket))
        ->assertOk()
        ->assertHeader('content-disposition', 'attachment; filename=emailed-log.txt');

    expect($response->streamedContent())->toBe('the emailed log');
});

test('staff can download an attachment from a reply', function () {
    $admin = Admin::factory()->create();
    $ticket = attachmentTicket();
    $reply = $ticket->replies()->create(['message' => 'here is the screenshot', 'admin' => null]);

    Storage::disk('local')->put("ticket-attachments/{$ticket->id}/screenshot.png", 'png bytes');
    $reply->update(['attachment' => "ticket-attachments/{$ticket->id}/screenshot.png"]);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.show', $ticket))
        ->assertOk()
        ->assertSee(route('admin.tickets.reply.attachment', [$ticket, $reply->id]));

    $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.reply.attachment', [$ticket, $reply->id]))
        ->assertOk()
        ->assertHeader('content-disposition', 'attachment; filename=screenshot.png');
});

test('a missing attachment is a 404, not an error page', function () {
    $admin = Admin::factory()->create();
    $ticket = attachmentTicket();

    $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.attachment', $ticket))
        ->assertNotFound();
});

test('each file of a message that arrived with several has its own link and download', function () {
    $admin = Admin::factory()->create();
    $ticket = attachmentTicket();

    Storage::disk('local')->put("ticket-attachments/{$ticket->id}/one.pdf", 'first file');
    Storage::disk('local')->put("ticket-attachments/{$ticket->id}/two.png", 'second file');
    $ticket->update(['attachment' => "ticket-attachments/{$ticket->id}/one.pdf,ticket-attachments/{$ticket->id}/two.png"]);

    $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.show', $ticket))
        ->assertOk()
        ->assertSee(route('admin.tickets.attachment', [$ticket, 0]))
        ->assertSee(route('admin.tickets.attachment', [$ticket, 1]));

    $second = $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.attachment', [$ticket, 1]))
        ->assertOk()
        ->assertHeader('content-disposition', 'attachment; filename=two.png');

    expect($second->streamedContent())->toBe('second file');

    $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.attachment', [$ticket, 2]))
        ->assertNotFound();
});

test('a reply on another ticket cannot be reached through this one', function () {
    $admin = Admin::factory()->create();
    $ticket = attachmentTicket();
    $other = attachmentTicket();
    $reply = $other->replies()->create(['message' => 'elsewhere', 'admin' => null]);

    Storage::disk('local')->put("ticket-attachments/{$other->id}/private.pdf", 'not yours');
    $reply->update(['attachment' => "ticket-attachments/{$other->id}/private.pdf"]);

    // The admin area answers a record it cannot find by sending staff back
    // to the list; what matters is that the file is not served.
    $response = $this->actingAs($admin, 'admin')
        ->get(route('admin.tickets.reply.attachment', [$ticket, $reply->id]));

    expect($response->status())->not->toBe(200)
        ->and($response->headers->get('content-disposition'))->toBeNull();
});

test('staff without view_tickets cannot download', function () {
    $ticket = attachmentTicket();
    Storage::disk('local')->put("ticket-attachments/{$ticket->id}/emailed-log.txt", 'the emailed log');
    $ticket->update(['attachment' => "ticket-attachments/{$ticket->id}/emailed-log.txt"]);

    $role = \App\Models\AdminRole::factory()->create();
    $limited = Admin::factory()->create(['role_id' => $role->id]);

    $this->actingAs($limited, 'admin')
        ->get(route('admin.tickets.attachment', $ticket))
        ->assertForbidden();
});
