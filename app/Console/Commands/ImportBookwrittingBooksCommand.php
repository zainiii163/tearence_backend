<?php

namespace App\Console\Commands;

use App\Models\Book;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Lists books from bookwritting.com on the Books marketplace, with their real covers.
 * Each listing links to the book on bookwritting.com, where it is bought.
 *
 * Input is a JSON manifest exported from bookwritting.com (one object per book) and the
 * folder that holds its cover files. Covers are resized to 600px wide JPEGs.
 */
class ImportBookwrittingBooksCommand extends Command
{
    protected $signature = 'books:import-bookwritting
        {manifest : Path to the exported JSON manifest}
        {--covers-dir= : Folder with the bookwritting.com cover files (its storage/app/public)}
        {--replace-active : Back up, then delete every active book before importing}
        {--delete-ids= : Extra book ids to back up and delete (comma separated)}
        {--dry-run : Show what would happen without writing}';

    protected $description = 'Import bookwritting.com books with their covers into the Books marketplace';

    private const SITE = 'https://bookwritting.com';

    /** bookwritting.com category => [genre, book_type] */
    private const GENRES = [
        'Business' => ['Business', 'business'],
        'Business & Entrepreneurship' => ['Business', 'business'],
        'Marketing & Online' => ['Business', 'business'],
        'Money & Finance' => ['Business', 'business'],
        'Career Development' => ['Business', 'business'],
        'Personal Development' => ['Self-Help', 'self-help'],
        'Self-Improvement' => ['Self-Help', 'self-help'],
        'Lifestyle' => ['Self-Help', 'self-help'],
        'Relationships & Dating' => ['Self-Help', 'self-help'],
        'Health & Fitness' => ['Health', 'self-help'],
        'Parenting & Family' => ['Parenting', 'self-help'],
        'Food & Recipes' => ['Cooking', 'non-fiction'],
        'Home & Garden' => ['Home & DIY', 'non-fiction'],
        'Hobbies & Leisure' => ['Hobbies', 'non-fiction'],
        'Guides & How-To' => ['Education', 'academic'],
    ];

    public function handle(): int
    {
        $manifestPath = (string) $this->argument('manifest');
        $coversDir = rtrim((string) $this->option('covers-dir'), '/');
        $dry = (bool) $this->option('dry-run');

        if (! is_file($manifestPath)) {
            $this->error("Manifest not found: {$manifestPath}");
            return self::FAILURE;
        }
        if ($coversDir === '' || ! is_dir($coversDir)) {
            $this->error('Pass --covers-dir with the bookwritting.com storage/app/public folder.');
            return self::FAILURE;
        }
        if (! function_exists('imagecreatefromstring')) {
            $this->error('The GD extension is needed to resize covers.');
            return self::FAILURE;
        }

        $rows = json_decode((string) file_get_contents($manifestPath), true);
        if (! is_array($rows)) {
            $this->error('Manifest is not a JSON list.');
            return self::FAILURE;
        }

        $toDelete = collect();
        if ($this->option('replace-active')) {
            $toDelete = $toDelete->merge(Book::where('status', 'active')->pluck('id'));
        }
        $extra = array_filter(array_map('intval', explode(',', (string) $this->option('delete-ids'))));
        $toDelete = $toDelete->merge($extra)->unique()->values();

        $ownerId = $this->ownerUserId();
        $plan = [];
        $skipped = 0;
        foreach ($rows as $row) {
            $cover = $coversDir.'/'.ltrim((string) ($row['cover_path'] ?? ''), '/');
            if (empty($row['title']) || empty($row['slug']) || ! is_file($cover)) {
                $skipped++;
                continue;
            }
            $plan[] = [$row, $cover];
        }

        $this->info('Books to delete: '.$toDelete->count().' (ids '.$toDelete->implode(',').')');
        $this->info('Books to import: '.count($plan).", skipped without title or cover file: {$skipped}");

        if ($dry) {
            foreach (array_slice($plan, 0, 5) as [$row]) {
                $this->line('  e.g. '.$row['title'].' -> '.$this->genreFor($row)[0]);
            }
            $this->warn('Dry run: nothing written.');
            return self::SUCCESS;
        }

        if ($toDelete->isNotEmpty()) {
            $backup = 'backups/books-before-bookwritting-'.now()->format('Ymd-His').'.json';
            Storage::disk('local')->put($backup, Book::whereIn('id', $toDelete)->get()->map->getAttributes()->toJson(JSON_PRETTY_PRINT));
            $this->info('Backup of removed books: storage/app/'.$backup);

            DB::transaction(function () use ($toDelete) {
                if (DB::getSchemaBuilder()->hasTable('book_upsells')) {
                    DB::table('book_upsells')->whereIn('book_id', $toDelete)->delete();
                }
                Book::whereIn('id', $toDelete)->delete();
            });
        }

        $created = 0;
        $existing = 0;
        $failed = 0;
        foreach ($plan as [$row, $cover]) {
            $slug = 'bw-'.Str::slug((string) $row['slug']);
            if (Book::where('slug', $slug)->exists()) {
                $existing++;
                continue;
            }

            $coverRel = 'books/covers/'.$slug.'.jpg';
            if (! $this->storeResizedCover($cover, $coverRel)) {
                $this->warn('  cover could not be read: '.$row['title']);
                $failed++;
                continue;
            }

            [$genre, $type] = $this->genreFor($row);
            $description = $this->cleanText((string) ($row['description'] ?: $row['short_description'] ?: ''));
            $short = $this->cleanText((string) ($row['short_description'] ?? '')) ?: Str::limit($description, 240);
            $free = ! empty($row['is_free']) || (int) ($row['price_cents'] ?? 0) <= 0;

            Book::create([
                'title' => Str::limit($this->cleanText((string) $row['title']), 250, ''),
                'slug' => $slug,
                'description' => $description !== '' ? $description : 'An ebook from BookWritting.com.',
                'short_description' => Str::limit($short, 490),
                'price' => $free ? 0 : round(((int) $row['price_cents']) / 100, 2),
                'is_free' => $free,
                'currency' => strtoupper((string) ($row['currency'] ?? 'USD')) ?: 'USD',
                'cover_image' => $coverRel,
                'book_type' => $type,
                'content_kind' => 'advert',
                'genre' => $genre,
                'author_name' => 'BookWritting.com',
                'country' => 'GB',
                'language' => 'en',
                'format' => 'ebook',
                'isbn' => $row['isbn'] ?? null,
                'publisher' => 'BookWritting.com',
                'publication_date' => ! empty($row['published_at']) ? substr((string) $row['published_at'], 0, 10) : null,
                'purchase_links' => [[
                    'platform' => 'Buy on BookWritting.com',
                    'url' => self::SITE.'/ebooks/'.rawurlencode((string) $row['slug']),
                ]],
                'status' => 'active',
                'advert_type' => 'standard',
                'user_id' => $ownerId,
            ]);
            $created++;
        }

        $this->info("Imported {$created} books. Already there: {$existing}. Cover failures: {$failed}.");

        return self::SUCCESS;
    }

