<?php
// Modules/Channel/Http/Controllers/Torob/TorobOrderController.php

namespace Modules\Channel\Http\Controllers\Torob;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;
use Modules\Channel\Services\TorobOrderService;

class TorobOrderController extends Controller
{
    /**
     * GET /channel/torob/v1/orders
     */
    public function __invoke(Request $request, TorobOrderService $service)
    {
        $validator = Validator::make($request->query(), [
            'purchase_timestamp_gt' => ['required', 'date'],
            'limit'                 => ['required', 'integer', 'min:1', 'max:1000'],
        ]);

        if ($validator->fails()) {
            return response()->json(['success' => false, 'errors' => $validator->errors()], 422);
        }

        // پارامتر UTC است؛ برای مقایسه با دیتابیس به تایم‌زون برنامه تبدیل می‌شود
        $after = Carbon::parse($request->query('purchase_timestamp_gt'))
            ->setTimezone(config('app.timezone'));

        return response()->json([
            'success' => true,
            'data'    => $service->fetch($after, (int) $request->query('limit')),
        ]);
    }
}