<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {

    public function up(): void
    {
        Schema::create('discounts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->string('code')->unique();
            $table->string('name');
            $table->enum('type', ['percentage', 'fixed']);
            // percentage: store percent with two decimal precision (e.g., 12.5 -> 12.50)
            $table->decimal('percent', 5, 2)->nullable();
            // fixed: store in integer cents
            $table->unsignedBigInteger('amount_cents')->nullable();
            $table->unsignedInteger('priority')->default(100);
            $table->boolean('active')->default(true);
            $table->timestamp('starts_at')->nullable();
            $table->timestamp('ends_at')->nullable();
            $table->timestamps();
            $table->index(['active', 'starts_at', 'ends_at']);
        });

        Schema::create('user_discounts', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('discount_id')->constrained('discounts')->cascadeOnDelete();
            $table->unsignedInteger('usage_limit')->default(config('discounts.defaults.per_user_usage_limit', 1));
            $table->unsignedInteger('used_count')->default(0);
            $table->timestamp('assigned_at')->useCurrent();
            $table->timestamp('revoked_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();
            $table->unique(['user_id', 'discount_id']);
            $table->index(['user_id', 'revoked_at']);
        });

        Schema::create('discount_audits', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->uuid('application_uid');
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('discount_id')->constrained('discounts')->cascadeOnDelete();
            $table->string('context_key'); // e.g., "order:12345"
            $table->timestamp('applied_at')->useCurrent();

            $table->unsignedBigInteger('subtotal_before_cents');
            $table->unsignedBigInteger('line_amount_cents'); // this discount's contribution
            $table->unsignedBigInteger('subtotal_after_cents');

            $table->json('meta')->nullable();
            $table->timestamps();

            // Idempotency and lookup
            $table->unique(['user_id', 'discount_id', 'context_key']);
            $table->index(['user_id', 'context_key']);
            $table->index('application_uid');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('discount_audits');
        Schema::dropIfExists('user_discounts');
        Schema::dropIfExists('discounts');
    }
};
