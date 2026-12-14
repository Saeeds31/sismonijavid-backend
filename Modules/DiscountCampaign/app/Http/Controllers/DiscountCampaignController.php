<?php

namespace Modules\DiscountCampaign\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Modules\Categories\Models\Category;
use Modules\DiscountCampaign\Models\DiscountCampaign;
use Modules\DiscountCampaign\Services\DiscountCampaignService;
use Modules\Products\Models\Product;

class DiscountCampaignController extends Controller
{
    public function __construct(protected DiscountCampaignService $service) {}

    // ===== لیست =====

    public function index(Request $request)
    {
        $query = DiscountCampaign::query()
            ->withCount('campaignProducts')
            ->latest();

        if ($request->filled('title')) {
            $query->where('title', 'like', "%{$request->title}%");
        }
        if ($request->filled('status')) {
            $query->where('status', $request->status);
        }

        return response()->json([
            'data' => $query->paginate($request->get('per_page', 15)),
        ]);
    }

    // ===== جزئیات =====

    public function show(DiscountCampaign $campaign)
    {
        return response()->json([
            'data' => $campaign->load([
                'campaignProducts.product:id,title,price,main_image,stock,slug',
                'campaignProducts.sourceCategory:id,title',
            ]),
        ]);
    }

    // ===== ایجاد =====

    public function store(Request $request)
    {
        $data = $request->validate([
            'title'             => 'required|string|max:255',
            'slug'              => 'nullable|string|max:255|unique:discount_campaigns,slug',
            'description'       => 'nullable|string',
            'start_at'          => 'nullable|date',
            'end_at'            => 'nullable|date|after_or_equal:start_at',
            'status'            => ['nullable', Rule::in(['draft', 'active', 'paused', 'canceled'])],
            'apply_to_variants' => 'boolean',
        ]);

        $data['slug'] = $data['slug'] ?: Str::slug($data['title']) . '-' . Str::random(4);
        $data['status'] = $data['status'] ?? 'draft';

        $campaign = DiscountCampaign::create($data);

        return response()->json([
            'message' => 'کمپین ایجاد شد',
            'data'    => $campaign,
        ], 201);
    }

    // ===== ویرایش =====
    public function update(Request $request, DiscountCampaign $campaign)
    {
        $data = $request->validate([
            'title'             => 'sometimes|string|max:255',
            'description'       => 'nullable|string',
            'start_at'          => 'nullable|date',
            'end_at'            => 'nullable|date|after_or_equal:start_at',
            'status'            => ['sometimes', Rule::in(['draft', 'active', 'paused', 'finished', 'canceled'])],
            'apply_to_variants' => 'boolean',
        ]);

        $oldStatus = $campaign->status;
        $campaign->update($data);
        $newStatus = $campaign->status;

        // ✅ اگه وضعیت تغییر کرد، محصولات رو همگام کن
        if ($oldStatus !== $newStatus) {
            $affected = $this->service->syncToProducts($campaign);

            return response()->json([
                'message' => "به‌روزرسانی شد. {$affected} محصول همگام‌سازی شد",
                'data'    => $campaign,
                'synced'  => $affected,
            ]);
        }

        return response()->json(['message' => 'به‌روزرسانی شد', 'data' => $campaign]);
    }

    // ===== حذف =====
    /**
     * بررسی می‌کنه آیا کمپین سفارش موفقی داشته یا نه.
     *
     * @return array{
     *   has_orders: bool,
     *   orders_count: int,
     *   total_revenue: float,
     *   first_order_at: string|null,
     *   last_order_at: string|null
     * }
     */

