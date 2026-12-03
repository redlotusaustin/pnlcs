<?php

use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\User;
use Illuminate\Support\Facades\Storage;

/*
 * A message that arrives by mail can carry several files, stored as one
 * comma-separated `attachment` column. Read as a single path, none of them
 * could be downloaded. Each file now has its own link, on the opening message
 * and on replies alike.
 */

beforeEach(fn () => Storage::fake('local'));

/** @return array{0: User, 1: Ticket} */
function ctaTicket(): array
{
    $user = User::factory()->create();
    $client = Client::factory()->create();
    $user->clients()->attach($client->id);

    $ticket = Ticket::factory()->create([
        'client_id' => $client->id,
        'department_id' => TicketDepartment::create(['name' => 'Support', 'hidden' => false, 'sort_order' => 1])->id,
    ]);

    return [$user, $ticket];
}

/** Store two files under the ticket and return the column value naming both. */
function ctaTwoFiles(Ticket $ticket): string
{
    Storage::disk('local')->put("ticket-attachments/{$ticket->id}/one.pdf", 'first file');
    Storage::disk('local')->put("ticket-attachments/{$ticket->id}/two.png", 'second file');

    return "ticket-attachments/{$ticket->id}/one.pdf,ticket-attachments/{$ticket->id}/two.png";
}

it('offers and serves every file on the opening message', function () {
    [$user, $ticket] = ctaTicket();
    $ticket->update(['attachment' => ctaTwoFiles($ticket)]);

    $this->actingAs($user)->get(route('client.tickets.show', $ticket))
        ->assertOk()
        ->assertSee(route('client.tickets.attachment', [$ticket, 0]), false)
        ->assertSee(route('client.tickets.attachment', [$ticket, 1]), false);

    $second = $this->actingAs($user)->get(route('client.tickets.attachment', [$ticket, 1]))
        ->assertOk()
        ->assertHeader('content-disposition', 'attachment; filename=two.png');

    expect($second->streamedContent())->toBe('second file');
});

it('offers and serves every file on a reply', function () {
    [$user, $ticket] = ctaTicket();
    $reply = $ticket->replies()->create(['message' => 'two more', 'client_id' => $ticket->client_id]);
    $reply->update(['attachment' => ctaTwoFiles($ticket)]);

    $this->actingAs($user)->get(route('client.tickets.show', $ticket))
        ->assertOk()
        ->assertSee(route('client.tickets.reply.attachment', [$ticket, $reply->id, 1]), false);

    $second = $this->actingAs($user)->get(route('client.tickets.reply.attachment', [$ticket, $reply->id, 1]))->assertOk();

    expect($second->streamedContent())->toBe('second file');
});

it('still serves the first file from a link without an index', function () {
    // The links that existed before a message could carry several.
    [$user, $ticket] = ctaTicket();
    $ticket->update(['attachment' => ctaTwoFiles($ticket)]);

    $first = $this->actingAs($user)->get(route('client.tickets.attachment', $ticket))->assertOk();

    expect($first->streamedContent())->toBe('first file');
});

it('answers 404 for an index past the last file', function () {
    [$user, $ticket] = ctaTicket();
    $ticket->update(['attachment' => ctaTwoFiles($ticket)]);

    $this->actingAs($user)->get(route('client.tickets.attachment', [$ticket, 2]))->assertNotFound();
});

it('does not serve another customer\'s attachment', function () {
    [, $ticket] = ctaTicket();
    [$stranger] = ctaTicket();
    $ticket->update(['attachment' => ctaTwoFiles($ticket)]);

    $this->actingAs($stranger)->get(route('client.tickets.attachment', [$ticket, 0]))->assertForbidden();
});
