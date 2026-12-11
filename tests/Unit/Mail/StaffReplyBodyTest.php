<?php

use App\Services\Mail\StaffReplyBody;

/*
 * What a staff member's emailed reply is cut down to before a customer sees
 * it - and when it is held back as an internal note instead.
 */

function cleanReply(string $body): array
{
    return (new StaffReplyBody)->clean($body);
}

it('cuts a Gmail reply at the quoted marker and drops the "wrote:" line', function () {
    $result = cleanReply(implode("\n", [
        'Restarted the mail service, it is delivering again.',
        '',
        'On Thu, Dec 10, 2026 at 3:04 PM Support <support@pnlcs-test.com> wrote:',
        '',
        '> '.StaffReplyBody::MARKER,
        '> Acme Hosting',
        '> A new support ticket has been opened.',
        '> Nothing leaves the server.',
    ]));

    expect($result)->toBe(['text' => 'Restarted the mail service, it is delivering again.', 'safe' => true, 'note' => false]);
});

it('drops a "wrote:" line a mail client wrapped over two lines', function () {
    $result = cleanReply("Done.\n\nOn Thu, Dec 10, 2026 at 3:04 PM Support <\nsupport@pnlcs-test.com> wrote:\n> ".StaffReplyBody::MARKER."\n> quoted");

    expect($result['text'])->toBe('Done.')->and($result['safe'])->toBeTrue();
});

it('cuts an Outlook reply at the original-message line', function () {
    $result = cleanReply(implode("\r\n", [
        'Please try again now.',
        '',
        '-----Original Message-----',
        'From: Support <support@pnlcs-test.com>',
        'Sent: Thursday, December 10, 2026 3:04 PM',
        'Subject: [Ticket #551234] Mail delivery is failing',
        '',
        StaffReplyBody::MARKER,
        'Nothing leaves the server.',
    ]));

    expect($result)->toBe(['text' => 'Please try again now.', 'safe' => true, 'note' => false]);
});

it('cuts an Outlook reply that quotes with a header block only', function () {
    $result = cleanReply(implode("\n", [
        'Please try again now.',
        '',
        '________________________________',
        'From: Support <support@pnlcs-test.com>',
        'Sent: Thursday, December 10, 2026 3:04 PM',
        'To: Jane Agent',
        'Subject: [Ticket #551234] Mail delivery is failing',
        '',
        StaffReplyBody::MARKER,
        'Nothing leaves the server.',
    ]));

    expect($result['text'])->toBe('Please try again now.')->and($result['safe'])->toBeTrue();
});

it('cuts at a quote run when the mail client dropped the marker', function () {
    $result = cleanReply("Fixed.\n\n> A new support ticket has been opened.\n> Nothing leaves the server.");

    expect($result)->toBe(['text' => 'Fixed.', 'safe' => true, 'note' => false]);
});

it('removes a signature under the reply', function () {
    $result = cleanReply("Fixed.\n-- \nJane Agent\nAcme Hosting\n\n> ".StaffReplyBody::MARKER);

    expect($result['text'])->toBe('Fixed.')->and($result['safe'])->toBeTrue();
});

it('holds back a reply that is only a signature', function () {
    $result = cleanReply("-- \nJane Agent\nAcme Hosting\n\n> ".StaffReplyBody::MARKER."\n> quoted");

    expect($result['text'])->toBe('')->and($result['safe'])->toBeFalse();
});

it('holds back a reply that is empty above the marker', function () {
    $result = cleanReply("\n\nOn 10 Dec 2026, Support wrote:\n> ".StaffReplyBody::MARKER."\n> quoted");

    expect($result['text'])->toBe('')->and($result['safe'])->toBeFalse();
});

it('holds back a body with no marker and nothing it can recognise as a trail', function () {
    $body = "Fixed.\n\nAcme Hosting\nA new support ticket has been opened.\nNothing leaves the server.";
    $result = cleanReply($body);

    expect($result['safe'])->toBeFalse()->and($result['text'])->toBe($body);
});

