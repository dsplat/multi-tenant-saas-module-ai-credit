<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ai_credit_credentials', function (Blueprint $t) {
            $t->unsignedBigInteger('ai_credit_credential_id')->primary();
            $t->unsignedBigInteger('tenant_id');
            $t->unsignedBigInteger('user_id');
            $t->string('gateway', 64);
            $t->string('username', 64);
            $t->text('secret');
            $t->timestamps();
            $t->unique(['tenant_id', 'user_id', 'gateway'], 'ai_credit_gateway_identity');
            $t->unique(['gateway', 'username']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ai_credit_credentials');
    }
};
