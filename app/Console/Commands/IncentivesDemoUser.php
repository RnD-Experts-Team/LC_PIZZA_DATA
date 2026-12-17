<?php

namespace App\Console\Commands;

use App\Models\Incentives\IncAssignment;
use App\Models\Incentives\IncPerson;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * LOCAL TESTING ONLY. Puts your real pizzasys account into the incentives
 * demo: makes sure the user exists here (normally synced by NATS) and adds
 * them as a person working in a demo store in the December weeks.
 *
 *   php artisan incentives:demo-user 812 "Your Name" --store=99001
 */
class IncentivesDemoUser extends Command
{
    protected $signature = 'incentives:demo-user {user_id} {name} {--email=} {--position=Store Manager} {--shift=3} {--store=99001}';

    protected $description = 'Local testing: add your own account to the incentives demo data';

    public function handle(): int
    {
        if (app()->environment('production')) {
            $this->error('Not in production.');

            return self::FAILURE;
        }

        $id = (int) $this->argument('user_id');
        $user = User::query()->find($id) ?? User::query()->create([
            'id' => $id,
            'name' => $this->argument('name'),
            'email' => $this->option('email') ?: "user{$id}@example.test",
        ]);

        IncPerson::query()->updateOrCreate(['user_id' => $id], [
            'name' => $user->name,
            'position' => $this->option('position'),
            'shift' => (int) $this->option('shift'),
            'start_date' => '2024-01-01',
            'active' => true,
        ]);

        foreach (['2026-12-01', '2026-12-08'] as $week) {
            IncAssignment::query()->updateOrCreate(
                ['user_id' => $id, 'week_start' => $week, 'store_id' => $this->option('store')],
                ['days' => 2],
            );
        }

        $this->info("User {$id} ({$user->name}) is in the incentives demo, store {$this->option('store')}, weeks 2026-12-01 and 2026-12-08.");

        return self::SUCCESS;
    }
}
