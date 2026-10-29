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
        Schema::table('converse_threads', function (Blueprint $table): void {
            $table->unsignedInteger('last_event_sequence')->default(0);
        });

        Schema::create('converse_runs', function (Blueprint $table): void {
            $table->string('id')->primary();
            $table->foreignId('thread_id')->constrained('converse_threads')->cascadeOnDelete();
            $table->string('thread_lock')->unique();
            $table->string('status');
            $table->string('prompt_message_id')->nullable();
            $table->string('client_message_id')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamps();

            $table->index(['thread_id', 'status']);
            $table->index(['thread_id', 'client_message_id']);
        });

        Schema::create('converse_thread_events', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('thread_id')->constrained('converse_threads')->cascadeOnDelete();
            $table->string('run_id');
            $table->foreign('run_id')->references('id')->on('converse_runs')->cascadeOnDelete();
            $table->unsignedInteger('sequence');
            $table->longText('payload');
            $table->timestamp('created_at')->nullable();

            $table->unique(['thread_id', 'sequence']);
            $table->index(['run_id', 'sequence']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('converse_thread_events');
        Schema::dropIfExists('converse_runs');

        Schema::table('converse_threads', function (Blueprint $table): void {
            $table->dropColumn('last_event_sequence');
        });
    }

    /**
     * Get the database connection name to use for the migration.
     */
    public function getConnection(): ?string
    {
        return config('converse.storage.connection') ?? parent::getConnection();
    }
};
