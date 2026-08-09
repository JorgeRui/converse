<?php

declare(strict_types=1);

use Laravel\Converse\Drivers\Discord\ModalRenderer as DiscordModalRenderer;
use Laravel\Converse\Drivers\Slack\ModalRenderer as SlackModalRenderer;
use Laravel\Converse\Modals\DateInput;
use Laravel\Converse\Modals\ExternalSelect;
use Laravel\Converse\Modals\Modal;
use Laravel\Converse\Modals\NumberInput;
use Laravel\Converse\Modals\OptionGroup;
use Laravel\Converse\Modals\RadioSelect;
use Laravel\Converse\Modals\SelectInput;
use Laravel\Converse\Modals\SelectOption;
use Laravel\Converse\Modals\TextInput;
use Laravel\Converse\ThreadId;

it('builds modal inputs with chat sdk defaults and fluent options', function () {
    $text = TextInput::make('summary', 'Summary')
        ->placeholder('What happened?')
        ->initialValue('An issue')
        ->optional()
        ->multiline()
        ->maxLength(500);
    $date = DateInput::make('due', 'Due date')->placeholder('Pick a date')->initialValue('2026-08-08')->optional();
    $number = NumberInput::make('amount', 'Amount')->placeholder('0.00')->initialValue(10.5)->min(1)->max(100)->decimal()->optional();
    $bug = SelectOption::make('bug', 'Bug')->description('Something is broken');
    $feature = SelectOption::make('feature', 'Feature');
    $group = OptionGroup::make('Kinds')->options($bug, $feature);
    $select = SelectInput::make('kind', 'Kind')->placeholder('Choose one')->initialOption('feature')->optional()->options($group);
    $external = ExternalSelect::make('owner', 'Owner')->placeholder('Search')->initialOption(SelectOption::make('u1', 'Taylor'))->minQueryLength(2)->optional();
    $radio = RadioSelect::make('priority', 'Priority')->initialOption('high')->optional()->options(SelectOption::make('high', 'High'));
    $modal = Modal::make('report')->title('Report issue')->submitLabel('Send')->closeLabel('Dismiss')->notifyOnClose()->metadata('ticket:42')->inputs($text, $date, $number, $select, $external, $radio);

    expect(Modal::make('plain'))
        ->title->toBeNull()
        ->submitLabel->toBe('Submit')
        ->closeLabel->toBe('Cancel')
        ->notifyOnClose->toBeFalse()
        ->metadata->toBeNull()
        ->inputs->toBe([])
        ->raw->toBe([])
        ->and($modal->id)->toBe('report')
        ->and($modal->title)->toBe('Report issue')
        ->and($modal->submitLabel)->toBe('Send')
        ->and($modal->closeLabel)->toBe('Dismiss')
        ->and($modal->notifyOnClose)->toBeTrue()
        ->and($modal->metadata)->toBe('ticket:42')
        ->and($modal->inputs)->toBe([$text, $date, $number, $select, $external, $radio])
        ->and($text->placeholder)->toBe('What happened?')
        ->and($text->initialValue)->toBe('An issue')
        ->and($text->optional)->toBeTrue()
        ->and($text->multiline)->toBeTrue()
        ->and($text->maxLength)->toBe(500)
        ->and($date->initialValue)->toBe('2026-08-08')
        ->and($number->initialValue)->toBe(10.5)
        ->and($number->min)->toBe(1)
        ->and($number->max)->toBe(100)
        ->and($number->decimal)->toBeTrue()
        ->and($select->options)->toBe([$group])
        ->and($external->initialOption->value)->toBe('u1')
        ->and($external->minQueryLength)->toBe(2)
        ->and($radio->initialOption)->toBe('high')
        ->and($bug->description)->toBe('Something is broken')
        ->and($group->options)->toBe([$bug, $feature]);
});

