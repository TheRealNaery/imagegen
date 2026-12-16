<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * Reference images users upload, beyond the brief (see WALKTHROUGH "Beyond the brief").
 * Kept in Postgres because the web container has no lasting disk: the rows survive
 * deploys, and the scheduler can prune them. Dropping this table removes the feature's
 * data and nothing else.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('reference_uploads', function (Blueprint $table) {
            $table->id();
            $table->ulid('ulid')->unique(); // in the signed link
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('width');
            $table->unsignedSmallInteger('height');
            // The re-saved WebP, base64. At most 2048 pixels a side: usually a few hundred
            // KB, about 1.3 MB for the noisiest image (measured 2026-12-16).
            $table->text('data');
            $table->timestamps();

            $table->index('created_at'); // for the daily cap and the hourly prune
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('reference_uploads');
    }
};
