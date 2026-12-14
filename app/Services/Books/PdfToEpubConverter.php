<?php

namespace App\Services\Books;

use RuntimeException;
use Symfony\Component\Process\Process;
use ZipArchive;

/**
 * Turns a text PDF into a simple reflowable EPUB 3 (cover, contents, the text in sections).
 * Needs the `pdftotext` tool (poppler). Layout, tables and pictures inside the PDF are not
 * kept: the result is the book's text, which suits the plain-text ebooks from bookwritting.com.
 */
class PdfToEpubConverter
{
    private const PAGES_PER_SECTION = 12;

    public function __construct(private string $pdftotext = 'pdftotext') {}

    /**
     * @return int number of characters of text in the book (0 = the PDF had no text)
     */
    public function convert(string $pdfPath, string $epubPath, string $title, string $author, ?string $coverPath = null, string $language = 'en'): int
    {
        // pdftotext marks each page break with \f, which is used to split the book into parts.
        $process = new Process([$this->pdftotext, '-enc', 'UTF-8', '-eol', 'unix', $pdfPath, '-']);
        $process->setTimeout(120);
        $process->run();
        if (! $process->isSuccessful()) {
            throw new RuntimeException('pdftotext failed: '.trim($process->getErrorOutput()));
        }

        $text = $this->cleanUtf8($process->getOutput());
        $pages = array_values(array_filter(array_map('trim', explode("\f", $text)), fn ($p) => $p !== ''));
        $length = array_sum(array_map('mb_strlen', $pages));
        if ($length === 0) {
            return 0;
        }

        $sections = array_chunk($pages, self::PAGES_PER_SECTION);
        $this->writeEpub($epubPath, $title, $author, $language, $sections, $coverPath);

        return $length;
    }

    private function writeEpub(string $epubPath, string $title, string $author, string $language, array $sections, ?string $coverPath): void
    {
        @unlink($epubPath);
        $zip = new ZipArchive();
        if ($zip->open($epubPath, ZipArchive::CREATE) !== true) {
            throw new RuntimeException('Could not create '.$epubPath);
        }

        // The mimetype entry must be first and stored uncompressed.
        $zip->addFromString('mimetype', 'application/epub+zip');
        $zip->setCompressionName('mimetype', ZipArchive::CM_STORE);
        $zip->addFromString('META-INF/container.xml', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<container version="1.0" xmlns="urn:oasis:names:tc:opendocument:xmlns:container">'
            .'<rootfiles><rootfile full-path="OEBPS/content.opf" media-type="application/oebps-package+xml"/></rootfiles></container>');

        $manifest = [];
        $spine = [];
        $navItems = [];

        $hasCover = $coverPath && is_file($coverPath);
        if ($hasCover) {
            $ext = strtolower(pathinfo($coverPath, PATHINFO_EXTENSION)) === 'png' ? 'png' : 'jpg';
            $mime = $ext === 'png' ? 'image/png' : 'image/jpeg';
            $zip->addFile($coverPath, 'OEBPS/cover.'.$ext);
            $manifest[] = '<item id="cover-image" href="cover.'.$ext.'" media-type="'.$mime.'" properties="cover-image"/>';
            $zip->addFromString('OEBPS/cover.xhtml', $this->page('Cover',
                '<div style="text-align:center"><img src="cover.'.$ext.'" alt="'.$this->e($title).'" style="max-width:100%;max-height:100%"/></div>'));
            $manifest[] = '<item id="cover" href="cover.xhtml" media-type="application/xhtml+xml"/>';
            $spine[] = '<itemref idref="cover"/>';
        }

        $zip->addFromString('OEBPS/title.xhtml', $this->page($title,
            '<h1>'.$this->e($title).'</h1><p>'.$this->e($author).'</p>'));
        $manifest[] = '<item id="title" href="title.xhtml" media-type="application/xhtml+xml"/>';
        $spine[] = '<itemref idref="title"/>';

        $count = count($sections);
        foreach ($sections as $i => $pages) {
            $n = $i + 1;
            $label = $count > 1 ? 'Part '.$n : $title;
            $body = $count > 1 ? '<h2>'.$this->e($label).'</h2>' : '';
            foreach ($pages as $page) {
                $body .= $this->paragraphs($page);
            }
            $file = sprintf('part-%03d.xhtml', $n);
            $zip->addFromString('OEBPS/'.$file, $this->page($label, $body));
            $manifest[] = '<item id="part'.$n.'" href="'.$file.'" media-type="application/xhtml+xml"/>';
            $spine[] = '<itemref idref="part'.$n.'"/>';
            $navItems[] = '<li><a href="'.$file.'">'.$this->e($label).'</a></li>';
        }

        $zip->addFromString('OEBPS/nav.xhtml', '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<!DOCTYPE html><html xmlns="http://www.w3.org/1999/xhtml" xmlns:epub="http://www.idpf.org/2007/ops" lang="'.$this->e($language).'">'
            .'<head><title>Contents</title></head><body><nav epub:type="toc" id="toc"><h1>Contents</h1><ol>'
            .implode('', $navItems).'</ol></nav></body></html>');
        $manifest[] = '<item id="nav" href="nav.xhtml" media-type="application/xhtml+xml" properties="nav"/>';

        $id = 'urn:uuid:'.$this->uuidFrom($title.'|'.$author);
        $zip->addFromString('OEBPS/content.opf', '<?xml version="1.0" encoding="UTF-8"?>'
            .'<package xmlns="http://www.idpf.org/2007/opf" version="3.0" unique-identifier="bookid" xml:lang="'.$this->e($language).'">'
            .'<metadata xmlns:dc="http://purl.org/dc/elements/1.1/">'
            .'<dc:identifier id="bookid">'.$id.'</dc:identifier>'
            .'<dc:title>'.$this->e($title).'</dc:title>'
            .'<dc:creator>'.$this->e($author).'</dc:creator>'
            .'<dc:language>'.$this->e($language).'</dc:language>'
            .'<meta property="dcterms:modified">'.gmdate('Y-m-d\TH:i:s\Z').'</meta>'
            .($hasCover ? '<meta name="cover" content="cover-image"/>' : '')
            .'</metadata><manifest>'.implode('', $manifest).'</manifest>'
            .'<spine>'.implode('', $spine).'</spine></package>');

        $zip->close();
    }

