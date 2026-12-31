<?php

namespace App\Models;

use App\Support\CustomerStatusCatalog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One entry of a "Why ...?" dropdown on the customer journey. Customers store
 * `value`, which never changes, so renaming an option relabels it everywhere
 * and deleting it leaves the files that carry it readable.
 *
 * @property int $id
 * @property int $customer_status_id
 * @property string $value
 * @property string $name
 * @property bool $is_active
 * @property int $sort_order
 */
class CustomerStatusReason extends Model
{
    protected $fillable = [
        'customer_status_id',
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
        static::creating(function (self $reason): void {
            $reason->value ??= $reason->freeValue();
        });

        static::saved(fn () => CustomerStatusCatalog::forget());
        static::deleted(fn () => CustomerStatusCatalog::forget());
    }

    /**
     * @return BelongsTo<CustomerStatus, $this>
     */
    public function customerStatus(): BelongsTo
    {
        return $this->belongsTo(CustomerStatus::class);
    }

    /** The name, numbered when a renamed option still owns that value. */
    private function freeValue(): string
    {
        $value = $this->name;

        for ($number = 2; self::query()->where('customer_status_id', $this->customer_status_id)->where('value', $value)->exists(); $number++) {
            $value = mb_substr($this->name, 0, 110)." ({$number})";
        }

        return $value;
    }
}
