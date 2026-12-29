<?php

declare(strict_types=1);

use ChurchCRM\dto\SystemConfig;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\Service\LocaleService;
use ChurchCRM\Service\MpdfRenderer;
use ChurchCRM\Service\ReportFonts;
use Tester\Assert;
use Tester\Environment;

require dirname(__DIR__, 3) . '/bootstrap.php';

// mPDF writes its shared font cache non-atomically; parallel test processes must not build it at once.
Environment::lock('mpdf-font-cache', sys_get_temp_dir());

SystemURLs::init('', [], APP_ROOT);
SystemConfig::init([], false);

$fontData = ReportFonts::fontData();
foreach (LocaleService::getSupportedLocales() as $name => $locale) {
    Assert::true(isset($fontData[$locale['pdfFont'] ?? '']), $name . ' names a font mPDF knows');
}
foreach (ReportFonts::files() as $file) {
    Assert::true(is_file(APP_ROOT . '/vendor/mpdf/mpdf/ttfonts/' . $file), $file . ' exists');
}
Assert::false(in_array('Sun-ExtB.ttf', ReportFonts::files(), true));
Assert::false(in_array('Aegyptus.otf', ReportFonts::files(), true));
Assert::false(isset($fontData['sun-exta']['sip-ext']));
Assert::same('', ReportFonts::config()['backupSIPFont']);

$fonts = new ReportFonts();
Assert::same('', $fonts->getLanguageOptions('en', false)[1]);
Assert::same('unbatang', $fonts->getLanguageOptions('ko', false)[1]);
Assert::same('sun-exta', $fonts->getLanguageOptions('zh-TW', false)[1]);
Assert::same('xbriyaz', $fonts->getLanguageOptions('ar', false)[1]);
Assert::same(ReportFonts::BASE, $fonts->getLanguageOptions('tl', false)[1]);
Assert::same(ReportFonts::BASE, $fonts->getLanguageOptions('und-Egyp', false)[1]);
Assert::same(ReportFonts::BASE, $fonts->getLanguageOptions('bo', false)[1]);

// A font directory holding only the shipped files: reaching for any other font fails the render.
$shipped = sys_get_temp_dir() . '/churchcrm-report-fonts-' . bin2hex(random_bytes(6));
mkdir($shipped);
try {
    foreach (ReportFonts::files() as $file) {
        symlink(APP_ROOT . '/vendor/mpdf/mpdf/ttfonts/' . $file, $shipped . '/' . $file);
    }
    $document = MpdfRenderer::createDocument([
        'mode' => 'utf-8',
        'fontDir' => [$shipped],
        'autoScriptToLang' => true,
        'autoLangToFont' => true,
        'useSubstitutions' => true,
    ]);
    $document->WriteHTML('<html lang="en"><body style="font-family: serif">Église <b>王小明</b> 김민준 山田 𠀋 القاهرة שלום हिन्दी ไทย ሰላም 𓀀 ༀ <code>mono</code></body></html>');
    Assert::same('%PDF-', substr($document->Output('', 'S'), 0, 5));
} finally {
    array_map(unlink(...), glob($shipped . '/*'));
    rmdir($shipped);
}
