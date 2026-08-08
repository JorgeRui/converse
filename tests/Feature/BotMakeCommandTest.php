<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

afterEach(function () {
    File::deleteDirectory(app_path('Bots'));
});

it('generates a bot handler class', function () {
    $this->artisan('make:bot', ['name' => 'SupportBot'])->assertSuccessful();

    expect(File::get(app_path('Bots/SupportBot.php')))
        ->toContain('namespace App\Bots;')
        ->toContain('class SupportBot implements HandlesMentions')
        ->toContain('public function handleMention(Message $message): void');
});
