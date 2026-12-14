<?php

namespace Tests\Feature;

use App\Mail\BookDownloadMail;
use App\Models\Book;
use App\Models\BookAdvertPurchase;
use App\Models\Customer;
use App\Models\CustomerBusiness;
use App\Services\Books\EpubStamper;
use App\Services\Books\PdfToEpubConverter;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;
use Tymon\JWTAuth\Facades\JWTAuth;
use ZipArchive;

/** The three ways a book is sold (Clive, Dec 2026): by WWA, by a seller on WWA, or as an advert. */
class BookSellingModesTest extends TestCase
{
    use DatabaseTransactions;

    private function member(string $first = 'Ada'): Customer
    {
        return Customer::forceCreate([
            'customer_uid' => Str::random(10), 'first_name' => $first, 'last_name' => 'Reader',
            'email' => Str::lower(Str::random(8)).'@example.test', 'password_hash' => bcrypt('secret'),
            'email_verified_at' => now(), 'kyc_status' => 'verified',
        ]);
    }

    private function auth(Customer $c): array
    {
        $this->app->forgetInstance('tymon.jwt.auth');
        $this->app->forgetInstance('tymon.jwt');
        $this->app['auth']->forgetGuards();

        return ['Authorization' => 'Bearer '.JWTAuth::fromUser($c)];
    }

    private function book(array $over = []): Book
    {
        return Book::create($over + [
            'title' => 'Test book', 'slug' => 'bw-test-'.Str::lower(Str::random(8)), 'description' => 'd',
            'price' => 0, 'is_free' => true, 'currency' => 'USD', 'book_type' => 'non-fiction',
            'content_kind' => 'book', 'genre' => 'Cooking', 'author_name' => 'BookWritting.com',
            'country' => 'GB', 'language' => 'en', 'format' => 'ebook', 'status' => 'active',
            'advert_type' => 'standard', 'user_id' => 1,
        ]);
    }

    /** A Book Writting Ltd style business page with its own login. */
    private function businessWithLogin(): array
    {
        $owner = $this->member('Owner');
        $page = CustomerBusiness::forceCreate([
            'customer_id' => $owner->customer_id,
            'business_name' => 'Test Books Ltd',
            'slug' => 'test-books-'.Str::lower(Str::random(6)),
            'business_email' => $owner->email,
            'business_phone_number' => '0100000000',
            'business_address' => '1 Test Street',
        ]);
        $userId = \App\Helpers\CommunityAuthHelper::usersUserId($owner, true);

        return [$page, (int) $userId];
    }

    private function epubFixture(string $path): void
    {
        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->addFromString('META-INF/container.xml', '<container><rootfiles><rootfile full-path="OEBPS/content.opf"/></rootfiles></container>');
        $zip->addFromString('OEBPS/content.opf', '<package><metadata><dc:title>T</dc:title></metadata><manifest><item id="cover" href="cover.xhtml"/></manifest><spine><itemref idref="cover"/></spine></package>');
        $zip->addFromString('OEBPS/cover.xhtml', '<html/>');
        $zip->close();
    }

    public function test_wwa_book_keeps_the_full_price(): void
    {
        $book = $this->book(['sold_by' => 'wwa', 'price' => 9.99, 'is_free' => false]);

        $this->postJson("/api/v1/books-adverts/{$book->id}/purchase", [], $this->auth($this->member()))
            ->assertCreated()
            ->assertJsonPath('data.fee_percent', 100)
            ->assertJsonPath('data.platform_fee', 9.99)
            ->assertJsonPath('data.seller_amount', 0);
    }

    public function test_seller_book_pays_wwa_ten_percent(): void
    {
        $book = $this->book(['sold_by' => 'seller', 'price' => 20, 'is_free' => false]);

        $this->postJson("/api/v1/books-adverts/{$book->id}/purchase", [], $this->auth($this->member()))
            ->assertCreated()
            ->assertJsonPath('data.fee_percent', 10)
            ->assertJsonPath('data.platform_fee', 2)
            ->assertJsonPath('data.seller_amount', 18);
    }

