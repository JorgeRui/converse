<?php

declare(strict_types=1);

namespace Laravel\Converse\Drivers\Slack;

use Laravel\Converse\Modals\DateInput;
use Laravel\Converse\Modals\ExternalSelect;
use Laravel\Converse\Modals\Input;
use Laravel\Converse\Modals\Modal;
use Laravel\Converse\Modals\NumberInput;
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
    public static function render(Modal $modal, ThreadId $threadId, ?string $messageId = null): array
    {
        $routing = json_encode([
            'thread_id' => $threadId->encode(),
            'metadata' => $modal->metadata,
            'message_id' => $messageId,
        ], JSON_THROW_ON_ERROR);

        if (isset($modal->raw['slack'])) {
            return array_replace($modal->raw['slack'], [
                'callback_id' => $modal->id,
                'private_metadata' => $routing,
            ]);
        }

        $payload = [
            'type' => 'modal',
            'callback_id' => $modal->id,
            'private_metadata' => $routing,
            'title' => self::plainText($modal->title ?? $modal->id),
            'submit' => self::plainText($modal->submitLabel),
            'close' => self::plainText($modal->closeLabel),
        ];

        if ($modal->notifyOnClose) {
            $payload['notify_on_close'] = true;
        }

        $payload['blocks'] = array_map(self::renderInput(...), $modal->inputs);

        return $payload;
    }

    /** @return array<string, mixed> */
    protected static function renderInput(Input $input): array
    {
        return match (true) {
            $input instanceof TextInput => self::renderBlock($input, self::renderTextInput($input)),
            $input instanceof DateInput => self::renderBlock($input, self::renderDateInput($input)),
            $input instanceof NumberInput => self::renderBlock($input, self::renderNumberInput($input)),
            $input instanceof SelectInput => self::renderBlock($input, self::renderSelectInput($input)),
            $input instanceof ExternalSelect => self::renderBlock($input, self::renderExternalSelect($input)),
            $input instanceof RadioSelect => self::renderBlock($input, self::renderRadioSelect($input)),
            default => throw new RuntimeException(sprintf('Slack modals do not support [%s].', $input::class)),
        };
    }

    /**
     * @param  array<string, mixed>  $element
     * @return array<string, mixed>
     */
    protected static function renderBlock(TextInput|DateInput|NumberInput|SelectInput|ExternalSelect|RadioSelect $input, array $element): array
    {
        $block = [
            'type' => 'input',
            'block_id' => $input->id,
            'label' => self::plainText($input->label),
        ];

        if ($input->optional) {
            $block['optional'] = true;
        }

        $block['element'] = $element;

        return $block;
    }

    /** @return array<string, mixed> */
    protected static function renderTextInput(TextInput $input): array
    {
        $element = ['type' => 'plain_text_input', 'action_id' => $input->id];

        if ($input->placeholder !== null) {
            $element['placeholder'] = self::plainText($input->placeholder);
        }

        if ($input->initialValue !== null) {
            $element['initial_value'] = $input->initialValue;
        }

        if ($input->multiline) {
            $element['multiline'] = true;
        }

        if ($input->maxLength !== null) {
            $element['max_length'] = $input->maxLength;
        }

        return $element;
    }

    /** @return array<string, mixed> */
    protected static function renderDateInput(DateInput $input): array
    {
        $element = ['type' => 'datepicker', 'action_id' => $input->id];

        if ($input->placeholder !== null) {
            $element['placeholder'] = self::plainText($input->placeholder);
        }

        if ($input->initialValue !== null && self::isDate($input->initialValue)) {
            $element['initial_date'] = $input->initialValue;
        }

        return $element;
    }

    /** @return array<string, mixed> */
    protected static function renderNumberInput(NumberInput $input): array
    {
        $element = [
            'type' => 'number_input',
            'action_id' => $input->id,
            'is_decimal_allowed' => $input->decimal,
        ];

        if ($input->placeholder !== null) {
            $element['placeholder'] = self::plainText($input->placeholder);
        }

        if ($input->initialValue !== null) {
            $element['initial_value'] = (string) $input->initialValue;
        }

        if ($input->min !== null) {
            $element['min_value'] = (string) $input->min;
        }

        if ($input->max !== null) {
            $element['max_value'] = (string) $input->max;
        }

        return $element;
    }

    /** @return array<string, mixed> */
    protected static function renderSelectInput(SelectInput $input): array
    {
        $element = [
            'type' => 'static_select',
            'action_id' => $input->id,
            'placeholder' => self::plainText($input->placeholder ?? $input->label),
        ];

        if ($input->options !== [] && $input->options[0] instanceof OptionGroup) {
            $element['option_groups'] = self::renderOptionGroups($input->options);
        } else {
            $element['options'] = array_map(
                fn (SelectOption|OptionGroup $option): array => self::renderOption($option),
                $input->options,
            );
        }

        $initialOption = self::findOption($input->options, $input->initialOption);

        if ($initialOption !== null) {
            $element['initial_option'] = self::renderOption($initialOption);
        }

        return $element;
    }

    /**
     * @param  array<int, SelectOption|OptionGroup>  $options
     * @return array<int, array<string, mixed>>
     */
    protected static function renderOptionGroups(array $options): array
    {
        $groups = [];

        foreach ($options as $group) {
            if (! $group instanceof OptionGroup) {
                throw new RuntimeException('A select cannot mix options and option groups.');
            }

            $groups[] = [
                'label' => self::plainText($group->label),
                'options' => array_map(self::renderOption(...), $group->options),
            ];
        }

        return $groups;
    }

    /** @return array<string, mixed> */
    protected static function renderExternalSelect(ExternalSelect $input): array
    {
        $element = [
            'type' => 'external_select',
            'action_id' => $input->id,
            'placeholder' => self::plainText($input->placeholder ?? $input->label),
        ];

        if ($input->minQueryLength !== null) {
            $element['min_query_length'] = $input->minQueryLength;
        }

        if ($input->initialOption !== null) {
            $element['initial_option'] = self::renderOption($input->initialOption);
        }

        return $element;
    }

    /** @return array<string, mixed> */
    protected static function renderRadioSelect(RadioSelect $input): array
    {
        $element = [
            'type' => 'radio_buttons',
            'action_id' => $input->id,
            'options' => array_map(self::renderOption(...), $input->options),
        ];
        $initialOption = self::findOption($input->options, $input->initialOption);

        if ($initialOption !== null) {
            $element['initial_option'] = self::renderOption($initialOption);
        }

        return $element;
    }

    /** @return array<string, mixed> */
    protected static function renderOption(SelectOption|OptionGroup $option): array
    {
        if (! $option instanceof SelectOption) {
            throw new RuntimeException('A select cannot mix options and option groups.');
        }

        $payload = ['text' => self::plainText($option->label), 'value' => $option->value];

        if ($option->description !== null) {
            $payload['description'] = self::plainText($option->description);
        }

        return $payload;
    }

    /**
     * @param  array<int, SelectOption|OptionGroup>  $options
     */
    protected static function findOption(array $options, ?string $value): ?SelectOption
    {
        foreach ($options as $option) {
            if ($option instanceof OptionGroup) {
                $match = self::findOption($option->options, $value);

                if ($match !== null) {
                    return $match;
                }
            } elseif ($option->value === $value) {
                return $option;
            }
        }

        return null;
    }

    /** @return array{type: string, text: string} */
    protected static function plainText(string $text): array
    {
        return ['type' => 'plain_text', 'text' => $text];
    }

    protected static function isDate(string $value): bool
    {
        $parts = array_map('intval', explode('-', $value));

        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $value) === 1
            && count($parts) === 3
            && checkdate($parts[1], $parts[2], $parts[0]);
    }
}
