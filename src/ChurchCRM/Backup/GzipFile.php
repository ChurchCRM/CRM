<?php

namespace ChurchCRM\Backup;

/**
 * Gzip compression and decompression in fixed-size chunks, so memory use does not grow with the file.
 */
class GzipFile
{
    private const int WRITE_CHUNK_BYTES = 65536;

    // Small, because one compressed chunk can inflate to about a thousand times its size
    private const int READ_CHUNK_BYTES = 8192;

    public static function compress(string $sourcePath, string $destinationPath): void
    {
        $source = fopen($sourcePath, 'rb');
        $destination = gzopen($destinationPath, 'wb6');
        if ($source === false || $destination === false) {
            throw new GzipException('Unable to open files to compress ' . $sourcePath);
        }

        try {
            while (!feof($source)) {
                $chunk = fread($source, self::WRITE_CHUNK_BYTES);
                if ($chunk === false || gzwrite($destination, $chunk) !== strlen($chunk)) {
                    throw new GzipException('Failed to compress ' . $sourcePath);
                }
            }
        } finally {
            fclose($source);
            gzclose($destination);
        }
    }

    /**
     * @throws GzipException when the source is not a complete gzip stream
     */
    public static function decompress(string $sourcePath, string $destinationPath): void
    {
        $source = fopen($sourcePath, 'rb');
        $destination = fopen($destinationPath, 'wb');
        if ($source === false || $destination === false) {
            throw new GzipException('Unable to open files to decompress ' . $sourcePath);
        }

        try {
            // gzread() returns partial data for a truncated file; the inflate status does not
            $context = inflate_init(ZLIB_ENCODING_GZIP);
            while (inflate_get_status($context) !== ZLIB_STREAM_END) {
                $chunk = fread($source, self::READ_CHUNK_BYTES);
                if ($chunk === false || $chunk === '') {
                    throw new GzipException('Incomplete gzip file ' . $sourcePath);
                }
                $data = @inflate_add($context, $chunk);
                if ($data === false || fwrite($destination, $data) !== strlen($data)) {
                    throw new GzipException('Failed to decompress ' . $sourcePath);
                }
            }
        } finally {
            fclose($source);
            fclose($destination);
        }
    }
}
