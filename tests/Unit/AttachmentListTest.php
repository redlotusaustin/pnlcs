<?php

use App\Models\Concerns\HasAttachmentList;

/**
 * The `attachment` column holds a comma-separated path list. Treating it as a
 * single path made every attachment on a multi-file email undownloadable, so
 * these cases pin the splitting itself.
 *
 * Plain PHPUnit, per tests/Pest.php: the trait touches no container.
 */
function attachmentHolder(?string $attachment): object
{
    return new class($attachment)
    {
        use HasAttachmentList;

        public function __construct(public ?string $attachment) {}
    };
}

it('returns no paths when the column is empty', function () {
    expect(attachmentHolder(null)->attachmentPaths())->toBe([])
        ->and(attachmentHolder('')->attachmentPaths())->toBe([])
        ->and(attachmentHolder('   ')->attachmentPaths())->toBe([])
        ->and(attachmentHolder(null)->hasAttachments())->toBeFalse();
});

it('reads a single stored path', function () {
    $holder = attachmentHolder('ticket-attachments/7/abc.pdf');

    expect($holder->attachmentPaths())->toBe(['ticket-attachments/7/abc.pdf'])
        ->and($holder->hasAttachments())->toBeTrue()
        ->and($holder->attachmentPathAt(0))->toBe('ticket-attachments/7/abc.pdf');
});

it('splits a multi-file list into every path', function () {
    $holder = attachmentHolder('ticket-attachments/7/a.pdf,ticket-attachments/7/b.png');

    expect($holder->attachmentPaths())->toBe([
        'ticket-attachments/7/a.pdf',
        'ticket-attachments/7/b.png',
    ]);
});

it('tolerates padding and empty segments', function () {
    $holder = attachmentHolder(' a/one.pdf , , a/two.zip ,');

    expect($holder->attachmentPaths())->toBe(['a/one.pdf', 'a/two.zip']);
});

it('indexes into the list, defaulting to the first file', function () {
    $holder = attachmentHolder('a/one.pdf,a/two.zip');

    expect($holder->attachmentPathAt())->toBe('a/one.pdf')
        ->and($holder->attachmentPathAt(1))->toBe('a/two.zip');
});

it('returns null for an index past the end, so the caller can 404', function () {
    $holder = attachmentHolder('a/one.pdf');

    expect($holder->attachmentPathAt(1))->toBeNull()
        ->and($holder->attachmentPathAt(99))->toBeNull()
        ->and(attachmentHolder(null)->attachmentPathAt(0))->toBeNull();
});

it('clamps a negative index to the first file rather than wrapping', function () {
    expect(attachmentHolder('a/one.pdf,a/two.zip')->attachmentPathAt(-1))->toBe('a/one.pdf');
});
