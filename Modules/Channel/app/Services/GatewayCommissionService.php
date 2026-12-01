<?php

namespace Modules\Channel\Services;

use Modules\Channel\Models\Channel;

class GatewayCommissionService
{


    /**
     * گرفتن کانال معتبر برای درگاه.
     * اگر درگاه در config نبود یا کانال پیدا نشد یا درصد نداشت → null (بدون کمیسیون).
     * اگر کانال پیدا شد ولی is_connected=false → خطای 422.
     *
     * @return array{channel: ?Channel, reason: ?string}
     */
    public function resolve(string $gateway): array
    {



        $channel = Channel::where('slug', $gateway)
            ->where('type', Channel::TYPE_GATEWAY)
            ->first();

        // کانال با این slug تعریف نشده → نادیده بگیر
        if (!$channel) {
            return ['channel' => null, 'reason' => null];
        }
        // کانال تعریف شده ولی قطع است → خطا
        if (!$channel->is_connected) {
            return [
                'channel' => null,
                'reason'  => "درگاه {$channel->name} در حال حاضر فعال نیست. لطفاً درگاه دیگری انتخاب کنید.",
            ];
        }
        // درصد صفر → کمیسیون نداره
        if ((float) $channel->commission_percent <= 0) {
            return ['channel' => null, 'reason' => null];
        }

        return ['channel' => $channel, 'reason' => null];
    }

    /**
     * محاسبه کمیسیون روی مبلغ.
     *
     * @return array{percent_bp: int, percent: float, amount: int}
     *   percent_bp = درصد به صورت ضریب ۱۰۰ (برای ذخیره در DB)
     */
    public function calculate(Channel $channel, int $amount): array
    {
        $percent = (float) $channel->commission_percent;
        $commission = (int) round($amount  / 100 * $percent);
        return [
            'percent'    => $percent,
            'amount'     => $commission,
        ];
    }
}
