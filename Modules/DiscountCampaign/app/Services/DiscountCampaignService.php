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
     * چک می‌کنه آیا این محصول در کمپین دیگه‌ای (غیر از $excludeCampaignId) در حال استفاده‌ست.
     * کمپین‌های «فعال» و «در انتظار (draft با تاریخ آینده)» به عنوان مشغول در نظر گرفته می‌شن.
     * کمپین‌های canceled / finished / paused بلوکه نمی‌کنن.
     *
     * @return DiscountCampaign|null  کمپین متضاد یا null
     */
    public function findConflictingCampaign(int $productId, ?int $excludeCampaignId = null): ?DiscountCampaign
    {
        $query = CampaignProduct::query()
            ->where('product_id', $productId)
            ->whereHas('campaign', function ($q) {
                $q->whereIn('status', ['active', 'draft'])
                    ->where(function ($qq) {
                        // کمپین هنوز منقضی نشده
                        $qq->whereNull('end_at')->orWhere('end_at', '>', now());
                    });
            });

        if ($excludeCampaignId) {
            $query->where('campaign_id', '!=', $excludeCampaignId);
        }

        $cp = $query->with('campaign:id,title,status,start_at,end_at')->first();

        return $cp?->campaign;
    }

    /**
     * چک گروهی — برای پیش‌نمایش قبل از اعمال
     *
     * @return array<int, DiscountCampaign>  آرایه‌ی product_id => کمپین متضاد
     */
    public function findConflicts(array $productIds, ?int $excludeCampaignId = null): array
    {
        $query = CampaignProduct::query()
            ->whereIn('product_id', $productIds)
            ->whereHas('campaign', function ($q) {
                $q->whereIn('status', ['active', 'draft'])
                    ->where(function ($qq) {
                        $qq->whereNull('end_at')->orWhere('end_at', '>', now());
                    });
            });

        if ($excludeCampaignId) {
            $query->where('campaign_id', '!=', $excludeCampaignId);
        }

        $result = [];
        foreach ($query->with('campaign:id,title,status,start_at,end_at')->get() as $cp) {
            $result[$cp->product_id] = $cp->campaign;
        }
        return $result;
    }
    /**
     * ثبت محصولات در کمپین.
     * اگه کمپین active باشه، تخفیف روی محصول اعمال می‌شه.
     * در غیر این صورت، فقط در pivot ثبت می‌شه (بدون دست زدن به محصول).
     */
    public function apply(DiscountCampaign $campaign, array $items): array
    {
        $applied = 0;      // تعداد ثبت‌شده (pivot)
        $skipped = 0;
        $errors  = [];
        $conflicts = [];

        $productIds = array_column($items, 'product_id');
        $conflictMap = $this->findConflicts($productIds, $campaign->id);
        $products = Product::whereIn('id', $productIds)->get()->keyBy('id');

        $cleanItems = [];
        foreach ($items as $item) {
            $pid = $item['product_id'] ?? null;
            if (isset($conflictMap[$pid])) {
                $other = $conflictMap[$pid];
                $conflicts[] = [
                    'product_id'      => $pid,
                    'product_title'   => $products->get($pid)?->title ?? "محصول #{$pid}",
                    'campaign_id'     => $other->id,
                    'campaign_title'  => $other->title,
                    'campaign_status' => $other->status,
                ];
                $skipped++;
                continue;
            }
            $cleanItems[] = $item;
        }

        // فقط اگه کمپین active باشه، تخفیف روی محصول اعمال می‌شه
        $shouldApplyDiscount = $campaign->status === 'active';

        DB::transaction(function () use (
            $campaign,
            $cleanItems,
            $products,
            &$applied,
            &$skipped,
            &$errors,
            $shouldApplyDiscount
        ) {
            foreach ($cleanItems as $item) {
                $productId = $item['product_id'] ?? null;
                $product   = $products->get($productId);

                if (!$product) {
                    $errors[] = "محصول #{$productId} یافت نشد";
                    $skipped++;
                    continue;
                }
                if (CampaignProduct::where('campaign_id', $campaign->id)
                    ->where('product_id', $productId)->exists()
                ) {
                    $errors[] = "محصول #{$productId} قبلاً در همین کمپین بوده";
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

                // همیشه در pivot ثبت می‌شه (با مقادیر previous که برای revert لازمه)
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
                    'applied_at'                 => $shouldApplyDiscount ? now() : null,
                ]);

                // ✅ اعمال روی محصول فقط اگه کمپین active باشه
                if ($shouldApplyDiscount) {
                    $product->update([
                        'discount_value'    => $value,
                        'discount_type'     => $type,
                        'discount_start_at' => $campaign->start_at,
                        'discount_end_at'   => $campaign->end_at,
                    ]);
                    $this->applyToVariants($campaign, $product, $type, $value);
                    $this->forgetProductCache($product->id);
                }

                $applied++;
            }
        });

        return compact('applied', 'skipped', 'errors', 'conflicts');
    }
    /**
     * همگام‌سازی تخفیف محصولات با وضعیت کمپین.
     *
     * - active: تخفیف اعمال می‌شه
     * - غیر از active (draft/paused/canceled/finished): تخفیف برداشته و previous بازگردانی می‌شه
     */
    public function syncToProducts(DiscountCampaign $campaign): int
    {
        $shouldApply = $campaign->status === 'active';
        $count = 0;

        DB::transaction(function () use ($campaign, $shouldApply, &$count) {
            $rows = CampaignProduct::where('campaign_id', $campaign->id)
                ->with('product')
                ->get();

            foreach ($rows as $cp) {
                $product = $cp->product;
                if (!$product) continue;

                if ($shouldApply) {
                    // اگه قبلاً اعمال شده، دوباره اعمال نکن
                    if ($cp->applied_at) continue;

                    $product->update([
                        'discount_value'    => $cp->discount_value,
                        'discount_type'     => $cp->discount_type,
                        'discount_start_at' => $campaign->start_at,
                        'discount_end_at'   => $campaign->end_at,
                    ]);

                    if ($campaign->apply_to_variants) {
                        $this->applyToVariants($campaign, $product, $cp->discount_type, $cp->discount_value);
                    }

                    $cp->update(['applied_at' => now()]);
                    $this->forgetProductCache($product->id);
                    $count++;
                } else {
                    // اگه اعمال نشده، کاری نکن
                    if (!$cp->applied_at) continue;

                    // بازگردانی
                    $product->update([
                        'discount_value'    => $cp->previous_discount_value,
                        'discount_type'     => $cp->previous_discount_type,
                        'discount_start_at' => $cp->previous_discount_start_at,
                        'discount_end_at'   => $cp->previous_discount_end_at,
                    ]);

                    $this->revertVariants($campaign, $product);
                    $cp->update(['applied_at' => null]);
                    $this->forgetProductCache($product->id);
                    $count++;
                }
            }
        });

        return $count;
    }
    protected function applyToVariants(
        DiscountCampaign $campaign,
        Product $product,
        string $type,
        int $value
    ): void {
        foreach ($product->variants as $variant) {
            // اگه قبلاً ثبت شده، صرف‌نظر کن
            $exists = CampaignVariant::where('campaign_id', $campaign->id)
                ->where('variant_id', $variant->id)->exists();
            if ($exists) continue;

            CampaignVariant::create([
                'campaign_id'                => $campaign->id,
                'variant_id'                 => $variant->id,
                'product_id'                 => $product->id,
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
            Cache::forget("variant_final_price_{$variant->id}");
        }
    }

    protected function revertVariants(DiscountCampaign $campaign, Product $product): void
    {
        $cvs = CampaignVariant::where('campaign_id', $campaign->id)
            ->where('product_id', $product->id)->get();

        foreach ($cvs as $cv) {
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
    }
    /**
     * خروج یک محصول از کمپین (بازگردانی)
     */
    public function revertProduct(DiscountCampaign $campaign, int $productId): bool
    {
        $cp = CampaignProduct::where('campaign_id', $campaign->id)
            ->where('product_id', $productId)->first();
        if (!$cp) return false;

        // اگه اعمال نشده بود، فقط pivot رو پاک کن
        if (!$cp->applied_at) {
            $cp->delete();
            return true;
        }

        $product = Product::find($productId);
        if ($product) {
            $product->update([
                'discount_value'    => $cp->previous_discount_value,
                'discount_type'     => $cp->previous_discount_type,
                'discount_start_at' => $cp->previous_discount_start_at,
                'discount_end_at'   => $cp->previous_discount_end_at,
            ]);
            $this->revertVariants($campaign, $product);
            $this->forgetProductCache($product->id);
        }

        $cp->delete();
        return true;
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
        $applied = 0;
        $failed = [];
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
            ->where(fn($q) => $q->whereIn('orders.status', ['paid', 'completed', 'shipped', 'delivered'])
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

        $bySource = $items->groupBy('source')->map(fn($g, $src) => [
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
    /**
     * سری فروش روزانه برای نمودار خطی
     */
    public function dailySales(DiscountCampaign $campaign): array
    {
        $productIds = $campaign->campaignProducts()->pluck('product_id')->all();
        if (empty($productIds)) return [];

        $start = $campaign->start_at ?? $campaign->created_at;
        $end   = $campaign->end_at   ?? now();

        $rows = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('order_items.product_id', $productIds)
            ->where(fn($q) => $q->whereIn('orders.status', ['paid', 'completed', 'shipped', 'delivered'])
                ->orWhere('orders.payment_status', 'paid'))
            ->whereBetween('orders.created_at', [$start, $end])
            ->selectRaw("
            DATE(orders.created_at) as date,
            SUM(order_items.quantity) as qty,
            SUM(order_items.price * order_items.quantity) as revenue
        ")
            ->groupBy('date')
            ->orderBy('date')
            ->get()
            ->keyBy('date');

        // پر کردن روزهای خالی
        $out = [];
        $cursor = \Carbon\Carbon::parse($start)->startOfDay();
        $last   = \Carbon\Carbon::parse($end)->startOfDay();
        while ($cursor->lte($last)) {
            $key = $cursor->toDateString();
            $row = $rows->get($key);
            $out[] = [
                'date'    => $key,
                'qty'     => (int)   ($row->qty     ?? 0),
                'revenue' => (float) ($row->revenue ?? 0),
            ];
            $cursor->addDay();
        }
        return $out;
    }

    /**
     * مقایسه چند کمپین
     *
     * @param array<int> $campaignIds
     * @return array   ['campaigns' => [...], 'series' => [date => [id => revenue]]]
     */
    public function compareCampaigns(array $campaignIds): array
    {
        $campaigns = DiscountCampaign::whereIn('id', $campaignIds)->get(['id', 'title', 'start_at', 'end_at']);

        $series = []; // date => [id => revenue]
        $totals = []; // id => total_revenue

        foreach ($campaigns as $c) {
            $daily = $this->dailySales($c);
            $totals[$c->id] = 0;
            foreach ($daily as $row) {
                $series[$row['date']] = $series[$row['date']] ?? [];
                $series[$row['date']][$c->id] = $row['revenue'];
                $totals[$c->id] += $row['revenue'];
            }
        }

        // مرتب‌سازی تاریخ‌ها
        ksort($series);

        return [
            'campaigns' => $campaigns->map(fn($c) => [
                'id'            => $c->id,
                'title'         => $c->title,
                'start_at'      => $c->start_at,
                'end_at'        => $c->end_at,
                'total_revenue' => $totals[$c->id] ?? 0,
            ])->values(),
            'dates'  => array_keys($series),
            'series' => $series,
        ];
    }
    public function checkHasSuccessfulOrders(DiscountCampaign $campaign): array
    {
        $productIds = $campaign->campaignProducts()->pluck('product_id')->all();

        if (empty($productIds)) {
            return [
                'has_orders'     => false,
                'orders_count'   => 0,
                'total_revenue'  => 0,
                'first_order_at' => null,
                'last_order_at'  => null,
            ];
        }

        $start = $campaign->start_at ?? $campaign->created_at;
        $end   = $campaign->end_at   ?? now();

        $row = DB::table('order_items')
            ->join('orders', 'orders.id', '=', 'order_items.order_id')
            ->whereIn('order_items.product_id', $productIds)
            ->where(fn($q) => $q->whereIn('orders.status', ['paid', 'completed', 'shipped', 'delivered'])
                ->orWhere('orders.payment_status', 'paid'))
            ->whereBetween('orders.created_at', [$start, $end])
            ->selectRaw('
            COUNT(DISTINCT orders.id) AS orders_count,
            SUM(order_items.price * order_items.quantity) AS total_revenue,
            MIN(orders.created_at) AS first_order_at,
            MAX(orders.created_at) AS last_order_at
        ')
            ->first();

        return [
            'has_orders'     => ($row->orders_count ?? 0) > 0,
            'orders_count'   => (int) ($row->orders_count ?? 0),
            'total_revenue'  => (float) ($row->total_revenue ?? 0),
            'first_order_at' => $row->first_order_at,
            'last_order_at'  => $row->last_order_at,
        ];
    }
}
