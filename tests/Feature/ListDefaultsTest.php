<?php

use App\Models\Admin;
use App\Models\Client;
use App\Models\Ticket;
use App\Models\TicketDepartment;

/*
 * Both lists open on what staff actually work with: the ticket list on the
 * tickets still in play (the statuses marked open in ticket_statuses), the
 * clients list on active accounts. ?status=all lifts each filter, and a
 * client search with no status still covers every status.
 */

function defaultsTicket(string $status): Ticket
{
    $client = Client::factory()->create();
    $department = TicketDepartment::create(['name' => 'Defaults '.uniqid(), 'hidden' => false]);

    return Ticket::create([
        'client_id' => $client->id,
        'department_id' => $department->id,
        'title' => 'defaults '.$status,
        'message' => 'body',
        'tid' => (string) random_int(100000, 999999),
        'status' => $status,
        'priority' => 'low',
        'name' => $client->first_name,
        'email' => 'customer@example.test',
    ]);
}

test('the ticket list opens on still-open tickets; ?status=all sees everything', function () {
    $admin = Admin::factory()->create();
    $open = defaultsTicket('Open');
    $closed = defaultsTicket('Closed');

    $default = $this->actingAs($admin, 'admin')->get(route('admin.tickets.index'))->assertOk()->getContent();
    expect($default)->toContain($open->tid)
        ->and($default)->not->toContain($closed->tid)
        // The page offers the ?status=all opt-out.
        ->and($default)->toContain(route('admin.tickets.index', ['status' => 'all']));

    $all = $this->actingAs($admin, 'admin')->get(route('admin.tickets.index', ['status' => 'all']))->assertOk()->getContent();
    expect($all)->toContain($open->tid)
        ->and($all)->toContain($closed->tid);
});

test('the clients list opens on active accounts; ?status=all sees everyone', function () {
    $admin = Admin::factory()->create();
    $active = Client::factory()->create(['status' => 'active', 'first_name' => 'Ada', 'last_name' => 'Live']);
    $closed = Client::factory()->create(['status' => 'closed', 'first_name' => 'Cora', 'last_name' => 'Gone']);

    $default = $this->actingAs($admin, 'admin')->get(route('admin.clients.index'))->assertOk()->getContent();
    expect($default)->toContain($active->email)
        ->and($default)->not->toContain($closed->email)
        // The status tabs say which view this is.
        ->and($default)->toMatch('#status=active"\s+style="[^"]*font-weight:700#');

    $all = $this->actingAs($admin, 'admin')->get(route('admin.clients.index', ['status' => 'all']))->assertOk()->getContent();
    expect($all)->toContain($active->email)
        ->and($all)->toContain($closed->email);
});

test('a client search with no status still finds a closed account', function () {
    $admin = Admin::factory()->create();
    $closed = Client::factory()->create(['status' => 'closed', 'first_name' => 'Cora', 'last_name' => 'Gone']);

    $found = $this->actingAs($admin, 'admin')
        ->get(route('admin.clients.index', ['search' => $closed->email]))
        ->assertOk()->getContent();

    expect($found)->toContain($closed->email)
        // The status tabs agree: a search covers every status.
        ->and($found)->toMatch('#status=all"\s+style="[^"]*font-weight:700#');
});
