<?php

use Illuminate\Support\Facades\Route;
use Modules\DiscountCampaign\Http\Controllers\DiscountCampaignController;

Route::middleware(['auth', 'verified'])->group(function () {
    Route::resource('discountcampaigns', DiscountCampaignController::class)->names('discountcampaign');
});
