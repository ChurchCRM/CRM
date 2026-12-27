<?php

declare(strict_types=1);

use ChurchCRM\Backup\GzipException;
use ChurchCRM\Backup\GzipFile;
use Tester\Assert;

require_once dirname(__DIR__, 2) . '/bootstrap.php';

$dir = sys_get_temp_dir() . '/crm-gzip-' . bin2hex(random_bytes(6));
mkdir($dir, 0700);

try {
    // Larger than the memory allowed to the round trip, so loading a whole file would show
    $handle = fopen("$dir/source.sql", 'wb');
    for ($i = 0; $i < 256; $i++) {
        fwrite($handle, str_repeat("INSERT INTO t VALUES ($i);\n", 1000) . bin2hex(random_bytes(20000)));
    }
    fclose($handle);
    Assert::true(filesize("$dir/source.sql") > 12 * 1024 * 1024);

    memory_reset_peak_usage();
    $before = memory_get_usage();
    GzipFile::compress("$dir/source.sql", "$dir/source.sql.gz");
    GzipFile::decompress("$dir/source.sql.gz", "$dir/restored.sql");
    Assert::true(memory_get_peak_usage() - $before < 10 * 1024 * 1024);

    Assert::same(hash_file('sha256', "$dir/source.sql"), hash_file('sha256', "$dir/restored.sql"));
    Assert::true(filesize("$dir/source.sql.gz") < filesize("$dir/source.sql"));

    // Concatenated members, with boundaries both inside and across read chunks
    $parts = ['first', bin2hex(random_bytes(40000)), '', 'last'];
    file_put_contents("$dir/members.sql.gz", implode('', array_map(gzencode(...), $parts)));
    GzipFile::decompress("$dir/members.sql.gz", "$dir/members.sql");
    Assert::same(implode('', $parts), file_get_contents("$dir/members.sql"));

    $compressed = file_get_contents("$dir/source.sql.gz");
    file_put_contents("$dir/truncated.sql.gz", substr($compressed, 0, intdiv(strlen($compressed), 2)));
    file_put_contents("$dir/garbage.sql.gz", 'not a gzip file');
    file_put_contents("$dir/empty.sql.gz", '');
    file_put_contents("$dir/trailing.sql.gz", gzencode('first') . 'not a member');
    file_put_contents("$dir/cut-member.sql.gz", gzencode('first') . substr(gzencode('second'), 0, 12));
    foreach (['truncated', 'garbage', 'empty', 'trailing', 'cut-member'] as $bad) {
        Assert::exception(
            fn () => GzipFile::decompress("$dir/$bad.sql.gz", "$dir/$bad.sql"),
            GzipException::class,
        );
    }
} finally {
    array_map(unlink(...), glob("$dir/*"));
    rmdir($dir);
}
