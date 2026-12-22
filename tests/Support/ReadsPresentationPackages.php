<?php

declare(strict_types=1);

namespace Tests\Support;

/**
 * Read a .pptx back without ext-zip.
 *
 * `ext-zip` is NOT INSTALLED ON THE TARGET HOST, which is why ZipPackage
 * writes the archive by hand in the first place (ADR-023). A test that used
 * ZipArchive to check the output would pass here and prove nothing about the
 * machine the file is actually produced on - so the archive is read the same
 * way it is written: from its local file headers.
 *
 * Shared rather than copied, because two suites now assert on slide text and
 * one rule, one implementation (CLAUDE.md architecture rule 14) applies to
 * test support as much as to application code.
 */
trait ReadsPresentationPackages
{
    /**
     * The visible text of a .pptx, taken from its slide parts.
     */
    protected function pptxText(string $bytes): string
    {
        $text = '';

        foreach ($this->zipEntries($bytes) as $name => $contents) {
            if (str_starts_with($name, 'ppt/slides/slide')) {
                // The separator matters: without it two adjacent runs join
                // into one word and a substring assertion passes or fails for
                // the wrong reason.
                $text .= strip_tags(str_replace('</a:t>', '</a:t> ', $contents));
            }
        }

        return html_entity_decode($text, ENT_QUOTES | ENT_XML1, 'UTF-8');
    }

    /**
     * Every entry in the archive, by served path.
     *
     * ZipPackage deflates where zlib is present and STORES the entry where it
     * is not, so both methods are handled: method 8 is deflate, method 0 is
     * stored.
     *
     * @return array<string, string>
     */
    protected function zipEntries(string $bytes): array
    {
        $entries = [];
        $offset = 0;

        while (($position = strpos($bytes, "PK\x03\x04", $offset)) !== false) {
            $header = unpack(
                'vversion/vflags/vmethod/vtime/vdate/Vcrc/Vcsize/Vusize/vnamelen/vextralen',
                substr($bytes, $position + 4, 26),
            );

            if ($header === false) {
                break;
            }

            $name = substr($bytes, $position + 30, $header['namelen']);
            $dataAt = $position + 30 + $header['namelen'] + $header['extralen'];
            $raw = substr($bytes, $dataAt, $header['csize']);

            $entries[$name] = $header['method'] === 8 ? (string) gzinflate($raw) : $raw;
            $offset = $dataAt + $header['csize'];
        }

        return $entries;
    }
}
