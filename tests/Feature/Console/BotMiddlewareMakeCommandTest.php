<?php

declare(strict_types=1);

use Illuminate\Support\Facades\File;

afterEach(function (): void {
    File::deleteDirectory(app_path('Bots'));
});

it('generates a bot middleware class', function (): void {
    $this->artisan('make:bot-middleware', ['name' => 'OnlyAllowedUsers'])->assertSuccessful();

    expect(File::get(app_path('Bots/Middleware/OnlyAllowedUsers.php')))
        ->toContain('namespace App\Bots\Middleware;')
        ->toContain('class OnlyAllowedUsers')
        ->toContain('public function handle(BotEvent $event, Closure $next): mixed')
        ->toContain('return $next($event);');
});
