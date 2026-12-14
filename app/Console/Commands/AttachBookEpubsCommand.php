<?php

namespace App\Console\Commands;

use App\Models\Book;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * Attaches EPUB files to the books sold on WWA. A file named <book slug>.epub in the folder
 * becomes that book's download (stored at books/digital/<slug>.epub on the public disk).
 * Adverts are skipped: they are bought on another site. Books whose PDF had no usable text
 * (picture or colouring books) get no EPUB; --advert-if-missing turns those back into adverts.
 */
class AttachBookEpubsCommand extends Command
{
    protected $signature = 'books:attach-epubs
        {dir : Folder with <slug>.epub files}
        {--force : Replace a download the book already has}
        {--advert-if-missing : Turn bookwritting.com books with no EPUB back into adverts that link to bookwritting.com}
        {--dry-run : Show what would be attached}';

    protected $description = 'Attach EPUB downloads to books sold on WWA';

    public function handle(): int
    {
        $dir = rtrim((string) $this->argument('dir'), '/');
        if (! is_dir($dir)) {
            $this->error("Folder not found: {$dir}");

            return self::FAILURE;
        }
        $dry = (bool) $this->option('dry-run');
        $attached = $kept = $missing = 0;
        $noFile = [];
        $toAdvert = [];

        Book::where('content_kind', '!=', 'advert')
            ->where('slug', 'like', 'bw-%')
            ->orderBy('id')
            ->chunkById(200, function ($books) use ($dir, $dry, &$attached, &$kept, &$missing, &$noFile, &$toAdvert) {
                foreach ($books as $book) {
                    $file = $dir.'/'.$book->slug.'.epub';
                    if (! is_file($file)) {
                        $hasFile = $book->digital_file && Storage::disk('public')->exists($book->digital_file);
                        if (! $hasFile) {
                            $missing++;
                            $noFile[] = $book->slug;
                            $toAdvert[] = $book;
                        } else {
                            $kept++;
                        }
                        continue;
                    }
                    if ($book->digital_file && Storage::disk('public')->exists($book->digital_file) && ! $this->option('force')) {
                        $kept++;
                        continue;
                    }
                    $path = 'books/digital/'.$book->slug.'.epub';
                    if (! $dry) {
                        Storage::disk('public')->put($path, file_get_contents($file));
                        $book->forceFill(['digital_file' => $path, 'format' => 'ebook'])->save();
                    }
                    $attached++;
                }
            });

        $this->info(($dry ? 'Would attach ' : 'Attached ')."{$attached}, already had a file {$kept}, no EPUB found {$missing}.");

        if ($toAdvert && $this->option('advert-if-missing')) {
            foreach ($toAdvert as $book) {
                if (! $dry) {
                    $book->forceFill([
                        'sold_by' => 'advert',
                        'content_kind' => 'advert',
                        'publisher' => 'BookWritting.com',
                        'purchase_links' => [[
                            'platform' => 'Buy on BookWritting.com',
                            'url' => 'https://bookwritting.com/ebooks/'.substr($book->slug, 3),
                        ]],
                    ])->save();
                }
            }
            $this->info(($dry ? 'Would turn ' : 'Turned ').count($toAdvert).' books without an EPUB back into adverts.');
        }
        if ($noFile) {
            $this->line('No EPUB for: '.implode(', ', array_slice($noFile, 0, 30)).(count($noFile) > 30 ? ' …' : ''));
        }

        return self::SUCCESS;
    }
}
