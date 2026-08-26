<?php

declare(strict_types=1);

use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\GetChannelInfo;
use Laravel\Converse\Facades\Converse;
use Laravel\Converse\ValueObjects\ThreadId;

it('falls back to the thread channel id where the platform has no channel metadata', function (): void {
    Converse::fake();
    $context = app(AgentContext::class);
    $thread = Converse::threadFor(new ThreadId('fake', 'channel-1', 'thread-1'));

    $context->for($thread, function () use ($context): void {
        expect(json_decode(new GetChannelInfo($context)->handle(new Request), true))->toBe([
            'platform' => 'fake',
            'id' => 'channel-1',
            'is_direct_message' => false,
        ]);
    });
});
