<?php

use App\Models\Setting;
use App\Services\Mail\SenderIdentityResolver;

/**
 * Baseline: MAIL_IMPORT_AUDIT_2026-12-01.md finding 2, plus the escalation
 * guard recorded in build_docs/1.33.0-mail-import-hardening.
 */

function mailFrom(string $from, string $replyTo = '', string $fromName = 'Form', string $replyToName = ''): array
{
    return [
        'from_email' => $from,
        'from_name' => $fromName,
        'reply_to_email' => $replyTo,
        'reply_to_name' => $replyToName,
    ];
}

function resolver(): SenderIdentityResolver
{
    return new SenderIdentityResolver;
}

it('keeps the From address when the policy is switched off', function () {
    Setting::set('TicketMailHonorReplyTo', 0);
    Setting::set('TicketMailReplyToRelays', 'admin@redlotusaustin.com');

    $sender = resolver()->resolve(mailFrom('admin@redlotusaustin.com', 'partner@wyzedigital.org'));

    expect($sender['email'])->toBe('admin@redlotusaustin.com')
        ->and($sender['used_reply_to'])->toBeFalse();
});

it('honors Reply-To for a configured relay address', function () {
    Setting::set('TicketMailHonorReplyTo', 1);
    Setting::set('TicketMailReplyToRelays', 'admin@redlotusaustin.com');

    $sender = resolver()->resolve(mailFrom('admin@redlotusaustin.com', 'partner@wyzedigital.org'));

    expect($sender['email'])->toBe('partner@wyzedigital.org')
        ->and($sender['used_reply_to'])->toBeTrue();
});

it('honors Reply-To for a configured relay domain', function () {
    Setting::set('TicketMailHonorReplyTo', 1);
    Setting::set('TicketMailReplyToRelays', '@redlotusaustin.com');

    $sender = resolver()->resolve(mailFrom('admin@redlotusaustin.com', 'partner@wyzedigital.org'));

    expect($sender['email'])->toBe('partner@wyzedigital.org');
});

it('ignores Reply-To from an address that is not a configured relay', function () {
    // The escalation guard: a spoofed From plus a chosen Reply-To must not let
    // an outsider claim another address.
    Setting::set('TicketMailHonorReplyTo', 1);
    Setting::set('TicketMailReplyToRelays', 'admin@redlotusaustin.com');

    $sender = resolver()->resolve(mailFrom('attacker@evil.test', 'ceo@bigclient.com'));

    expect($sender['email'])->toBe('attacker@evil.test')
        ->and($sender['used_reply_to'])->toBeFalse();
});

it('ignores an empty relay allowlist entirely', function () {
    Setting::set('TicketMailHonorReplyTo', 1);
    Setting::set('TicketMailReplyToRelays', '');

    $sender = resolver()->resolve(mailFrom('admin@redlotusaustin.com', 'partner@wyzedigital.org'));

    expect($sender['email'])->toBe('admin@redlotusaustin.com');
});

it('ignores a malformed Reply-To', function () {
    Setting::set('TicketMailHonorReplyTo', 1);
    Setting::set('TicketMailReplyToRelays', 'admin@redlotusaustin.com');

    $sender = resolver()->resolve(mailFrom('admin@redlotusaustin.com', 'not-an-address'));

    expect($sender['email'])->toBe('admin@redlotusaustin.com');
});

it('ignores a Reply-To identical to the From address', function () {
    Setting::set('TicketMailHonorReplyTo', 1);
    Setting::set('TicketMailReplyToRelays', 'admin@redlotusaustin.com');

    $sender = resolver()->resolve(mailFrom('admin@redlotusaustin.com', 'admin@redlotusaustin.com'));

    expect($sender['used_reply_to'])->toBeFalse();
});

it('falls back to the From display name when Reply-To carries none', function () {
    Setting::set('TicketMailHonorReplyTo', 1);
    Setting::set('TicketMailReplyToRelays', 'admin@redlotusaustin.com');

    $sender = resolver()->resolve(
        mailFrom('admin@redlotusaustin.com', 'partner@wyzedigital.org', 'Website Form')
    );

    expect($sender['name'])->toBe('Website Form');
});

it('prefers the Reply-To display name when present', function () {
    Setting::set('TicketMailHonorReplyTo', 1);
    Setting::set('TicketMailReplyToRelays', 'admin@redlotusaustin.com');

    $sender = resolver()->resolve(
        mailFrom('admin@redlotusaustin.com', 'partner@wyzedigital.org', 'Website Form', 'Real Lead')
    );

    expect($sender['name'])->toBe('Real Lead');
});
