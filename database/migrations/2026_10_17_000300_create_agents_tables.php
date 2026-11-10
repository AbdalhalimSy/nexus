<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agents', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->string('client_type', 40)->nullable(); // informational: claude, codex, grok, cursor, other
            $table->string('status', 20)->default('active'); // active | suspended | revoked
            $table->timestamp('last_used_at')->nullable();
            $table->string('last_ip', 45)->nullable();
            $table->string('last_client', 200)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        Schema::create('agent_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120)->default('default');
            $table->string('token_prefix', 16); // first characters, for display only
            $table->char('token_hash', 64)->unique(); // sha256 of the full token
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();

            $table->index(['agent_id', 'revoked_at']);
        });

        Schema::create('agent_account_permissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agent_id')->constrained()->cascadeOnDelete();
            $table->foreignId('email_account_id')->constrained()->cascadeOnDelete();
            $table->boolean('can_read')->default(false);
            $table->boolean('can_search')->default(false);
            $table->boolean('can_read_attachments')->default(false);
            $table->boolean('can_draft')->default(false);
            $table->boolean('can_request_send')->default(false);
            $table->boolean('can_execute_approved_send')->default(false);
            $table->boolean('can_mark')->default(false);
            $table->boolean('can_move')->default(false);
            $table->json('allowed_folders')->nullable(); // null = all folders
            $table->timestamps();

            $table->unique(['agent_id', 'email_account_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agent_account_permissions');
        Schema::dropIfExists('agent_tokens');
        Schema::dropIfExists('agents');
    }
};
