<?php

namespace App\Support;

use App\Models\LeadStatus;
use App\Models\LeadStatusReason;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Admin-managed lead statuses and their reasons, read once per request
 * (scoped in AppServiceProvider) and retired on any write to either table.
 * Kept per connection because /demo switches the default one at runtime.
 */
class LeadStatusCatalog
{
    /**
     * @var array<string, Collection<string, LeadStatus>>
     */
    private array $statuses = [];

    public static function current(): self
    {
        return app(self::class);
    }

    public static function forget(): void
    {
        app()->forgetInstance(self::class);
    }

    /**
     * Every status, switched-off ones included, for filters and listings.
     *
     * @return array<string, string>
     */
    public function all(): array
    {
        return $this->names($this->statuses());
    }

    /**
     * What a form offers: active statuses, plus the one the record already
     * holds when it has since been switched off.
     *
     * @return array<string, string>
     */
    public function options(?string $keep = null): array
    {
        return $this->names($this->statuses()->filter(
            fn (LeadStatus $status): bool => $status->is_active || $status->name === $keep
        ));
    }

    /**
     * Statuses that end the chase, so no next follow-up is expected.
     *
     * @return list<string>
     */
    public function closed(): array
    {
        return $this->statuses()->where('closes_follow_up', true)->keys()->all();
    }

    public function closesFollowUp(?string $status): bool
    {
        return (bool) $this->find($status)?->closes_follow_up;
    }

    /** Whether a lead with this status may move on to a customer file. */
    public function allowsConversion(?string $status): bool
    {
        return (bool) $this->find($status)?->allows_conversion;
    }

    /**
     * The second dropdown for $status: its active reasons, plus the one the
     * record already holds when it has since been switched off or deleted.
     *
     * @return array<string, string>
     */
    public function reasonOptions(?string $status, ?string $keep = null): array
    {
        $reasons = $this->activeReasons($status);

        if (filled($keep)) {
            $reasons[$keep] ??= $keep;
        }

        return $reasons;
    }

    /** Mandatory only while the status has reasons to choose from. */
    public function requiresReason(?string $status): bool
    {
        return (bool) $this->find($status)?->reason_required
            && $this->activeReasons($status) !== [];
    }

    /**
     * @return array<string, string>
     */
    private function activeReasons(?string $status): array
    {
        return $this->find($status)?->reasons
            ->where('is_active', true)
            ->mapWithKeys(fn (LeadStatusReason $reason): array => [$reason->name => $reason->name])
            ->all() ?? [];
    }

    private function find(?string $status): ?LeadStatus
    {
        return $this->statuses()->get((string) $status);
    }

    /**
     * @param  Collection<string, LeadStatus>  $statuses
     * @return array<string, string>
     */
    private function names(Collection $statuses): array
    {
        return $statuses->map(fn (LeadStatus $status): string => $status->name)->all();
    }

    /**
     * @return Collection<string, LeadStatus>
     */
    private function statuses(): Collection
    {
        return $this->statuses[DB::getDefaultConnection()] ??= LeadStatus::query()
            ->with('reasons')
            ->orderBy('sort_order')
            ->orderBy('id')
            ->get()
            ->toBase()
            ->keyBy('name');
    }
}
