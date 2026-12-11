<?php

namespace Modules\DiscountCampaign\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Products\Models\Product;
use Modules\Products\Models\ProductVariant;

class CampaignVariant extends Model
{
    protected $table = 'campaign_variants';

    protected $fillable = [
        'campaign_id',
        'variant_id',
        'product_id',
        'discount_type',
        'discount_value',
        'previous_discount_value',
        'previous_discount_type',
        'previous_discount_start_at',
        'previous_discount_end_at',
        'applied_at',
    ];

    protected $casts = [
        'discount_value' => 'integer',
        'previous_discount_value' => 'integer',
        'previous_discount_start_at' => 'datetime',
        'previous_discount_end_at'   => 'datetime',
        'applied_at' => 'datetime',
    ];

    public function campaign()
    {
        return $this->belongsTo(DiscountCampaign::class, 'campaign_id');
    }

    public function variant()
    {
        return $this->belongsTo(ProductVariant::class);
    }

    public function product()
    {
        return $this->belongsTo( Product::class);
    }
}