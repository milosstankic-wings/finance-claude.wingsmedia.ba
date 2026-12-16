<?php

namespace App\Domain\Settings;

use App\Models\Setting;
use Illuminate\Support\Carbon;

/**
 * Verzionisane postavke: svaka promjena je novi red sa valid_from, razlogom i korisnikom (codex 3, audit).
 */
class Settings
{
    public const RESERVE_BAM = 'treasury.reserve_bam';            // obavezna rezerva, KM
    public const PROFIT_GOAL_BAM = 'treasury.profit_goal_bam';    // cilj dobiti mjesečno, nije obaveza ni pravo na isplatu
    public const HORIZON_DAYS = 'treasury.horizon_days';          // konzervativni horizont za „koliko smijem danas“
    public const STATEMENT_MAX_AGE_DAYS = 'treasury.statement_max_age_days'; // stariji izvod = „Nije moguće potvrditi“
    public const APPROVAL_THRESHOLD_BAM = 'invoices.approval_threshold_bam'; // null = sve obaveze traže odobrenje
    public const AUTO_MATCH_TOLERANCE = 'bank.auto_match_tolerance'; // dozvoljena razlika iznosa za automatsko uparivanje

    /** @var array<string, mixed> */
    public const DEFAULTS = [
        self::RESERVE_BAM => '60000.00',
        self::PROFIT_GOAL_BAM => '5000.00',
        self::HORIZON_DAYS => 91,
        self::STATEMENT_MAX_AGE_DAYS => 3,
        self::APPROVAL_THRESHOLD_BAM => null,
        self::AUTO_MATCH_TOLERANCE => '0.00',
    ];

    /** @var array<string, mixed> */
    private array $cache = [];

    public function get(string $key, ?int $organizationId = null, mixed $default = null): mixed
    {
        $cacheKey = ($organizationId ?? 0).':'.$key;
        if (array_key_exists($cacheKey, $this->cache)) {
            return $this->cache[$cacheKey];
        }

        $row = Setting::query()
            ->where('key', $key)
            ->where(fn ($q) => $q->where('organization_id', $organizationId)->orWhereNull('organization_id'))
            ->where('valid_from', '<=', now())
            ->orderByRaw('organization_id is null')
            ->orderByDesc('valid_from')
            ->first();

        $value = $row ? $row->value['v'] : ($default ?? (self::DEFAULTS[$key] ?? null));

        return $this->cache[$cacheKey] = $value;
    }

    public function set(string $key, mixed $value, ?int $organizationId, ?int $userId, ?string $reason = null, ?Carbon $validFrom = null): Setting
    {
        $this->cache = [];

        return Setting::create([
            'organization_id' => $organizationId,
            'key' => $key,
            'value' => ['v' => $value],
            'valid_from' => $validFrom ?? now(),
            'created_by' => $userId,
            'reason' => $reason,
        ]);
    }

    public function forget(): void
    {
        $this->cache = [];
    }
}
