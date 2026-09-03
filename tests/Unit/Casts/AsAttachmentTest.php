<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Storage;
use Laravel\Converse\Attachment;
use Laravel\Converse\Casts\AsAttachment;
use Laravel\Converse\Models\Message;

beforeEach(function (): void {
    Storage::fake('attachments');

    config()->set('converse.attachments.disk', 'attachments');
});

it('stores nothing for a message that carries no attachment column', function (): void {
    $cast = new AsAttachment;

    expect($cast->set(new Message, 'attachments', null, []))->toBeNull()
        ->and($cast->get(new Message, 'attachments', null, []))->toBeEmpty();
});

it('round trips attachments through the stored json', function (): void {
    $cast = new AsAttachment;
    $attachment = Attachment::fromStorage('converse/notes.txt', 'attachments', 'notes.txt');

    $stored = $cast->set(new Message, 'attachments', [$attachment], []);

    expect($stored)->toBeString()
        ->and($cast->get(new Message, 'attachments', $stored, []))->toEqual([$attachment]);
});

it('rehydrates attachments already handed over as an array', function (): void {
    $cast = new AsAttachment;

    $attachments = $cast->get(new Message, 'attachments', [['type' => 'document', 'name' => 'notes.txt']], []);

    expect($attachments)->toHaveCount(1)
        ->and($attachments[0]->name())->toBe('notes.txt')
        ->and($attachments[0]->isStored())->toBeFalse();
});
