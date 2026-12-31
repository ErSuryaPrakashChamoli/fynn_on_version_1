<?php

namespace App\Models;

use App\Support\LeadStatusCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry of the second dropdown, shown once its lead status is picked:
 * why the lead is Eligible, Not Eligible, and so on.
 *
 * @property int $id
 * @property int $lead_status_id
 * @property string $name
 * @property bool $is_active
 * @property int $sort_order
 */
class LeadStatusReason extends Model
{
    protected $fillable = [
        'lead_status_id',
        'name',
        'is_active',
        'sort_order',
    ];

    protected $casts = [
        'is_active' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => LeadStatusCatalog::forget());
        static::deleted(fn () => LeadStatusCatalog::forget());
    }

    /**
     * @return BelongsTo<LeadStatus, $this>
     */
    public function leadStatus(): BelongsTo
    {
        return $this->belongsTo(LeadStatus::class);
    }
}
