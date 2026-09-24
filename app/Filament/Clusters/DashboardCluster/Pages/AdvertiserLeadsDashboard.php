<?php

namespace App\Filament\Clusters\DashboardCluster\Pages;

use App\Filament\Clusters\DashboardCluster;
use App\Filament\Widgets\HotLeadsWidget;
use App\Filament\Widgets\LeadPipelineChartWidget;
use App\Filament\Widgets\PackageInterestWidget;
use Filament\Pages\Page;

class AdvertiserLeadsDashboard extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-sparkles';

    protected static ?string $navigationLabel = 'Advertiser Leads';

    protected static ?string $title = 'Advertiser Leads Dashboard';

    protected static ?string $cluster = DashboardCluster::class;

    protected static ?int $navigationSort = 4;

    protected static string $view = 'filament.clusters.dashboard-cluster.pages.dashboard-topic';

    public function getSubheading(): ?string
    {
        return 'AI-qualified advertiser prospects, package interest, and next actions for the sales team.';
    }

    protected function getHeaderWidgets(): array
    {
        return [
            HotLeadsWidget::class,
            LeadPipelineChartWidget::class,
            PackageInterestWidget::class,
        ];
    }

    public function getHeaderWidgetsColumns(): int | array
    {
        return 1;
    }
}
