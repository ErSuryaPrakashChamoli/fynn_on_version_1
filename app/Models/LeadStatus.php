<?php

namespace App\Models;

use App\Support\LeadStatusCatalog;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One entry of the lead status dropdown, managed by the Admin from Leads →
 * Lead Statuses. Leads and follow-ups store the name as text, so what was
 * logged stays readable whatever happens to the list. Built-in statuses
 * drive the bureau check, conversion and reports: they can be switched off,
 * never renamed or deleted. Read them through LeadStatusCatalog.
 *
 * @property int $id
 * @property string $name
 * @property bool $is_system
 * @property bool $closes_follow_up
 * @property bool $allows_conversion
 * @property bool $reason_required
 * @property bool $is_active
 * @property int $sort_order
 * @property-read Collection<int, LeadStatusReason> $reasons
 */
class LeadStatus extends Model
{
    use HasFactory;

    /** The status every new lead starts with, so it is always offered. */
    public const DEFAULT = 'Pending';

    protected $fillable = [
        'name',
        'closes_follow_up',
        'allows_conversion',
        'reason_required',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_system' => 'boolean',
        'closes_follow_up' => 'boolean',
        'allows_conversion' => 'boolean',
        'reason_required' => 'boolean',
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => LeadStatusCatalog::forget());
        static::deleted(fn () => LeadStatusCatalog::forget());
    }

    /**
     * @return HasMany<LeadStatusReason, $this>
     */
    public function reasons(): HasMany
    {
        return $this->hasMany(LeadStatusReason::class)->orderBy('sort_order')->orderBy('id');
    }

    /** Whether any lead or follow-up log entry carries this status. */
    public function isInUse(): bool
    {
        return Lead::query()->where('status', $this->name)->exists()
            || FollowUp::query()->where('status', $this->name)->exists();
    }

    /** Only the Admin's own statuses, and only while nothing uses them. */
    public function isDeletable(): bool
    {
        return ! $this->is_system && ! $this->isInUse();
    }
}
