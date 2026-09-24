<?php

namespace App\Filament\Widgets;

use App\Models\AdvertiserLead;
use Filament\Widgets\ChartWidget;

class LeadPipelineChartWidget extends ChartWidget
{
    protected static bool $isDiscovered = false;

    protected static ?string $heading = 'Lead pipeline by stage';

    protected static ?string $maxHeight = '280px';

    protected function getData(): array
    {
        $stages = [
            'new' => 'New',
            'qualifying' => 'Qualifying',
            'qualified' => 'Qualified',
            'nurturing' => 'Nurturing',
            'converted' => 'Converted',
            'lost' => 'Lost',
        ];

        $counts = [];
        foreach (array_keys($stages) as $stage) {
            $counts[] = AdvertiserLead::query()->where('stage', $stage)->count();
        }

        return [
            'datasets' => [
                [
                    'label' => 'Leads',
                    'data' => $counts,
                    'backgroundColor' => [
                        '#94a3b8',
                        '#38bdf8',
                        '#6366f1',
                        '#f59e0b',
                        '#10b981',
                        '#ef4444',
                    ],
                ],
            ],
            'labels' => array_values($stages),
        ];
    }

    protected function getType(): string
    {
        return 'bar';
    }
}