    public function destroy(DiscountCampaign $campaign)
    {
        // 🔒 چک سفارش موفق
        $check = $this->service->checkHasSuccessfulOrders($campaign);

        if ($check['has_orders']) {
            return response()->json([
                'message' => sprintf(
                    'این کمپین قابل حذف نیست. %d سفارش موفق با مجموع %s تومان در بازه‌ی این کمپین ثبت شده است. ' .
                        'برای حذف، ابتدا وضعیت کمپین را به «لغو» تغییر دهید.',
                    $check['orders_count'],
                    number_format($check['total_revenue'])
                ),
                'code'    => 'CAMPAIGN_HAS_ORDERS',
                'details' => $check,
            ], 409); // Conflict
        }

        // ادامه‌ی حذف
        $campaign->update(['status' => 'canceled']);
        $count = $this->service->syncToProducts($campaign);
        $campaign->delete();

        return response()->json([
            'message' => "کمپین حذف شد و {$count} محصول بازگردانی شد",
        ]);
    }


    // ===== اعمال محصولات =====

    public function syncProducts(Request $request, DiscountCampaign $campaign)
    {
        $data = $request->validate([
            'items'                       => 'required|array|min:1',
            'items.*.product_id'          => 'required|integer|exists:products,id',
            'items.*.discount_type'       => 'required|in:percent,fixed',
            'items.*.discount_value'      => 'required|integer|min:1',
            'items.*.source'              => 'nullable|in:manual,by_category,by_product',
            'items.*.source_category_id'  => 'nullable|integer|exists:categories,id',
        ]);

        $result = $this->service->apply($campaign, $data['items']);
        if (!empty($result['conflicts'])) {
            return response()->json([
                'message'   => 'برخی محصولات در کمپین‌های دیگر در حال استفاده هستند',
                'result'    => $result,
                'conflicts' => $result['conflicts'],
            ], 409);
        }

        return response()->json([
            'message' => "اعمال شد: {$result['applied']}، رد شد: {$result['skipped']}",
            'result'  => $result,
        ]);
    }

    // ===== حذف محصولات از کمپین =====

    public function removeProducts(Request $request, DiscountCampaign $campaign)
    {
        $data = $request->validate([
            'product_ids'   => 'required|array|min:1',
            'product_ids.*' => 'integer|exists:products,id',
        ]);

        $count = 0;
        foreach ($data['product_ids'] as $pid) {
            if ($this->service->revertProduct($campaign, $pid)) $count++;
        }

        return response()->json([
            'message' => "{$count} محصول از کمپین خارج شد",
        ]);
    }

    // ===== آپدیت تخفیف تک محصول =====

    public function updateProductDiscount(Request $request, DiscountCampaign $campaign, int $productId)
    {
        $data = $request->validate([
            'discount_type'  => 'required|in:percent,fixed',
            'discount_value' => 'required|integer|min:1',
        ]);

        $res = $this->service->updateProductDiscount(
            $campaign,
            $productId,
            $data['discount_type'],
            $data['discount_value']
        );

        return response()->json(
            ['message' => $res['message']],
            $res['ok'] ? 200 : 422
        );
    }

    // ===== آپدیت گروهی =====

    public function bulkUpdateDiscount(Request $request, DiscountCampaign $campaign)
    {
        $data = $request->validate([
            'product_ids'    => 'required|array|min:1',
            'product_ids.*'  => 'integer|exists:products,id',
            'discount_type'  => 'required|in:percent,fixed',
            'discount_value' => 'required|integer|min:1',
        ]);

        $res = $this->service->bulkUpdateDiscount(
            $campaign,
            $data['product_ids'],
            $data['discount_type'],
            $data['discount_value']
        );

        return response()->json([
            'message' => "{$res['applied']} محصول به‌روزرسانی شد",
            'failed'  => $res['failed'],
        ]);
    }

    // ===== لغو کل کمپین =====

    public function revert(DiscountCampaign $campaign)
    {
        $campaign->update(['status' => 'canceled']);
        $count = $this->service->syncToProducts($campaign);
        return response()->json(['message' => "کمپین لغو شد و {$count} محصول بازگردانی شد"]);
    }

    // ===== پیش‌نمایش محصولات یک دسته =====

