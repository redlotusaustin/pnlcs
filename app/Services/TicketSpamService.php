<?php

namespace App\Services;

use App\Models\Setting;
use App\Models\Ticket;
use App\Models\TicketSpamFilter;
use Illuminate\Support\Facades\Log;

class TicketSpamService
{
    /** rspamd actions that mean "our MX considered this spam". */
    private const RSPAMD_SPAM_ACTIONS = ['reject', 'add header', 'rewrite subject', 'soft reject'];

    /**
     * Did our own MX already flag this message? Mail reaching the importer has
     * passed through rspamd on ziv, which annotates it - and the importer used
     * to throw that verdict away (audit finding 5). The incident message was
     * scored 6.20 / action "add header" and would have been stopped here.
     *
     * A sender can of course add these headers to their own mail, but that only
     * gets their own message dropped; it cannot be used to slip one through.
     *
     * @param  array<string, string>  $headers  lowercase header name => value
     */
    public function isFlaggedByMx(array $headers): bool
    {
        if (! (bool) Setting::get('TicketMailHonorSpamHeaders', 1)) {
            return false;
        }

        if (str_starts_with(strtolower(trim($headers['x-spam-flag'] ?? '')), 'yes')) {
            return true;
        }

        if (str_starts_with(strtolower(trim($headers['x-spam-status'] ?? '')), 'yes')) {
            return true;
        }

        $action = strtolower(trim($headers['x-rspamd-action'] ?? ''));

        return in_array($action, self::RSPAMD_SPAM_ACTIONS, true);
    }

    public function isSpam(string $email, string $subject, string $message): bool
    {
        // Check banned email patterns from ticket_spam_filters
        $emailFilters = TicketSpamFilter::where("type", "email")->pluck("content")->toArray();
        foreach ($emailFilters as $pattern) {
            $pattern = trim($pattern);
            if (!$pattern) {
                continue;
            }
            if (str_contains(strtolower($email), strtolower($pattern))) {
                Log::info("Ticket spam filter: blocked address matching pattern \"{$pattern}\"");
                return true;
            }
        }

        // Check banned keywords in subject/message
        $keywordFilters = TicketSpamFilter::where("type", "keyword")->pluck("content")->toArray();
        $content = strtolower($subject . " " . $message);
        foreach ($keywordFilters as $keyword) {
            $keyword = trim(strtolower($keyword));
            if (!$keyword) {
                continue;
            }
            if (str_contains($content, $keyword)) {
                Log::info("Ticket spam filter: blocked content matching keyword \"{$keyword}\"");
                return true;
            }
        }

        // Rate limit: max tickets per hour per email
        $maxPerHour = (int) Setting::get("TicketSpamMaxPerHour", 5);
        if ($maxPerHour > 0) {
            $recentCount = Ticket::where("email", $email)
                ->where("created_at", ">=", now()->subHour())
                ->count();
            if ($recentCount >= $maxPerHour) {
                Log::info("Ticket spam filter: rate limit exceeded ({$recentCount}/{$maxPerHour} in the last hour)");
                return true;
            }
        }

        return false;
    }
}
