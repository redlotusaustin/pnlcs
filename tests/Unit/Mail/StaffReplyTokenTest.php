<?php

use App\Models\Admin;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Services\Mail\StaffReplyToken;

/*
 * The signed reply address is the whole authorization for an emailed staff
 * reply, so these pin what it accepts and - more to the point - what it
 * refuses.
 */

function tokenTicket(array $department = [], array $ticket = []): Ticket
{
    $department = TicketDepartment::factory()->create(array_merge(['email' => 'support@pnlcs-test.com'], $department));

    return Ticket::factory()->create(array_merge([
        'tid' => (string) random_int(100000, 999999),
        'department_id' => $department->id,
    ], $ticket));
}

beforeEach(function () {
    Setting::set(StaffReplyToken::SETTING, '1');
    $this->tokens = new StaffReplyToken;
    $this->admin = Admin::factory()->create(['is_disabled' => false]);
});

it('issues an address that verifies for the same member of staff and ticket', function () {
    $ticket = tokenTicket();

    $address = $this->tokens->issue($this->admin, $ticket);

    expect($address)->toMatch('/^support\+a'.$this->admin->id.'\.'.$ticket->tid.'\.[0-9a-f]{16}@pnlcs-test\.com$/')
        ->and($this->tokens->verify(['delivered-to' => $address], $ticket)?->id)->toBe($this->admin->id);
});

it('reads the address out of To when the server added no Delivered-To', function () {
    $ticket = tokenTicket();
    $address = $this->tokens->issue($this->admin, $ticket);

    expect($this->tokens->verify(['to' => "Support <{$address}>"], $ticket)?->id)->toBe($this->admin->id)
        ->and($this->tokens->verify(['cc' => "someone@example.com, {$address}"], $ticket)?->id)->toBe($this->admin->id);
});

it('accepts an address a mail client upper-cased', function () {
    $ticket = tokenTicket();
    $address = strtoupper($this->tokens->issue($this->admin, $ticket));

    expect($this->tokens->verify(['to' => $address], $ticket)?->id)->toBe($this->admin->id);
});

it('refuses a tampered signature', function () {
    $ticket = tokenTicket();
    $address = $this->tokens->issue($this->admin, $ticket);
    $forged = preg_replace_callback('/\.([0-9a-f]{16})@/', fn ($m) => '.'.strrev($m[1]).'x@', $address);
    $flipped = preg_replace_callback('/([0-9a-f])@/', fn ($m) => ($m[1] === '0' ? '1' : '0').'@', $address);

    expect($this->tokens->verify(['delivered-to' => $forged], $ticket))->toBeNull()
        ->and($this->tokens->verify(['delivered-to' => $flipped], $ticket))->toBeNull();
});

it('refuses a truncated signature, and still sees it as a token', function () {
    $ticket = tokenTicket();
    $address = $this->tokens->issue($this->admin, $ticket);
    $truncated = preg_replace('/[0-9a-f]{8}@/', '@', $address);
    $bare = preg_replace('/\.[0-9a-f]{16}@/', '@', $address);

    expect($this->tokens->verify(['delivered-to' => $truncated], $ticket))->toBeNull()
        ->and($this->tokens->extract(['delivered-to' => $truncated]))->not->toBeNull()
        ->and($this->tokens->verify(['delivered-to' => $bare], $ticket))->toBeNull()
        ->and($this->tokens->extract(['delivered-to' => $bare]))->not->toBeNull();
});

it('refuses a token issued for another ticket', function () {
    $ticket = tokenTicket();
    $other = tokenTicket();

    expect($this->tokens->verify(['delivered-to' => $this->tokens->issue($this->admin, $ticket)], $other))->toBeNull();
});

it('refuses a signature moved onto another member of staff', function () {
    $ticket = tokenTicket();
    $colleague = Admin::factory()->create(['is_disabled' => false]);
    $address = str_replace("+a{$this->admin->id}.", "+a{$colleague->id}.", $this->tokens->issue($this->admin, $ticket));

    expect($this->tokens->verify(['delivered-to' => $address], $ticket))->toBeNull();
});

it('refuses a disabled member of staff and one who no longer exists', function () {
    $ticket = tokenTicket();
    $address = $this->tokens->issue($this->admin, $ticket);

    $this->admin->update(['is_disabled' => true]);
    expect($this->tokens->verify(['delivered-to' => $address], $ticket))->toBeNull();

    $this->admin->delete();
    expect($this->tokens->verify(['delivered-to' => $address], $ticket))->toBeNull();
});

it('issues nothing and verifies nothing while the feature is off', function () {
    $ticket = tokenTicket();
    $address = $this->tokens->issue($this->admin, $ticket);

    Setting::set(StaffReplyToken::SETTING, '0');

    expect($this->tokens->issue($this->admin, $ticket))->toBeNull()
        ->and($this->tokens->verify(['delivered-to' => $address], $ticket))->toBeNull();
});

it('issues nothing for a department without an address', function () {
    expect($this->tokens->issue($this->admin, tokenTicket(['email' => null])))->toBeNull()
        ->and($this->tokens->issue($this->admin, tokenTicket(['email' => 'not an address'])))->toBeNull();
});

it('issues nothing when the address would outgrow a local part', function () {
    $ticket = tokenTicket(['email' => str_repeat('s', 45).'@pnlcs-test.com']);

    expect($this->tokens->issue($this->admin, $ticket))->toBeNull();
});

it('trusts the signature, not the header it arrived in', function () {
    $ticket = tokenTicket();
    $valid = $this->tokens->issue($this->admin, $ticket);
    $forged = "support+a{$this->admin->id}.{$ticket->tid}.deadbeefdeadbeef@pnlcs-test.com";

    // An injected Delivered-To is read first and refused; the valid To behind
    // it is not consulted. Position grants nothing either way.
    expect($this->tokens->verify(['delivered-to' => $forged, 'to' => $valid], $ticket))->toBeNull()
        ->and($this->tokens->verify(['delivered-to' => $forged], $ticket))->toBeNull();
});

it('finds no token in ordinary mail', function () {
    expect($this->tokens->extract(['to' => 'support@pnlcs-test.com', 'cc' => 'jane+work@example.com']))->toBeNull()
        ->and($this->tokens->extract([]))->toBeNull();
});
