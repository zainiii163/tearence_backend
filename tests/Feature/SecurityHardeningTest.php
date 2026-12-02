<?php

namespace Tests\Feature;

use App\Helpers\FileUploadHelper;
use App\Http\Controllers\Api\StoreOrderController;
use App\Models\Customer;
use App\Models\StoreProduct;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use DatabaseTransactions;

    public function test_api_has_browser_security_headers_and_rejects_untrusted_cors(): void
    {
        $this->getJson('/api/v1/health')->assertOk()
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('X-Frame-Options', 'SAMEORIGIN');
        $this->withHeaders(['Origin' => 'https://untrusted.example'])->options('/api/v1/health')
            ->assertForbidden()->assertHeaderMissing('Access-Control-Allow-Origin');
    }

    public function test_production_server_errors_do_not_expose_internal_details(): void
    {
        $this->app['env'] = 'production';
        $response = (new \App\Http\Middleware\SecurityHeaders)->handle(Request::create('/api/v1/example'), fn () => response()->json(['message' => 'SQLSTATE password=private'], 500));
        $this->assertSame(500, $response->getStatusCode());
        $this->assertStringNotContainsString('SQLSTATE', $response->getContent());
        $this->assertStringNotContainsString('private', $response->getContent());
    }

    public function test_upload_rejects_php_disguised_as_an_image(): void
    {
        Storage::fake('public');
        $this->expectException(ValidationException::class);
        (new FileUploadHelper)->uploadFile(UploadedFile::fake()->createWithContent('photo.jpg', '<?php echo "unsafe";'), 'test');
    }

    public function test_base64_rejects_script_even_when_mime_claims_png(): void
    {
        $this->expectException(ValidationException::class);
        (new FileUploadHelper)->uploadFile('data:image/png;base64,'.base64_encode('<?php echo "unsafe";'), 'test');
    }

    public function test_svg_active_content_is_rejected(): void
    {
        $this->expectException(ValidationException::class);
        (new FileUploadHelper)->uploadFile('data:image/svg+xml;base64,'.base64_encode('<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'), 'test');
    }

    public function test_valid_image_uses_detected_extension(): void
    {
        Storage::fake('public');
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+a3ioAAAAASUVORK5CYII=');
        $path = (new FileUploadHelper)->uploadFile('data:image/php;base64,'.base64_encode($png), 'security-test');
        $this->assertStringEndsWith('.png', $path);
        Storage::disk('public')->assertExists($path);
    }

    public function test_fake_demo_and_inactive_store_products_cannot_create_orders(): void
    {
        $customer = Customer::forceCreate(['customer_uid' => Str::random(10), 'first_name' => 'Security', 'last_name' => 'QA', 'email' => Str::uuid().'@example.test', 'password_hash' => bcrypt('secret')]);
        $this->actingAs($customer, 'api');
        $controller = app(StoreOrderController::class);
        foreach ([['amount' => 1, 'title' => 'Invented'], ['product_slug' => 'hand-loom-throw'], ['product_id' => 999999999]] as $payload) {
            $this->assertSame(422, $controller->createOrder(Request::create('/', 'POST', $payload))->getStatusCode());
        }
        $product = StoreProduct::create(['slug' => Str::uuid(), 'title' => 'Private', 'price' => 20, 'is_active' => false]);
        $this->assertSame(422, $controller->createOrder(Request::create('/', 'POST', ['product_id' => $product->id]))->getStatusCode());
        $product->update(['is_active' => true, 'stock' => 0]);
        $this->assertSame(422, $controller->createOrder(Request::create('/', 'POST', ['product_id' => $product->id]))->getStatusCode());
    }
}
