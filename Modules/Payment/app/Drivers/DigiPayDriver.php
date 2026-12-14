<?php

namespace Modules\Payment\Drivers;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Modules\Gateway\Models\GatewayTransaction;
use Modules\Orders\Models\Order;
use Modules\Payment\Contracts\GatewayInterface;
use Modules\Payment\Exceptions\PaymentFailedException;
use Modules\Payment\Services\MoneyService;

class DigiPayDriver implements GatewayInterface
{
    protected string $baseUrl;
    protected string $clientId;
    protected string $clientSecret;
    protected string $username;
    protected string $password;

    public function __construct(
        protected MoneyService $money
    ) {
        $this->baseUrl = rtrim(config('payment.drivers.digipay.base_url'), '/');
        $this->clientId = config('payment.drivers.digipay.client_id');
        $this->clientSecret = config('payment.drivers.digipay.client_secret');
        $this->username = config('payment.drivers.digipay.username');
        $this->password = config('payment.drivers.digipay.password');
    }

    /**
     * دریافت توکن Bearer (OAuth Password Grant)
     */
    protected function getToken(): string
    {
        return Cache::remember('digipay_token', 3500, function () {
            $basicAuth = base64_encode($this->clientId . ':' . $this->clientSecret);

            $requestBody = [
                'grant_type' => 'password',
                'username'   => $this->username,
                'password'   => $this->password,
            ];

            Log::info('DigiPay Token Request', [
                'url'     => "{$this->baseUrl}/oauth/token",
                'headers' => [
                    'Authorization' => 'Basic ' . $basicAuth,
                    'Content-Type'  => 'application/x-www-form-urlencoded',
                ],
                'body'    => $requestBody,
            ]);

            try {
                $response = Http::withHeaders([
                    'Authorization' => 'Basic ' . $basicAuth,
                    'Content-Type'  => 'application/x-www-form-urlencoded',
                ])->asForm()->post("{$this->baseUrl}/oauth/token", $requestBody);

                Log::info('DigiPay Token Response', [
                    'http_status' => $response->status(),
                    'body'        => $response->json(),
                ]);

                if ($response->failed()) {
                    throw new \RuntimeException(
                        'DigiPay token request failed: ' . $response->body()
                    );
                }

                return $response->json()['access_token'];
            } catch (\Throwable $e) {
                Log::error('DigiPay Token Exception', [
                    'message' => $e->getMessage(),
                    'trace'   => $e->getTraceAsString(),
                ]);
                throw $e;
            }
        });
    }

    public function pay(GatewayTransaction $transaction): string
    {
        $token = $this->getToken();
        $amountInRial = $this->money->tomanToRial($transaction->amount);

        $payable = $transaction->payable;
        $order = $payable instanceof Order ? $payable : null;
        $user = $order?->user;

        $basketItems = [];
        $type = 11;

        if ($order) {
            foreach ($order->items as $item) {
                $product = $item->product;
                $basketItems[] = [
                    'productCode' => (string) $item->product_variant_id,
                    'brand'       => $product->brand ?? 'نامشخص',
                    'productType' => 1,
                    'count'       => (int) $item->quantity,
                    'categoryId'  => (string) ($product->categories->first()?->id ?? 'default'),
                ];
            }
        }

        $payload = [
            'amount'       => $amountInRial,
            'providerId'   => (string) $transaction->id,
            'callbackUrl'  => route('payment.callback', 'digipay'),
            'cellNumber'   => $user->mobile ?? '',
            'basketDetailsDto' => [
                'items'    => $basketItems,
                'basketId' => (string) $transaction->id,
            ],
        ];

        Log::info('DigiPay Ticket Request', [
            'url' => "{$this->baseUrl}/tickets/business?type={$type}",
            'payload' => $payload,
        ]);

        $response = Http::withToken($token)
            ->withHeaders([
                'Agent' => 'WEB',
                'Digipay-Version' => '2022-02-02',
            ])
            ->post("{$this->baseUrl}/tickets/business?type={$type}", $payload)
            ->throw()
            ->json();

        Log::info('DigiPay Ticket Response', ['response' => $response]);

        $transaction->update([
            'authority' => $response['ticket'],
            'request_data' => $response,
        ]);

        return $response['redirectUrl'];
    }

