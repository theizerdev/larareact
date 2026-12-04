<?php

namespace App\Jobs;

use App\Models\CrmInbox\CrmWebhook;
use App\Models\CrmInbox\CrmWebhookDelivery;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;

class DispatchCrmWebhookJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /**
     * @var array<int, int>
     */
    public array $backoff = [10, 60, 300];

    /**
     * @param  array<string, mixed>  $payload
     */
    public function __construct(
        public int $webhookId,
        public string $event,
        public array $payload,
    ) {}

    public function handle(): ?CrmWebhookDelivery
    {
        $webhook = CrmWebhook::find($this->webhookId);
        if (! $webhook || (! $webhook->is_active && $this->event !== 'webhook.test')) {
            return null;
        }

        return self::deliver($webhook, $this->event, $this->payload, max(1, $this->attempts()), function (int $attempt) {
            if (config('queue.default') !== 'sync' && $attempt < $this->tries) {
                $this->release($this->backoff[$attempt - 1] ?? 300);
            }
        });
    }

    /**
     * Ejecuta la entrega HTTP firmada con HMAC-SHA256 y registra la bitácora en crm_webhook_deliveries.
     *
     * @param  array<string, mixed>  $payload
     */
    public static function deliver(
        CrmWebhook $webhook,
        string $event,
        array $payload,
        int $attempt = 1,
        ?callable $onFailureRetry = null,
    ): CrmWebhookDelivery {
        $timestamp = (string) now()->timestamp;
        $jsonBody = (string) json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $signature = 'sha256=' . hash_hmac('sha256', $timestamp . '.' . $jsonBody, (string) $webhook->secret);

        $status = null;
        $body = null;
        $succeeded = false;

        try {
            $response = Http::timeout(10)
                ->withHeaders([
                    'Content-Type' => 'application/json',
                    'User-Agent' => 'FixSale-CRMInbox-Webhook/1.0',
                    'X-CRMInbox-Event' => $event,
                    'X-CRMInbox-Timestamp' => $timestamp,
                    'X-CRMInbox-Signature' => $signature,
                ])
                ->withBody($jsonBody, 'application/json')
                ->post($webhook->url);

            $status = $response->status();
            $body = mb_substr($response->body(), 0, 4000);
            $succeeded = $response->successful();
        } catch (\Throwable $e) {
            $status = null;
            $body = mb_substr($e->getMessage(), 0, 4000);
            $succeeded = false;
        }

        $delivery = CrmWebhookDelivery::create([
            'webhook_id' => $webhook->id,
            'event' => $event,
            'payload' => $payload,
            'response_status' => $status,
            'response_body' => $body,
            'attempt' => $attempt,
            'succeeded' => $succeeded,
            'created_at' => now(),
        ]);

        if ($succeeded) {
            if ($webhook->failure_count > 0) {
                $webhook->updateQuietly(['failure_count' => 0]);
            }
        } else {
            $webhook->increment('failure_count');
            if ($onFailureRetry) {
                $onFailureRetry($attempt);
            }
        }

        return $delivery;
    }
}
