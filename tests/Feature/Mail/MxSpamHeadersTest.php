<?php

use App\Models\Setting;
use App\Services\TicketSpamService;
use App\Support\TicketMailReferences;

/** Baseline: MAIL_IMPORT_AUDIT_2026-12-01.md findings 3 and 5. */

it('flags the exact headers our MX put on the incident message', function () {
    // Verbatim from the audit: score 6.20, action "add header".
    $flagged = app(TicketSpamService::class)->isFlaggedByMx([
        'x-rspamd-action' => 'add header',
        'x-spam-status' => 'Yes, score=6.20',
    ]);

    expect($flagged)->toBeTrue();
});

it('flags each spam header form on its own', function (array $headers) {
    expect(app(TicketSpamService::class)->isFlaggedByMx($headers))->toBeTrue();
})->with([
    [['x-spam-flag' => 'YES']],
    [['x-spam-status' => 'Yes, score=9.1']],
    [['x-rspamd-action' => 'reject']],
    [['x-rspamd-action' => 'rewrite subject']],
    [['x-rspamd-action' => 'soft reject']],
]);

it('passes clean mail through', function (array $headers) {
    expect(app(TicketSpamService::class)->isFlaggedByMx($headers))->toBeFalse();
})->with([
    [[]],
    [['x-spam-status' => 'No, score=-1.2']],
    [['x-spam-flag' => 'NO']],
    [['x-rspamd-action' => 'no action']],
    [['x-rspamd-action' => 'greylist']],
]);

it('can be switched off', function () {
    Setting::set('TicketMailHonorSpamHeaders', 0);

    expect(app(TicketSpamService::class)->isFlaggedByMx(['x-spam-flag' => 'YES']))->toBeFalse();
});

it('recognises a Message-ID we minted as our own mail', function () {
    config(['app.url' => 'https://pnlcs.test']);

    expect(TicketMailReferences::isOwnMessageId('ticket-728708-r0@pnlcs.test'))->toBeTrue()
        ->and(TicketMailReferences::isOwnMessageId('<ticket-728708-r3@pnlcs.test>'))->toBeTrue();
});

it('does not mistake foreign mail for our own', function () {
    config(['app.url' => 'https://pnlcs.test']);

    expect(TicketMailReferences::isOwnMessageId('ticket-728708-r0@evil.test'))->toBeFalse()
        ->and(TicketMailReferences::isOwnMessageId('CAE1234@mail.gmail.com'))->toBeFalse()
        ->and(TicketMailReferences::isOwnMessageId(null))->toBeFalse()
        ->and(TicketMailReferences::isOwnMessageId(''))->toBeFalse();
});
