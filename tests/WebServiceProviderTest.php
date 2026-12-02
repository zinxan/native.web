<?php

declare(strict_types=1);

use Illuminate\Container\Container;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Request as HttpRequest;
use Illuminate\Routing\Route as LaravelRoute;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use ZXN\NativeWatch\Core\Client;
use ZXN\NativeWatch\Core\Laravel\NativeWatch;
use ZXN\NativeWatch\Web\WebServiceProvider;

beforeEach(function (): void {
    Http::preventStrayRequests();
    Http::fake(['zxguard.test/*' => Http::response(status: 202)]);

    config([
        'app.name' => 'Example Store',
        'app.url' => 'https://store.example.com',
        'app.version' => '2.3.1',
        'nativewatch.key' => 'nw_web',
        'nativewatch.url' => 'https://zxguard.test',
        'nativewatch.outbox.path' => temporaryOutbox(),
    ]);
});

it('reports exceptions with web runtime context and omits PII by default', function (): void {
    $this->app->register(WebServiceProvider::class);

    Log::info('Loaded checkout');
    report(new RuntimeException('Payment gateway timed out.'));

    expect(NativeWatch::pending())->toBe(1);
    Http::assertNothingSent();

    $this->app->terminate();

    Http::assertSent(fn (Request $request): bool => $request->header('X-NativeWatch-Key') === ['nw_web']
        && $request['platform'] === 'web'
        && $request['release'] === '2.3.1'
        && $request['context']['app']['name'] === 'Example Store'
        && $request['context']['app']['url'] === 'https://store.example.com'
        && $request['context']['runtime']['php'] === PHP_VERSION
        && $request['context']['runtime']['sapi'] === PHP_SAPI
        && ! isset($request['context']['device']['hostname'])
        && $request['exception']['value'] === 'Payment gateway timed out.'
        && collect($request['breadcrumbs'])->contains('message', 'Loaded checkout')
        && $request['sdk']['name'] === 'zinxan/native-web');
});

it('does not attach single-device file consent on multi-user websites', function (): void {
    config([
        'nativewatch.require_consent' => true,
        'nativewatch.consent.path' => temporaryOutbox().'/consent.json',
    ]);
    $this->app->register(WebServiceProvider::class);

    expect(NativeWatch::requiresConsent())->toBeFalse()
        ->and(NativeWatch::isEnabled())->toBeTrue();
});

it('captures request details without query strings and respects send_default_pii', function (): void {
    config(['nativewatch.send_default_pii' => true]);
    $this->app->register(WebServiceProvider::class);

    Route::get('/_test/web-error', function (): never {
        throw new RuntimeException('Checkout exploded');
    })->name('checkout.show');

    $this->withHeader('User-Agent', 'NativeWatchTestBrowser/1.0')
        ->get('/_test/web-error?token=super-secret')
        ->assertInternalServerError();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/occurrences')
        && $request['platform'] === 'web'
        && $request['context']['request']['method'] === 'GET'
        && str_ends_with($request['context']['request']['url'], '/_test/web-error')
        && ! str_contains($request['context']['request']['url'], 'super-secret')
        && $request['context']['request']['route'] === 'checkout.show'
        && $request['context']['request']['user_agent'] === 'NativeWatchTestBrowser/1.0'
        && isset($request['context']['request']['ip'])
        && isset($request['context']['device']['hostname']));
});

it('isolates scope, dedupe cache, and request-local beforeSend across Octane requests while keeping boot defaults', function (): void {
    $this->app->register(WebServiceProvider::class);
    $client = app(Client::class);

    $client->beforeSend(function (array $event): array {
        $event['context']['boot_tag'] = 'app-default';

        return $event;
    });
    $client->snapshotBeforeSend();

    $throwSame = static fn (): RuntimeException => new RuntimeException('Same line failure');

    // Request A installs a request-local beforeSend hook, sets user, and reports the exception.
    $client->scope->setUser(['id' => 42]);
    $client->addBreadcrumb('auth', 'Signed in');
    $client->beforeSend(function (array $event): array {
        $event['context']['request_a_only'] = true;

        return $event;
    });
    expect($client->captureException($throwSame()))->not->toBeNull();

    // Octane receives Request B.
    event('Laravel\\Octane\\Events\\RequestReceived');

    expect($client->scope->toContext())->not->toHaveKey('user')
        ->and($client->scope->breadcrumbs->all())->toBe([]);

    // Request B reports an identical exception at the same line: must NOT be deduped or tagged by Request A.
    expect($client->captureException($throwSame()))->not->toBeNull();

    $events = sentOccurrences();

    expect($events)->toHaveCount(2)
        ->and($events[0]['context'])->toHaveKey('request_a_only', true)
        ->and($events[1]['context'])->not->toHaveKey('request_a_only')
        ->and($events[1]['context'])->toHaveKey('boot_tag', 'app-default');
});

