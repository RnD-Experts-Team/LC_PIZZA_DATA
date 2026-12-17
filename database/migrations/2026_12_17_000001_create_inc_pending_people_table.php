<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * People from the "who worked where" file that have no dashboard account yet.
 * They wait here with the weeks they worked (assignments JSON) until the
 * specialist links them to an account; then the weeks move to inc_assignments.
 * Kept apart from inc_people so everything keyed by user_id stays unchanged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inc_pending_people', function (Blueprint $table) {
            $table->id();
            $table->string('match_key')->unique(); // email, or the name, lower-cased
            $table->string('name');
            $table->string('email')->nullable();
            $table->unsignedBigInteger('given_user_id')->nullable(); // an id typed in the file that had no account
            $table->string('position');
            $table->unsignedTinyInteger('shift')->nullable();
            $table->date('start_date')->nullable();
            $table->json('assignments'); // [{week_start, store_id, days}]
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inc_pending_people');
    }
};
