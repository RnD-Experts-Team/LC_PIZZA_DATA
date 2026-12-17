<?php

namespace App\Providers;

use App\Services\Incentives\ScoreSources\FixtureScoreSource;
use App\Services\Incentives\ScoreSources\ReportsScoreSource;
use App\Services\Incentives\ScoreSources\ScoreSource;
use Illuminate\Support\ServiceProvider;

class IncentivesServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ScoreSource::class, fn () => config('incentives.score_source') === 'fixture'
            ? new FixtureScoreSource()
            : new ReportsScoreSource());
    }

    public function boot(): void
    {
        \App\Models\Goal::observe(\App\Observers\GoalObserver::class);
    }
}
