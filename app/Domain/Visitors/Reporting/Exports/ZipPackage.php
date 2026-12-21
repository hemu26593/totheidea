<?php

declare(strict_types=1);

namespace App\Domain\Visitors\Reporting\Exports;

/**
 * A minimal, dependency-free, deterministic ZIP writer.
 *
 * WHY NOT ZipArchive. ext-zip is common on shared hosting but is NOT
 * guaranteed, and the brief asks for an export approach compatible with the
 * existing hosting and for every extension it adds to be documented. This adds
 * none: it writes the archive bytes directly, uses ext-zlib's gzdeflate() when
 * that function exists and stores entries uncompressed when it does not, so a
 * .pptx is produced on a PHP build with no optional extensions at all. The
 * only cost of a missing zlib is a larger file.
 *
 * WHY NOT A LIBRARY. The alternative is PhpPresentation, which brings its own
 * tree and a writer for features this report does not use, in order to emit
 * the same twelve XML parts. CLAUDE.md rule 12 asks that each dependency be
 * justified rather than assumed, and the same reasoning that kept
 * SimplePdfDocument dependency-free applies here. The parts are built from
 * strings that are entirely under our control.
 *
 * DETERMINISTIC. Every entry carries the same fixed DOS timestamp - the
 * epoch's 1 January 1980 - so the same report produces byte-identical output
 * every time. That is what makes the stored checksum meaningful: a mismatch
 * means the file changed, not that it was rebuilt on a different afternoon.
 *
 * WHAT THIS IS NOT: it is not a general archive library and must not grow into
 * one. No ZIP64, no encryption, no directory entries, no reading. Office Open
 * XML needs none of those, and an OOXML part is comfortably under the 4 GB
 * where ZIP64 starts to matter.
 */
class ZipPackage
{
    /** PKWARE's "deflated" method. */
    private const METHOD_DEFLATE = 8;

    /** PKWARE's "stored" method - no compression. */
    private const METHOD_STORE = 0;

    /** 1 January 1980, as DOS packs a date: (1980-1980)<<9 | 1<<5 | 1. */
    private const DOS_DATE = 0x0021;

    private const DOS_TIME = 0x0000;

    /** @var array<string, string> published path => contents */
    private array $entries = [];

    /**
     * Add one part. Adding the same path twice replaces it rather than writing
     * two entries, because an archive with a duplicated name is a file whose
     * meaning depends on which reader opens it.
     */
    public function add(string $path, string $contents): void
    {
        $this->entries[ltrim($path, '/')] = $contents;
    }

    /**
     * The finished archive.
     */
    public function render(): string
    {
        $local = '';
        $central = '';
        $offset = 0;

        // Sorted, so the order never depends on the order the builder happened
        // to add parts in. [Content_Types].xml sorts first naturally, which is
        // also where readers expect it.
        $paths = array_keys($this->entries);
        sort($paths);

        foreach ($paths as $path) {
            $contents = $this->entries[$path];
            $crc = crc32($contents);
            $uncompressed = strlen($contents);

            [$method, $payload] = $this->compress($contents);
            $compressed = strlen($payload);

            // Built in pieces rather than with one long format string: the
            // field widths change partway through, and a single format string
            // that happened to total the right number of bytes would be much
            // harder to check against the specification.
            //
            //   signature, version needed (2.0), flags, method
            //   modification time, modification date
            //   crc-32, compressed size, uncompressed size
            //   file name length, extra field length
            $header = pack('Vvvv', 0x04034B50, 20, 0, $method)
                .pack('vv', self::DOS_TIME, self::DOS_DATE)
                .pack('VVV', $crc, $compressed, $uncompressed)
                .pack('vv', strlen($path), 0)
                .$path;

            $local .= $header.$payload;

            $central .= pack('Vvvvv', 0x02014B50, 20, 20, 0, $method)
                .pack('vv', self::DOS_TIME, self::DOS_DATE)
                .pack('VVV', $crc, $compressed, $uncompressed)
                .pack('vvvvv', strlen($path), 0, 0, 0, 0)
                .pack('VV', 0, $offset)
                .$path;

            $offset += strlen($header) + $compressed;
        }

        $count = count($paths);

        $end = pack(
            'VvvvvVVv',
            0x06054B50,         // end of central directory signature
            0,                  // this disk
            0,                  // disk with the central directory
            $count,
            $count,
            strlen($central),
            $offset,
            0,                  // comment length
        );

        return $local.$central.$end;
    }

    /**
     * Raw deflate where available, stored otherwise.
     *
     * gzdeflate() is ext-zlib, which every mainstream PHP build enables and
     * Composer's own installer already relies on - but relying on it here
     * would mean a build without it produces no file at all, and a slightly
     * larger .pptx is a far better outcome than that. Both branches produce a
     * valid archive.
     *
     * @return array{0: int, 1: string}
     */
    private function compress(string $contents): array
    {
        if ($contents === '' || ! function_exists('gzdeflate')) {
            return [self::METHOD_STORE, $contents];
        }

        $deflated = gzdeflate($contents, 9);

        if ($deflated === false || strlen($deflated) >= strlen($contents)) {
            return [self::METHOD_STORE, $contents];
        }

        return [self::METHOD_DEFLATE, $deflated];
    }
}
