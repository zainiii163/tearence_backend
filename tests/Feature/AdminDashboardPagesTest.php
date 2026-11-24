<?php

namespace Tests\Feature;

use App\Models\User;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

/** Every admin dashboard page renders its widgets, and every widget on those pages renders without errors. */
class AdminDashboardPagesTest extends TestCase
{
    use DatabaseTransactions;

    private function admin(): User
    {
        $panel = Filament::getPanel('admin');
        $user = User::all()->first(fn ($u) => $u->canAccessPanel($panel));
        if (! $user) {
            $this->markTestSkipped('No user that can open the admin panel on this database.');
        }

        return $user;
    }

    public static function pages(): array
    {
        $out = [];
        foreach (glob(__DIR__.'/../../app/Filament/Clusters/*/Pages/*.php') as $file) {
            if (str_contains(file_get_contents($file), 'dashboard-topic')) {
                $out[basename($file, '.php')] = [$file];
            }
        }

        return $out;
    }

    /** @dataProvider pages */
    public function test_page_opens_and_all_its_widgets_render(string $file): void
    {
        $this->actingAs($this->admin(), 'admin-web');
        Filament::setCurrentPanel(Filament::getPanel('admin'));

        $class = 'App\\Filament\\Clusters\\'.basename(dirname(dirname($file))).'\\Pages\\'.basename($file, '.php');
        // The widgets are drawn by Filament's page layout; a bare view leaves the page empty
        $this->get($class::getUrl())->assertOk()->assertSee('app.filament.widgets.', false);

        $widgets = (new \ReflectionMethod($class, 'getHeaderWidgets'));
        $widgets->setAccessible(true);
        foreach ($widgets->invoke(app($class)) as $widget) {
            Livewire::test($widget)->assertSuccessful();
        }
    }
}
