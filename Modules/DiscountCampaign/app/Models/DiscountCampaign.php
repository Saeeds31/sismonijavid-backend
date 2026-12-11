<?php

namespace Modules\DiscountCampaign\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Modules\Products\Models\Product;
use Modules\Products\Models\ProductVariant;

class DiscountCampaign extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'title',
        'slug',
        'description',
        'start_at',
        'end_at',
        'status',
        'apply_to_variants',
    ];

    protected $casts = [
        'start_at' => 'datetime',
        'end_at'   => 'datetime',
        'apply_to_variants' => 'boolean',
    ];

    // ===== روابط =====

    public function campaignProducts()
    {
        return $this->hasMany(CampaignProduct::class, 'campaign_id');
    }

    public function campaignVariants()
    {
        return $this->hasMany(CampaignVariant::class, 'campaign_id');
    }

    public function products()
    {
        return $this->belongsToMany(
            Product::class,
            'campaign_products',
            'campaign_id',
            'product_id'
        )->withPivot([
            'source', 'source_category_id',
            'discount_type', 'discount_value',
            'previous_discount_value', 'previous_discount_type',
            'previous_discount_start_at', 'previous_discount_end_at',
            'applied_at',
        ])->withTimestamps();
    }

    public function variants()
    {
        return $this->belongsToMany(
            ProductVariant::class,
            'campaign_variants',
            'campaign_id',
            'variant_id'
        )->withPivot([
            'product_id',
            'discount_type', 'discount_value',
            'previous_discount_value', 'previous_discount_type',
            'previous_discount_start_at', 'previous_discount_end_at',
            'applied_at',
        ])->withTimestamps();
    }

    // ===== Scopes =====

    public function scopeActive($query)
    {
        $now = now();
        return $query->where('status', 'active')
            ->where(fn ($q) => $q->whereNull('start_at')->orWhere('start_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('end_at')->orWhere('end_at', '>', $now));
    }

    public function scopeDraft($query)
    {
        return $query->where('status', 'draft');
    }

    // ===== کمکی =====

    public function isRunning(): bool
    {
        if ($this->status !== 'active') return false;
        $now = now();
        if ($this->start_at && $this->start_at > $now) return false;
        if ($this->end_at && $this->end_at <= $now) return false;
        return true;
    }

    public function isExpired(): bool
    {
        return $this->end_at && $this->end_at <= now();
    }
}