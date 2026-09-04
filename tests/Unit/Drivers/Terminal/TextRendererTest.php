<?php

declare(strict_types=1);

use Laravel\Converse\Cards\Actions;
use Laravel\Converse\Cards\Button;
use Laravel\Converse\Cards\Card;
use Laravel\Converse\Cards\CardLink;
use Laravel\Converse\Cards\Divider;
use Laravel\Converse\Cards\Field;
use Laravel\Converse\Cards\Fields;
use Laravel\Converse\Cards\Image;
use Laravel\Converse\Cards\LinkButton;
use Laravel\Converse\Cards\Section;
use Laravel\Converse\Cards\Select;
use Laravel\Converse\Cards\Table;
use Laravel\Converse\Cards\Text;
use Laravel\Converse\Drivers\Terminal\TerminalAction;
use Laravel\Converse\Drivers\Terminal\TextRenderer;
use Laravel\Converse\Markdown;

it('renders plain text and markdown untouched', function (): void {
    expect(TextRenderer::render('Hello there'))->toBe('Hello there')
        ->and(TextRenderer::render(Markdown::make('**Hello** there')))->toBe('**Hello** there');
});

it('escapes console formatting tags in message text', function (): void {
    expect(TextRenderer::render('Run <info>php artisan</info>'))
        ->toBe('Run \\<info\\>php artisan\\</info\\>');
});

it('renders a card title above its subtitle', function (): void {
    $card = Card::make('Deployment')->withSubtitle('production')->add(Text::make('Shipped.'));

    expect(TextRenderer::render($card))->toBe(implode("\n", [
        '<options=bold>Deployment</>',
        '<fg=gray>production</>',
        '',
        'Shipped.',
    ]));
});

it('renders every card element', function (): void {
    $card = Card::make('Report')->withChildren(
        Text::make('All good.'),
        Divider::make(),
        Image::make('https://laravel.com/logo.png', 'The logo'),
        CardLink::make('Docs', 'https://laravel.com/docs'),
        Fields::make(Field::make('Status', 'Passing')),
        Section::make(Text::make('Nested.'), Divider::make()),
    );

    expect(TextRenderer::render($card))
        ->toContain('All good.')
        ->toContain(str_repeat('─', 40))
        ->toContain('[image]', 'The logo')
        ->toContain('Docs', 'https://laravel.com/docs')
        ->toContain('Status', 'Passing')
        ->toContain('Nested.');
});

it('aligns table columns and prints the caption last', function (): void {
    $table = Table::make()
        ->withHeaders(['Job', 'State'])
        ->row(['deploy', 'queued'])
        ->row(['prune', 'done'])
        ->withCaption('Two jobs');

    expect(TextRenderer::render(Card::make()->add($table)))->toBe(implode("\n", [
        '<options=bold>Job     State</>',
        'deploy  queued',
        'prune   done',
        '<fg=gray>Two jobs</>',
    ]));
});

it('numbers every control below the card body', function (): void {
    $card = Card::make('Approval required')->withChildren(
        Text::make('The agent wants to use: search'),
        Actions::make(
            Button::make('approve')->withLabel('Approve')->withValue('yes'),
            Button::make('reject')->withLabel('Reject'),
        ),
    );

    expect(TextRenderer::render($card))->toContain(
        '<fg=yellow>[1]</> Approve',
        '<fg=yellow>[2]</> Reject',
    );
});

it('collects buttons, link buttons, and select options in render order', function (): void {
    $card = Card::make()->withChildren(
        Actions::make(Button::make('approve')->withLabel('Approve')->withValue('yes')),
        Section::make(Actions::make(
            LinkButton::make('Docs', 'https://laravel.com/docs'),
            Select::make('size')->withLabel('Size')->option('Large', 'lg'),
            Select::make('plan')->option('Pro', 'pro'),
        )),
        Text::make('Ignored.'),
    );

    $actions = TextRenderer::actions($card);

    expect($actions)->toHaveCount(4)
        ->and($actions->map(fn (TerminalAction $action): string => $action->label())->all())
        ->toBe(['Approve', 'Docs: https://laravel.com/docs', 'Size: Large', 'Pro'])
        ->and($actions->map(fn (TerminalAction $action): ?string => $action->id())->all())
        ->toBe(['approve', null, 'size', 'plan'])
        ->and($actions->map(fn (TerminalAction $action): ?string => $action->value())->all())
        ->toBe(['yes', null, 'lg', 'pro'])
        ->and($actions->last()->url())->toBeNull()
        ->and($actions->get(1)->url())->toBe('https://laravel.com/docs');
});

it('keeps the url of a button that opens a link', function (): void {
    $card = Card::make()->add(Actions::make(Button::make('docs')->withLabel('Docs')->withUrl('https://laravel.com')));

    expect(TextRenderer::actions($card)->first()->url())->toBe('https://laravel.com');
});

it('falls back to the card text when the card renders nothing', function (): void {
    expect(TextRenderer::render(Card::make()->withFallback('Nothing to show')))->toBe('Nothing to show');
});
