<?php

namespace Modules\Payment\Services;

use Illuminate\Validation\ValidationException;
use Modules\Orders\Models\Order;
use Modules\Wallet\Models\Wallet;
use Modules\Wallet\Services\WalletService;

class OrderWalletSettlement
{
    public function __construct(protected WalletService $wallets) {}

    public function settle(Order $order, int $oldTotal): void
    {
        $diff = (int) $order->total - $oldTotal;
        if ($order->payment_status !== 'paid' || $diff === 0) {
            return;
        }

        $wallet = Wallet::firstOrCreate(['user_id' => $order->user_id], ['balance' => 0]);
        $description = "مابه‌التفاوت ویرایش سفارش #{$order->id}";

        if ($diff < 0) {
            $this->wallets->deposit($wallet, -$diff, $description, $order);
            return;
        }

        try {
            $this->wallets->withdraw($wallet, $diff, $description, $order);
        } catch (\RuntimeException $e) {
            // Exception کل تراکنش را Rollback می‌کند
            throw ValidationException::withMessages([
                'wallet' => 'موجودی کیف پول برای مابه‌التفاوت کافی نیست',
            ]);
        }
    }
}
