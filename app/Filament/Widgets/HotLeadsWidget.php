<?php

namespace App\Filament\Widgets;

use App\Models\AdvertiserLead;
use Filament\Widgets\StatsOverviewWidget as BaseWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class HotLeadsWidget extends BaseWidget
{
    protected static bool $isDiscovered = false;

    protected static ?string $pollingInterval = '300s';

    protected function getStats(): array
    {
        $today = AdvertiserLead::query()->whereDate('created_at', today())->count();
        $hot = AdvertiserLead::query()->hot()->activePipeline()->count();
        $withEmail = AdvertiserLead::query()->whereNotNull('email')->whereDate('created_at', '>=', now()->subDays(7))->count();
        $converted = AdvertiserLead::query()->where('stage', AdvertiserLead::STAGE_CONVERTED)->count();
        $total = max(1, AdvertiserLead::query()->whereNotNull('email')->count());
        $rate = round(($converted / $total) * 100, 1);

        return [
            Stat::make('New leads today', number_format($today))
                ->description('AI assistant sessions started')
                ->descriptionIcon('heroicon-m-sparkles')
                ->color('primary'),
            Stat::make('Hot leads', number_format($hot))
                ->description('Score 70+ in active pipeline')
                ->descriptionIcon('heroicon-m-fire')
                ->color('danger'),
            Stat::make('Emails captured (7d)', number_format($withEmail))
                ->description('Consented contacts this week')
                ->descriptionIcon('heroicon-m-envelope')
                ->color('info'),
            Stat::make('Conversion rate', $rate . '%')
                ->description(number_format($converted) . ' converted of emailed leads')
                ->descriptionIcon('heroicon-m-check-badge')
                ->color('success'),
        ];
    }
}
