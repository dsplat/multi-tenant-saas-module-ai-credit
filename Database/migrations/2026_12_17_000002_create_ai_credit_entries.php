<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_credit_entries', function (Blueprint $t) {
            $t->unsignedBigInteger('ai_credit_entry_id')->primary();
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('kind', 20);
            $t->string('reference', 100);
            $t->string('state', 20);
            $t->unsignedBigInteger('amount_fen');
            $t->unsignedBigInteger('remaining_fen')->default(0);
            $t->timestamp('expires_at')->nullable();
            $t->json('details');
            $t->timestamps();
            $t->unique(['tenant_id', 'kind', 'reference']);
            $t->index(['tenant_id', 'user_id', 'state', 'kind'], 'ai_credit_owner');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_credit_entries');
    }
};
