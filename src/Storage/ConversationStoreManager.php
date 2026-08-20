<?php

declare(strict_types=1);

namespace Laravel\Converse\Storage;

use Illuminate\Support\Manager;
use InvalidArgumentException;
use Laravel\Converse\Contracts\ConversationStore;

class ConversationStoreManager extends Manager
{
    public function getDefaultDriver(): string
    {
        return (string) $this->config->get('converse.storage.driver', 'database');
    }

    public function store(?string $driver = null): ConversationStore
    {
        $store = $this->driver($driver);

        return $store instanceof ConversationStore
            ? $store
            : throw new InvalidArgumentException('Converse storage drivers must implement the ConversationStore contract.');
    }

    protected function createDatabaseDriver(): DatabaseConversationStore
    {
        return $this->container->make(DatabaseConversationStore::class);
    }
}
