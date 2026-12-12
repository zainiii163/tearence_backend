<?php

namespace Tests\Feature;

use App\Models\Book;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ImportBookwrittingBooksTest extends TestCase
{
    use DatabaseTransactions;

    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('public');
        Storage::fake('local');

        $this->dir = sys_get_temp_dir().'/bw-import-test-'.uniqid();
        mkdir($this->dir.'/covers', 0777, true);
        $img = imagecreatetruecolor(1200, 1800);
        imagepng($img, $this->dir.'/covers/7.png');
        imagedestroy($img);

        file_put_contents($this->dir.'/manifest.json', json_encode([
            ['id' => 7, 'title' => 'Healthy Meals &amp; More', 'slug' => 'healthy-meals-more-test', 'isbn' => null,
                'description' => '<p>Simple <b>recipes</b>.</p>', 'short_description' => null, 'price_cents' => 499,
                'currency' => 'USD', 'is_free' => false, 'cover_path' => 'covers/7.png', 'published_at' => '2026-01-02',
                'categories' => ['Miscellaneous']],
            ['id' => 8, 'title' => 'No cover file', 'slug' => 'no-cover-test', 'cover_path' => 'covers/missing.png',
                'price_cents' => 100, 'currency' => 'USD', 'is_free' => false, 'categories' => []],
        ]));
    }

    public function test_books_are_imported_with_a_resized_cover_and_a_link_to_bookwritting(): void
    {
        $this->artisan('books:import-bookwritting', ['manifest' => $this->dir.'/manifest.json', '--covers-dir' => $this->dir])
            ->assertSuccessful();

        $book = Book::where('slug', 'bw-healthy-meals-more-test')->firstOrFail();
        $this->assertSame('Healthy Meals & More', $book->title);
        $this->assertSame('Simple recipes.', $book->description);
        $this->assertSame('4.99', (string) $book->price);
        $this->assertSame('Cooking', $book->genre);
        $this->assertSame('advert', $book->content_kind);
        $this->assertSame('active', $book->status);
        $this->assertSame('https://bookwritting.com/ebooks/healthy-meals-more-test', $book->purchase_links[0]['url']);

        Storage::disk('public')->assertExists($book->cover_image);
        [$w] = getimagesizefromstring(Storage::disk('public')->get($book->cover_image));
        $this->assertSame(600, $w);
        $this->assertFalse(Book::where('slug', 'bw-no-cover-test')->exists());

        // Running it again adds nothing
        $this->artisan('books:import-bookwritting', ['manifest' => $this->dir.'/manifest.json', '--covers-dir' => $this->dir]);
        $this->assertSame(1, Book::where('slug', 'like', 'bw-healthy-meals-more-test%')->count());
    }

    public function test_replace_active_backs_up_and_removes_only_showing_books(): void
    {
        $base = ['description' => 'x', 'price' => 1, 'currency' => 'USD', 'book_type' => 'fiction', 'genre' => 'Fiction',
            'author_name' => 'A', 'format' => 'ebook', 'language' => 'en', 'country' => 'GB', 'user_id' => 1];
        $active = Book::create($base + ['title' => 'Old showing', 'slug' => 'old-showing-test', 'status' => 'active']);
        $pending = Book::create($base + ['title' => 'Old pending', 'slug' => 'old-pending-test', 'status' => 'pending']);

        $this->artisan('books:import-bookwritting', [
            'manifest' => $this->dir.'/manifest.json', '--covers-dir' => $this->dir, '--replace-active' => true,
        ])->assertSuccessful();

        $this->assertNull(Book::find($active->id));
        $this->assertNotNull(Book::find($pending->id));
        $backups = Storage::disk('local')->files('backups');
        $this->assertCount(1, $backups);
        $this->assertStringContainsString('old-showing-test', Storage::disk('local')->get($backups[0]));
    }
}
