<?php

namespace App\Support;

use App\Models\CustomerStatus;
use App\Models\CustomerStatusReason;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The Admin-managed reasons behind each customer journey status, read once
 * per request (scoped in AppServiceProvider) and retired on any write to
 * either table. Kept per connection because /demo switches the default one
 * at runtime.
 */
class CustomerStatusCatalog
{
    /**
     * Status column => its dropdown's label and the column its reason is in.
     *
     * @var array<string, array{label: string, reason: string}>
     */
    public const FIELDS = [
        'eligibility_status' => ['label' => 'Eligibility', 'reason' => 'eligibility_reason'],
        'documentation_status' => ['label' => 'Documentation', 'reason' => 'documentation_reason'],
        'underwriting_status' => ['label' => 'Underwriting', 'reason' => 'underwriting_reason'],
        'disbursal_status' => ['label' => 'Disbursal', 'reason' => 'disbursal_reason'],
        'journey_status' => ['label' => 'Application Stage', 'reason' => 'journey_not_approved_reason'],
    ];

    /**
     * @var array<string, Collection<string, CustomerStatus>>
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

    public static function reasonColumn(string $field): string
    {
        return self::FIELDS[$field]['reason'];
    }

    /**
     * The "Why ...?" dropdown for a status: its active reasons, plus the one
     * the file already holds when it has since been switched off or deleted.
     *
     * @return array<string, string>
     */
    public function reasonOptions(string $field, ?string $status, ?string $keep = null): array
    {
        $options = $this->reasons($field, $status)
            ->where('is_active', true)
            ->mapWithKeys(fn (CustomerStatusReason $reason): array => [$reason->value => $reason->name])
            ->all();

        if (filled($keep)) {
            $options[$keep] ??= $this->reasonLabel($field, $status, $keep);
        }

        return $options;
    }

    /**
     * Active reasons of every status of a dropdown, for screens that do not
     * know the status (customer edit requests).
     *
     * @return array<string, string>
     */
    public function allReasonOptions(string $field): array
    {
        return $this->statuses()
            ->where('field', $field)
            ->reduce(fn (array $options, CustomerStatus $status): array => $options + $this->reasonOptions($field, $status->value), []);
    }

    /** Mandatory only while the status has reasons to choose from. */
    public function requiresReason(string $field, ?string $status): bool
    {
        return (bool) $this->find($field, $status)?->reason_required
            && $this->reasonOptions($field, $status) !== [];
    }

    public function statusLabel(string $field, ?string $status): string
    {
        return $this->find($field, $status)->name ?? str((string) $status)->headline()->toString();
    }

    /** What a stored reason reads as; a deleted one falls back to its value. */
    public function reasonLabel(string $field, ?string $status, ?string $value): ?string
    {
        if (blank($value)) {
            return null;
        }

        $label = $this->reasons($field, $status)->firstWhere('value', $value)?->name;

        return $label ?? (preg_match('/^[a-z0-9_]+$/', $value) ? str($value)->headline()->toString() : $value);
    }

    /**
     * @return Collection<int, CustomerStatusReason>
     */
    private function reasons(string $field, ?string $status): Collection
    {
        return $this->find($field, $status)?->reasons->toBase() ?? collect();
    }

    private function find(string $field, ?string $status): ?CustomerStatus
    {
        return $this->statuses()->get("{$field}:{$status}");
    }

    /**
     * @return Collection<string, CustomerStatus>
     */
    private function statuses(): Collection
    {
        return $this->statuses[DB::getDefaultConnection()] ??= CustomerStatus::query()
            ->with('reasons')
            ->orderBy('sort_order')
            ->get()
            ->toBase()
            ->keyBy(fn (CustomerStatus $status): string => "{$status->field}:{$status->value}");
    }
}
