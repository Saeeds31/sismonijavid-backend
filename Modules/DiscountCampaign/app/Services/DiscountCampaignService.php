<?php

namespace Modules\DiscountCampaign\Services;

use App\Support\CacheService;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Modules\DiscountCampaign\Models\CampaignProduct;
use Modules\DiscountCampaign\Models\CampaignVariant;
use Modules\DiscountCampaign\Models\DiscountCampaign;
use Modules\Products\Models\Product;
use Modules\Products\Models\ProductVariant;

class DiscountCampaignService
{
    /**
     * اعمال کمپین روی محصولات با تخفیف اختصاصی هر محصول.
     *
     * items: [
     *   ['product_id'=>1, 'discount_type'=>'percent', 'discount_value'=>12,
     *    'source'=>'manual', 'source_category_id'=>null],
     *   ...
     * ]
     *
     * @return array{applied:int, skipped:int, errors:array}
     */
    public function apply(DiscountCampaign $campaign, array $items): array
    {
        $applied = 0;
        $skipped = 0;
        $errors  = [];

        DB::transaction(function () use ($campaign, $items, &$applied, &$skipped, &$errors) {
            $productIds = array_column($items, 'product_id');
            $products   = Product::whereIn('id', $productIds)->get()->keyBy('id');

            foreach ($items as $item) {
                $productId = $item['product_id'] ?? null;
                $product   = $products->get($productId);

                if (!$product) {
                    $errors[] = "محصول #{$productId} یافت نشد";
                    $skipped++;
                    continue;
                }

                if (CampaignProduct::where('campaign_id', $campaign->id)
                        ->where('product_id', $productId)->exists()) {
                    $errors[] = "محصول #{$productId} قبلاً در کمپین بوده";
                    $skipped++;
                    continue;
                }

                $type  = $item['discount_type'] ?? 'percent';
                $value = (int) ($item['discount_value'] ?? 0);

                $validation = $this->validateDiscount($type, $value, $product->price);
                if ($validation !== true) {
                    $errors[] = "محصول #{$productId}: {$validation}";
                    $skipped++;
                    continue;
                }

                CampaignProduct::create([
                    'campaign_id'                => $campaign->id,
                    'product_id'                 => $product->id,
                    'source'                     => $item['source'] ?? 'manual',
                    'source_category_id'         => $item['source_category_id'] ?? null,
                    'discount_type'              => $type,
                    'discount_value'             => $value,
                    'previous_discount_value'    => $product->discount_value,
                    'previous_discount_type'     => $product->discount_type,
                    'previous_discount_start_at' => $product->discount_start_at,
                    'previous_discount_end_at'   => $product->discount_end_at,
                    'applied_at'                 => now(),
                ]);

                $product->update([
                    'discount_value'    => $value,
                    'discount_type'     => $type,
                    'discount_start_at' => $campaign->start_at,
                    'discount_end_at'   => $campaign->end_at,
                ]);

                if ($campaign->apply_to_variants) {
                    foreach ($product->variants as $variant) {
                        $this->applyVariant($campaign, $variant, $type, $value);
                        Cache::forget("variant_final_price_{$variant->id}");
                    }
                }

                $this->forgetProductCache($product->id);
                $applied++;
            }
        });

        return compact('applied', 'skipped', 'errors');
    }

    /**
     * خروج یک محصول از کمپین (بازگردانی)
     */
    public function revertProduct(DiscountCampaign $campaign, int $productId): bool
    {
        return DB::transaction(function () use ($campaign, $productId) {
            $cp = CampaignProduct::where('campaign_id', $campaign->id)
                ->where('product_id', $productId)->first();
            if (!$cp) return false;

            $product = Product::find($productId);
            if ($product) {
                $product->update([
                    'discount_value'    => $cp->previous_discount_value,
                    'discount_type'     => $cp->previous_discount_type,
                    'discount_start_at' => $cp->previous_discount_start_at,
                    'discount_end_at'   => $cp->previous_discount_end_at,
                ]);
                $this->forgetProductCache($product->id);
            }

            foreach (CampaignVariant::where('campaign_id', $campaign->id)
                         ->where('product_id', $productId)->get() as $cv) {
                $variant = $cv->variant;
                if ($variant) {
                    $variant->update([
                        'discount_value'    => $cv->previous_discount_value,
                        'discount_type'     => $cv->previous_discount_type,
                        'discount_start_at' => $cv->previous_discount_start_at,
                        'discount_end_at'   => $cv->previous_discount_end_at,
                    ]);
                    Cache::forget("variant_final_price_{$variant->id}");
                }
                $cv->delete();
            }

            $cp->delete();
            return true;
        });
    }

    /**
     * لغو کل کمپین
     */
    public function revertAll(DiscountCampaign $campaign): int
    {
        $count = 0;
        foreach ($campaign->campaignProducts()->pluck('product_id') as $pid) {
            if ($this->revertProduct($campaign, $pid)) $count++;
        }
        $campaign->update(['status' => 'canceled']);
        return $count;
    }

