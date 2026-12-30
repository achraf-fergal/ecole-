<?php

namespace App\Services\Assistant;

use App\Models\AssistantUsageEvent;
use Carbon\Carbon;
use InvalidArgumentException;

/**
 * DB-backed quota ledger for AI-provider usage.
 *
 * Why this exists: the Gemini free tier is quota'd per project, not per
 * center — roughly 15 requests/minute and 500 requests/day for
 * gemini-3.5-flash-lite, with embeddings sharing a separate bucket of
 * ~100 texts/minute and ~1,000 texts/day across indexing AND chat.
 * Those numbers are community-observed (Google publishes no free-tier
 * table), so every limit here is configurable and defaults leave
 * headroom. Daily windows reset at midnight Pacific, matching the
 * observed provider behavior; 429 responses carry a quotaId that
 * distinguishes per-minute from per-day exhaustion.
 *
 * Concurrency note: tryAcquire() counts then inserts, which is not
 * atomic. At assistant traffic volumes (at most a few hundred calls a
 * day across all centers) the race window is negligible, and the
 * provider itself remains the hard backstop. Revisit only if volumes
 * grow by orders of magnitude.
 *
 * Not wired into the live single-shot generation path yet — the
 * bounded agent (next phase) is its first consumer, together with the
 * embedding indexer later. Deterministic answering never touches the
 * quota, so a disabled/exhausted provider degrades to catalogue+FAQ
 * answers instead of errors.
 */
class AssistantQuotaManager
{
    public const KIND_AGENT_CALL = 'agent_call';

    public const KIND_GENERATION = 'generation';

    public const KIND_EMBEDDING = 'embedding';

    /**
     * kind => [per-minute config key, per-day config key]
     *
     * @var array<string, array{0: string, 1: string}>
     */
    private const LIMIT_KEYS = [
        self::KIND_AGENT_CALL => ['agent_calls_per_minute', 'agent_calls_per_day'],
        self::KIND_GENERATION => ['generations_per_minute', 'generations_per_day'],
        self::KIND_EMBEDDING => ['embeddings_per_minute', 'embeddings_per_day'],
    ];

    /**
     * @return array{per_minute: int, per_day: int}
     */
    public function limitsFor(string $kind): array
    {
        [$minuteKey, $dayKey] = $this->limitKeys($kind);

        return [
            'per_minute' => $this->limitValue($minuteKey),
            'per_day' => $this->limitValue($dayKey),
        ];
    }

    /**
     * Optional per-center daily cap for a kind; 0 means unlimited.
     * Only meaningful for kinds with a configured per-center key.
     */
    public function perCenterPerDayLimit(string $kind): int
    {
        $this->limitKeys($kind);

        $key = match ($kind) {
            self::KIND_AGENT_CALL => 'agent_calls_per_center_per_day',
            self::KIND_GENERATION => 'generations_per_center_per_day',
            default => null,
        };

        return $key === null ? 0 : $this->limitValue($key);
    }

    /**
     * Start of the current quota day in UTC. Quota days reset at
     * midnight in the configured timezone (America/Los_Angeles by
     * default, matching provider behavior).
     */
    public function dayWindowStart(): Carbon
    {
        $timezone = (string) config('services.assistant.quota.timezone', 'America/Los_Angeles');

        try {
            return Carbon::now($timezone)->startOfDay()->setTimezone('UTC');
        } catch (\Throwable) {
            return Carbon::now('UTC')->startOfDay();
        }
    }

    public function minuteWindowStart(): Carbon
    {
        return Carbon::now('UTC')->subMinute();
    }

    /**
     * Units consumed for a kind since $since. With $centerId null this
     * is the global (per-project) bucket; otherwise only that center's
     * usage counts.
     */
    public function usedSince(string $kind, Carbon $since, ?int $centerId = null): int
    {
        $this->limitKeys($kind);

        return (int) AssistantUsageEvent::query()
            ->where('kind', $kind)
            ->where('created_at', '>=', $since)
            ->when($centerId !== null, fn ($query) => $query->where('center_id', $centerId))
            ->sum('units');
    }

    /**
     * Remaining budget in each window. A limit of 0 means unlimited,
     * reported as PHP_INT_MAX remaining.
     *
     * @return array{minute: int, day: int, center_day: int|null}
     */
    public function remaining(string $kind, ?int $centerId = null): array
    {
        $limits = $this->limitsFor($kind);
        $centerLimit = $centerId === null ? 0 : $this->perCenterPerDayLimit($kind);

        return [
            'minute' => $this->remainingFor($limits['per_minute'], $this->usedSince($kind, $this->minuteWindowStart())),
            'day' => $this->remainingFor($limits['per_day'], $this->usedSince($kind, $this->dayWindowStart())),
            'center_day' => $centerLimit > 0
                ? max(0, $centerLimit - $this->usedSince($kind, $this->dayWindowStart(), $centerId))
                : null,
        ];
    }

    /**
     * Record usage if every applicable bucket can afford it. Returns
     * false (and records nothing) when any bucket would be exceeded,
     * so callers can degrade gracefully instead of calling the
     * provider into a 429.
     */
    public function tryAcquire(string $kind, ?string $model = null, ?int $centerId = null, int $units = 1): bool
    {
        if ($units < 1) {
            throw new InvalidArgumentException('Quota units must be at least 1.');
        }

        $remaining = $this->remaining($kind, $centerId);

        if ($remaining['minute'] < $units || $remaining['day'] < $units) {
            return false;
        }

        if ($remaining['center_day'] !== null && $remaining['center_day'] < $units) {
            return false;
        }

        $this->record($kind, $model, $centerId, $units);

        return true;
    }

    /**
     * Record usage unconditionally (e.g. after a call the provider
     * already billed, or by the indexer which batches units).
     */
    public function record(string $kind, ?string $model = null, ?int $centerId = null, int $units = 1): void
    {
        $this->limitKeys($kind);

        if ($units < 1) {
            throw new InvalidArgumentException('Quota units must be at least 1.');
        }

        AssistantUsageEvent::query()->create([
            'center_id' => $centerId,
            'kind' => $kind,
            'model' => $model,
            'units' => $units,
        ]);
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function limitKeys(string $kind): array
    {
        if (! isset(self::LIMIT_KEYS[$kind])) {
            throw new InvalidArgumentException("Unknown assistant usage kind [{$kind}].");
        }

        return self::LIMIT_KEYS[$kind];
    }

    private function limitValue(string $key): int
    {
        $value = config("services.assistant.quota.{$key}");

        return $value === null ? 0 : max(0, (int) $value);
    }

    private function remainingFor(int $limit, int $used): int
    {
        return $limit <= 0 ? PHP_INT_MAX : max(0, $limit - $used);
    }
}