it('reports same-origin browser errors without URL queries and rejects missing or cross-origin headers', function (): void {
    $this->app->register(WebServiceProvider::class);

    $this->postJson('https://store.example.com/_nativewatch/browser-errors', [
        'type' => 'TypeError',
        'message' => 'Cannot read properties of null',
        'stack' => "TypeError: Cannot read properties of null\n    at submit (https://store.example.com/app.js?token=secret#top:18:4)",
        'url' => 'https://store.example.com/checkout?reset=secret#step-3',
    ], ['Origin' => 'https://store.example.com'])->assertNoContent();

    Http::assertSent(fn (Request $request): bool => str_ends_with($request->url(), '/api/v1/occurrences')
        && $request['platform'] === 'web'
        && $request['context']['browser']['url'] === 'https://store.example.com/checkout'
        && $request['context']['crash']['mechanism'] === 'browser'
        && $request['exception']['frames'][0]['file'] === '/app.js');

    $this->postJson('https://store.example.com/_nativewatch/browser-errors', [
        'type' => 'Error',
        'message' => 'Headerless spam',
    ])->assertForbidden();

    $this->postJson('https://store.example.com/_nativewatch/browser-errors', [
        'type' => 'Error',
        'message' => 'Cross-origin spam',
    ], ['Origin' => 'https://evil.example'])->assertForbidden();

    $this->postJson('https://store.example.com/_nativewatch/browser-errors', [
        'type' => 'Error',
        'message' => 'Cross-site spam',
    ], ['Sec-Fetch-Site' => 'cross-site'])->assertForbidden();
});

it('keeps a visitor beforeSend opt-out active through all terminating callbacks and resets after RequestTerminated', function (): void {
    $this->app->register(WebServiceProvider::class);
    $client = app(Client::class);

    // Visitor A opts out of reporting, and an app terminating callback registered later captures an event.
    $client->beforeSend(fn (): null => null);
    $this->app->terminating(static function () use ($client): void {
        $client->captureMessage('Captured in app terminating callback');
        $client->activities->record('jobs', 'VisitorALateActivity');
    });

    $this->app->terminate();

    expect($client->pending())->toBe(0);
    Http::assertNothingSent();

    // After Octane finishes the request lifecycle, buffered late activities are dropped and default reporting resumes.
    event('Laravel\\Octane\\Events\\RequestTerminated');
    $client->storeActivities();
    $client->flush();

    Http::assertNothingSent();

    $client->captureMessage('Visitor B message');
    $client->flush();

    Http::assertSentCount(1);
});

it('resolves the active request from a cloned Octane application container at capture time', function (): void {
    $this->app->register(WebServiceProvider::class);
    $client = app(Client::class);

    $clonedApp = clone $this->app;
    $request = HttpRequest::create('https://store.example.com/checkout?token=secret', 'POST');
    $route = new LaravelRoute('POST', '/checkout', static fn (): string => 'ok');
    $route->name('checkout.store');
    $request->setRouteResolver(static fn (): LaravelRoute => $route);
    $clonedApp->instance('request', $request);

    $original = Container::getInstance();
    Container::setInstance($clonedApp);

    try {
        $client->captureException(new RuntimeException('Cloned app failure'));
        $client->flush();
    } finally {
        Container::setInstance($original);
    }

    Http::assertSent(fn (Request $httpRequest): bool => str_ends_with($httpRequest->url(), '/api/v1/occurrences')
        && $httpRequest['context']['request']['method'] === 'POST'
        && $httpRequest['context']['request']['url'] === 'https://store.example.com/checkout'
        && $httpRequest['context']['request']['route'] === 'checkout.store');
});
