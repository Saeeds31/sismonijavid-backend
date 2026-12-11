<?php

namespace Modules\DiscountCampaign\Console;

use Illuminate\Console\Command;
use Modules\DiscountCampaign\Models\DiscountCampaign;
use Modules\DiscountCampaign\Services\DiscountCampaignService;

class ProcessCampaignsCommand extends Command
{
    protected $signature = 'discount-campaigns:process {--dry-run}';
    protected $description = 'فعال‌سازی و پایان‌دهی خودکار کمپین‌ها';

    public function handle(DiscountCampaignService $service): int
    {
        $now = now();
        $dry = $this->option('dry-run');

        // 1) کمپین‌های draft که زمان شروعشون رسیده → active
        $toActivate = DiscountCampaign::where('status', 'draft')
            ->where(fn ($q) => $q->whereNull('start_at')->orWhere('start_at', '<=', $now))
            ->where(fn ($q) => $q->whereNull('end_at')->orWhere('end_at', '>', $now))
            ->get();

        $this->info("→ " . $toActivate->count() . " کمپین برای فعال‌سازی");
        if (!$dry) {
            foreach ($toActivate as $c) {
                $c->update(['status' => 'active']);
                $this->line("  ✅ فعال شد: #{$c->id} {$c->title}");
            }
        }

        // 2) کمپین‌های active که به پایان رسیدن → finished + revert
        $toFinish = DiscountCampaign::where('status', 'active')
            ->whereNotNull('end_at')
            ->where('end_at', '<=', $now)
            ->get();

        $this->info("→ " . $toFinish->count() . " کمپین برای پایان‌دهی");
        if (!$dry) {
            foreach ($toFinish as $c) {
                $count = $service->revertAll($c); // revert + status=canceled داخلی
                $c->update(['status' => 'finished']);
                $this->line("  ✅ پایان یافت: #{$c->id} {$c->title} ({$count} محصول بازگردانی)");
            }
        }

        // 3) کمپین‌های canceled/paused که هنوز بازگردانی نشدن → احتیاطی
        //    (در حالت عادی نیازی نیست چون revertAll در destroy صدا زده می‌شه)

        $this->info('✅ انجام شد');
        return self::SUCCESS;
    }
}