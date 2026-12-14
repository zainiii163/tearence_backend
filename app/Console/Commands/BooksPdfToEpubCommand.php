<?php

namespace App\Console\Commands;

use App\Services\Books\PdfToEpubConverter;
use Illuminate\Console\Command;

/**
 * Converts book PDFs to EPUBs. Input is a JSON manifest: a list of
 * {"slug", "title", "author", "pdf", "cover"} objects (cover optional). Each EPUB is written
 * to <out-dir>/<slug>.epub. Needs pdftotext (config commerce.pdftotext_path).
 */
class BooksPdfToEpubCommand extends Command
{
    protected $signature = 'books:pdf-to-epub
        {manifest : JSON list of books to convert}
        {out-dir : Folder for the EPUB files}
        {--force : Convert again even if the EPUB exists}';

    protected $description = 'Convert book PDFs to EPUB files';

    public function handle(): int
    {
        $items = json_decode((string) @file_get_contents((string) $this->argument('manifest')), true);
        if (! is_array($items)) {
            $this->error('Manifest is missing or not valid JSON.');

            return self::FAILURE;
        }
        $outDir = rtrim((string) $this->argument('out-dir'), '/');
        if (! is_dir($outDir) && ! mkdir($outDir, 0775, true)) {
            $this->error("Cannot create {$outDir}");

            return self::FAILURE;
        }

        $converter = new PdfToEpubConverter((string) config('commerce.pdftotext_path', 'pdftotext'));
        $done = $skipped = $failed = 0;
        $problems = [];

        foreach ($items as $item) {
            $slug = (string) ($item['slug'] ?? '');
            $pdf = (string) ($item['pdf'] ?? '');
            $out = $outDir.'/'.$slug.'.epub';
            if ($slug === '' || ! is_file($pdf)) {
                $failed++;
                $problems[] = [$slug ?: '?', 'PDF not found'];
                continue;
            }
            if (is_file($out) && ! $this->option('force')) {
                $skipped++;
                continue;
            }
            try {
                $chars = $converter->convert($pdf, $out, (string) ($item['title'] ?? $slug), (string) ($item['author'] ?? ''), $item['cover'] ?? null);
                if ($chars < 500) {
                    @unlink($out);
                    $failed++;
                    $problems[] = [$slug, $chars === 0 ? 'PDF has no text (scanned?)' : "only {$chars} characters of text"];
                    continue;
                }
                $done++;
            } catch (\Throwable $e) {
                $failed++;
                $problems[] = [$slug, $e->getMessage()];
            }
        }

        $this->info("Converted {$done}, already done {$skipped}, failed {$failed}.");
        if ($problems) {
            $this->table(['Book', 'Problem'], $problems);
        }

        return self::SUCCESS;
    }
}
