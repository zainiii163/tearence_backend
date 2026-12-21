<?php

namespace App\Filament\Pages;

use App\Http\Controllers\Admin\CustomerTroubleshootingController;
use App\Services\Platform\AdminAccessService;
use App\Support\AdminIdentity;
use Illuminate\Http\Request;
use Filament\Pages\Page;

class CustomerTroubleshooting extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-wrench-screwdriver';
    protected static ?string $navigationLabel = 'Customer Troubleshooting';
    protected static ?string $navigationGroup = 'Analytics';
    protected static ?int $navigationSort = 3;
    protected static ?string $title = 'Customer Troubleshooting';
    protected static ?string $slug = 'troubleshooting';
    protected static string $view = 'filament.pages.customer-troubleshooting';

    public string $query = '';
    public array $results = [];
    public ?array $selected = null;
    public array $timeline = [];
    public array $pagination = [];
    public int $timelinePage = 1;
    public ?string $error = null;

    public static function canAccess(): bool
    {
        return AdminIdentity::canViewSensitiveLogs(AdminIdentity::resolve());
    }

    public function search(CustomerTroubleshootingController $controller, AdminAccessService $access): void
    {
        $this->error = null;
        $response = $controller->search(
            Request::create('/api/v1/admin/platform/customers/search', 'GET', [
                'q' => $this->query,
                'per_page' => 20,
            ]),
            $access
        );

        if ($response->getStatusCode() !== 200) {
            $this->results = [];
            $this->error = $response->getData(true)['message'] ?? 'Customer search was denied.';
            return;
        }

        $this->results = $response->getData(true)['data']['items'] ?? [];
        $this->selected = null;
        $this->timeline = [];
        $this->timelinePage = 1;
    }

    public function showCustomer(int $customerId, CustomerTroubleshootingController $controller, AdminAccessService $access): void
    {
        $this->timelinePage = 1;
        $this->loadTimeline($customerId, $controller, $access);
    }

    public function changeTimelinePage(int $page, CustomerTroubleshootingController $controller, AdminAccessService $access): void
    {
        if (! $this->selected || $page < 1 || $page > (int) ceil(($this->pagination['total'] ?? 0) / 10)) {
            return;
        }
        $this->timelinePage = $page;
        $this->loadTimeline((int) $this->selected['customer']['customer_id'], $controller, $access);
    }

    private function loadTimeline(int $customerId, CustomerTroubleshootingController $controller, AdminAccessService $access): void
    {
        $response = $controller->timeline(Request::create('/api/v1/admin/platform/customers/'.$customerId.'/timeline', 'GET', ['per_page' => 10, 'page' => $this->timelinePage]), $customerId, $access);
        if ($response->getStatusCode() !== 200) {
            $this->error = $response->getData(true)['message'] ?? 'Customer timeline could not be loaded.';
            return;
        }
        $data = $response->getData(true)['data'];
        $this->selected = $data;
        $this->timeline = $data['items'] ?? [];
        $this->pagination = $data['pagination'] ?? [];
        $this->error = null;
    }
}
