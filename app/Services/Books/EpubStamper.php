<?php

namespace App\Services\Books;

use RuntimeException;
use ZipArchive;

/**
 * Makes a personal copy of an EPUB for one buyer (Clive, Dec 2026): a licence page with the
 * buyer's name, email and order number goes first in the book, and the same details go in
 * the book's rights metadata. This is "social DRM": it does not stop copying, but every
 * shared copy shows who it was sold to.
 */
class EpubStamper
{
    public const LICENCE_FILE = 'wwa-licence.xhtml';

    /**
     * @return string path of the stamped temporary copy (caller deletes it)
     */
    public function stamp(string $sourcePath, array $buyer): string
    {
        $target = tempnam(sys_get_temp_dir(), 'epub-');
        if ($target === false || ! copy($sourcePath, $target)) {
            throw new RuntimeException('Could not copy the EPUB.');
        }

        $zip = new ZipArchive();
        if ($zip->open($target) !== true) {
            @unlink($target);
            throw new RuntimeException('Not a valid EPUB file.');
        }

        try {
            $opfPath = $this->opfPath($zip);
            $opf = $zip->getFromName($opfPath);
            if ($opf === false) {
                throw new RuntimeException('EPUB package file missing.');
            }

            $dir = str_contains($opfPath, '/') ? substr($opfPath, 0, strrpos($opfPath, '/') + 1) : '';
            $notice = $this->noticeText($buyer);

            $zip->addFromString($dir.self::LICENCE_FILE, $this->licencePage($buyer, $notice));
            $zip->addFromString($opfPath, $this->patchOpf($opf, $notice));
        } finally {
            $zip->close();
        }

        return $target;
    }

    public function noticeText(array $buyer): string
    {
        return sprintf(
            'Licensed to %s (%s), order %s, %s. Sold by %s through Worldwide Adverts. For personal use only: do not copy, share or resell.',
            $buyer['name'] ?: 'the buyer',
            $buyer['email'] ?: 'no email',
            $buyer['order'] ?? '-',
            $buyer['date'] ?? date('j F Y'),
            $buyer['seller'] ?? 'Worldwide Adverts'
        );
    }

    private function opfPath(ZipArchive $zip): string
    {
        $container = $zip->getFromName('META-INF/container.xml');
        if ($container && preg_match('/full-path="([^"]+)"/', $container, $m)) {
            return $m[1];
        }
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            if (str_ends_with(strtolower($name), '.opf')) {
                return $name;
            }
        }
        throw new RuntimeException('EPUB package file not found.');
    }

    private function patchOpf(string $opf, string $notice): string
    {
        if (str_contains($opf, self::LICENCE_FILE)) {
            return $opf;
        }

        $rights = '<dc:rights>'.$this->e($notice).'</dc:rights>';
        $opf = preg_replace('#<dc:rights>.*?</dc:rights>#s', '', $opf);
        $opf = preg_replace('#</metadata>#', $rights.'</metadata>', $opf, 1);

        $item = '<item id="wwa-licence" href="'.self::LICENCE_FILE.'" media-type="application/xhtml+xml"/>';
        $opf = preg_replace('#</manifest>#', $item.'</manifest>', $opf, 1);

        // Right after the cover page if the book starts with one, otherwise first.
        $ref = '<itemref idref="wwa-licence"/>';
        if (preg_match('#<spine[^>]*>\s*(<itemref[^>]*idref="cover[^"]*"[^>]*/>)#', $opf, $m)) {
            return str_replace($m[1], $m[1].$ref, $opf);
        }

        return preg_replace('#(<spine[^>]*>)#', '$1'.$ref, $opf, 1);
    }

    private function licencePage(array $buyer, string $notice): string
    {
        $rows = [
            'Licensed to' => $buyer['name'] ?: '-',
            'Email' => $buyer['email'] ?: '-',
            'Order' => $buyer['order'] ?? '-',
            'Date' => $buyer['date'] ?? date('j F Y'),
            'Sold by' => $buyer['seller'] ?? 'Worldwide Adverts',
        ];
        $list = '';
        foreach ($rows as $label => $value) {
            $list .= '<p><strong>'.$this->e($label).':</strong> '.$this->e((string) $value).'</p>';
        }

        return '<?xml version="1.0" encoding="UTF-8"?>'."\n"
            .'<!DOCTYPE html><html xmlns="http://www.w3.org/1999/xhtml" lang="en"><head><title>Licence</title></head><body>'
            .'<h2>Your personal copy</h2>'.$list
            .'<p>'.$this->e($notice).'</p>'
            .'</body></html>';
    }

    private function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }
}
