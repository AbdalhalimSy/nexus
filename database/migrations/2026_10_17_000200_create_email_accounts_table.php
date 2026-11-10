<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('email_accounts', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name', 120);
            $table->string('email_address', 254);
            $table->string('from_name', 120)->nullable();
            $table->string('provider', 20)->default('imap'); // imap | gmail | microsoft
            $table->string('auth_type', 20)->default('password'); // password | oauth

            $table->string('imap_host', 253)->nullable();
            $table->unsignedSmallInteger('imap_port')->nullable();
            $table->string('imap_encryption', 10)->nullable(); // ssl | starttls
            $table->string('smtp_host', 253)->nullable();
            $table->unsignedSmallInteger('smtp_port')->nullable();
            $table->string('smtp_encryption', 10)->nullable(); // ssl | starttls
            $table->string('username', 254)->nullable();

            // Encrypted JSON (password, OAuth tokens). Never serialized to API responses.
            $table->text('credentials')->nullable();

            $table->string('status', 20)->default('active'); // active | disabled | disconnected
            $table->string('imap_health', 20)->default('unknown'); // unknown | ok | error
            $table->string('smtp_health', 20)->default('unknown');
            $table->timestamp('imap_checked_at')->nullable();
            $table->timestamp('smtp_checked_at')->nullable();
            $table->string('last_error', 500)->nullable();
            $table->json('capabilities')->nullable();
            $table->json('restrictions')->nullable();
            $table->string('sent_folder', 200)->nullable();
            $table->string('drafts_folder', 200)->nullable();
            $table->timestamps();

            $table->unique(['email_address', 'provider']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('email_accounts');
    }
};
