<?php

namespace Tests\Concerns;

/**
 * Perfect Day tests run on the in-memory sqlite connection and migrate only
 * what they need (the employees table plus every 2026_12_03_1000xx migration)
 * rather than the full history, which carries MySQL-only migrations.
 * Use with Illuminate\Foundation\Testing\TestCase, like ThrottleTest does.
 */
trait MigratesPerfectDay
{
    protected function migratePerfectDay(): void
    {
        $this->artisan('migrate', [
            '--path' => $this->perfectDayMigrationPaths(),
            '--realpath' => true,
            '--force' => true,
        ])->assertExitCode(0);
    }

    /** @return array<int, string> */
    protected function perfectDayMigrationPaths(): array
    {
        return array_merge(
            [database_path('migrations/2026_04_20_153837_create_employees_table.php')],
            glob(database_path('migrations/2026_12_03_1000*.php')) ?: [],
        );
    }
}
