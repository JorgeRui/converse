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
            : throw new InvalidArgumentException(sprintf(
                'Converse storage driver [%s] must implement the [%s] contract.',
                $driver ?? $this->getDefaultDriver(),
                ConversationStore::class,
            ));
    }

    protected function createDatabaseDriver(): DatabaseConversationStore
    {
        return $this->container->make(DatabaseConversationStore::class);
    }
}
