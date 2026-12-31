<?php

namespace App\Models;

use App\Support\CustomerStatusCatalog;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One choice of a customer journey status dropdown. The rows are fixed,
 * because the journey, targets and incentives are built on their values; the
 * Admin manages the reasons under each one from Customers → Customer
 * Statuses. Read them through CustomerStatusCatalog.
 *
 * @property int $id
 * @property string $field
 * @property string $value
 * @property string $name
 * @property bool $reason_required
 * @property int $sort_order
 * @property-read Collection<int, CustomerStatusReason> $reasons
 */
class CustomerStatus extends Model
{
    protected $fillable = [
        'reason_required',
    ];

    protected $casts = [
        'reason_required' => 'boolean',
        'sort_order' => 'integer',
    ];

    protected static function booted(): void
    {
        static::saved(fn () => CustomerStatusCatalog::forget());
        static::deleted(fn () => CustomerStatusCatalog::forget());
    }

    /**
     * @return HasMany<CustomerStatusReason, $this>
     */
    public function reasons(): HasMany
    {
        return $this->hasMany(CustomerStatusReason::class)->orderBy('sort_order')->orderBy('id');
    }
}
