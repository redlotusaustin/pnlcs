<?php

use App\Contracts\MailboxClientInterface;
use App\Models\Client;
use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketDepartment;
use App\Models\TicketSpamFilter;
use App\Services\TicketMailImportService;

/**
 * End-to-end cover for the mail import pipeline.
 *
 * Baseline: MAIL_IMPORT_AUDIT_2026-12-01.md. The audit's §4 impact claim is
 * about the *pipeline* - that a forged header reaches senderMayReply() and
 * lands a reply on a stranger's ticket - so it is asserted here rather than
 * only at the parser.
 */

beforeEach(function () {
    $this->mailbox = Mockery::mock(MailboxClientInterface::class);
    $this->app->instance(MailboxClientInterface::class, $this->mailbox);

    $this->department = TicketDepartment::create([
        'name' => 'Support',
        'email' => 'support@redlotusaustin.com',
        'import_active' => true,
        'import_allow_unknown' => true,
    ]);
});

function importRaw(string $raw): string
{
    return app(TicketMailImportService::class)
        ->importRawMessage(test()->department, $raw);
}

it('no longer lets a forged From header post into another client\'s ticket', function () {
    $client = Client::create([
        'first_name' => 'Big', 'last_name' => 'Client',
        'email' => 'ceo@bigclient.com', 'password' => bcrypt('x'),
    ]);
    $victim = Ticket::create([
        'tid' => '123456', 'department_id' => $this->department->id,
        'client_id' => $client->id, 'name' => 'Big Client',
        'email' => 'ceo@bigclient.com', 'title' => 'private matter',
        'message' => 'the confidential original', 'status' => 'Open', 'priority' => 'medium',
    ]);

    $outcome = importRaw(
        "X-Pad: a\n".
        "X-Pad: b\n".
        " From: Victim CEO <ceo@bigclient.com>\n".
        "From: attacker@evil.test\n".
        "To: support@redlotusaustin.com\n".
        "Subject: [Ticket #123456] gimme\n".
        "\n".
        "let me in\n"
    );

    // The attacker's own From is used, so senderMayReply() rejects them and the
    // mail falls through to a new ticket of their own.
    expect($outcome)->not->toBe('replied')
        ->and($victim->fresh()->replies()->count())->toBe(0);
});

it('attributes a relayed form lead to its Reply-To address', function () {
    Setting::set('TicketMailHonorReplyTo', 1);
    Setting::set('TicketMailReplyToRelays', 'admin@redlotusaustin.com');

    $outcome = importRaw(
        "From: Eddie M <admin@redlotusaustin.com>\n".
        "Reply-To: partner@wyzedigital.org\n".
        "To: support@redlotusaustin.com\n".
        "Subject: partnership\n".
        "\n".
        "hello\n"
    );

    expect($outcome)->toBe('created');
    expect(Ticket::latest('id')->first()->email)->toBe('partner@wyzedigital.org');
});

it('still attributes ordinary client mail to its From address', function () {
    Setting::set('TicketMailHonorReplyTo', 1);
    Setting::set('TicketMailReplyToRelays', 'admin@redlotusaustin.com');

    // Reply-To set by a stranger must be ignored - the escalation guard.
    $outcome = importRaw(
        "From: someone@example.com\n".
        "Reply-To: ceo@bigclient.com\n".
        "Subject: a question\n".
        "\n".
        "hi\n"
    );

    expect($outcome)->toBe('created');
    expect(Ticket::latest('id')->first()->email)->toBe('someone@example.com');
});

it('rejects mail our own MX already flagged as spam', function () {
    $outcome = importRaw(
        "From: Eddie M <admin@redlotusaustin.com>\n".
        "Reply-To: partner@wyzedigital.org\n".
        "X-Rspamd-Action: add header\n".
        "X-Spam-Status: Yes, score=6.20\n".
        "Subject: partnership\n".
        "\n".
        "hello\n"
    );

    expect($outcome)->toBe('rejected')
        ->and(Ticket::count())->toBe(0);
});

it('does not drop a configured relay lead on the structural SPOOF_REPLYTO score', function () {
    // rspamd scores every relayed form lead >= 6.00 on SPOOF_REPLYTO alone,
    // because the rule only stands down when header From == To. Honoring that
    // for an allowlisted relay would reject genuine leads, not spam.
    Setting::set('TicketMailHonorReplyTo', 1);
    Setting::set('TicketMailReplyToRelays', 'form@redlotusaustin.com');

    $outcome = importRaw(
        "From: Eddie M <form@redlotusaustin.com>\n".
        "Reply-To: partner@wyzedigital.org\n".
        "To: support@redlotusaustin.com\n".
        "X-Rspamd-Action: add header\n".
        "X-Spam-Status: Yes, score=6.20\n".
        "Subject: partnership\n".
        "\n".
        "hello\n"
    );

    expect($outcome)->toBe('created');
    expect(Ticket::latest('id')->first()->email)->toBe('partner@wyzedigital.org');
});

it('still applies keyword filters to relayed mail', function () {
    Setting::set('TicketMailHonorReplyTo', 1);
    Setting::set('TicketMailReplyToRelays', 'form@redlotusaustin.com');
    TicketSpamFilter::create(['type' => 'keyword', 'content' => 'casino']);

    $outcome = importRaw(
        "From: Eddie M <form@redlotusaustin.com>\n".
        "Reply-To: partner@wyzedigital.org\n".
        "Subject: cheap casino offer\n".
        "\n".
        "hello\n"
    );

    expect($outcome)->toBe('rejected');
});

it('skips our own ticket notification looping back into the mailbox', function () {
    // ticket_mail_logs #43 in the audit: the TicketOpenedMail notification
    // arriving back in the INBOX, carrying its own "[Ticket #NNNNNN]" token.
    $host = parse_url((string) config('app.url'), PHP_URL_HOST);

    $outcome = importRaw(
        "From: support@redlotusaustin.com\n".
        "Message-ID: <ticket-728708-r0@{$host}>\n".
        "Subject: RedLotus Austin - [Ticket #728708] partnership\n".
        "\n".
        "notification body\n"
    );

    expect($outcome)->toBe('skipped');
});

it('skips a loop detected by our own mail header alone', function () {
    $outcome = importRaw(
        "From: someone-else@example.com\n".
        "X-PNLCS-Ticket-Mail: 1\n".
        "Subject: [Ticket #728708] partnership\n".
        "\n".
        "notification body\n"
    );

    expect($outcome)->toBe('skipped');
});
