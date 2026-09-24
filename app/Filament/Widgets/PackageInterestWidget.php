<?php

namespace App\Filament\Widgets;

use App\Models\AdvertiserLead;
use App\Models\AdvertiserLeadConversation;
use Filament\Widgets\ChartWidget;

class PackageInterestWidget extends ChartWidget
{
    protected static bool $isDiscovered = false;

    protected static ?string $heading = 'Top packages by interest';

    protected static ?string $maxHeight = '280px';

    protected function getData(): array
    {
        $tallies = [];

        AdvertiserLead::query()
            ->whereNotNull('recommended_packages')
            ->orderByDesc('id')
            ->limit(200)
            ->get(['recommended_packages'])
            ->each(function (AdvertiserLead $lead) use (&$tallies) {
                foreach ($lead->recommended_packages ?? [] as $pkg) {
                    $name = $pkg['name'] ?? $pkg['slug'] ?? 'Unknown';
                    $tallies[$name] = ($tallies[$name] ?? 0) + 1;
                }
            });

        AdvertiserLeadConversation::query()
            ->whereNotNull('packages_clicked')
            ->orderByDesc('id')
            ->limit(200)
            ->get(['packages_clicked'])
            ->each(function (AdvertiserLeadConversation $c) use (&$tallies) {
                foreach ($c->packages_clicked ?? [] as $slug) {
                    $tallies[$slug] = ($tallies[$slug] ?? 0) + 2; // clicks weigh more
                }
            });

        arsort($tallies);
        $top = array_slice($tallies, 0, 8, true);

        if (empty($top)) {
            $top = ['No data yet' => 0];
        }

        return [
            'datasets' => [
                [
                    'label' => 'Interest score',
                    'data' => array_values($top),
                    'backgroundColor' => '#0f766e',
                ],
            ],
            'labels' => array_keys($top),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
