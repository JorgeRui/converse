<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools\Concerns;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Illuminate\JsonSchema\Types\Type;
use Illuminate\Support\Number;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\BotEvents\Message;

trait InteractsWithMessagePages
{
    protected const int PER_PAGE = 50;

    protected const int MAX_PER_PAGE = 200;

    /**
     * @param  iterable<int, Message>  $messages
     */
    protected function page(iterable $messages, Request $request): string
    {
        $limit = (int) Number::clamp($request->integer('limit', self::PER_PAGE), 1, self::MAX_PER_PAGE);
        $cursor = (string) $request->string('before_message_id');
        $reached = $cursor === '';
        $page = [];

        foreach ($messages as $message) {
            if (! $reached) {
                $reached = $message->id === $cursor;

                continue;
            }

            $page[] = $message;

            if (count($page) > $limit) {
                break;
            }
        }

        if (! $reached) {
            return 'No message with that before_message_id has been seen here. Omit it to read the newest messages.';
        }

        $next = count($page) > $limit ? $page[$limit - 1]->id : null;
        $page = array_slice($page, 0, $limit);

        return implode("\n", [
            '<messages>',
            ...array_map(fn (Message $message): string => $message->toContext(), $page),
            '</messages>',
            ...($next !== null ? ["next_before_message_id: {$next}"] : []),
        ]);
    }

    /**
     * @return array<string, Type>
     */
    protected function pageSchema(JsonSchema $schema): array
    {
        return [
            'limit' => $schema->integer()->min(1)->max(self::MAX_PER_PAGE)->description('How many messages to return, newest first. Defaults to ['.self::PER_PAGE.'], at most ['.self::MAX_PER_PAGE.'].'),
            'before_message_id' => $schema->string()->description('Return only messages older than this one, using the next_before_message_id of a previous call. Omit it to start from the newest message.'),
        ];
    }
}
