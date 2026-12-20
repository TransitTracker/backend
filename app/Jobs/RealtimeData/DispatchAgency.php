<?php

namespace App\Jobs\RealtimeData;

use App\Models\Agency;
use Cron\CronExpression;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\RequestException;
use Illuminate\Http\Client\Response;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class DispatchAgency implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public Carbon $dispatchedAt;

    /**
     * Create a new job instance.
     */
    public function __construct(public Agency $agency, public bool $forceRefresh = false)
    {
        $this->dispatchedAt = now();
    }

    /**
     * Get the middleware the job should pass through.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        if ($this->forceRefresh) {
            return [];
        }

        // If no refresh, don't allow download overlaps for a specified agency, for 30 seconds
        return [
            (new WithoutOverlapping("realtime-download:{$this->agency->slug}"))
                ->dontRelease()
                ->expireAfter(30),
        ];
    }

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        // Check if agency is due and if refresh is active
        // Skip verification if force refresh
        if (! $this->forceRefresh) {
            $cron = new CronExpression($this->agency->cron_schedule);
            // Use the dispatchedAt time. If there is a delay on the queue, it will still respect the normal refresh time
            if (! $cron->isDue($this->dispatchedAt) || ! $this->agency->refresh_is_active) {
                return;
            }
        }

        $url = $this->agency->realtime_url;
        $headers = $this->agency->headers ?? [];

        // For Société de transport de l'Outaouais only
        // Special authentification that requires an hash for each request
        if ($this->agency->slug === 'sto') {
            $stoPrivate = $headers['sto_private'] ?? null;

            if (blank($stoPrivate)) {
                Log::warning('Missing STO private key in agency headers', [
                    'agency' => $this->agency->slug,
                ]);

                return;
            }

            $dateUtc = now()->setTimezone('UTC');
            $hash = strtoupper(hash('sha256', "{$stoPrivate}{$dateUtc->format('Ymd')}T{$dateUtc->format('Hi')}Z"));
            $separator = str_contains($url, '?') ? '&' : '?';
            $url = "{$url}{$separator}hash={$hash}";
            $headers = [];
        }

        try {
            $response = Http::withHeaders($headers)
                ->connectTimeout(5)
                ->timeout(8)
                ->retry(
                    3,
                    fn (int $attempt): int => $attempt * 1000,
                    function (Throwable $exception, PendingRequest $pendingRequest): bool {
                        // Only retry if ConnectionException, if 400 (bad request), 408 (server timeout) or 500+ (server error)
                        if ($exception instanceof ConnectionException) {
                            return true;
                        }

                        if ($exception instanceof RequestException) {
                            $status = $exception->response->status();

                            return in_array($status, [400, 408], true) || $status >= 500;
                        }

                        return false;
                    },
                    throw: false,
                )
                ->get($url);
        } catch (ConnectionException $e) {
            Log::warning('Realtime HTTP connection failed', [
                'agency' => $this->agency->slug,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        if ($response->failed()) {
            $this->logFailedResponse($response);

            return;
        }

        $body = $response->body();

        if (blank($body)) {
            Log::warning('Realtime HTTP response was empty', [
                'agency' => $this->agency->slug,
            ]);

            return;
        }

        if (in_array($this->agency->realtime_type, ['gtfsrt', 'javascript-gtfsrt', 'new-gtfsrt'], true) && $this->isHtmlResponse($response, $body)) {
            Log::warning('Realtime HTTP response returned HTML instead of protobuf', [
                'agency' => $this->agency->slug,
                'content_type' => $response->header('Content-Type'),
                'body' => Str::limit($body, 250),
            ]);

            return;
        }

        Storage::put("realtime/{$this->agency->slug}", $body);

        $handler = match ($this->agency->realtime_type) {
            'gtfsrt' => GtfsRtHandler::class,
            'javascript-gtfsrt' => JavascriptGtfsRtHandler::class,
            'new-gtfsrt' => NewGtfsRtHandler::class,
        };

        // Dispatch on realtime-process
        // Two separated queues to allow process to run as quick as possible after download
        $handler::dispatch($this->agency, time())->onQueue('realtime-process');
    }

    private function logFailedResponse(Response $response): void
    {
        $status = $response->status();
        $context = [
            'agency' => $this->agency->slug,
            'status' => $status,
            'body' => Str::limit($response->body(), 500),
        ];

        if ($status === 429) {
            $context['retry_after'] = $response->header('Retry-After');
            Log::warning('Realtime HTTP rate limited', $context);

            return;
        }

        Log::warning('Error in DispatchAgency http request', $context);
    }

    // Check if the response is HTML
    private function isHtmlResponse(Response $response, string $body): bool
    {
        $contentType = strtolower($response->header('Content-Type') ?? '');

        if (str_contains($contentType, 'text/html')) {
            return true;
        }

        $prefix = ltrim(strtolower(substr($body, 0, 64)));

        return str_starts_with($prefix, '<!doctype') || str_starts_with($prefix, '<html');
    }
}
