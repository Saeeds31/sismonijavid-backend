<?php

namespace Modules\DiscountCampaign\Models;

use Illuminate\Database\Eloquent\Model;
use Modules\Categories\Models\Category;
use Modules\Products\Models\Product;

class CampaignProduct extends Model
{
    protected $table = 'campaign_products';

    protected $fillable = [
        'campaign_id',
        'product_id',
        'source',
        'source_category_id',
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

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function sourceCategory()
    {
        return $this->belongsTo(Category::class, 'source_category_id');
    }
}