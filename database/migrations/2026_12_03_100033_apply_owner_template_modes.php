<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * The owner's choices (2026-12-21) for databases seeded before them; the create-only catalog seeder
 * never rewrites an existing template. The templates the owner edited are once per store, and the
 * Blue Line and Pepsi orders are active again (their per-store order days come from tasks:import-keys).
 * A fresh database gets the same from the seeder, so here nothing matches.
 */
return new class extends Migration
{
    private const ONCE_PER_STORE = ['ds-daily-checklist', 'hnr-daily', 'pi-portioning', 'pi-usage-review', 'or-receive-order'];

    private const ACTIVE = ['blueline-order', 'pepsi-order'];

    public function up(): void
    {
        DB::table('task_templates')->whereIn('slug', self::ONCE_PER_STORE)->where('fill_mode', 'each_manager')
            ->update(['fill_mode' => 'store_once', 'updated_at' => now()]);

        DB::table('task_templates')->whereIn('slug', self::ACTIVE)->where('is_active', false)
            ->update(['is_active' => true, 'updated_at' => now()]);
    }

    public function down(): void
    {
        // A data choice: nothing to put back.
    }
};