it('holds back a reply that still carries a signed reply address', function () {
    $result = cleanReply("Answer it at support+a3.551234.0123456789abcdef@pnlcs-test.com\n\n> ".StaffReplyBody::MARKER);

    expect($result['safe'])->toBeFalse();
});

it('reports a reply that starts with #note, without the tag', function () {
    $result = cleanReply("#NOTE\nCustomer phoned, waiting on the registrar.\n\n> ".StaffReplyBody::MARKER."\n> quoted");

    expect($result)->toBe(['text' => 'Customer phoned, waiting on the registrar.', 'safe' => true, 'note' => true]);
});

it('does not take #note further down, or as part of a word, for the tag', function () {
    expect(cleanReply("See below.\n#note this is not one\n\n> quoted")['note'])->toBeFalse()
        ->and(cleanReply("#notebook is on its way\n\n> quoted")['note'])->toBeFalse();
});

it('cuts at the first marker when the reply itself quotes the marker text', function () {
    // The cut errs towards publishing less: a member of staff who types the
    // marker ends their own reply there. Nothing below it is ever shown.
    $result = cleanReply(implode("\n", [
        'The line to look for is:',
        '',
        '    '.StaffReplyBody::MARKER,
        '',
        'internal detail that must not go out',
        '',
        '> '.StaffReplyBody::MARKER,
        '> quoted',
    ]));

    expect($result['text'])->not->toContain('internal detail')->and($result['text'])->not->toContain('quoted');
});

it('keeps a closing line that ends in a colon but is no "wrote:" line', function () {
    $result = cleanReply("Thanks for waiting.\n\nPlease send us the following:\n\n> ".StaffReplyBody::MARKER);

    expect($result['text'])->toBe("Thanks for waiting.\n\nPlease send us the following:");
});

it('holds back a reply whose quoted header block is in a language it does not know', function () {
    // German Outlook, replying to HTML mail: no ">" and no rule, only the
    // header block - which names the staff member's own address - right above
    // the marker. Publishing "everything above the marker" would send it out.
    $result = cleanReply(implode("\n", [
        'Das ist behoben.',
        '',
        'Von: Support <support@pnlcs-test.com>',
        'Gesendet: Donnerstag, 10. Dezember 2026 15:04',
        'An: Jane Agent <jane.private@staff.example.test>',
        'Betreff: [Ticket #551234] Mail delivery is failing',
        '',
        StaffReplyBody::MARKER,
        'Nothing leaves the server.',
    ]));

    expect($result['safe'])->toBeFalse();
});

it('cuts a translated original-message rule by its shape', function () {
    $result = cleanReply(implode("\n", [
        'Das ist behoben.',
        '',
        '-----Ursprüngliche Nachricht-----',
        'Von: Support <support@pnlcs-test.com>',
        'Gesendet: Donnerstag, 10. Dezember 2026 15:04',
        'An: Jane Agent <jane.private@staff.example.test>',
        'Betreff: [Ticket #551234] Mail delivery is failing',
        '',
        StaffReplyBody::MARKER,
        'Nothing leaves the server.',
    ]));

    expect($result)->toBe(['text' => 'Das ist behoben.', 'safe' => true, 'note' => false]);
});

it('holds back a "wrote:" line that names an address but was not recognised as one', function () {
    $result = cleanReply("Done.\n\nSupport\nvia the helpdesk\nof Acme Hosting\n<support@pnlcs-test.com> wrote:\n> ".StaffReplyBody::MARKER);

    expect($result['safe'])->toBeFalse();
});

it('holds back a reply written between the quoted lines rather than publish half of it', function () {
    $result = cleanReply(implode("\n", [
        'Run this:',
        '',
        '> /etc/init.d/nginx restart',
        '',
        'then tell me what it prints.',
        '',
        'On Thu, Dec 10, 2026 at 3:04 PM Support <support@pnlcs-test.com> wrote:',
        '> '.StaffReplyBody::MARKER,
        '> quoted',
    ]));

    expect($result['safe'])->toBeFalse();
});

