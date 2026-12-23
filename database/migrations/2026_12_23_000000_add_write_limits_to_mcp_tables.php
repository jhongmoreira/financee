<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('mcp_tokens', function (Blueprint $table) {
            $table->unsignedBigInteger('max_write_amount_cents')->nullable()->after('max_history_months');
            $table->unsignedSmallInteger('max_writes_per_day')->nullable()->after('max_write_amount_cents');
        });

        Schema::table('mcp_oauth_codes', function (Blueprint $table) {
            $table->unsignedBigInteger('max_write_amount_cents')->nullable()->after('max_history_months');
            $table->unsignedSmallInteger('max_writes_per_day')->nullable()->after('max_write_amount_cents');
        });

        Schema::create('mcp_write_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('mcp_token_id')->constrained('mcp_tokens')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('tool', 64);
            $table->string('subject_type', 40)->nullable();
            $table->unsignedBigInteger('subject_id')->nullable();
            $table->unsignedBigInteger('amount_cents')->nullable();
            $table->string('summary', 250);
            $table->timestamp('created_at')->index();

            $table->index(['mcp_token_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('mcp_write_logs');

        Schema::table('mcp_oauth_codes', function (Blueprint $table) {
            $table->dropColumn(['max_write_amount_cents', 'max_writes_per_day']);
        });

        Schema::table('mcp_tokens', function (Blueprint $table) {
            $table->dropColumn(['max_write_amount_cents', 'max_writes_per_day']);
        });
    }
};
