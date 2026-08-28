<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools\WhatsApp;

use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Attributes\Strict;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\Tools\Concerns\InteractsWithAgentContext;
use Laravel\Converse\Enums\Capability;

#[Strict]
class CreateTemplateMessage implements Approvable, Tool
{
    use InteractsWithAgentContext;
    use InteractsWithApprovals;

    /**
     * @param  array<int, string>  $templates
     */
    public function __construct(protected array $templates = []) {}

    public function description(): string
    {
        $allowed = $this->templates === []
            ? 'The template must already be approved on the platform.'
            : 'Allowed templates: '.$this->allowed().'.';

        return 'Send a pre-approved WhatsApp message template to the active thread. Use this instead of a plain message when the WhatsApp customer service window has closed. Only available on WhatsApp connections. '.$allowed;
    }

    public function handle(Request $request): string
    {
        $name = $request->string('name')->value();

        if ($this->templates !== [] && ! in_array($name, $this->templates, true)) {
            return 'That template is not allowed. Allowed templates: '.$this->allowed().'.';
        }

        $thread = $this->context()->thread();

        if (! $thread->supports(Capability::CreateTemplateMessage)) {
            return "The [{$thread->platform()}] platform does not support message templates.";
        }

        $message = $thread->sendTemplate(
            $name,
            $request->string('language')->value(),
            $this->components($request->array('parameters')),
        );

        return "Template [{$name}] sent as message [{$message->id}].";
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('The exact name of a template already approved on the platform. Never invent a template name.')->required(),
            'language' => $schema->string()->description('The template language code, such as en_US.')->required(),
            'parameters' => $schema->array()->items($schema->string())->description('The body placeholder values, in the order the template declares them. Pass null for a template with no placeholders.')->nullable()->required(),
        ];
    }

    protected function allowed(): string
    {
        return '['.implode('], [', $this->templates).']';
    }

    /**
     * @param  array<int, mixed>  $parameters
     * @return array<int, array<string, mixed>>
     */
    protected function components(array $parameters): array
    {
        if ($parameters === []) {
            return [];
        }

        return [[
            'type' => 'body',
            'parameters' => array_map(fn (mixed $parameter): array => [
                'type' => 'text',
                'text' => (string) $parameter,
            ], array_values($parameters)),
        ]];
    }
}
