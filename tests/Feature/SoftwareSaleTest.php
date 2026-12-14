<?php

namespace Tests\Feature;

use App\Models\BusinessTemplate;
use App\Models\Customer;
use App\Models\CustomerBusiness;
use App\Models\TemplatePurchase;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;

/**
 * Software sold in the marketplace (Clive, Nov 2026): 10% admin fee, seller named, file only after payment.
 */
class SoftwareSaleTest extends TestCase
{
    use DatabaseTransactions;

    private function customer(): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10),
            'first_name' => 'Ada',
            'last_name' => 'Buyer',
            'email' => Str::random(8).'@example.test',
            'password_hash' => bcrypt('secret'),
        ]);
    }

    private function auth(Customer $c): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    private function listing(Customer $seller, string $vertical = 'software'): BusinessTemplate
    {
        return BusinessTemplate::create([
            'user_id' => $seller->customer_id,
            'title' => 'Test Invoice Maker '.Str::random(4),
            'slug' => 'test-'.Str::random(10),
            'vertical' => $vertical,
            'category_slug' => 'tools',
            'price' => 12,
            'currency' => 'USD',
            'template_type' => 'Vanilla JS',
            'file_url' => '/templates/invoice-maker.html',
            'status' => 'active',
            'is_catalog' => false,
        ]);
    }

    public function test_software_sale_takes_ten_percent(): void
    {
        $seller = $this->customer();
        $buyer = $this->customer();
        $tpl = $this->listing($seller);

        $res = $this->postJson('/api/v1/business-templates/purchase', ['template_id' => $tpl->id], $this->auth($buyer))->assertCreated();

        $purchase = TemplatePurchase::find($res->json('data.purchase_id'));
        $this->assertSame('10.00', (string) $purchase->fee_percent);
        $this->assertSame('1.20', (string) $purchase->platform_fee);
        $this->assertSame('10.80', (string) $purchase->seller_amount);
        $this->assertSame('pending', $purchase->payment_status);
    }

    public function test_other_templates_also_take_ten_percent(): void
    {
        $seller = $this->customer();
        $buyer = $this->customer();
        $tpl = $this->listing($seller, 'business');

        $id = $this->postJson('/api/v1/business-templates/purchase', ['template_id' => $tpl->id], $this->auth($buyer))->json('data.purchase_id');

        $this->assertSame('10.00', (string) TemplatePurchase::find($id)->fee_percent);
    }

    public function test_wwa_owned_listing_keeps_the_whole_payment(): void
    {
        $seller = $this->customer();
        $buyer = $this->customer();
        $tpl = $this->listing($seller);
        $tpl->forceFill(['user_id' => null])->save();

        $id = $this->postJson('/api/v1/business-templates/purchase', ['template_id' => $tpl->id], $this->auth($buyer))->assertCreated()->json('data.purchase_id');

        $purchase = TemplatePurchase::find($id);
        $this->assertSame('12.00', (string) $purchase->platform_fee);
        $this->assertSame('0.00', (string) $purchase->seller_amount);
    }

    public function test_file_is_not_given_before_payment(): void
    {
        $seller = $this->customer();
        $buyer = $this->customer();
        $tpl = $this->listing($seller);

        $id = $this->postJson('/api/v1/business-templates/purchase', ['template_id' => $tpl->id], $this->auth($buyer))->json('data.purchase_id');
        $token = TemplatePurchase::find($id)->download_token;

        $this->getJson("/api/v1/business-templates/download/{$token}")->assertUnauthorized();
    }

    public function test_paid_purchase_downloads_the_file_and_seller_is_named(): void
    {
        $seller = $this->customer();
        CustomerBusiness::create(['customer_id' => $seller->customer_id, 'business_name' => 'Test Soft Ltd', 'business_phone_number' => '1', 'business_address' => 'London', 'business_email' => $seller->email, 'slug' => Str::random(12)]);
        $buyer = $this->customer();
        $tpl = $this->listing($seller);

        $id = $this->postJson('/api/v1/business-templates/purchase', ['template_id' => $tpl->id], $this->auth($buyer))->json('data.purchase_id');
        $purchase = TemplatePurchase::find($id);
        $purchase->paid_at = now();
        $purchase->markCompleted('paypal');

        $this->get("/api/v1/business-templates/download/{$purchase->download_token}")->assertOk();
        $this->assertSame('Test Soft Ltd', $tpl->fresh()->seller_name);
    }

    public function test_seller_can_upload_a_file_into_private_storage(): void
    {
        $seller = $this->customer();

        $res = $this->post('/api/v1/business-templates/upload', [
            'file' => UploadedFile::fake()->create('tool.zip', 20, 'application/zip'),
        ], $this->auth($seller) + ['Accept' => 'application/json'])->assertOk();

        $path = $res->json('data.file_url');
        $this->assertStringStartsWith('software-uploads/'.$seller->customer_id.'/', $path);
        $this->assertTrue(Storage::disk('local')->exists($path));
        $this->assertFileDoesNotExist(public_path('storage/'.$path));
        Storage::disk('local')->delete($path);
    }

    public function test_uploaded_file_is_downloaded_only_after_payment(): void
    {
        $seller = $this->customer();
        $buyer = $this->customer();
        $path = 'software-uploads/'.$seller->customer_id.'/'.Str::uuid().'.zip';
        Storage::disk('local')->put($path, 'zip bytes');

        $tpl = $this->listing($seller);
        $tpl->forceFill(['file_url' => $path])->save();
        $id = $this->postJson('/api/v1/business-templates/purchase', ['template_id' => $tpl->id], $this->auth($buyer))->json('data.purchase_id');
        $purchase = TemplatePurchase::find($id);

        $this->getJson("/api/v1/business-templates/download/{$purchase->download_token}")->assertUnauthorized();

        $purchase->paid_at = now();
        $purchase->markCompleted('paypal');
        $this->get("/api/v1/business-templates/download/{$purchase->download_token}")->assertOk()->assertDownload();

        Storage::disk('local')->delete($path);
    }

    public function test_upload_rejects_programs_and_scripts(): void
    {
        $seller = $this->customer();

        $this->post('/api/v1/business-templates/upload', [
            'file' => UploadedFile::fake()->create('setup.exe', 10, 'application/octet-stream'),
        ], $this->auth($seller) + ['Accept' => 'application/json'])->assertStatus(422);
    }

    public function test_a_listing_cannot_point_the_download_at_a_server_file(): void
    {
        $seller = $this->customer();
        $buyer = $this->customer();
        $tpl = $this->listing($seller);
        $tpl->forceFill(['file_url' => '../.env'])->save();

        $id = $this->postJson('/api/v1/business-templates/purchase', ['template_id' => $tpl->id], $this->auth($buyer))->json('data.purchase_id');
        $purchase = TemplatePurchase::find($id);
        $purchase->paid_at = now();
        $purchase->markCompleted('paypal');

        $response = $this->get("/api/v1/business-templates/download/{$purchase->download_token}");
        $this->assertFalse($response->baseResponse instanceof \Symfony\Component\HttpFoundation\BinaryFileResponse);
    }
}
