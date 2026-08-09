<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Discord;

use Laravel\Converse\Modals\Input;
use Laravel\Converse\Modals\Modal;
use Laravel\Converse\Modals\OptionGroup;
use Laravel\Converse\Modals\RadioSelect;
use Laravel\Converse\Modals\SelectInput;
use Laravel\Converse\Modals\SelectOption;
use Laravel\Converse\Modals\TextInput;
use Laravel\Converse\ThreadId;
use RuntimeException;

class ModalRenderer
{
    /** @return array<string, mixed> */
    public static function render(Modal $modal, ThreadId $threadId, bool $deferResponse = false, ?string $messageId = null): array
    {
        $customId = self::routingEnvelope($modal, $threadId, $deferResponse, $messageId);
        $title = $modal->title ?? $modal->id;

        if (isset($modal->raw['discord'])) {
            return array_replace($modal->raw['discord'], [
                'custom_id' => $customId,
                'title' => $title,
            ]);
        }

        return [
            'custom_id' => $customId,
            'title' => $title,
            'components' => array_map(self::renderInput(...), $modal->inputs),
        ];
    }

    /** @return array{string, ThreadId, string|null, bool, string|null} */
    public static function decodeRouting(string $customId): array
    {
        $json = base64_decode(strtr($customId, '-_', '+/'), true);
        $routing = is_string($json) ? json_decode($json, true) : null;

        if (! is_array($routing) || ! isset($routing[0], $routing[1])) {
            throw new RuntimeException('Invalid Discord modal routing envelope.');
        }

        return [
            (string) $routing[0],
            ThreadId::decode((string) $routing[1]),
            isset($routing[2]) ? (string) $routing[2] : null,
            (bool) ($routing[3] ?? false),
            isset($routing[4]) ? (string) $routing[4] : null,
        ];
    }

    /** @return array<string, mixed> */
    protected static function renderInput(Input $input): array
    {
        return match (true) {
            $input instanceof TextInput => self::renderLabel($input, self::renderTextInput($input)),
            $input instanceof SelectInput => self::renderLabel($input, self::renderSelectInput($input)),
            $input instanceof RadioSelect => self::renderLabel($input, self::renderRadioSelect($input)),
            default => throw new RuntimeException(sprintf('Discord modals do not support [%s].', $input::class)),
        };
    }

    /**
     * @param  array<string, mixed>  $component
     * @return array<string, mixed>
     */
    protected static function renderLabel(TextInput|SelectInput|RadioSelect $input, array $component): array
    {
        return [
            'type' => 18,
            'label' => $input->label,
            'component' => $component,
        ];
    }

    /** @return array<string, mixed> */
    protected static function renderTextInput(TextInput $input): array
    {
        $component = [
            'type' => 4,
            'custom_id' => $input->id,
            'style' => $input->multiline ? 2 : 1,
            'required' => ! $input->optional,
        ];

        if ($input->placeholder !== null) {
            $component['placeholder'] = $input->placeholder;
        }

        if ($input->initialValue !== null) {
            $component['value'] = $input->initialValue;
        }

        if ($input->maxLength !== null) {
            $component['max_length'] = $input->maxLength;
        }

        return $component;
    }

    /** @return array<string, mixed> */
    protected static function renderSelectInput(SelectInput $input): array
    {
        $component = [
            'type' => 3,
            'custom_id' => $input->id,
            'min_values' => $input->optional ? 0 : 1,
            'max_values' => 1,
            'required' => ! $input->optional,
        ];

        if ($input->placeholder !== null) {
            $component['placeholder'] = $input->placeholder;
        }

        $component['options'] = array_map(
            fn (SelectOption $option): array => self::renderOption($option, $input->initialOption),
            self::flattenOptions($input->options),
        );

        return $component;
    }

    /** @return array<string, mixed> */
    protected static function renderRadioSelect(RadioSelect $input): array
    {
        return [
            'type' => 21,
            'custom_id' => $input->id,
            'required' => ! $input->optional,
            'options' => array_map(
                fn (SelectOption $option): array => self::renderOption($option, $input->initialOption),
                $input->options,
            ),
        ];
    }

    /** @return array<string, mixed> */
    protected static function renderOption(SelectOption $option, ?string $initialOption): array
    {
        $payload = ['label' => $option->label, 'value' => $option->value];

        if ($option->description !== null) {
            $payload['description'] = $option->description;
        }

        if ($option->value === $initialOption) {
            $payload['default'] = true;
        }

        return $payload;
    }

    /**
     * @param  array<int, SelectOption|OptionGroup>  $options
     * @return array<int, SelectOption>
     */
    protected static function flattenOptions(array $options): array
    {
        $flattened = [];

        foreach ($options as $option) {
            if ($option instanceof OptionGroup) {
                array_push($flattened, ...$option->options);
            } else {
                $flattened[] = $option;
            }
        }

        return $flattened;
    }

    protected static function routingEnvelope(Modal $modal, ThreadId $threadId, bool $deferResponse, ?string $messageId): string
    {
        $routing = [$modal->id, $threadId->encode(), $modal->metadata];

        if ($deferResponse || $messageId !== null) {
            $routing[] = $deferResponse;
        }

        if ($messageId !== null) {
            $routing[] = $messageId;
        }

        $json = json_encode($routing, JSON_THROW_ON_ERROR);
        $envelope = rtrim(strtr(base64_encode($json), '+/', '-_'), '=');

        if (strlen($envelope) > 100) {
            throw new RuntimeException('Discord modal routing envelope exceeds 100 characters.');
        }

        return $envelope;
    }
}
