<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_drafts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('email_account_id')->constrained()->cascadeOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained()->nullOnDelete();
            $table->json('to')->nullable();
            $table->json('cc')->nullable();
            $table->json('bcc')->nullable();
            $table->string('subject', 998)->default('');
            $table->longText('body_text')->nullable();
            $table->longText('body_html')->nullable();
            $table->json('reference')->nullable(); // {mode: reply|reply_all|forward, folder, uid}
            $table->json('attachments')->nullable();
            $table->timestamps();

            $table->index(['email_account_id', 'updated_at']);
        });

        Schema::create('send_requests', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('email_account_id')->constrained()->restrictOnDelete();
            $table->foreignId('agent_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('draft_id')->nullable()->constrained('email_drafts')->nullOnDelete();
            $table->string('source', 10); // agent | owner
            $table->string('status', 20)->default('pending');
            // pending | approved | rejected | cancelled | expired | sending | sent | failed | uncertain

            // Immutable payload: exactly what will be sent. payload_hash = sha256(canonical json).
            $table->json('payload');
            $table->char('payload_hash', 64);
            $table->string('message_id', 255)->unique(); // RFC 5322 Message-ID generated at request time
            $table->string('idempotency_key', 120)->nullable();
            $table->string('idempotency_scope', 80); // "agent:{id}" | "owner"
            $table->string('summary', 300)->nullable();

            $table->char('approved_payload_hash', 64)->nullable();
            $table->timestamp('approved_at')->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('rejected_at')->nullable();
            $table->string('decision_note', 500)->nullable();
            $table->timestamp('expires_at')->nullable();

            $table->unsignedInteger('attempt_count')->default(0);
            $table->timestamp('sending_started_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->string('last_error', 1000)->nullable();
            $table->timestamps();

            $table->unique(['idempotency_scope', 'idempotency_key']);
            $table->index(['status', 'created_at']);
        });

        Schema::create('send_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('send_request_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('attempt_number');
            $table->string('triggered_by', 20); // owner | agent
            $table->string('outcome', 20)->default('in_progress'); // in_progress | sent | failed | uncertain
            $table->string('smtp_response', 1000)->nullable();
            $table->string('error', 1000)->nullable();
            $table->timestamp('started_at');
            $table->timestamp('finished_at')->nullable();
            $table->timestamps();

            $table->unique(['send_request_id', 'attempt_number']);
        });

        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->string('actor_type', 10); // owner | agent | system
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->foreignId('agent_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('email_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('category', 20); // auth | account | agent | access | mail | send | security | system
            $table->string('action', 80);
            $table->string('outcome', 10); // success | denied | failed
            $table->string('severity', 10)->default('info'); // info | warning | critical
            $table->string('ip_address', 45)->nullable();
            $table->string('user_agent', 255)->nullable();
            $table->json('context')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['category', 'created_at']);
            $table->index(['agent_id', 'created_at']);
            $table->index(['outcome', 'created_at']);
            $table->index('created_at');
        });

        Schema::create('settings', function (Blueprint $table) {
            $table->string('key', 100)->primary();
            $table->json('value');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('settings');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('send_attempts');
        Schema::dropIfExists('send_requests');
        Schema::dropIfExists('email_drafts');
    }
};
