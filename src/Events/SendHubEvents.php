<?php

namespace Aisenger\HubConnector\Events;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Aisenger\HubConnector\Signature;

/**
 * Sends events to the Hub's /connectors/v1/events, signed with this app's secret. Queued, so
 * a slow or unreachable Hub never slows the store; retried with growing waits for about a
 * day. Each event keeps its id across retries, so the Hub stores it once.
 */
class SendHubEvents implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 10;

    /** @param list<array{id: string, type: string, occurredAt: string, data: array<string, mixed>}> $events */
    public function __construct(public array $events)
    {
    }

    /** @param list<array{id: string, type: string, occurredAt: string, data: array<string, mixed>}> $events */
    public static function dispatchEvents(array $events): void
    {
        if ($events === [] || ! config('hub.key') || ! config('hub.secret')) {
            return;
        }
        $job = new self($events);
        if ($connection = config('hub.queue_connection')) {
            $job->onConnection($connection);
        }
        if ($queue = config('hub.queue')) {
            $job->onQueue($queue);
        }
        dispatch($job);
    }

    /** @return list<int> Seconds to wait before each retry. */
    public function backoff(): array
    {
        return [10, 30, 60, 300, 900, 1800, 3600, 7200, 14400];
    }

    public function handle(): void
    {
        $path = '/connectors/v1/events';
        $body = json_encode(['events' => $this->events], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $response = Http::withHeaders(Signature::headers(
            (string) config('hub.key'),
            (string) config('hub.secret'),
            'POST',
            $path,
            $body,
        ))
            ->withBody($body, 'application/json')
            ->timeout(15)
            ->post(rtrim((string) config('hub.url'), '/').$path);

        if ($response->status() === 400) {
            // The Hub refused the shape: retrying the same events cannot help.
            report(new RuntimeException('The Hub refused events: '.$response->body()));

            return;
        }
        if (! $response->successful()) {
            throw new RuntimeException('The Hub answered '.$response->status().': '.$response->body());
        }
    }
}
