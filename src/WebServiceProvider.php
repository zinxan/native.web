<?php

declare(strict_types=1);

namespace ZXN\NativeWatch\Web;

use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Event;
use ZXN\NativeWatch\Core\Client;
use ZXN\NativeWatch\Core\Config;
use ZXN\NativeWatch\Core\Contracts\ContextProvider;
use ZXN\NativeWatch\Core\Contracts\ReportingConsent;
use ZXN\NativeWatch\Core\Laravel\NativeWatchServiceProvider;

final class WebServiceProvider extends NativeWatchServiceProvider
{
    /**
     * Get the name of the SDK, as it shows on every event.
     */
    protected function sdkName(): string
    {
        return 'zinxan/native-web';
    }

    /**
     * Get the context provider of the platform.
     */
    protected function contextProvider(Application $app): ContextProvider
    {
        return new WebContext(
            $app,
            $app->make('config'),
            $app->version(),
            $app->make(Config::class)->sendDefaultPii,
        );
    }

    /**
     * Multi-user websites must never share one on-disk device consent file across visitors.
     * Gate per-visitor consent with beforeSend() or conditional script rendering instead.
     */
    protected function reportingConsent(Application $app): ?ReportingConsent
    {
        return null;
    }

    /**
     * Isolate request-scoped state between Laravel Octane requests while keeping
     * the visitor's beforeSend filter active through all terminating callbacks.
     */
    protected function bootPlatform(Client $client): void
    {
        $reset = static function () use ($client): void {
            $client->resetRequestState();
        };

        Event::listen([
            'Laravel\\Octane\\Events\\RequestTerminated',
            'Laravel\\Octane\\Events\\RequestReceived',
        ], $reset);
    }
}
