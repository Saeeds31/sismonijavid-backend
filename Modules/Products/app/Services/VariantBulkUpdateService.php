<?php

namespace Modules\Products\Services;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Products\Models\Product;
use Modules\Products\Models\ProductVariant;

class VariantBulkUpdateService
{
    public function __construct(
        protected ProductStockService $stockService,
    ) {}

    /**
     * آپدیت گروهی واریانت‌ها بر اساس ردیف‌های اعتبارسنجی‌شده
     *
     * @param array $rows خروجی VariantsImport::$rows
     * @param int   $adminId
     * @return array گزارش
     */
    public function bulkUpdate(array $rows, int $adminId): array
    {
        if (empty($rows)) {
            return ['updated' => 0, 'skipped' => 0, 'synced_products' => 0, 'price_synced_products' => 0];
        }

        $variantIds = array_column($rows, 'variant_id');

        $existingIds = ProductVariant::whereIn('id', $variantIds)->pluck('id')->all();
        $missingIds = array_values(array_diff($variantIds, $existingIds));
        if (!empty($missingIds)) {
            throw new \RuntimeException('واریانت‌های زیر یافت نشدند: ' . implode(', ', $missingIds));
        }

        $variantToProduct = ProductVariant::whereIn('id', $variantIds)
            ->pluck('product_id', 'id')
            ->all();

        $updatedCount = 0;
        $skippedCount = 0;
        $affectedProductIds = [];
        $priceAffectedProductIds = []; // محصولاتی که قیمتشون باید هماهنگ بشه

        DB::transaction(function () use (
            $rows,
            $variantToProduct,
            &$updatedCount,
            &$skippedCount,
            &$affectedProductIds,
            &$priceAffectedProductIds,
            $adminId
        ) {
            foreach ($rows as $row) {
                $variant = ProductVariant::lockForUpdate()->find($row['variant_id']);
                if (!$variant) {
                    $skippedCount++;
                    continue;
                }

                $changed = false;
                $priceChanged = false;
                $before = [
                    'stock' => $variant->stock,
                    'price' => $variant->price,
                    'in_store_price' => $variant->in_store_price,
                ];

                if ((int) $variant->stock !== $row['stock']) {
                    $variant->stock = $row['stock'];
                    $changed = true;
                }
                if ((int) $variant->price !== $row['price']) {
                    $variant->price = $row['price'];
                    $changed = true;
                    $priceChanged = true;
                }
                if ((int) ($variant->in_store_price ?? 0) !== (int) ($row['in_store_price'] ?? 0)) {
                    $variant->in_store_price = $row['in_store_price'];
                    $changed = true;
                    $priceChanged = true;
                }

                if (!$changed) {
                    $skippedCount++;
                    continue;
                }

                $variant->save();
                $updatedCount++;
                $affectedProductIds[$variant->product_id] = true;

                if ($priceChanged) {
                    $priceAffectedProductIds[$variant->product_id] = true;
                }

                Log::channel('excel_import')->info('variant updated', [
                    'admin_id' => $adminId,
                    'variant_id' => $variant->id,
                    'product_id' => $variant->product_id,
                    'before' => $before,
                    'after' => [
                        'stock' => $variant->stock,
                        'price' => $variant->price,
                        'in_store_price' => $variant->in_store_price,
                    ],
                ]);
            }
        });

        // 1) sync موجودی و وضعیت
        $syncedCount = 0;
        foreach (array_keys($affectedProductIds) as $productId) {
            try {
                $product = Product::find($productId);
                if ($product) {
                    $this->stockService->sync($product);
                    $syncedCount++;
                }
            } catch (\Throwable $e) {
                Log::channel('excel_import')->error('sync failed', [
                    'product_id' => $productId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // 2) هماهنگ‌سازی قیمت محصولات تک‌واریانتی که واریانتشان هیچ value ندارد
        $priceSyncedCount = 0;
        foreach (array_keys($priceAffectedProductIds) as $productId) {
            try {
                $product = Product::query()
                    ->withCount('variants')
                    ->with(['variants' => function ($q) {
                        $q->withCount('values');
                    }])
                    ->find($productId);

                // فقط اگه محصول دقیقاً یک واریانت داره
                if (!$product || $product->variants_count !== 1) {
                    continue;
                }

                $onlyVariant = $product->variants->first();

                // شرط کلیدی: واریانت نباید هیچ value داشته باشه
                if (!$onlyVariant || $onlyVariant->values_count > 0) {
                    continue;
                }

                $product->update([
                    'price'          => $onlyVariant->price,
                    'in_store_price' => $onlyVariant->in_store_price,
                ]);
                $priceSyncedCount++;

            } catch (\Throwable $e) {
                Log::channel('excel_import')->error('price sync failed', [
                    'product_id' => $productId,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'updated' => $updatedCount,
            'skipped' => $skippedCount,
            'synced_products' => $syncedCount,
            'price_synced_products' => $priceSyncedCount,
        ];
    }
}