it('renders every input as a Slack Block Kit modal', function () {
    $threadId = new ThreadId('slack', 'C123', '1700.01');
    $modal = Modal::make('report', 'Report')
        ->notifyOnClose()
        ->metadata('ticket:42')
        ->inputs(
            TextInput::make('summary', 'Summary')->placeholder('Details')->initialValue('Broken')->multiline()->maxLength(500),
            DateInput::make('due', 'Due')->initialValue('2026-08-08')->optional(),
            NumberInput::make('amount', 'Amount')->initialValue(10.5)->min(1)->max(100)->decimal(),
            SelectInput::make('kind', 'Kind')->placeholder('Choose')->initialOption('feature')->options(
                OptionGroup::make('Kinds')->options(
                    SelectOption::make('bug', 'Bug')->description('Broken'),
                    SelectOption::make('feature', 'Feature'),
                ),
            ),
            ExternalSelect::make('owner', 'Owner')->initialOption(SelectOption::make('u1', 'Taylor'))->minQueryLength(2),
            RadioSelect::make('priority', 'Priority')->initialOption('high')->options(
                SelectOption::make('high', 'High'),
                SelectOption::make('low', 'Low'),
            ),
        );

    expect(SlackModalRenderer::render($modal, $threadId))->toBe([
        'type' => 'modal',
        'callback_id' => 'report',
        'private_metadata' => json_encode(['thread_id' => $threadId->encode(), 'metadata' => 'ticket:42', 'message_id' => null], JSON_THROW_ON_ERROR),
        'title' => ['type' => 'plain_text', 'text' => 'Report'],
        'submit' => ['type' => 'plain_text', 'text' => 'Submit'],
        'close' => ['type' => 'plain_text', 'text' => 'Cancel'],
        'notify_on_close' => true,
        'blocks' => [
            [
                'type' => 'input',
                'block_id' => 'summary',
                'label' => ['type' => 'plain_text', 'text' => 'Summary'],
                'element' => [
                    'type' => 'plain_text_input',
                    'action_id' => 'summary',
                    'placeholder' => ['type' => 'plain_text', 'text' => 'Details'],
                    'initial_value' => 'Broken',
                    'multiline' => true,
                    'max_length' => 500,
                ],
            ],
            [
                'type' => 'input',
                'block_id' => 'due',
                'label' => ['type' => 'plain_text', 'text' => 'Due'],
                'optional' => true,
                'element' => ['type' => 'datepicker', 'action_id' => 'due', 'initial_date' => '2026-08-08'],
            ],
            [
                'type' => 'input',
                'block_id' => 'amount',
                'label' => ['type' => 'plain_text', 'text' => 'Amount'],
                'element' => [
                    'type' => 'number_input',
                    'action_id' => 'amount',
                    'is_decimal_allowed' => true,
                    'initial_value' => '10.5',
                    'min_value' => '1',
                    'max_value' => '100',
                ],
            ],
            [
                'type' => 'input',
                'block_id' => 'kind',
                'label' => ['type' => 'plain_text', 'text' => 'Kind'],
                'element' => [
                    'type' => 'static_select',
                    'action_id' => 'kind',
                    'placeholder' => ['type' => 'plain_text', 'text' => 'Choose'],
                    'option_groups' => [[
                        'label' => ['type' => 'plain_text', 'text' => 'Kinds'],
                        'options' => [
                            ['text' => ['type' => 'plain_text', 'text' => 'Bug'], 'value' => 'bug', 'description' => ['type' => 'plain_text', 'text' => 'Broken']],
                            ['text' => ['type' => 'plain_text', 'text' => 'Feature'], 'value' => 'feature'],
                        ],
                    ]],
                    'initial_option' => ['text' => ['type' => 'plain_text', 'text' => 'Feature'], 'value' => 'feature'],
                ],
            ],
            [
                'type' => 'input',
                'block_id' => 'owner',
                'label' => ['type' => 'plain_text', 'text' => 'Owner'],
                'element' => [
                    'type' => 'external_select',
                    'action_id' => 'owner',
                    'placeholder' => ['type' => 'plain_text', 'text' => 'Owner'],
                    'min_query_length' => 2,
                    'initial_option' => ['text' => ['type' => 'plain_text', 'text' => 'Taylor'], 'value' => 'u1'],
                ],
            ],
            [
                'type' => 'input',
                'block_id' => 'priority',
                'label' => ['type' => 'plain_text', 'text' => 'Priority'],
                'element' => [
                    'type' => 'radio_buttons',
                    'action_id' => 'priority',
                    'options' => [
                        ['text' => ['type' => 'plain_text', 'text' => 'High'], 'value' => 'high'],
                        ['text' => ['type' => 'plain_text', 'text' => 'Low'], 'value' => 'low'],
                    ],
                    'initial_option' => ['text' => ['type' => 'plain_text', 'text' => 'High'], 'value' => 'high'],
                ],
            ],
        ],
    ]);
});

