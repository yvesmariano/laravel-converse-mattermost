<?php

declare(strict_types=1);

namespace YvesMariano\ConverseMattermost;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;
use Laravel\Converse\Facades\Converse;

class MattermostServiceProvider extends ServiceProvider
{
    public function boot(): void
    {
        Converse::extend('mattermost', fn (Application $app, array $config): MattermostDriver => new MattermostDriver($config));
    }
}