    /**
     * Verify + Deliver (برای Credit/BNPL)
     */
    public function verify(GatewayTransaction $transaction, array $callback): array
    {
        $token = $this->getToken();

        $trackingCode = $callback['trackingCode'] ?? null;
        $providerId   = $callback['providerId'] ?? null;
        $type         = (int) ($callback['type'] ?? 0);
        $result       = $callback['result'] ?? null;

        Log::info('DigiPay Full Callback', [
            'type' => $type,
            'trackingCode' => $trackingCode,
            'providerId' => $providerId,
            'result' => $result,
            'amount' => $callback['amount'] ?? null,
            'all' => $callback,
        ]);

        if ($result === 'FAILURE') {
            throw new PaymentFailedException(
                'دیجی‌پی: پرداخت ناموفق بود یا توسط کاربر لغو شد.',
                $callback
            );
        }

        if (!$trackingCode || !$providerId) {
            throw new PaymentFailedException('دیجی‌پی: پارامترهای ضروری در کال‌بک وجود ندارند.');
        }

        if (
            (int)$callback['amount'] !== $this->money->tomanToRial($transaction->amount)
            || (string)$providerId !== (string)$transaction->id
        ) {
            throw new PaymentFailedException('دیجی‌پی: مبلغ یا شناسه سفارش با کال‌بک مطابقت ندارد.');
        }

        // ==================== مرحله ۱: Verify ====================
        $verifyResponse = null;
        $maxAttempts = 3;

        for ($attempt = 1; $attempt <= $maxAttempts; $attempt++) {
            Log::info('DigiPay Verify Request', [
                'attempt' => $attempt,
                'url' => "{$this->baseUrl}/purchases/verify?type={$type}",
                'trackingCode' => $trackingCode,
                'providerId' => $providerId,
            ]);

            $verifyHttpResponse = Http::withToken($token)
                ->withHeaders(['Agent' => 'WEB', 'Digipay-Version' => '2022-02-02'])
                ->post("{$this->baseUrl}/purchases/verify?type={$type}", [
                    'trackingCode' => $trackingCode,
                    'providerId'   => $providerId,
                ]);

            Log::info('DigiPay Verify Response', [
                'attempt' => $attempt,
                'http_status' => $verifyHttpResponse->status(),
                'body' => $verifyHttpResponse->json(),
            ]);

            if ($verifyHttpResponse->successful()) {
                $verifyResponse = $verifyHttpResponse->json();
                break;
            }

            $errorStatus = $verifyHttpResponse->json('result.status');

            Log::warning('DigiPay Verify Attempt Failed', [
                'attempt' => $attempt,
                'status' => $errorStatus,
                'response' => $verifyHttpResponse->json(),
            ]);

            if ($errorStatus === 1000 && $attempt < $maxAttempts) {
                sleep(3);
                continue;
            }

            throw new PaymentFailedException(
                $verifyHttpResponse->json('result.message') ?? 'دیجی‌پی: تایید پرداخت ناموفق بود.',
                $verifyHttpResponse->json() ?? []
            );
        }

        if (($verifyResponse['result']['status'] ?? -1) !== 0) {
            throw new PaymentFailedException('دیجی‌پی: تایید پرداخت ناموفق بود.', $verifyResponse);
        }

        Log::info('DigiPay Verify Success', ['response' => $verifyResponse]);

        // ==================== مرحله ۲: Deliver (فقط برای BNPL و Credit) ====================
        $deliverResponse = null;

        if (in_array($type, [5, 13])) {
            // ⚠️ products باید آرایه‌ای از رشته‌ها (نام فارسی محصول) باشد
            $products = [];
            foreach ($transaction->payable->items as $item) {
                $productName = $item->product->title ?? 'محصول';

                // اضافه کردن نام variant
                $variantName = $item->variant?->values
                    ->pluck('value')
                    ->filter()
                    ->implode(' / ');

                if ($variantName) {
                    $productName .= ' - ' . $variantName;
                }

                $products[] = $productName;
            }

            Log::info('DigiPay Deliver Request', [
                'url' => "{$this->baseUrl}/purchases/deliver?type={$type}",
                'type' => $type,
                'trackingCode' => $trackingCode,
                'deliveryDate' => now()->timestamp * 1000,
                'invoiceNumber' => (string) $transaction->id,
                'products' => $products,
            ]);

            $deliverHttpResponse = Http::withToken($token)
                ->withHeaders(['Agent' => 'WEB', 'Digipay-Version' => '2022-02-02'])
                ->post("{$this->baseUrl}/purchases/deliver?type={$type}", [
                    'deliveryDate' => now()->timestamp * 1000,
                    'invoiceNumber' => (string) $transaction->id,
                    'trackingCode' => $trackingCode,
                    'products' => $products,
                ]);

            Log::info('DigiPay Deliver Response', [
                'http_status' => $deliverHttpResponse->status(),
                'body' => $deliverHttpResponse->json(),
            ]);

            if ($deliverHttpResponse->failed()) {
                throw new PaymentFailedException(
                    $deliverHttpResponse->json('result.message') ?? 'دیجی‌پی: تحویل خرید ناموفق بود.',
                    $deliverHttpResponse->json() ?? []
                );
            }

            $deliverResponse = $deliverHttpResponse->json();

            if (($deliverResponse['result']['status'] ?? -1) !== 0) {
                throw new PaymentFailedException('دیجی‌پی: تحویل خرید (Deliver) ناموفق بود.', $deliverResponse);
            }

            Log::info('DigiPay Deliver Success', ['response' => $deliverResponse]);
        }

        $transaction->update([
            'verify_data' => ['verify' => $verifyResponse, 'deliver' => $deliverResponse],
        ]);

        return [
            'success' => true,
            'ref_id'  => $trackingCode,
            'response' => $verifyResponse,
        ];
    }
}