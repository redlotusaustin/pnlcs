<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/*
 * Build 0.20.0, FR11: "we could not ask your server" is not "you have no
 * domains".
 *
 * Core maps an empty domain list onto `hosting.*.no_domains` — "No domains on
 * this service yet." — whatever the reason for it being empty. So when client
 * #2's server was destroyed, the Databases, Backups and DNS screens told them
 * they had never set anything up, next to a backup count from a cache. These
 * are the words for the other reason.
 *
 * Seeding only inserts what is missing, so a key added after the hosting
 * catalogue was first seeded needs its own migration or it renders as a raw
 * translation key (the lesson of 2026_08_17_160000).
 */
return new class extends Migration
{
    private const GROUP = 'client';

    private const VALUE = 'We could not ask your server for this just now, so nothing can be listed. Your data has not been changed.';

    private const KEYS = [
        'hosting.backups.unavailable',
        'hosting.cron.unavailable',
        'hosting.databases.unavailable',
        'hosting.dns.unavailable',
        'hosting.subdomains.unavailable',
    ];

    public function up(): void
    {
        foreach (self::KEYS as $key) {
            $exists = DB::table('dynamic_translations')
                ->where('language', 'en')
                ->where('group', self::GROUP)
                ->where('key', $key)
                ->exists();

            if ($exists) {
                continue;
            }

            DB::table('dynamic_translations')->insert([
                'language' => 'en',
                'group' => self::GROUP,
                'key' => $key,
                'value' => self::VALUE,
                'is_auto_translated' => false,
                'is_reviewed' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        $this->flush();
    }

    public function down(): void
    {
        DB::table('dynamic_translations')
            ->where('language', 'en')
            ->where('group', self::GROUP)
            ->whereIn('key', self::KEYS)
            ->delete();

        $this->flush();
    }

    /** Translations are cached per language and group; a new key is invisible until this runs. */
    private function flush(): void
    {
        try {
            foreach (DB::table('dynamic_translations')->distinct()->pluck('language') as $lang) {
                Cache::forget("translations:{$lang}:".self::GROUP);
            }
        } catch (\Throwable $e) {
            // A cache store that is not reachable during migrate must not fail
            // the migration; the keys are in the table either way.
        }
    }
};