    public function previewByCategory(Request $request)
    {
        $data = $request->validate([
            'category_ids'     => 'required|array|min:1',
            'category_ids.*'   => 'integer|exists:categories,id',
            'include_children' => 'boolean',
        ]);

        $ids = $data['category_ids'];
        if ($request->boolean('include_children')) {
            $ids = $this->getAllChildCategoryIds($ids);
        }

        $max = config('discountcampaign.preview_max_products', 1000);

        $products = Product::query()
            ->where('status', 'published')
            ->whereHas('categories', fn($q) => $q->whereIn('categories.id', $ids))
            ->limit($max)
            ->get(['id', 'title', 'price', 'main_image', 'stock']);

        return response()->json(['data' => $products]);
    }

    // ===== جستجوی محصول =====

    public function searchProducts(Request $request)
    {
        $query = Product::query()->where('status', 'published');
        if ($request->filled('q')) {
            $q = $request->q;
            $query->where(function ($sub) use ($q) {
                $sub->where('title', 'like', "%{$q}%")
                    ->orWhere('sku', 'like', "%{$q}%")
                    ->orWhere('barcode', 'like', "%{$q}%");
            });
        }

        return response()->json([
            'data' => $query->limit(30)->get(['id', 'title', 'sku', 'price', 'main_image', 'stock']),
        ]);
    }

    // ===== گزارش =====

    public function report(DiscountCampaign $campaign)
    {
        return response()->json([
            'campaign' => $campaign->only(['id', 'title', 'start_at', 'end_at', 'status']),
            'report'   => $this->service->report($campaign),
        ]);
    }

    // ===== Helper =====

    protected function getAllChildCategoryIds(array $ids): array
    {
        $all = $ids;
        $children = Category::whereIn('parent_id', $ids)->pluck('id')->all();
        while (!empty($children)) {
            $all = array_merge($all, $children);
            $children = Category::whereIn('parent_id', $children)->pluck('id')->all();
        }
        return array_values(array_unique($all));
    }
    /**
     * چک همپوشانی محصولات قبل از افزودن
     *
     * body: { product_ids: [1,2,3], campaign_id?: 5 }
     */
    public function checkConflicts(Request $request)
    {
        $data = $request->validate([
            'product_ids'   => 'required|array|min:1',
            'product_ids.*' => 'integer|exists:products,id',
            'campaign_id'   => 'nullable|integer|exists:discount_campaigns,id',
        ]);

        $conflicts = $this->service->findConflicts($data['product_ids'], $data['campaign_id'] ?? null);

        $out = [];
        foreach ($conflicts as $productId => $campaign) {
            $p = Product::find($productId);
            $out[] = [
                'product_id'      => $productId,
                'product_title'   => $p?->title,
                'campaign_id'     => $campaign->id,
                'campaign_title'  => $campaign->title,
                'campaign_status' => $campaign->status,
            ];
        }

        return response()->json(['conflicts' => $out]);
    }
    // کنترلر
    public function dailySales(DiscountCampaign $campaign)
    {
        return response()->json([
            'data' => $this->service->dailySales($campaign),
        ]);
    }

    public function compare(Request $request)
    {
        $data = $request->validate([
            'campaign_ids'   => 'required|array|min:1|max:5',
            'campaign_ids.*' => 'integer|exists:discount_campaigns,id',
        ]);

        return response()->json([
            'data' => $this->service->compareCampaigns($data['campaign_ids']),
        ]);
    }

