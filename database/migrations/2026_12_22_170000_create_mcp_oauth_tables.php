<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mcp_oauth_clients', function (Blueprint $table) {
            $table->id();
            $table->string('client_id', 64)->unique();
            $table->string('client_secret_hash', 64)->nullable();
            $table->string('name', 120);
            $table->json('redirect_uris');
            $table->string('token_endpoint_auth_method', 32)->default('none');
            $table->timestamps();
        });

        Schema::create('mcp_oauth_codes', function (Blueprint $table) {
            $table->id();
            $table->string('code_hash', 64)->unique();
            $table->string('client_id', 64)->index();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->string('redirect_uri', 512);
            $table->string('code_challenge', 128);
            $table->string('code_challenge_method', 16)->default('S256');
            $table->string('resource', 255)->nullable();
            $table->json('scopes');
            $table->unsignedSmallInteger('max_history_months')->nullable();
            $table->boolean('hide_notes')->default(false);
            $table->text('instructions')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamps();
        });

        Schema::table('mcp_tokens', function (Blueprint $table) {
            $table->string('oauth_client_id', 64)->nullable()->index()->after('token_prefix');
            $table->string('refresh_token_hash', 64)->nullable()->unique()->after('oauth_client_id');
            $table->timestamp('expires_at')->nullable()->after('last_used_at');
        });
    }

    public function down(): void
    {
        Schema::table('mcp_tokens', function (Blueprint $table) {
            $table->dropUnique(['refresh_token_hash']);
            $table->dropIndex(['oauth_client_id']);
            $table->dropColumn(['oauth_client_id', 'refresh_token_hash', 'expires_at']);
        });

        Schema::dropIfExists('mcp_oauth_codes');
        Schema::dropIfExists('mcp_oauth_clients');
    }
};