it('holds back a reply with words under the quote when the marker is gone', function () {
    expect(cleanReply("Hi John,\n\n> is it fixed?\n\nYes, since this morning.")['safe'])->toBeFalse();
});

it('keeps the staff member\'s own last line when it ends in a colon and has a number', function () {
    $result = cleanReply("Hi,\n\nPlease run these 2 commands:\n\n> ".StaffReplyBody::MARKER."\n> quoted");

    expect($result)->toBe(['text' => "Hi,\n\nPlease run these 2 commands:", 'safe' => true, 'note' => false]);
});

it('takes #notes and "#note:" for the note tag too', function () {
    expect(cleanReply("#notes waiting on the registrar\n\n> quoted"))->toBe(['text' => 'waiting on the registrar', 'safe' => true, 'note' => true])
        ->and(cleanReply("#note: waiting on the registrar\n\n> quoted"))->toBe(['text' => 'waiting on the registrar', 'safe' => true, 'note' => true]);
});

// ---------------------------------------------------------------------------
// A signature above the quoted mail, with no "-- " line before it
// ---------------------------------------------------------------------------

it('ends the reply at the line that is the sender\'s own name', function () {
    $body = "This is a reply with some really useful information.\n\n\n[image: Photo]\n\nRuben Ramirez\n\nCEO\n\nAcme Hosting\n\nruben@example.test\n\nhttps://example.test\n\n"
        ."On Thu, Dec 10, 2026 at 3:04 PM Support <support@example.test> wrote:\n\n> ".StaffReplyBody::MARKER."\n> A new support ticket has been opened.";

    expect((new StaffReplyBody)->clean($body, 'Ruben Ramirez'))
        ->toBe(['text' => 'This is a reply with some really useful information.', 'safe' => true, 'note' => false]);
});

it('knows the name in bold, in another case and with a comma', function (string $line) {
    $body = "Fixed.\n\n{$line}\nCEO\n\n> ".StaffReplyBody::MARKER;

    expect((new StaffReplyBody)->clean($body, 'Ruben  Ramirez')['text'])->toBe('Fixed.');
})->with(['*Ruben Ramirez*', 'RUBEN RAMIREZ', 'Ruben Ramirez,', '  ruben   ramirez  ']);

it('keeps a name that is part of the answer', function () {
    $body = "Ruben Ramirez\nwill call you at noon. Ask for Ruben Ramirez at the desk.\n\n> ".StaffReplyBody::MARKER;

    expect((new StaffReplyBody)->clean($body, 'Ruben Ramirez')['text'])
        ->toBe("Ruben Ramirez\nwill call you at noon. Ask for Ruben Ramirez at the desk.");
});

it('keeps a sign-off phrase and cuts from the name', function () {
    $body = "Done.\n\nBest,\nRuben Ramirez\nPhone: 555 0100\nEmail: ruben@example.test\n\n> ".StaffReplyBody::MARKER;

    expect((new StaffReplyBody)->clean($body, 'Ruben Ramirez'))
        ->toBe(['text' => "Done.\n\nBest,", 'safe' => true, 'note' => false]);
});

it('cuts nothing without a usable name', function (?string $name) {
    $body = "Done.\n\nRuben Ramirez\nCEO\n\n> ".StaffReplyBody::MARKER;

    expect((new StaffReplyBody)->clean($body, $name)['text'])->toBe("Done.\n\nRuben Ramirez\nCEO");
})->with([null, '', ' ', 'Al']);

it('does not let a signature cut make an unmarked reply publishable', function () {
    expect((new StaffReplyBody)->clean("Done.\n\nRuben Ramirez\nCEO", 'Ruben Ramirez'))
        ->toBe(['text' => 'Done.', 'safe' => false, 'note' => false]);
});

it('cuts at whichever of several signature openings comes first', function () {
    $body = "Done.\n\nDavid Barnes\nSupport Lead\n\n> ".StaffReplyBody::MARKER;

    expect((new StaffReplyBody)->clean($body, ['David B', 'David Barnes', null, ''])['text'])->toBe('Done.');
});
