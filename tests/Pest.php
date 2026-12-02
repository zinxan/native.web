<?php

declare(strict_types=1);

use ZXN\NativeWatch\Web\Tests\TestCase;

pest()->extend(TestCase::class)->in(__DIR__);

function temporaryOutbox(): string
{
    $path = sys_get_temp_dir().'/nativewatch-tests/'.bin2hex(random_bytes(6));
    mkdir($path, 0755, true);

    return $path;
}

/**
 * Get the events that the SDK sent, after the app finished its work.
 *
 * @return list<array<string, mixed>>
 */
function sentOccurrences(): array
{
    app()->terminate();

    $events = [];

    foreach (Illuminate\Support\Facades\Http::recorded() as [$request]) {
        if (str_ends_with($request->url(), '/api/v1/occurrences')) {
            $events[] = $request->data();
        }
    }

    return $events;
}
