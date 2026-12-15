<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('generations', function (Blueprint $table) {
            $table->id();
            // Our public id. Also the Idempotency-Key and metadata.generation_id sent to
            // Pixelforge, so a retry or an early webhook always finds this row.
            $table->ulid('ulid')->unique();
            $table->foreignId('user_id')->constrained()->restrictOnDelete(); // money records outlive accounts
            $table->string('provider_id')->nullable()->unique();
            $table->string('status', 20);

            $table->text('prompt');
            $table->string('size', 20);
            $table->string('quality', 10);
            $table->jsonb('reference_images');

            // What the user was shown before submitting (user price, nanodollars). The
            // maximum is held from their balance while the generation is in flight.
            $table->bigInteger('estimate_min_nanos');
            $table->bigInteger('estimate_max_nanos');

            // Fixed by Pixelforge when it accepted the generation.
            $table->jsonb('rates')->nullable();
            $table->unsignedInteger('input_text_tokens')->nullable();
            $table->unsignedInteger('input_image_tokens')->nullable();
            $table->unsignedInteger('output_tokens')->nullable();
            $table->unsignedInteger('reasoning_tokens')->nullable();

            // Set exactly once, when the generation reaches a final status.
            $table->bigInteger('provider_cost_nanos')->nullable();
            $table->bigInteger('charge_nanos')->nullable();

            $table->text('image_url')->nullable();
            $table->timestamp('image_url_expires_at')->nullable();
            $table->string('error_code')->nullable();
            $table->text('error_message')->nullable();

            // Submission bookkeeping (see SubmitGenerationToPixelforge).
            $table->unsignedSmallInteger('submit_attempts')->default(0);
            $table->boolean('submit_outcome_unknown')->default(false);
            $table->timestamp('last_submit_attempt_at')->nullable();

            // Pixelforge's own timestamps, in UTC. completed_at decides the billing day.
            $table->timestamp('provider_created_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();
            $table->timestamps();

            $table->index(['user_id', 'created_at']);
            $table->index(['status', 'last_synced_at']);
            $table->index('completed_at');
        });

        DB::statement("ALTER TABLE generations ADD CONSTRAINT generations_status_check
            CHECK (status IN ('pending', 'queued', 'processing', 'succeeded', 'failed'))");
        // Money is recorded if and only if the generation is final; failed ones record 0.
        DB::statement("ALTER TABLE generations ADD CONSTRAINT generations_final_money_check
            CHECK ((status IN ('succeeded', 'failed')) = (charge_nanos IS NOT NULL AND provider_cost_nanos IS NOT NULL))");
        DB::statement("ALTER TABLE generations ADD CONSTRAINT generations_failed_is_free_check
            CHECK (status <> 'failed' OR (charge_nanos = 0 AND provider_cost_nanos = 0))");
        DB::statement('ALTER TABLE generations ADD CONSTRAINT generations_estimate_check
            CHECK (estimate_min_nanos >= 0 AND estimate_max_nanos >= estimate_min_nanos)');
    }

    public function down(): void
    {
        Schema::dropIfExists('generations');
    }
};
