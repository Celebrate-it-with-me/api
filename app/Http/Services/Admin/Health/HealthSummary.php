<?php

namespace App\Http\Services\Admin\Health;

use App\Http\Services\WhatsApp\WhatsAppService;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * One line per system for the dashboard footer (GET admin/health/summary): the existing probes, reduced to ok / warning /
 * error / unknown. Cached for a minute, so opening the home many times costs one probe. It never calls Stripe or Meta,
 * and it never carries a secret, a host or the text of an exception.
 */
class HealthSummary
{
    public const CACHE_KEY = 'admin:health-summary';

    public const TTL_SECONDS = 60;

    private const RANK = ['ok' => 0, 'warning' => 1, 'error' => 2];

    public function __construct(private readonly Connections $connections, private readonly QueueStatus $queues, private readonly WhatsAppService $whatsapp) {}

    public function get(): array
    {
        try {
            return Cache::remember(self::CACHE_KEY, self::TTL_SECONDS, fn () => $this->build());
        } catch (Throwable) {
            // The cache itself may be what is down: answer without it.
            return $this->build();
        }
    }

    public function build(): array
    {
        $items = [
            $this->safely('payments', fn () => $this->payments()),
            $this->safely('whatsapp', fn () => $this->whatsapp()),
        ];

        $probes = [];
        try {
            $probes = collect($this->connections->report())->keyBy('key')->all();
        } catch (Throwable) {
        }
        foreach (['mail', 'database', 'redis', 'storage'] as $key) {
            $items[] = ['key' => $key, 'status' => $this->status($probes[$key]['status'] ?? 'unknown')];
        }
        $items[] = $this->safely('queues', fn () => $this->queueItem());

        return ['status' => $this->overall($items), 'checkedAt' => now()->toIso8601String(), 'items' => $items];
    }

    /** @return array{key: string, status: string, detail?: string} */
    private function payments(): array
    {
        $gateway = (string) config('services.payments.gateway');
        $production = app()->environment('production');
        $local = app()->environment('local', 'testing');

        if ($gateway === 'fake') {
            return ['key' => 'payments', 'status' => $production ? 'error' : ($local ? 'ok' : 'warning'), 'detail' => 'fake'];
        }
        if ($gateway === 'stripe') {
            if (blank(config('services.stripe.secret')) || blank(config('services.stripe.webhook_secret'))) {
                return ['key' => 'payments', 'status' => 'error'];
            }
            $live = (bool) preg_match('/^(sk|rk)_live_/', (string) config('services.stripe.secret'));

            return ['key' => 'payments', 'status' => $live || ! $production ? 'ok' : 'error', 'detail' => $live ? 'live' : 'test'];
        }
        if ($gateway === 'manual') {
            return ['key' => 'payments', 'status' => blank(config('services.payments.webhook_secret')) ? 'error' : 'ok', 'detail' => 'manual'];
        }

        return ['key' => 'payments', 'status' => 'error'];
    }

    private function whatsapp(): array
    {
        $driver = $this->whatsapp->driverName();
        if ($driver === 'fake') {
            return ['key' => 'whatsapp', 'status' => app()->environment('production') ? 'error' : 'warning', 'detail' => 'fake'];
        }

        return ['key' => 'whatsapp', 'status' => $this->whatsapp->isAvailable() ? 'ok' : 'error', 'detail' => 'meta'];
    }

    private function queueItem(): array
    {
        $report = $this->queues->report();
        if ($report['error'] !== null) {
            return ['key' => 'queues', 'status' => 'error'];
        }
        if (! $report['measurable']) {
            return ['key' => 'queues', 'status' => 'unknown'];
        }
        $stale = $this->queues->scheduler()['status'] === 'stale';

        return ['key' => 'queues', 'status' => $report['stalledSuspected'] === true || $stale ? 'warning' : 'ok'];
    }

    private function safely(string $key, callable $item): array
    {
        try {
            return $item();
        } catch (Throwable) {
            return ['key' => $key, 'status' => 'unknown'];
        }
    }

    private function status(string $status): string
    {
        return isset(self::RANK[$status]) ? $status : 'unknown';
    }

    /** The worst known status; `unknown` only wins when nothing else is known. */
    private function overall(array $items): string
    {
        $known = array_filter(array_column($items, 'status'), fn ($s) => isset(self::RANK[$s]));
        if ($known === []) {
            return 'unknown';
        }

        return array_search(max(array_map(fn ($s) => self::RANK[$s], $known)), self::RANK, true);
    }
}
