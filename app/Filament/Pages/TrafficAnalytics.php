<?php

namespace App\Filament\Pages;

use App\Services\Traffic\TrafficAnalyticsService;
use App\Support\AdminIdentity;
use Filament\Pages\Page;
use Throwable;

class TrafficAnalytics extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-globe-alt';
    protected static ?string $navigationLabel = 'Traffic Analytics';
    protected static ?string $navigationGroup = 'Analytics';
    protected static ?int $navigationSort = 2;
    protected static ?string $title = 'Traffic Analytics';
    protected static ?string $slug = 'traffic';
    protected static string $view = 'filament.pages.traffic-analytics';

    public string $range = '30d';
    public array $summary = [];
    public ?string $error = null;

    public static function canAccess(): bool
    {
        return AdminIdentity::isSuperAdmin(AdminIdentity::resolve());
    }

    public function mount(TrafficAnalyticsService $service): void
    {
        $this->refreshSummary($service);
    }

    public function refresh(TrafficAnalyticsService $service): void
    {
        $this->refreshSummary($service);
    }

    private function refreshSummary(TrafficAnalyticsService $service): void
    {
        try {
            $this->summary = $service->summary($service->resolveRange($this->range));
            $this->error = null;
        } catch (Throwable $exception) {
            report($exception);
            $this->error = 'Traffic analytics could not be loaded. Please try again.';
        }
    }
}
