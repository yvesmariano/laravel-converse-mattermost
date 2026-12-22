<?php

declare(strict_types=1);

namespace YvesMariano\ConverseMattermost\Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Ai\AiServiceProvider;
use Laravel\Converse\ConverseServiceProvider;
use Orchestra\Testbench\TestCase as Orchestra;
use YvesMariano\ConverseMattermost\MattermostServiceProvider;

abstract class TestCase extends Orchestra
{
    use RefreshDatabase;

    public const string SECRET = 'whsec_MDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWY=';

    /**
     * @param  Application  $app
     */
    protected function defineEnvironment($app): void
    {
        $app['config']->set('cache.default', 'array');
        $app['config']->set('queue.default', 'sync');
        $app['config']->set('database.default', 'testing');
        $app['config']->set('converse.connections.mattermost', [
            'driver' => 'mattermost',
            'gateway_url' => 'http://gateway.test:8080',
            'api_token' => 'api-token',
            'webhook_secret' => self::SECRET,
        ]);
    }

    protected function defineDatabaseMigrations(): void
    {
        $this->loadMigrationsFrom(__DIR__.'/../vendor/laravel/converse/database/migrations');
        $this->loadMigrationsFrom(__DIR__.'/../vendor/laravel/ai/database/migrations');
    }

    /**
     * @param  Application  $app
     * @return array<int, class-string>
     */
    protected function getPackageProviders($app): array
    {
        return [
            AiServiceProvider::class,
            ConverseServiceProvider::class,
            MattermostServiceProvider::class,
        ];
    }
}
