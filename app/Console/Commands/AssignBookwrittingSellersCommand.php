<?php

namespace App\Console\Commands;

use App\Helpers\CommunityAuthHelper;
use App\Models\Book;
use App\Models\Customer;
use App\Models\CustomerBusiness;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Splits the imported bookwritting.com books ("bw-" slugs) into the three ways of selling
 * (Clive, Dec 2026):
 *  - WWA: mostly marketing and advertising books, the buyer pays Worldwide Adverts
 *  - Book Writting Ltd: a random mix, sold on WWA by the Book Writting Ltd business page
 *  - Advert: a random mix, the buyer is sent to bookwritting.com
 *
 * The pick is random but repeatable: each book's place comes from a hash of its slug and
 * --seed, so a dry run and the real run choose the same books.
 */
class AssignBookwrittingSellersCommand extends Command
{
    protected $signature = 'books:assign-bookwritting-sellers
        {--business=book-writting-ltd : Slug or id of the Book Writting Ltd business page}
        {--wwa=100 : How many books WWA sells itself}
        {--seller-share=50 : Percent of the remaining books sold by Book Writting Ltd (the rest stay adverts)}
        {--seed=wwa-books-2026 : Changes the random pick}
        {--list= : Write the chosen group of every book to this JSON file}
        {--dry-run : Show the split without saving}';

    protected $description = 'Split the bookwritting.com books between WWA, Book Writting Ltd and adverts';

    private const MARKETING = '/marketing|advertis|brand|\bseo\b|social media|affiliate|sales|selling|copywrit|promot/i';

    private const SITE = 'https://bookwritting.com';

    public function handle(): int
    {
        $seed = (string) $this->option('seed');
        $wwaCount = max(0, (int) $this->option('wwa'));
        $share = min(100, max(0, (int) $this->option('seller-share')));
        $dry = (bool) $this->option('dry-run');

        $books = Book::where('slug', 'like', 'bw-%')->get(['id', 'slug', 'title', 'user_id', 'content_kind', 'sold_by', 'purchase_links']);
        if ($books->isEmpty()) {
            $this->warn('No bookwritting.com books (bw- slugs) found.');

            return self::SUCCESS;
        }

        $rank = fn (Book $b) => hash('sha256', $seed.'|'.$b->slug);
        [$marketing, $others] = $books->partition(fn (Book $b) => preg_match(self::MARKETING, (string) $b->title) === 1);
        $marketing = $marketing->sortBy($rank)->values();
        $others = $others->sortBy($rank)->values();

        $wwa = $marketing->take($wwaCount);
        if ($wwa->count() < $wwaCount) {
            $wwa = $wwa->concat($others->take($wwaCount - $wwa->count()));
        }
        $wwaIds = $wwa->pluck('id')->flip();
        $rest = $books->reject(fn (Book $b) => isset($wwaIds[$b->id]))->sortBy($rank)->values();
        $sellerCount = (int) round($rest->count() * $share / 100);
        $seller = $rest->take($sellerCount);
        $advert = $rest->slice($sellerCount);

        $this->table(['Group', 'Books', 'Of which marketing/advertising'], [
            ['WWA', $wwa->count(), $wwa->filter(fn ($b) => preg_match(self::MARKETING, (string) $b->title))->count()],
            ['Book Writting Ltd', $seller->count(), $seller->filter(fn ($b) => preg_match(self::MARKETING, (string) $b->title))->count()],
            ['Advert', $advert->count(), $advert->filter(fn ($b) => preg_match(self::MARKETING, (string) $b->title))->count()],
        ]);

        if ($list = $this->option('list')) {
            $map = [];
            foreach ([['wwa', $wwa], ['seller', $seller], ['advert', $advert]] as [$group, $items]) {
                foreach ($items as $b) {
                    $map[$b->slug] = $group;
                }
            }
            file_put_contents($list, json_encode($map, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
            $this->info("Wrote {$list}");
        }

        $sellerUserId = $this->sellerUserId((string) $this->option('business'), ! $dry);
        if ($seller->isNotEmpty() && ! $sellerUserId && ! $dry) {
            $this->error('Could not find the login behind the Book Writting Ltd business page.');

            return self::FAILURE;
        }
        $this->line('Book Writting Ltd seller login (users.user_id): '.($sellerUserId ?: 'will be linked on the real run'));

        if ($dry) {
            $this->info('Dry run: nothing saved.');

            return self::SUCCESS;
        }

        DB::transaction(function () use ($wwa, $seller, $advert, $sellerUserId) {
            foreach ($wwa as $b) {
                $this->apply($b, ['sold_by' => 'wwa', 'content_kind' => 'book', 'purchase_links' => null, 'publisher' => 'Worldwide Adverts']);
            }
            foreach ($seller as $b) {
                $this->apply($b, ['sold_by' => 'seller', 'content_kind' => 'book', 'purchase_links' => null, 'publisher' => 'Book Writting Ltd', 'user_id' => $sellerUserId]);
            }
            foreach ($advert as $b) {
                $this->apply($b, [
                    'sold_by' => 'advert',
                    'content_kind' => 'advert',
                    'publisher' => 'BookWritting.com',
                    'purchase_links' => [[
                        'platform' => 'Buy on BookWritting.com',
                        'url' => self::SITE.'/ebooks/'.substr($b->slug, 3),
                    ]],
                ]);
            }
        });

        $this->info('Saved.');

        return self::SUCCESS;
    }

    private function apply(Book $book, array $values): void
    {
        $book->forceFill($values)->save();
    }

    /** The users.user_id that books listed by the business page belong to. */
    private function sellerUserId(string $business, bool $createIfMissing): ?int
    {
        $page = is_numeric($business) ? CustomerBusiness::find($business) : null;
        $page = $page ?: CustomerBusiness::where('slug', $business)->first();
        $customer = $page?->customer_id ? Customer::find($page->customer_id) : null;
        if (! $customer) {
            return null;
        }

        return CommunityAuthHelper::usersUserId($customer, $createIfMissing);
    }
}