    /** @return array{0: string, 1: string} */
    /** Title words checked first: bookwritting.com files many books under one catch-all category. */
    private const TITLE_GENRES = [
        ['Religion', 'non-fiction', ['bible', 'quran', 'enoch', 'jubilees', 'prayer', 'christian', 'islam', 'spiritual']],
        ['Cooking', 'non-fiction', ['recipe', 'cook', 'baking', 'kitchen', 'meal', 'grill']],
        ['Health', 'self-help', ['health', 'diet', 'weight', 'fat ', 'fitness', 'yoga', 'acupuncture', 'sleep', 'diabetes', 'detox', 'muscle', 'metabolism']],
        ['Parenting', 'self-help', ['parent', 'baby', 'toddler', 'child']],
        ['Business', 'business', ['business', 'marketing', 'money', 'income', 'profit', 'sales', 'affiliate', 'seo', 'traffic', 'blog', 'ecommerce', 'invest', 'finance', 'wealth', 'entrepreneur']],
        ['Self-Help', 'self-help', ['success', 'confidence', 'motivation', 'mindset', 'habit', 'stress', 'happiness', 'goal', 'productivity', 'affirmation']],
    ];

    private function genreFor(array $row): array
    {
        $title = ' '.Str::lower((string) ($row['title'] ?? '')).' ';
        foreach (self::TITLE_GENRES as [$genre, $type, $words]) {
            foreach ($words as $word) {
                if (str_contains($title, $word)) {
                    return [$genre, $type];
                }
            }
        }

        foreach ((array) ($row['categories'] ?? []) as $name) {
            if (isset(self::GENRES[$name])) {
                return self::GENRES[$name];
            }
        }

        return ['Non-Fiction', 'non-fiction'];
    }

    private function cleanText(string $text): string
    {
        $text = html_entity_decode(strip_tags(str_replace(['<br>', '<br/>', '<br />', '</p>'], "\n", $text)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = preg_replace("/[ \t]+/", ' ', $text);
        $text = preg_replace("/\n{3,}/", "\n\n", (string) $text);

        return trim((string) $text);
    }

    private function storeResizedCover(string $source, string $target): bool
    {
        $img = @imagecreatefromstring((string) file_get_contents($source));
        if (! $img) {
            return false;
        }

        $w = imagesx($img);
        $h = imagesy($img);
        $newW = min(600, $w);
        $newH = (int) round($h * ($newW / max(1, $w)));
        $out = imagecreatetruecolor($newW, $newH);
        imagefill($out, 0, 0, imagecolorallocate($out, 255, 255, 255));
        imagecopyresampled($out, $img, 0, 0, 0, 0, $newW, $newH, $w, $h);

        ob_start();
        imagejpeg($out, null, 82);
        $jpeg = (string) ob_get_clean();
        imagedestroy($img);
        imagedestroy($out);

        return $jpeg !== '' && Storage::disk('public')->put($target, $jpeg);
    }

    private function ownerUserId(): int
    {
        // Same owner as the earlier imported book collection (the site's first admin user)
        $user = User::query()->orderBy('user_id')->first();

        return (int) ($user?->user_id ?? 1);
    }
}
