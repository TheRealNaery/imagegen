<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('credit_transactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained()->restrictOnDelete(); // money records outlive accounts
            $table->string('type', 20);
            // Signed nanodollars: purchases add, charges subtract.
            $table->bigInteger('amount_nanos');
            $table->bigInteger('balance_after_nanos');
            // UNIQUE: a generation can be charged at most once, whatever reports it
            // (webhook, duplicate webhook, poll, idempotent replay).
            $table->foreignId('generation_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->string('description');
            $table->timestamp('created_at')->useCurrent();

            $table->index(['user_id', 'id']);
        });

        DB::statement("ALTER TABLE credit_transactions ADD CONSTRAINT credit_transactions_type_check
            CHECK ((type = 'purchase' AND amount_nanos > 0 AND generation_id IS NULL)
                OR (type = 'charge' AND amount_nanos <= 0 AND generation_id IS NOT NULL))");
    }

    public function down(): void
    {
        Schema::dropIfExists('credit_transactions');
    }
};