    /**
     * آپدیت تخفیف یک محصول داخل کمپین
     */
    public function updateProductDiscount(
        DiscountCampaign $campaign,
        int $productId,
        string $type,
        int $value
    ): array {
        $cp = CampaignProduct::where('campaign_id', $campaign->id)
            ->where('product_id', $productId)->first();
        if (!$cp) return ['ok' => false, 'message' => 'محصول در کمپین نیست'];

        $product = Product::find($productId);
        if (!$product) return ['ok' => false, 'message' => 'محصول یافت نشد'];

        $validation = $this->validateDiscount($type, $value, $product->price);
        if ($validation !== true) {
            return ['ok' => false, 'message' => $validation];
        }

        DB::transaction(function () use ($campaign, $cp, $product, $type, $value) {
            $cp->update(['discount_type' => $type, 'discount_value' => $value]);
            $product->update(['discount_value' => $value, 'discount_type' => $type]);

            foreach ($campaign->campaignVariants()->where('product_id', $product->id)->get() as $cv) {
                $cv->update(['discount_type' => $type, 'discount_value' => $value]);
                if ($cv->variant) {
                    $cv->variant->update(['discount_value' => $value, 'discount_type' => $type]);
                    Cache::forget("variant_final_price_{$cv->variant->id}");
                }
            }

            $this->forgetProductCache($product->id);
        });

        return ['ok' => true, 'message' => 'به‌روزرسانی شد'];
    }

    /**
     * آپدیت گروهی
     */
    public function bulkUpdateDiscount(DiscountCampaign $campaign, array $productIds, string $type, int $value): array
    {
        $applied = 0; $failed = [];
        foreach ($productIds as $pid) {
            $res = $this->updateProductDiscount($campaign, $pid, $type, $value);
            if ($res['ok']) $applied++;
            else $failed[] = "محصول #{$pid}: {$res['message']}";
        }
        return ['applied' => $applied, 'failed' => $failed];
    }

    /**
     * گزارش فروش کمپین
     */
    public function report(DiscountCampaign $campaign): array
    {
        $rows = $campaign->campaignProducts()
            ->with(['product:id,title,main_image,price', 'sourceCategory:id,title'])
            ->get();

        if ($rows->isEmpty()) {
            return $this->emptyReport();
        }

        $productIds = $rows->pluck('product_id')->all();
        $start = $campaign->start_at ?? $campaign->created_at;
        $end   = $campaign->end_at   ?? now();

        $sales = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('order_items.product_id', $productIds)
            ->where(fn ($q) => $q->whereIn('orders.status', ['paid', 'completed', 'shipped', 'delivered'])
                                 ->orWhere('orders.payment_status', 'paid'))
            ->whereBetween('orders.created_at', [$start, $end])
            ->selectRaw('
                order_items.product_id,
                SUM(order_items.quantity) AS total_qty,
                SUM(order_items.price * order_items.quantity) AS total_revenue,
                AVG(order_items.price) AS avg_price
            ')
            ->groupBy('order_items.product_id')
            ->get()
            ->keyBy('product_id');

        $items = $rows->map(function (CampaignProduct $cp) use ($sales) {
            $s = $sales->get($cp->product_id);
            return [
                'product_id'      => $cp->product_id,
                'title'           => $cp->product?->title,
                'main_image'      => $cp->product?->main_image,
                'price'           => $cp->product?->price,
                'source'          => $cp->source,
                'source_category' => $cp->sourceCategory?->title,
                'discount_type'   => $cp->discount_type,
                'discount_value'  => $cp->discount_value,
                'total_qty'       => (int) ($s->total_qty ?? 0),
                'total_revenue'   => (float) ($s->total_revenue ?? 0),
                'avg_price'       => (float) ($s->avg_price ?? 0),
            ];
        })->sortByDesc('total_revenue')->values();

        $bySource = $items->groupBy('source')->map(fn ($g, $src) => [
            'source'  => $src,
            'count'   => $g->count(),
            'qty'     => $g->sum('total_qty'),
            'revenue' => $g->sum('total_revenue'),
        ])->values();

        return [
            'total_products' => $items->count(),
            'sold_products'  => $items->where('total_qty', '>', 0)->count(),
            'total_qty'      => $items->sum('total_qty'),
            'total_revenue'  => $items->sum('total_revenue'),
            'items'          => $items,
            'by_source'      => $bySource,
            'start'          => $start,
            'end'            => $end,
        ];
    }

    // ===== Helpers =====

    protected function validateDiscount(string $type, int $value, int $price): string|bool
    {
        if ($value <= 0) return 'مقدار تخفیف نامعتبر';
        if ($type === 'percent' && $value > 100) return 'درصد تخفیف بیشتر از ۱۰۰';
        if ($type === 'fixed' && $value >= $price) return 'مبلغ تخفیف بیشتر از قیمت';
        if (!in_array($type, ['percent', 'fixed'])) return 'نوع تخفیف نامعتبر';
        return true;
    }

    protected function applyVariant(
        DiscountCampaign $campaign,
        ProductVariant $variant,
        string $type,
        int $value
    ): void {
        CampaignVariant::create([
            'campaign_id'                => $campaign->id,
            'variant_id'                 => $variant->id,
            'product_id'                 => $variant->product_id,
            'discount_type'              => $type,
            'discount_value'             => $value,
            'previous_discount_value'    => $variant->discount_value,
            'previous_discount_type'     => $variant->discount_type,
            'previous_discount_start_at' => $variant->discount_start_at,
            'previous_discount_end_at'   => $variant->discount_end_at,
            'applied_at'                 => now(),
        ]);

        $variant->update([
            'discount_value'    => $value,
            'discount_type'     => $type,
            'discount_start_at' => $campaign->start_at,
            'discount_end_at'   => $campaign->end_at,
        ]);
    }

    protected function forgetProductCache(int $productId): void
    {
        Cache::forget("product_final_price_{$productId}");
        CacheService::forgetProducts();
        CacheService::forget("product_detail_{$productId}");
    }

    protected function emptyReport(): array
    {
        return [
            'total_products' => 0,
            'sold_products'  => 0,
            'total_qty'      => 0,
            'total_revenue'  => 0,
            'items'          => [],
            'by_source'      => [],
            'start'          => null,
            'end'            => null,
        ];
    }
}