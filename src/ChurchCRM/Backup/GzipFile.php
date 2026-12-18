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
            if ($source !== false) {
                fclose($source);
            }
            if ($destination !== false) {
                gzclose($destination);
                @unlink($destinationPath);
            }
            throw new GzipException('Unable to open files to compress ' . $sourcePath);
        }

        $destinationClosed = false;
        $succeeded = false;
        try {
            while (!feof($source)) {
                $chunk = fread($source, self::WRITE_CHUNK_BYTES);
                if ($chunk === false || gzwrite($destination, $chunk) !== strlen($chunk)) {
                    throw new GzipException('Failed to compress ' . $sourcePath);
                }
            }
            $destinationClosed = true;
            if (!gzclose($destination)) {
                throw new GzipException('Failed to finalize compressed file ' . $destinationPath);
            }
            $succeeded = true;
        } finally {
            fclose($source);
            if (!$destinationClosed) {
                gzclose($destination);
            }
            if (!$succeeded) {
                @unlink($destinationPath);
            }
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
            // gzread() returns partial data for a truncated file; the inflate status does not.
            // A gzip file may hold several members, each needing its own context.
            $context = null;
            $pending = '';
            $members = 0;
            while (true) {
                if ($pending === '') {
                    $pending = fread($source, self::READ_CHUNK_BYTES);
                    if ($pending === false) {
                        throw new GzipException('Failed to read ' . $sourcePath);
                    }
                    if ($pending === '') {
                        break;
                    }
                }
                $context ??= inflate_init(ZLIB_ENCODING_GZIP);
                $consumedBefore = inflate_get_read_len($context);
                $data = @inflate_add($context, $pending);
                if ($data === false || fwrite($destination, $data) !== strlen($data)) {
                    throw new GzipException('Failed to decompress ' . $sourcePath);
                }
                if (inflate_get_status($context) === ZLIB_STREAM_END) {
                    $pending = substr($pending, inflate_get_read_len($context) - $consumedBefore);
                    $context = null;
                    $members++;
                } else {
                    $pending = '';
                }
            }
            if ($context !== null || $members === 0) {
                throw new GzipException('Incomplete gzip file ' . $sourcePath);
            }
        } finally {
            fclose($source);
            fclose($destination);
        }
    }
}
