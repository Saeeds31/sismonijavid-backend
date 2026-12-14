<?php

use Illuminate\Support\Facades\Route;
use Modules\DiscountCampaign\Http\Controllers\DiscountCampaignController;

Route::prefix('v1/admin/discount-campaigns')
    ->middleware(['auth:sanctum'])
    ->group(function () {

        // CRUD
        Route::get('/',                 [DiscountCampaignController::class, 'index']);
        Route::post('/',                [DiscountCampaignController::class, 'store']);
        Route::get('/{campaign}',       [DiscountCampaignController::class, 'show']);
        Route::put('/{campaign}',       [DiscountCampaignController::class, 'update']);
        Route::delete('/{campaign}',    [DiscountCampaignController::class, 'destroy']);

        // محصولات
        Route::post('/{campaign}/products',           [DiscountCampaignController::class, 'syncProducts']);
        Route::delete('/{campaign}/products',         [DiscountCampaignController::class, 'removeProducts']);
        Route::patch('/{campaign}/products/{product}', [DiscountCampaignController::class, 'updateProductDiscount']);
        Route::patch('/{campaign}/bulk-discount',     [DiscountCampaignController::class, 'bulkUpdateDiscount']);

        // لغو
        Route::post('/{campaign}/revert',             [DiscountCampaignController::class, 'revert']);

        // گزارش
        Route::get('/{campaign}/report',              [DiscountCampaignController::class, 'report']);

        // کمکی
        Route::post('/preview-category',              [DiscountCampaignController::class, 'previewByCategory']);
        Route::get('/search/products',                [DiscountCampaignController::class, 'searchProducts']);
        Route::post('/check-conflicts', [DiscountCampaignController::class, 'checkConflicts']);
        Route::get('/{campaign}/daily-sales',   [DiscountCampaignController::class, 'dailySales']);
        Route::post('/compare',                 [DiscountCampaignController::class, 'compare']);
        Route::get('/list/for-compare',         [DiscountCampaignController::class, 'listForCompare']);
    });
Route::prefix('v1/front/discount-campaigns')
    ->group(function () {
        Route::get('/{slug}', [DiscountCampaignController::class, 'showBySlug']);
    });
