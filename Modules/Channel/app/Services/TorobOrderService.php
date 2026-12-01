<?php

namespace Modules\Channel\Services;

use Illuminate\Support\Carbon;
use Modules\Orders\Models\Order;

class TorobOrderService
{
    /** وضعیت‌هایی که از دید ترب «لغو شده» حساب می‌شوند */
    protected array $cancelledStatuses = ['canceled', 'cancelled', 'failed', 'returned'];

    public function fetch(Carbon $after, int $limit): array
    {
        $orders = Order::query()
            ->whereNotNull('torob_clid')
            ->where('torob_clid', '!=', '')
            ->where('created_at', '>', $after)
            ->where(function ($q) {
                // فقط سفارش‌هایی که واقعاً یک بار پرداخت شده‌اند
                $q->where('payment_status', 'paid')
                    ->orWhere('wallet_payment', '>', 0)
                    ->orWhereHas('gatewayTransactions', fn($g) => $g->where('status', 'paid'));
            })
            ->with(['user', 'items.product', 'gatewayTransactions'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        return $orders->map(fn(Order $o) => $this->map($o))->values()->all();
    }

    protected function map(Order $order): array
    {
        $paidTx = $order->gatewayTransactions->firstWhere('status', 'paid');

        $isCancelled = in_array($order->status, $this->cancelledStatuses, true)
            || in_array($order->payment_status, ['failed', 'refunded'], true);

        $data = [
            'purchase_timestamp'     => $this->iso($order->created_at),
            'last_updated_timestamp' => $this->iso($order->updated_at),
            'torob_clid'             => $order->torob_clid,
            'status'                 => $isCancelled ? 'cancelled' : 'completed',
            'order_value'            => $this->money($order->subtotal - $order->discount_amount),
            'shipping_amount'        => $this->money($order->shipping_cost),
            'products'               => $this->products($order),
        ];

        if ($paidTx?->gateway) {
            $data['psp'] = $paidTx->gateway; // برای ترب‌پی باید دقیقاً "torobpay" باشد
        }

        if ($order->user?->mobile) {
            $data['phone_number'] = (string) $order->user->mobile;
        }

        return $data;
    }

    protected function products(Order $order): array
    {
        $base = rtrim(config('app.front_url', 'https://sismonijavid.ir'), '/');

        return $order->items
            ->filter(fn($item) => $item->product)
            ->map(fn($item) => [
                'product_url'   => $base . '/product/' . ($item->product->slug ?: $item->product->id),
                'product_price' => $this->money($item->price),
                'quantity'      => (int) $item->quantity,
            ])
            ->values()
            ->all();
    }

    protected function money($value): int
    {
        return (int) round((float) $value); // قیمت‌ها در دیتابیس تومان است
    }

    protected function iso($date): ?string
    {
        return $date ? $date->copy()->utc()->format('Y-m-d\TH:i:s.u\Z') : null;
    }
}