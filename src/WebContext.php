<?php

declare(strict_types=1);

namespace ZXN\NativeWatch\Web;

use Illuminate\Container\Container;
use Illuminate\Contracts\Config\Repository;
use Illuminate\Contracts\Foundation\Application;
use ZXN\NativeWatch\Core\Contracts\ContextProvider;

final readonly class WebContext implements ContextProvider
{
    public function __construct(
        private Application $app,
        private Repository $config,
        private string $laravelVersion,
        private bool $sendDefaultPii = false,
    ) {}

    /**
     * Get the platform that the website runs on.
     */
    public function platform(): string
    {
        return 'web';
    }

    /**
     * Get the release version of the website when NATIVEWATCH_RELEASE is empty.
     */
    public function release(): ?string
    {
        $version = $this->config->get('app.version');

        return is_string($version) && $version !== '' ? $version : null;
    }

    /**
     * Get the context that describes the server runtime and current HTTP request.
     *
     * @return array<string, array<string, mixed>>
     */
    public function context(): array
    {
        return array_filter([
            'os' => [
                'name' => $this->osName(),
                'kernel' => php_uname('r'),
                'arch' => php_uname('m'),
            ],
            'app' => array_filter([
                'name' => $this->stringConfig('app.name'),
                'url' => $this->stringConfig('app.url'),
                'version' => $this->release(),
            ], fn (mixed $value): bool => $value !== null),
            'runtime' => [
                'php' => PHP_VERSION,
                'laravel' => $this->laravelVersion,
                'sapi' => PHP_SAPI,
            ],
            'request' => $this->requestContext(),
            'device' => $this->sendDefaultPii ? ['hostname' => (string) gethostname()] : [],
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function requestContext(): array
    {
        $app = $this->activeApplication();

        if (($app->runningInConsole() && ! $app->runningUnitTests()) || ! $app->bound('request')) {
            return [];
        }

        $request = $app->make('request');

        if ($app->runningUnitTests() && $request->route() === null) {
            return [];
        }

        return array_filter([
            'method' => $request->method(),
            'url' => $request->url(),
            'route' => $request->route()?->getName(),
            'user_agent' => $request->userAgent(),
            'ip' => $this->sendDefaultPii ? $request->ip() : null,
        ], fn (mixed $value): bool => is_string($value) && $value !== '');
    }

    private function activeApplication(): Application
    {
        $instance = Container::getInstance();

        return $instance instanceof Application ? $instance : $this->app;
    }

    private function stringConfig(string $key): ?string
    {
        $value = $this->config->get($key);

        return is_string($value) && $value !== '' ? $value : null;
    }

    private function osName(): string
    {
        return match (PHP_OS_FAMILY) {
            'Darwin' => 'macOS',
            default => PHP_OS_FAMILY,
        };
    }
}
