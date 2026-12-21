<?php

namespace App\Filament\Pages;

use App\Services\Platform\PlatformAnalyticsService;
use App\Support\AdminIdentity;
use Filament\Pages\Page;
use Throwable;

class PlatformAnalytics extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-chart-bar-square';
    protected static ?string $navigationLabel = 'Platform Analytics';
    protected static ?string $navigationGroup = 'Analytics';
    protected static ?int $navigationSort = 1;
    protected static ?string $title = 'Platform Analytics';
    protected static string $view = 'filament.pages.platform-analytics';

    public string $range = '30d';
    public string $category = '';
    public string $platform = 'all';
    public array $summary = [];
    public ?string $error = null;

    public static function canAccess(): bool
    {
        return AdminIdentity::canViewAnalytics(AdminIdentity::resolve());
    }

    public function mount(PlatformAnalyticsService $service): void
    {
        $this->refreshSummary($service);
    }

    public function refresh(PlatformAnalyticsService $service): void
    {
        $this->refreshSummary($service);
    }

    private function refreshSummary(PlatformAnalyticsService $service): void
    {
        try {
            $range = $service->resolveRange($this->range);
            $this->summary = $service->summary(
                $range,
                $this->category !== '' ? $this->category : null,
                $this->platform
            );
            $this->error = null;
        } catch (Throwable $exception) {
            report($exception);
            $this->error = 'Analytics could not be loaded. Please try again.';
        }
    }
}
