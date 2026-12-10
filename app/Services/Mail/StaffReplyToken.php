<?php

namespace App\Services\Mail;

use App\Models\Admin;
use App\Models\Setting;
use App\Models\Ticket;

/**
 * The signed reply address that lets a member of staff answer a ticket by
 * replying to its notification email.
 *
 *     <department local part>+a<adminId>.<tid>.<sig>@<department domain>
 *
 * SECURITY - this signature is the only thing that authorizes an emailed staff
 * reply. Not From:, not Reply-To:, not which header the address was found in:
 * all of those are written by whoever sent the message (see
 * SenderIdentityResolver). An address that carries a token but fails
 * verification must be refused outright by the caller, never treated as
 * ordinary mail.
 *
 * The token is a pure function of (admin id, ticket number, APP_KEY), so
 * nothing is stored and nothing expires: it stops working when the ticket is
 * closed (the importer's rule) or the member of staff is disabled.
 */
class StaffReplyToken
{
    /** The switch on the settings screen; off until the operator turns it on. */
    public const SETTING = 'TicketStaffEmailReplyEnabled';

    /** A well-formed token inside any text; used to keep one out of published replies. */
    public const TOKEN_PATTERN = '/\+a\d+\.\d{6}\.[0-9a-f]{16}@/i';

    /**
     * Anything shaped like an attempt at a token. Deliberately looser than
     * what verifies, so a truncated or mangled one is still seen - and
     * refused - instead of passing for mail that never had one.
     */
    private const CANDIDATE_PATTERN = '/\+a(\d+)\.(\d+)(?:\.([0-9a-z]*))?@/i';

    /** Where the delivered address is looked for, most trustworthy hop first. */
    private const RECIPIENT_HEADERS = ['delivered-to', 'x-original-to', 'to', 'cc'];

    private const SIGNATURE_LENGTH = 16;

    private const MAX_LOCAL_PART = 64;

    public function enabled(): bool
    {
        return (string) Setting::get(self::SETTING, '0') === '1';
    }

    /**
     * The reply address for this member of staff on this ticket, or null when
     * there is none to give: the feature is off, the department has no usable
     * address, or the ticket has no ticket number.
     */
    public function issue(Admin $admin, Ticket $ticket): ?string
    {
        $email = (string) $ticket->department?->email;
        $tid = (string) $ticket->tid;

        if (! $this->enabled()
            || ! $admin->id
            || ! preg_match('/^\d{6}$/', $tid)
            || ! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        [$local, $domain] = explode('@', $email, 2);
        $local .= sprintf('+a%d.%s.%s', $admin->id, $tid, $this->signature((int) $admin->id, $tid));

        return strlen($local) <= self::MAX_LOCAL_PART ? $local.'@'.$domain : null;
    }

    /**
     * The first token-shaped address among the recipient headers, unverified.
     * Null means the message carries no token at all and is ordinary mail.
     *
     * @param  array<string, string>  $headers  lower-cased names, as RawMessageParser returns them
     * @return array{admin_id: int, tid: string, sig: string}|null
     */
    public function extract(array $headers): ?array
    {
        foreach (self::RECIPIENT_HEADERS as $name) {
            if (preg_match(self::CANDIDATE_PATTERN, (string) ($headers[$name] ?? ''), $m)) {
                return ['admin_id' => (int) $m[1], 'tid' => $m[2], 'sig' => strtolower($m[3] ?? '')];
            }
        }

        return null;
    }

    /**
     * The member of staff a message may speak for on this ticket, or null.
     *
     * Null covers every refusal alike - feature off, no token, bad signature,
     * a token for another ticket, an unknown or disabled member of staff - so
     * a caller cannot act on a half-valid token by mistake. Use extract() to
     * tell "no token" from "refused".
     *
     * @param  array<string, string>  $headers
     */
    public function verify(array $headers, Ticket $ticket): ?Admin
    {
        $token = $this->extract($headers);

        if ($token === null
            || ! $this->enabled()
            || $token['tid'] !== (string) $ticket->tid
            || ! hash_equals($this->signature($token['admin_id'], $token['tid']), $token['sig'])) {
            return null;
        }

        return Admin::where('id', $token['admin_id'])->where('is_disabled', false)->first();
    }

    /** 64 bits of HMAC-SHA256 under APP_KEY, bound to one member of staff and one ticket. */
    private function signature(int $adminId, string $tid): string
    {
        return substr(
            hash_hmac('sha256', "staffreply:v1:{$adminId}:{$tid}", (string) config('app.key')),
            0,
            self::SIGNATURE_LENGTH
        );
    }
}
