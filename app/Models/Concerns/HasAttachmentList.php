<?php

namespace App\Models\Concerns;

/**
 * Tickets and ticket replies keep their uploaded files as a comma-separated
 * list of storage paths in a single `attachment` column.
 *
 * One inbound email can carry several files
 * (TicketMailImportService::storeAttachments stores up to five and joins the
 * paths with commas), so a reader that treats the column as one path gets
 * "a/one.pdf,a/two.png" and finds nothing on disk. Every reader goes through
 * attachmentPaths() instead.
 */
trait HasAttachmentList
{
    /**
     * The stored paths for this record, in the order they were saved.
     *
     * @return list<string>
     */
    public function attachmentPaths(): array
    {
        $raw = trim((string) ($this->attachment ?? ''));

        if ($raw === '') {
            return [];
        }

        return array_values(array_filter(
            array_map('trim', explode(',', $raw)),
            fn (string $path): bool => $path !== ''
        ));
    }

    /**
     * The nth stored path, or null when the index is out of range.
     *
     * Index 0 is the default so the single-file download links that predate
     * multi-file support keep resolving.
     */
    public function attachmentPathAt(int $index = 0): ?string
    {
        return $this->attachmentPaths()[max(0, $index)] ?? null;
    }

    public function hasAttachments(): bool
    {
        return $this->attachmentPaths() !== [];
    }
}