    /** Joins the PDF's wrapped lines back into paragraphs. */
    private function paragraphs(string $page): string
    {
        $html = '';
        foreach (preg_split("/\n\s*\n/", $page) as $block) {
            $lines = array_filter(array_map('trim', explode("\n", $block)), fn ($l) => $l !== '');
            if (! $lines) {
                continue;
            }
            $joined = '';
            foreach ($lines as $line) {
                if ($joined !== '' && str_ends_with($joined, '-') && preg_match('/^\p{Ll}/u', $line)) {
                    $joined = substr($joined, 0, -1).$line; // re-join a hyphenated word
                } else {
                    $joined .= ($joined === '' ? '' : ' ').$line;
                }
            }
            if (preg_match('/^\d{1,4}$/', $joined)) {
                continue; // a lone page number
            }
            $html .= '<p>'.$this->e($joined).'</p>';
        }

        return $html;
    }

    private function page(string $title, string $body): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<!DOCTYPE html><html xmlns="http://www.w3.org/1999/xhtml" lang="en"><head><title>'.$this->e($title).'</title>'
            .'<style>body{font-family:serif;line-height:1.5;margin:0 5%}p{margin:0 0 .8em;text-align:justify}h1,h2{text-align:center}</style>'
            .'</head><body>'.$body.'</body></html>';
    }

    private function cleanUtf8(string $text): string
    {
        $text = mb_convert_encoding($text, 'UTF-8', 'UTF-8');
        // Drop control characters XHTML does not allow (keep tab, newline and the page break).
        return preg_replace('/[\x00-\x08\x0B\x0E-\x1F\x7F]/u', '', $text) ?? '';
    }

    private function uuidFrom(string $seed): string
    {
        $h = md5($seed);

        return sprintf('%s-%s-5%s-%s-%s', substr($h, 0, 8), substr($h, 8, 4), substr($h, 13, 3), substr($h, 16, 4), substr($h, 20, 12));
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
