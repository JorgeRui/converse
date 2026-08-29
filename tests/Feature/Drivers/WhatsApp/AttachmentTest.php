<?php

declare(strict_types=1);

use Illuminate\Support\Facades\Http;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Exceptions\AttachmentException;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\Attachment;
use Laravel\Converse\ValueObjects\ThreadId;

beforeEach(function (): void {
    config()->set('converse.connections.whatsapp.access_token', 'wa-token');
    config()->set('converse.connections.whatsapp.phone_number_id', 'PHONE1');

    $this->driver = Converse::connection('whatsapp');
});

function whatsAppMessage(array $message): array
{
    $payload = payload('whatsapp/message');
    $payload['entry'][0]['changes'][0]['value']['messages'][0] = [
        'from' => '15551234567',
        'id' => 'wamid.1',
        'timestamp' => '1700000001',
        ...$message,
    ];

    return $payload;
}

it('normalizes media messages into attachments and keeps the caption as text', function (): void {
    [$message] = iterator_to_array($this->driver->events(whatsAppMessage([
        'type' => 'image',
        'image' => ['id' => 'MEDIA1', 'mime_type' => 'image/jpeg', 'caption' => 'Receipt'],
    ])));

    expect($message->text)->toBe('Receipt')
        ->and($message->attachments)->toHaveCount(1)
        ->and($message->attachments[0]->type)->toBe(AttachmentType::Image)
        ->and($message->attachments[0]->id)->toBe('MEDIA1')
        ->and($message->attachments[0]->mimeType)->toBe('image/jpeg');
});

it('no longer fabricates placeholder text for media', function (): void {
    [$message] = iterator_to_array($this->driver->events(whatsAppMessage([
        'type' => 'document',
        'document' => ['id' => 'D1', 'mime_type' => 'application/pdf', 'filename' => 'invoice.pdf'],
    ])));

    expect($message->text)->toBeEmpty()
        ->and($message->attachments[0]->name)->toBe('invoice.pdf');
});

it('strips codec parameters from the declared media type', function (): void {
    [$message] = iterator_to_array($this->driver->events(whatsAppMessage([
        'type' => 'audio',
        'audio' => ['id' => 'A1', 'mime_type' => 'audio/ogg; codecs=opus', 'voice' => true],
    ])));

    expect($message->attachments[0]->mimeType)->toBe('audio/ogg');
});

it('normalizes stickers and videos', function (string $type, string $mimeType, AttachmentType $expected): void {
    [$message] = iterator_to_array($this->driver->events(whatsAppMessage([
        'type' => $type,
        $type => ['id' => 'M1', 'mime_type' => $mimeType],
    ])));

    expect($message->text)->toBeEmpty()
        ->and($message->attachments[0]->type)->toBe($expected);
})->with([
    ['sticker', 'image/webp', AttachmentType::Image],
    ['video', 'video/mp4', AttachmentType::Video],
]);

it('resolves a media ID before downloading it', function (): void {
    Http::fake([
        'graph.facebook.com/*/A1' => Http::response(['url' => 'https://lookaside.fbsbx.com/whatsapp/A1', 'mime_type' => 'audio/ogg']),
        'lookaside.fbsbx.com/*' => Http::response('OGGDATA'),
    ]);

    expect($this->driver->download(new Attachment(AttachmentType::Audio, id: 'A1'), 1024, 10))->toBe('OGGDATA');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), 'lookaside.fbsbx.com')
        && $request->hasHeader('Authorization', 'Bearer wa-token'));
});

it('refuses a media URL pointing somewhere other than Meta', function (): void {
    Http::fake([
        'graph.facebook.com/*/A1' => Http::response(['url' => 'http://169.254.169.254/latest/meta-data/']),
    ]);

    $this->driver->download(new Attachment(AttachmentType::Audio, id: 'A1'), 1024, 10);
})->throws(AttachmentException::class, 'untrusted host');

it('uploads media before sending it', function (): void {
    Http::fake([
        'graph.facebook.com/*/media' => Http::response(['id' => 'UPLOADED1']),
        'graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'wamid.out']]]),
    ]);

    $sent = $this->driver->sendAttachment(
        new ThreadId('whatsapp', '15551234567'),
        Attachment::fromContents('%PDF-1.4', 'invoice.pdf', 'application/pdf'),
        'Your invoice',
    );

    expect($sent->id)->toBe('wamid.out');

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/messages')
        && $request['type'] === 'document'
        && $request['document']['id'] === 'UPLOADED1'
        && $request['document']['caption'] === 'Your invoice'
        && $request['document']['filename'] === 'invoice.pdf');
});

it('sends a remote URL as a link without uploading', function (): void {
    Http::fake(['graph.facebook.com/*/messages' => Http::response(['messages' => [['id' => 'wamid.link']]])]);

    $this->driver->sendAttachment(
        new ThreadId('whatsapp', '15551234567'),
        Attachment::fromUrl('https://example.com/a.png', 'a.png', 'image/png'),
    );

    Http::assertSent(fn ($request): bool => str_contains($request->url(), '/messages')
        && $request['image']['link'] === 'https://example.com/a.png');
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), '/media'));
});

it('refuses a media ID that is not an opaque identifier', function (string $id): void {
    Http::fake();

    try {
        $this->driver->download(new Attachment(AttachmentType::Audio, id: $id), 1024, 10);
    } finally {
        Http::assertNothingSent();
    }
})->with([
    'https://169.254.169.254/latest/meta-data/',
    '../../me',
    'A1/../../oauth/access_token',
    '',
])->throws(AttachmentException::class, 'malformed media ID');