    public function test_advert_cannot_be_bought_on_wwa(): void
    {
        $book = $this->book(['sold_by' => 'advert', 'price' => 5, 'is_free' => false,
            'purchase_links' => [['platform' => 'Buy', 'url' => 'https://bookwritting.com/ebooks/x']]]);

        $this->assertSame('advert', $book->fresh()->content_kind);
        $this->postJson("/api/v1/books-adverts/{$book->id}/purchase", [], $this->auth($this->member()))
            ->assertStatus(422);
    }

    public function test_sold_by_and_advert_kind_stay_in_step(): void
    {
        $book = $this->book(['content_kind' => 'advert', 'purchase_links' => [['platform' => 'x', 'url' => 'https://x.test']]]);
        $this->assertSame('advert', $book->sold_by);

        $book->update(['sold_by' => 'wwa']);
        $this->assertSame('book', $book->fresh()->content_kind);

        $book->update(['content_kind' => 'advert']);
        $this->assertSame('advert', $book->fresh()->sold_by);
    }

    public function test_book_page_shows_seller_and_download_terms(): void
    {
        [$page, $userId] = $this->businessWithLogin();
        $book = $this->book(['sold_by' => 'seller', 'user_id' => $userId, 'digital_file' => 'books/digital/x.epub']);

        $this->getJson("/api/v1/books-adverts/{$book->slug}")
            ->assertOk()
            ->assertJsonPath('data.sold_by', 'seller')
            ->assertJsonPath('data.seller.name', 'Test Books Ltd')
            ->assertJsonPath('data.seller.business_slug', $page->slug)
            ->assertJsonPath('data.fee_percent', 10)
            ->assertJsonPath('data.download_info.format', 'epub')
            ->assertJsonPath('data.download_info.limit', 5);

        $wwa = $this->book(['sold_by' => 'wwa']);
        $this->getJson("/api/v1/books-adverts/{$wwa->slug}")->assertJsonPath('data.seller.name', 'Worldwide Adverts');
    }

    public function test_business_books_tab_lists_only_its_books_sold_on_wwa(): void
    {
        [$page, $userId] = $this->businessWithLogin();
        $mine = $this->book(['sold_by' => 'seller', 'user_id' => $userId, 'title' => 'Mine']);
        $this->book(['sold_by' => 'advert', 'user_id' => $userId, 'purchase_links' => [['platform' => 'x', 'url' => 'https://x.test']]]);
        $this->book(['sold_by' => 'seller', 'user_id' => 1]);

        $res = $this->getJson("/api/v1/business/{$page->slug}/books")->assertOk();
        $this->assertSame(1, $res->json('data.total'));
        $this->assertSame($mine->id, $res->json('data.items.0.id'));
    }

    public function test_epub_download_is_stamped_emailed_and_limited(): void
    {
        Mail::fake();
        Storage::fake('public');
        $tmp = tempnam(sys_get_temp_dir(), 'fx');
        $this->epubFixture($tmp);
        Storage::disk('public')->put('books/digital/stamp.epub', file_get_contents($tmp));
        @unlink($tmp);

        $buyer = $this->member('Grace');
        $book = $this->book(['sold_by' => 'wwa', 'digital_file' => 'books/digital/stamp.epub', 'title' => 'Soup Book']);

        $token = $this->postJson("/api/v1/books-adverts/{$book->id}/purchase", [], $this->auth($buyer))
            ->assertOk()->json('data.download_token');

        Mail::assertSent(BookDownloadMail::class, fn ($m) => $m->hasTo($buyer->email) && str_contains($m->downloadUrl, $token));

        $res = $this->get("/api/v1/books-adverts/purchases/download/{$token}")->assertOk();
        $file = $res->baseResponse->getFile()->getPathname();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($file) === true);
        $licence = $zip->getFromName('OEBPS/'.EpubStamper::LICENCE_FILE);
        $opf = $zip->getFromName('OEBPS/content.opf');
        $zip->close();
        $this->assertStringContainsString($buyer->email, $licence);
        $this->assertStringContainsString('Grace Reader', $licence);
        $this->assertMatchesRegularExpression('#<itemref idref="cover"/><itemref idref="wwa-licence"/>#', $opf);
        $this->assertStringContainsString('<dc:rights>', $opf);

