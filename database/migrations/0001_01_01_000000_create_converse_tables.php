<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('converse_threads', function (Blueprint $table): void {
            $table->id();
            $table->string('bot');
            $table->string('connection');
            $table->string('external_id');
            $table->string('channel');
            $table->string('type')->nullable();
            $table->string('agent_conversation_id')->nullable();
            $table->json('pending_approvals')->nullable();
            $table->timestamp('subscribed_at')->nullable();
            $table->json('meta')->nullable();
            $table->timestamps();

            $table->unique(['bot', 'connection', 'external_id']);
            $table->index(['bot', 'connection', 'channel']);
        });

        Schema::create('converse_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('thread_id')->constrained('converse_threads')->cascadeOnDelete();
            $table->string('role');
            $table->string('status');
            $table->string('external_id')->nullable();
            $table->json('external_user')->nullable();
            $table->text('text');
            $table->string('type');
            $table->json('attachments')->nullable();
            $table->timestamp('external_sent_at', 6);
            $table->timestamp('external_edited_at', 6)->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['thread_id', 'external_id']);
            $table->index(['thread_id', 'status', 'external_sent_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('converse_messages');
        Schema::dropIfExists('converse_threads');
    }

    /**
     * Get the database connection name to use for the migration.
     */
    public function getConnection(): ?string
    {
        return config('converse.storage.connection') ?? parent::getConnection();
    }
};
