<?php

declare(strict_types=1);

namespace Laravel\Converse\Ai\Tools\WhatsApp;

use Illuminate\Container\Container;
use Illuminate\Contracts\JsonSchema\JsonSchema;
use Laravel\Ai\Concerns\InteractsWithApprovals;
use Laravel\Ai\Contracts\Approvable;
use Laravel\Ai\Contracts\Tool;
use Laravel\Ai\Tools\Request;
use Laravel\Converse\Ai\AgentContext;
use Laravel\Converse\Ai\Tools\Concerns\ResolvesAgentContext;
use RuntimeException;

class SendTemplateMessage implements Approvable, Tool
{
    use InteractsWithApprovals;
    use ResolvesAgentContext;

    /**
     * @param  array<int, string>  $templates
     */
    public function __construct(protected array $templates = [], ?AgentContext $context = null)
    {
        $this->context = $context ?? Container::getInstance()->make(AgentContext::class);
    }

    public function description(): string
    {
        $allowed = $this->templates === []
            ? 'The template must already be approved on the platform.'
            : 'Allowed templates: '.implode(', ', $this->templates).'.';

        return 'Send a pre-approved WhatsApp message template to the active thread. Use this instead of a plain message when the WhatsApp customer service window has closed. Only available on WhatsApp connections. '.$allowed;
    }

    public function handle(Request $request): string
    {
        $name = (string) $request->string('name');

        if ($this->templates !== [] && ! in_array($name, $this->templates, true)) {
            return 'That template is not allowed. Allowed templates: '.implode(', ', $this->templates).'.';
        }

        $thread = $this->context->thread();

        if (! $thread->supportsTemplates()) {
            return "The [{$thread->platform()}] platform does not support message templates.";
        }

        try {
            $message = $thread->sendTemplate(
                $name,
                (string) $request->string('language'),
                $this->components($request->array('parameters')),
            );
        } catch (RuntimeException $runtimeException) {
            return $runtimeException->getMessage();
        }

        return "Template [{$name}] sent as message [{$message->id}].";
    }

    public function schema(JsonSchema $schema): array
    {
        return [
            'name' => $schema->string()->description('The exact name of a template already approved on the platform. Never invent a template name.')->required(),
            'language' => $schema->string()->description('The template language code, such as en_US.')->required(),
            'parameters' => $schema->array()->items($schema->string())->description('The body placeholder values, in the order the template declares them. Omit for a template with no placeholders.'),
        ];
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