    // همه‌ی کمپین‌ها برای انتخاب (مقایسه)
    public function listForCompare()
    {
        return response()->json([
            'data' => DiscountCampaign::orderByDesc('created_at')
                ->limit(100)
                ->get(['id', 'title', 'status', 'start_at', 'end_at']),
        ]);
    }
    public function showBySlug(string $slug)
    {
        $campaign = DiscountCampaign::query()
            ->where('slug', $slug)
            ->whereIn('status', ['active', 'paused'])
            ->with([
                'campaignProducts.product:id,title,price,main_image,stock,slug',
                'campaignProducts.product.categories:id,title,slug',
                'campaignProducts.sourceCategory:id,title',
            ])
            ->first();

        if (! $campaign) {
            return response()->json([
                'message' => 'کمپین یافت نشد یا فعال نیست.',
                'code'    => 'CAMPAIGN_NOT_FOUND',
            ], 404);
        }

        // ── ساخت لیست محصولات تمیز
        $products = $campaign->campaignProducts->map(function ($cp) {
            $product = $cp->product;
            if (! $product) return null;

            $original = (int) $product->price;
            $discountValue = (int) $cp->discount_value;
            $final = $cp->discount_type === 'percent'
                ? (int) round($original - ($original * $discountValue / 100))
                : max(0, $original - $discountValue);

            return [
                'id'              => $product->id,
                'title'           => $product->title,
                'slug'            => $product->slug,
                'main_image'      => $product->main_image,
                'stock'           => $product->stock,
                'price'           => $original,
                'final_price'     => $final,
                'discount_type'   => $cp->discount_type,
                'discount_value'  => $discountValue,
                'discount_percent' => $original > 0
                    ? (int) round(($original - $final) / $original * 100)
                    : 0,
                // شناسه‌ی دسته‌های محصول (برای گروه‌بندی)
                'category_ids'    => $product->categories->pluck('id')->all(),
                'category_titles' => $product->categories->pluck('title')->all(),
            ];
        })->filter()->values();

        // ── گروه‌بندی بر اساس پرتکرارترین دسته
        $groups = $this->groupProductsByCategory($products, 5);

        return response()->json([
            'data' => [
                'id'          => $campaign->id,
                'title'       => $campaign->title,
                'slug'        => $campaign->slug,
                'description' => $campaign->description,
                'status'      => $campaign->status,
                'start_at'    => $campaign->start_at,
                'end_at'      => $campaign->end_at,
                'total_products' => $products->count(),
                'groups'      => $groups,   // ← دسته‌بندی‌شده
                'products'    => $products, // ← نسخه تخت (برای سازگاری)
            ],
        ]);
    }

    /**
     * محصولات را بر اساس پرتکرارترین دسته گروه‌بندی می‌کند.
     * هر دسته‌ای که تعداد محصولاتش >= $minPerGroup باشد، گروه مستقل می‌شود.
     * بقیه در گروه "سایر محصولات" می‌روند.
     */
    protected function groupProductsByCategory($products, int $minPerGroup = 5): array
    {
        // شمارش هر دسته بین همه محصولات
        $categoryCount = [];      // id => count
        $categoryTitle = [];      // id => title

        foreach ($products as $p) {
            foreach ($p['category_ids'] as $idx => $catId) {
                $categoryCount[$catId] = ($categoryCount[$catId] ?? 0) + 1;
                $categoryTitle[$catId] = $p['category_titles'][$idx] ?? 'بدون دسته';
            }
        }

        // دسته‌های واجد شرط (>= minPerGroup)، مرتب بر اساس تعداد نزولی
        arsort($categoryCount);
        $eligible = array_filter(
            $categoryCount,
            fn($c) => $c >= $minPerGroup
        );

        // ساخت گروه‌ها
        $groups = [];
        $assignedProductIds = [];

        foreach ($eligible as $catId => $count) {
            $groupProducts = $products->filter(function ($p) use ($catId) {
                return in_array($catId, $p['category_ids'], true);
            })->values();

            if ($groupProducts->isEmpty()) continue;

            $groups[] = [
                'key'      => 'cat_' . $catId,
                'type'     => 'category',
                'title'    => $categoryTitle[$catId],
                'count'    => $groupProducts->count(),
                'products' => $groupProducts,
            ];

            foreach ($groupProducts as $gp) {
                $assignedProductIds[$gp['id']] = true;
            }
        }

        // باقی محصولات → «سایر محصولات»
        $others = $products->filter(
            fn($p) => ! isset($assignedProductIds[$p['id']])
        )->values();

        if ($others->isNotEmpty()) {
            $groups[] = [
                'key'      => 'others',
                'type'     => 'others',
                'title'    => 'سایر محصولات',
                'count'    => $others->count(),
                'products' => $others,
            ];
        }

        return $groups;
    }
}
