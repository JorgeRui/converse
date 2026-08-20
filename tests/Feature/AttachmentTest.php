<?php

declare(strict_types=1);

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Converse\Attachment;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Contracts\Drivers\ResolvesAttachments;
use Laravel\Converse\Contracts\Drivers\SupportsAttachments;
use Laravel\Converse\Drivers\Driver as BaseDriver;
use Laravel\Converse\Enums\AttachmentType;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\Markdown;
use Laravel\Converse\SentMessage;
use Laravel\Converse\ThreadId;

it('infers the attachment type from the file name', function (): void {
    expect(Attachment::fromContent('bytes', 'photo.jpg')->type)->toBe(AttachmentType::Image)
        ->and(Attachment::fromContent('bytes', 'photo.jpg')->mimeType)->toBe('image/jpeg')
        ->and(Attachment::fromContent('bytes', 'clip.mp3')->type)->toBe(AttachmentType::Audio)
        ->and(Attachment::fromContent('bytes', 'clip.mp4')->type)->toBe(AttachmentType::Video)
        ->and(Attachment::fromContent('bytes', 'report.pdf')->type)->toBe(AttachmentType::File)
        ->and(Attachment::fromContent('bytes', 'report.pdf')->size)->toBe(5);
});

it('overrides an inferred type', function (): void {
    expect(Attachment::fromContent('bytes', 'voice.bin')->as(AttachmentType::Audio)->type)->toBe(AttachmentType::Audio);
});

it('reads an attachment from a disk', function (): void {
    Storage::fake('local')->put('reports/annual.pdf', 'pdf-bytes');

    $attachment = Attachment::fromStorage('reports/annual.pdf');

    expect($attachment->name)->toBe('annual.pdf')
        ->and($attachment->mimeType)->toBe('application/pdf')
        ->and($attachment->contents())->toBe('pdf-bytes');
});

it('reads an attachment from a path after serialization', function (): void {
    $path = tempnam(sys_get_temp_dir(), 'converse-');
    file_put_contents($path, 'path-bytes');

    try {
        $attachment = unserialize(serialize(Attachment::fromPath($path)));

        expect($attachment)->toBeInstanceOf(Attachment::class)
            ->and($attachment->contents())->toBe('path-bytes');
    } finally {
        unlink($path);
    }
});

it('downloads a remote attachment only when its contents are read', function (): void {
    Http::fake(['example.com/*' => Http::response('remote-bytes')]);

    $attachment = Attachment::fromUrl('https://example.com/files/report.pdf');

    Http::assertNothingSent();

    expect($attachment->name)->toBe('report.pdf')
        ->and($attachment->contents())->toBe('remote-bytes');
});

it('rejects a download larger than the configured maximum', function (): void {
    config()->set('converse.attachments.max_size', 4);

    Http::fake(['example.com/*' => Http::response('far-too-many-bytes')]);

    Attachment::fromUrl('https://example.com/big.pdf')->contents();
})->throws(RuntimeException::class, 'exceeds the maximum size of 4 bytes');

it('stores an attachment on a disk', function (): void {
    Storage::fake('local');

    $path = Attachment::fromContent('pdf-bytes', 'report.pdf')->store('converse');

    expect($path)->toStartWith('converse/')
        ->and($path)->toEndWith('.pdf')
        ->and(Storage::disk('local')->get($path))->toBe('pdf-bytes');
});

it('resolves an attachment through the connection that received it', function (): void {
    config()->set('converse.connections.telegram.token', 'test-token');

    Http::fake([
        'api.telegram.org/bottest-token/getFile' => Http::response(['ok' => true, 'result' => ['file_path' => 'photos/1.jpg']]),
        'api.telegram.org/file/bottest-token/*' => Http::response('image-bytes'),
    ]);

    $attachment = Attachment::fromConnection('telegram', 'file-123', 'photo.jpg');

    expect($attachment->contents())->toBe('image-bytes');
});

it('posts attachments through the driver', function (): void {
    $fake = Converse::fake();

    $attachment = Attachment::fromContent('pdf-bytes', 'report.pdf');

    Converse::threadFor(new ThreadId('slack', 'C1'))->send('Here is the report.', [$attachment]);

    expect($fake->sent[0]['content'])->toBe('Here is the report.')
        ->and($fake->sent[0]['attachments'])->toBe([$attachment]);
});

it('fails when the connection does not support attachments', function (): void {
    Converse::extend('carrier', fn ($app, array $config): AttachmentlessDriver => new AttachmentlessDriver($config));

    config()->set('converse.connections.carrier', ['driver' => 'carrier']);

    Converse::threadFor(new ThreadId('carrier', 'C1'))->send('Hello', [Attachment::fromContent('bytes', 'a.txt')]);
})->throws(RuntimeException::class, 'The [carrier] connection does not support attachments.');

it('separates attachment sending from inbound reference resolution', function (): void {
    Http::fake(['example.com/*' => Http::response('resolved')]);

    Converse::extend('sender', fn ($app, array $config): SendingOnlyDriver => new SendingOnlyDriver($config));
    Converse::extend('resolver', fn ($app, array $config): ResolvingOnlyDriver => new ResolvingOnlyDriver($config));
    config()->set('converse.connections.sender', ['driver' => 'sender']);
    config()->set('converse.connections.resolver', ['driver' => 'resolver']);

    expect(Converse::threadFor(new ThreadId('sender', 'C1'))->send('Hello', [Attachment::fromContent('bytes', 'a.txt')]))
        ->toBeInstanceOf(SentMessage::class)
        ->and(Attachment::fromConnection('resolver', 'file')->contents())->toBe('resolved');

    expect(fn () => Attachment::fromConnection('sender', 'file')->contents())
        ->toThrow(RuntimeException::class, 'cannot resolve attachments')
        ->and(fn () => Converse::threadFor(new ThreadId('resolver', 'C1'))->send('Hello', [Attachment::fromContent('bytes', 'a.txt')]))
        ->toThrow(RuntimeException::class, 'does not support attachments');
});

class AttachmentlessDriver extends BaseDriver
{
    public function verify(Request $request): bool
    {
        return true;
    }

    public function events(array $payload): iterable
    {
        return [];
    }

    public function send(ThreadId $threadId, Card|Markdown|string $content): SentMessage
    {
        return new SentMessage($threadId, '1');
    }

    public function edit(SentMessage $message, Card|Markdown|string $content): SentMessage
    {
        return $message;
    }
}

class SendingOnlyDriver extends AttachmentlessDriver implements SupportsAttachments
{
    public function sendAttachments(ThreadId $threadId, Card|Markdown|string $content, array $attachments): SentMessage
    {
        return new SentMessage($threadId, 'sent');
    }
}

class ResolvingOnlyDriver extends AttachmentlessDriver implements ResolvesAttachments
{
    public function attachment(string $reference): array
    {
        return ['url' => 'https://example.com/'.$reference, 'headers' => []];
    }
}
