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
        Schema::create('converse_linked_accounts', function (Blueprint $table): void {
            $table->id();
            $table->string('connection');
            $table->string('external_id');
            $table->json('external_user')->nullable();
            $table->morphs('account');
            $table->timestamps();

            $table->unique(['connection', 'external_id']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('converse_linked_accounts');
    }

    /**
     * Get the database connection name to use for the migration.
     */
    public function getConnection(): ?string
    {
        return config('converse.storage.connection') ?? parent::getConnection();
    }
};
