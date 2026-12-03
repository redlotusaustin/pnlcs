<?php

use App\Services\Mail\RawMessageParser;

/**
 * Regression tests for the header-injection fix and the Reply-To exposure.
 *
 * Baseline: MAIL_IMPORT_AUDIT_2026-12-01.md findings 1 and 2. The two
 * injection cases are the audit's own reproductions; before the fix both
 * returned the forged value.
 */
function parseRaw(string $raw): array
{
    return (new RawMessageParser)->parse($raw);
}

it('does not let a folded line after a duplicate header forge the From address', function () {
    // The real From is a duplicate-name victim: " From:" on a continuation line
    // used to become the first (and therefore winning) From header.
    $mail = parseRaw(
        "X-Pad: a\n".
        "X-Pad: b\n".
        " From: Victim CEO <ceo@bigclient.com>\n".
        "From: attacker@evil.test\n".
        "To: support@redlotusaustin.com\n".
        "Subject: [Ticket #123456] gimme\n".
        "\n".
        "body\n"
    );

    expect($mail['from_email'])->toBe('attacker@evil.test')
        ->and($mail['from_name'])->not->toBe('Victim CEO');
});

it('does not let a folded line after a duplicate header forge the Subject', function () {
    $mail = parseRaw(
        "X-Pad: a\n".
        "X-Pad: b\n".
        " Subject: [Ticket #999999] hijack\n".
        "From: attacker@evil.test\n".
        "Subject: harmless\n".
        "\n".
        "body\n"
    );

    expect($mail['subject'])->toBe('harmless');
});

it('discards a continuation line that has no header above it', function () {
    $mail = parseRaw(
        " From: ghost@evil.test\n".
        "From: real@example.com\n".
        "Subject: hi\n".
        "\n".
        "body\n"
    );

    expect($mail['from_email'])->toBe('real@example.com');
});

it('ignores a line whose field name contains a space', function () {
    $mail = parseRaw("X Pad: a\nFrom: real@example.com\nSubject: hi\n\nbody\n");

    expect($mail['from_email'])->toBe('real@example.com')
        ->and($mail['headers'])->not->toHaveKey('x pad');
});

it('still parses normal mail carrying repeated Received headers', function () {
    // The guard against over-correcting: Received legitimately repeats and is
    // folded, and that must not disturb the headers we actually read.
    $mail = parseRaw(
        "Received: from a.example\n".
        "        by mx.google.com\n".
        "Received: from b.example\n".
        "        by mx2.google.com\n".
        "From: Real Client <client@example.com>\n".
        "Subject: normal question\n".
        "\n".
        "body\n"
    );

    expect($mail['from_email'])->toBe('client@example.com')
        ->and($mail['from_name'])->toBe('Real Client')
        ->and($mail['subject'])->toBe('normal question');
});

it('unfolds a legitimately folded header', function () {
    $mail = parseRaw("From: Long Name\n <long@example.com>\nSubject: folded\n  continued\n\nbody\n");

    expect($mail['from_email'])->toBe('long@example.com')
        ->and($mail['subject'])->toBe('folded continued');
});

it('exposes Reply-To and the raw header map for the incident header shape', function () {
    $mail = parseRaw(
        "From: Eddie M <admin@redlotusaustin.com>\n".
        "Reply-To: partner@wyzedigital.org\n".
        "To: support@redlotusaustin.com\n".
        "Subject: partnership\n".
        "\n".
        "hello\n"
    );

    expect($mail['from_email'])->toBe('admin@redlotusaustin.com')
        ->and($mail['reply_to_email'])->toBe('partner@wyzedigital.org')
        ->and($mail['headers'])->toHaveKey('reply-to');
});

it('leaves reply_to_email empty when the header is absent', function () {
    $mail = parseRaw("From: client@example.com\nSubject: hi\n\nbody\n");

    expect($mail['reply_to_email'])->toBe('');
});

it('applies the same header rules to MIME sub-parts', function () {
    // walkPart() reuses parseHeaders(), so a forged sub-part header must not
    // change which part we treat as the body.
    $mail = parseRaw(
        "From: client@example.com\n".
        "Subject: multipart\n".
        "Content-Type: multipart/alternative; boundary=\"bnd\"\n".
        "\n".
        "--bnd\n".
        "X-Pad: a\n".
        "X-Pad: b\n".
        " Content-Type: text/html\n".
        "Content-Type: text/plain\n".
        "\n".
        "the real plain body\n".
        "--bnd--\n"
    );

    expect($mail['body_text'])->toContain('the real plain body');
});
