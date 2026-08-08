<?php

declare(strict_types=1);

use Laravel\Converse\Facades\Converse;

it('generates a Slack manifest for documented commands', function () {
    Converse::bot('manifest')
        ->connection('slack')
        ->onCommand('/deploy', function (): void {}, description: 'Deploy the application');

    $this->artisan('converse:slack-manifest', [
        'bot' => 'manifest',
        '--url' => 'https://bot.example.com/',
    ])
        ->expectsOutputToContain('"features": {')
        ->expectsOutputToContain('"command": "/deploy"')
        ->expectsOutputToContain('"description": "Deploy the application"')
        ->expectsOutputToContain('"url": "https://bot.example.com/converse/manifest/slack"')
        ->assertSuccessful();
});

it('requires descriptions for every Slack command', function () {
    Converse::bot('undocumented')
        ->connection('slack')
        ->onCommand('/deploy', function (): void {});

    $this->artisan('converse:slack-manifest', [
        'bot' => 'undocumented',
        '--url' => 'https://bot.example.com',
    ])
        ->expectsOutputToContain('Add descriptions to these commands: /deploy')
        ->assertFailed();
});

it('uses the application URL by default', function () {
    config()->set('app.url', 'https://bot.example.com');

    Converse::bot('default-url')
        ->connection('slack')
        ->onCommand('/deploy', function (): void {}, description: 'Deploy the application');

    $this->artisan('converse:slack-manifest', ['bot' => 'default-url'])
        ->expectsOutputToContain('"url": "https://bot.example.com/converse/default-url/slack"')
        ->assertSuccessful();
});
