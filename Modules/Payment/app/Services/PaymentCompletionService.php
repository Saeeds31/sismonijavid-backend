<?php

namespace Modules\Payment\Services;

use App\Services\SmsService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Gateway\Models\GatewayTransaction;
use Modules\Notifications\Services\NotificationService;
use Modules\Orders\Models\Order;
use Modules\Wallet\Models\Wallet;
use Modules\Wallet\Services\WalletService;

class PaymentCompletionService
{
    public function __construct(
        protected WalletService $walletService,
        protected NotificationService $notificationService,
        protected SmsService $smsService,
        protected PaymentFailureService $failureService,
    ) {}

    public function complete(
        GatewayTransaction $transaction,
        array $verify
    ): void {

        DB::transaction(function () use ($transaction, $verify) {

            $transaction = GatewayTransaction::query()
                ->lockForUpdate()
                ->findOrFail($transaction->id);

            if ($transaction->paid_at) {
                return;
            }

            if (!$verify['success']) {

                $transaction->update([
                    'status' => 'failed',
                    'message' => $verify['message'] ?? null,
                    'verify_data' => $verify['response'] ?? null,
                ]);

                if ($transaction->payable instanceof Order) {
                    $this->failureService->failOrder(
                        order: $transaction->payable,
                        gatewayTransaction: $transaction,
                        reason: $verify['message'] ?? 'Payment failed.',
                    );
                }

                return;
            }

            $transaction->update([
                'status' => 'paid',
                'ref_id' => $verify['ref_id'] ?? null,
                'verify_data' => $verify['response'],
                'paid_at' => now(),
            ]);

            $payable = $transaction->payable;

            match (true) {

                $payable instanceof Order => $this->completeOrder(
                    $payable,
                    $transaction
                ),

                $payable instanceof Wallet => $this->completeWallet(
                    $payable,
                    $transaction
                ),

                default => throw new \RuntimeException('Unsupported payable type'),
            };
        });
    }

    private function completeOrder(
        Order $order,
        ?GatewayTransaction $transaction = null
    ): void {

        if ($order->status === 'paid') {
            return;
        }
        $order->update([
            'payment_status' => 'paid',
            'status' => $order->status === 'reserved' ? 'reserved' : 'paid',
        ]);

        $user = $order->user;

        try {
            $this->notificationService->create(
                'سفارش کامل شد',
                'پرداخت سفارش با موفقیت انجام شد.',
                'notification_order',
                ['order' => $order->id]
            );
        } catch (\Throwable $e) {
            Log::channel('payment')->error(
                "Order #{$order->id} notification failed: " . $e->getMessage()
            );
        }
        try {
            if ($order->status === 'reserved') {
                $reserveDayLabel = $order->reservation_type == "three_days" ? "سه روز" : "هفت روز";
                $this->smsService->sendToKavenegar(
                    'reservedordercustomer',
                    $user->mobile,
                    $order->id,

                    ['token20' => $reserveDayLabel]
                );
            } else {

                $this->smsService->sendToKavenegar(
                    'createorderuser',
                    $user->mobile,
                    $order->id,
                    ['token20' => $user->getDisplayName($order->address->receiver_name)]
                );
            }
        } catch (\Throwable $e) {
            Log::channel('payment')->error(
                "Order #{$order->id} SMS failed: " . $e->getMessage()
            );
        }
        try {
            $this->smsService->sendToAdmins(
                'customer-order-admin',
                $order->id
            );
        } catch (\Throwable $e) {
            Log::channel('payment')->error(
                "Order #{$order->id} SMS failed to admin: " . $e->getMessage()
            );
        }
    }

    private function completeWallet(
        Wallet $wallet,
        GatewayTransaction $transaction
    ): void {

        $this->walletService->deposit(
            wallet: $wallet,
            amount: $transaction->amount,
            description: 'شارژ کیف پول',
            gatewayTransaction: $transaction,
        );

        $this->notificationService->create(
            'کیف پول شارژ شد',
            'کیف پول شما با موفقیت شارژ شد.',
            'notification_wallet',
            []
        );
    }
    public function completeWalletOrder(
        Order $order
    ): void {

        $this->completeOrder(
            $order,
            null
        );
    }
}