it('renders supported inputs with Discord label components and routing metadata', function () {
    $threadId = new ThreadId('discord', 'C123', 'M456');
    $modal = Modal::make('survey', 'Survey')->metadata('campaign')->inputs(
        TextInput::make('notes', 'Notes')->placeholder('Optional notes')->initialValue('Hello')->multiline()->maxLength(250)->optional(),
        SelectInput::make('color', 'Color')->placeholder('Pick one')->initialOption('blue')->optional()->options(
            SelectOption::make('red', 'Red')->description('Warm'),
            SelectOption::make('blue', 'Blue'),
        ),
        RadioSelect::make('size', 'Size')->initialOption('large')->options(
            SelectOption::make('small', 'Small'),
            SelectOption::make('large', 'Large'),
        ),
    );
    $payload = DiscordModalRenderer::render($modal, $threadId);
    $envelope = rtrim(strtr(base64_encode(json_encode(['survey', $threadId->encode(), 'campaign'], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

    expect($payload)->toBe([
        'custom_id' => $envelope,
        'title' => 'Survey',
        'components' => [
            [
                'type' => 18,
                'label' => 'Notes',
                'component' => [
                    'type' => 4,
                    'custom_id' => 'notes',
                    'style' => 2,
                    'required' => false,
                    'placeholder' => 'Optional notes',
                    'value' => 'Hello',
                    'max_length' => 250,
                ],
            ],
            [
                'type' => 18,
                'label' => 'Color',
                'component' => [
                    'type' => 3,
                    'custom_id' => 'color',
                    'min_values' => 0,
                    'max_values' => 1,
                    'required' => false,
                    'placeholder' => 'Pick one',
                    'options' => [
                        ['label' => 'Red', 'value' => 'red', 'description' => 'Warm'],
                        ['label' => 'Blue', 'value' => 'blue', 'default' => true],
                    ],
                ],
            ],
            [
                'type' => 18,
                'label' => 'Size',
                'component' => [
                    'type' => 21,
                    'custom_id' => 'size',
                    'required' => true,
                    'options' => [
                        ['label' => 'Small', 'value' => 'small'],
                        ['label' => 'Large', 'value' => 'large', 'default' => true],
                    ],
                ],
            ],
        ],
    ])->and(strlen($payload['custom_id']))->toBeLessThanOrEqual(100);
});

it('forces routing fields on raw modal payloads', function () {
    $threadId = new ThreadId('slack', 'C1');
    $modal = Modal::make('raw', 'Routed')->metadata('context')
        ->raw('slack', ['type' => 'modal', 'callback_id' => 'ignored', 'private_metadata' => 'ignored', 'blocks' => []])
        ->raw('discord', ['custom_id' => 'ignored', 'title' => 'Ignored', 'components' => []]);

    $slack = SlackModalRenderer::render($modal, $threadId);
    $discord = DiscordModalRenderer::render($modal, $threadId);

    expect($slack['callback_id'])->toBe('raw')
        ->and(json_decode($slack['private_metadata'], true, flags: JSON_THROW_ON_ERROR))->toBe([
            'thread_id' => $threadId->encode(),
            'metadata' => 'context',
            'message_id' => null,
        ])
        ->and($slack['blocks'])->toBe([])
        ->and($discord['custom_id'])->not->toBe('ignored')
        ->and($discord['title'])->toBe('Routed')
        ->and($discord['components'])->toBe([]);
});

it('rejects unsupported Discord modal inputs', function (object $input) {
    DiscordModalRenderer::render(Modal::make('unsupported')->inputs($input), new ThreadId('discord', 'C1'));
})->with([
    'date input' => DateInput::make('date', 'Date'),
    'number input' => NumberInput::make('number', 'Number'),
    'external select' => ExternalSelect::make('external', 'External'),
])->throws(RuntimeException::class, 'Discord modals do not support');

it('rejects Discord routing envelopes longer than 100 characters', function () {
    DiscordModalRenderer::render(
        Modal::make('modal')->metadata(str_repeat('x', 100)),
        new ThreadId('discord', 'channel'),
    );
})->throws(RuntimeException::class, 'Discord modal routing envelope exceeds 100 characters.');