        $limit = BookAdvertPurchase::downloadLimit();
        DB::table('book_advert_purchases')->where('download_token', $token)->update(['download_attempts' => $limit]);
        $this->get("/api/v1/books-adverts/purchases/download/{$token}")
            ->assertStatus(403)
            ->assertJsonFragment(['success' => false]);
    }

    public function test_pdf_converts_to_a_valid_epub(): void
    {
        $pdftotext = (new ExecutableFinder())->find('pdftotext');
        if (! $pdftotext) {
            $this->markTestSkipped('pdftotext not installed');
        }

        $pdf = tempnam(sys_get_temp_dir(), 'pdf');
        file_put_contents($pdf, $this->tinyPdf(['First page words here.', 'Second page has more words.']));
        $epub = tempnam(sys_get_temp_dir(), 'epub').'.epub';

        $chars = (new PdfToEpubConverter($pdftotext))->convert($pdf, $epub, 'Tiny Book', 'Someone');
        $this->assertGreaterThan(10, $chars);

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($epub) === true);
        $this->assertSame('mimetype', $zip->getNameIndex(0));
        $this->assertSame('application/epub+zip', $zip->getFromName('mimetype'));
        $this->assertStringContainsString('Second page has more words.', $zip->getFromName('OEBPS/part-001.xhtml'));
        $this->assertStringContainsString('<dc:title>Tiny Book</dc:title>', $zip->getFromName('OEBPS/content.opf'));
        $zip->close();
        @unlink($pdf);
        @unlink($epub);
    }

    public function test_assign_command_splits_books_between_the_three_groups(): void
    {
        [$page] = $this->businessWithLogin();
        DB::table('books')->where('slug', 'like', 'bw-%')->update(['slug' => DB::raw("CONCAT('old-', slug)")]);
        foreach (range(1, 6) as $i) {
            $this->book(['title' => "Internet Marketing {$i}", 'content_kind' => 'advert', 'purchase_links' => [['platform' => 'x', 'url' => 'https://x.test']]]);
        }
        foreach (range(1, 14) as $i) {
            $this->book(['title' => "Recipes {$i}", 'content_kind' => 'advert', 'purchase_links' => [['platform' => 'x', 'url' => 'https://x.test']]]);
        }

        $this->artisan('books:assign-bookwritting-sellers', ['--business' => $page->slug, '--wwa' => 8, '--seller-share' => 50])
            ->assertExitCode(0);

        $counts = Book::where('slug', 'like', 'bw-%')->selectRaw('sold_by, count(*) c')->groupBy('sold_by')->pluck('c', 'sold_by');
        $this->assertSame(8, (int) $counts['wwa']);
        $this->assertSame(6, (int) $counts['seller']);
        $this->assertSame(6, (int) $counts['advert']);
        $this->assertSame(6, Book::where('sold_by', 'wwa')->where('slug', 'like', 'bw-%')->where('title', 'like', 'Internet Marketing%')->count());
        $this->assertSame(0, Book::where('sold_by', 'seller')->where('slug', 'like', 'bw-%')->where('content_kind', 'advert')->count());
        $this->assertSame(6, $this->getJson("/api/v1/business/{$page->slug}/books")->json('data.total'));
    }

    public function test_attach_epubs_adds_files_and_turns_books_without_one_into_adverts(): void
    {
        Storage::fake('public');
        $dir = sys_get_temp_dir().'/epubs-'.Str::random(6);
        mkdir($dir);
        $with = $this->book(['sold_by' => 'wwa']);
        $without = $this->book(['sold_by' => 'seller']);
        file_put_contents($dir.'/'.$with->slug.'.epub', 'epub-bytes');

        $this->artisan('books:attach-epubs', ['dir' => $dir, '--advert-if-missing' => true])->assertExitCode(0);

        $this->assertSame('books/digital/'.$with->slug.'.epub', $with->fresh()->digital_file);
        Storage::disk('public')->assertExists('books/digital/'.$with->slug.'.epub');
        $this->assertSame('advert', $without->fresh()->sold_by);
        $this->assertSame('advert', $without->fresh()->content_kind);
        $this->assertStringStartsWith('https://bookwritting.com/ebooks/', $without->fresh()->purchase_links[0]['url']);
        @unlink($dir.'/'.$with->slug.'.epub');
        @rmdir($dir);
    }

    public function test_admin_can_move_books_to_a_business_in_bulk(): void
    {
        $panel = \Filament\Facades\Filament::getPanel('admin');
        $admin = \App\Models\User::all()->first(fn ($u) => $u->canAccessPanel($panel));
        if (! $admin) {
            $this->markTestSkipped('No user that can open the admin panel on this database.');
        }
        $this->actingAs($admin, 'admin-web');
        \Filament\Facades\Filament::setCurrentPanel($panel);

        [$page, $userId] = $this->businessWithLogin();
        $books = collect([
            $this->book(['content_kind' => 'advert', 'purchase_links' => [['platform' => 'x', 'url' => 'https://x.test']]]),
            $this->book(['content_kind' => 'advert', 'purchase_links' => [['platform' => 'x', 'url' => 'https://x.test']]]),
        ]);

        \Livewire\Livewire::test(\App\Filament\Resources\BookAdvertResource\Pages\ListBookAdverts::class)
            ->assertSuccessful()
            ->callTableBulkAction('changeSoldBy', $books, data: ['sold_by' => 'seller', 'business_id' => $page->id])
            ->assertHasNoTableBulkActionErrors();

        foreach ($books as $book) {
            $fresh = $book->fresh();
            $this->assertSame('seller', $fresh->sold_by);
            $this->assertSame('book', $fresh->content_kind);
            $this->assertSame($userId, (int) $fresh->user_id);
        }
    }

    /** A minimal one-font PDF, one page per string. */
    private function tinyPdf(array $pages): string
    {
        $objects = [];
        $kids = [];
        $n = count($pages);
        $objects[1] = '<< /Type /Catalog /Pages 2 0 R >>';
        $objects[3] = '<< /Type /Font /Subtype /Type1 /BaseFont /Helvetica >>';
        $next = 4;
        foreach ($pages as $text) {
            $pageId = $next++;
            $contentId = $next++;
            $kids[] = "{$pageId} 0 R";
            $stream = 'BT /F1 18 Tf 72 720 Td ('.$text.') Tj ET';
            $objects[$pageId] = "<< /Type /Page /Parent 2 0 R /MediaBox [0 0 612 792] /Resources << /Font << /F1 3 0 R >> >> /Contents {$contentId} 0 R >>";
            $objects[$contentId] = '<< /Length '.strlen($stream)." >>\nstream\n{$stream}\nendstream";
        }
        $objects[2] = '<< /Type /Pages /Kids ['.implode(' ', $kids)."] /Count {$n} >>";
        ksort($objects);

        $out = "%PDF-1.4\n";
        $offsets = [];
        foreach ($objects as $id => $body) {
            $offsets[$id] = strlen($out);
            $out .= "{$id} 0 obj\n{$body}\nendobj\n";
        }
        $xref = strlen($out);
        $out .= "xref\n0 ".(count($objects) + 1)."\n0000000000 65535 f \n";
        foreach ($offsets as $offset) {
            $out .= sprintf("%010d 00000 n \n", $offset);
        }

        return $out.'trailer << /Size '.(count($objects) + 1)." /Root 1 0 R >>\nstartxref\n{$xref}\n%%EOF";
    }
}
