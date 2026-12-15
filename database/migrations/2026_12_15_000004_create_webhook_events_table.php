<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('webhook_events', function (Blueprint $table) {
            // Pixelforge's event id (evt_...). The primary key is what makes a second
            // delivery of the same event a no-op.
            $table->string('id')->primary();
            $table->string('type');
            $table->foreignId('generation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('provider_generation_id')->nullable();
            $table->unsignedSmallInteger('delivery_attempt')->nullable();
            // applied | ignored (stale or out of order) | unmatched | ping
            $table->string('outcome', 20);
            $table->unsignedInteger('duplicate_deliveries')->default(0);
            $table->jsonb('payload');
            $table->timestamp('received_at')->useCurrent();
            $table->timestamp('last_received_at')->useCurrent();

            $table->index('generation_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('webhook_events');
    }
};
