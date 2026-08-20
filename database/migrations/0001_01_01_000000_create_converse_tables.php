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
            $table->string('bot')->default('');
            $table->string('connection');
            $table->string('external_id');
            $table->timestamp('subscribed_at')->nullable();
            $table->json('state')->nullable();
            $table->timestamp('last_activity_at')->nullable()->index();
            $table->timestamps();

            $table->unique(['bot', 'connection', 'external_id']);
        });

        Schema::create('converse_messages', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('thread_id')->constrained('converse_threads')->cascadeOnDelete();
            $table->string('role');
            $table->string('platform_message_id')->nullable();
            $table->string('event_id')->nullable();
            $table->string('author_id')->nullable();
            $table->json('author')->nullable();
            $table->text('text');
            $table->string('type')->default('message');
            $table->json('raw')->nullable();
            $table->json('meta')->nullable();
            $table->timestamp('sent_at');
            $table->timestamp('edited_at')->nullable();
            $table->timestamp('processed_at')->nullable();
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['thread_id', 'platform_message_id']);
            $table->index(['thread_id', 'processed_at']);
            $table->index(['thread_id', 'author_id']);
        });

        Schema::create('converse_thread_agent_conversations', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('thread_id')->constrained('converse_threads')->cascadeOnDelete();
            $table->string('agent');
            $table->string('conversation_id');
            $table->timestamps();

            $table->unique(['thread_id', 'agent']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('converse_thread_agent_conversations');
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
