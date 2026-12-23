<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    /**
     * Little Caesars' restaurant reviews (GOER, and Top Ops before it), one per visit,
     * read from the report files the review site exports.
     */
    public function up(): void
    {
        Schema::create('goer_reviews', function (Blueprint $table) {
            $table->id();
            // The review's ID on the review site, from the end of the exported file's name (the report
            // itself does not carry it). A different ID is a different review, even with the same answers.
            $table->unsignedBigInteger('report_number')->unique();
            $table->string('store_number', 50);
            $table->string('form_name', 100);
            $table->string('review_type', 100);
            $table->string('auditor');
            $table->date('review_date');
            // Clock times as printed in the report, which names no time zone.
            $table->dateTime('started_at');
            $table->dateTime('ended_at')->nullable();
            $table->dateTime('uploaded_at')->nullable();
            // The official result. Any auto-fail answer makes the score 0.
            $table->decimal('score', 5, 2);
            $table->string('rating', 30);
            // The points earned before that rule, and their share of the total.
            $table->unsignedSmallInteger('points');
            $table->unsignedSmallInteger('total_points');
            $table->decimal('points_score', 5, 2);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index(['store_number', 'review_date']);
            $table->index('review_date');
        });

        Schema::create('goer_review_categories', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goer_review_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('name', 100);
            $table->unsignedSmallInteger('points');
            $table->unsignedSmallInteger('total_points');
            $table->decimal('score', 5, 2)->nullable();

            $table->unique(['goer_review_id', 'name']);
        });

        Schema::create('goer_review_answers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goer_review_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            $table->string('section', 100);
            $table->string('category', 100)->nullable();
            $table->string('question', 500);
            $table->string('answer', 100);
            // Null when the question is not scored (N/A in the report).
            $table->unsignedSmallInteger('points')->nullable();
            $table->unsignedSmallInteger('total_points')->nullable();
            // Listed in the report's critical question summary: a critical question that lost points. Being
            // listed does not zero the score by itself.
            $table->boolean('is_critical')->default(false);
            // This answer failed the whole review by itself: any one of them makes the score 0.
            $table->boolean('is_auto_fail')->default(false);

            $table->unique(['goer_review_id', 'position']);
        });

        Schema::create('goer_review_comments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('goer_review_answer_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position');
            // finding = picked from the form's list; note = written by the auditor.
            $table->enum('kind', ['finding', 'note']);
            $table->text('comment');

            $table->unique(['goer_review_answer_id', 'position']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('goer_review_comments');
        Schema::dropIfExists('goer_review_answers');
        Schema::dropIfExists('goer_review_categories');
        Schema::dropIfExists('goer_reviews');
    }
};
