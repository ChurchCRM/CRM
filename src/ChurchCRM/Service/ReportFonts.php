<?php

namespace ChurchCRM\Service;

use Mpdf\Config\FontVariables;
use Mpdf\Language\LanguageToFont;
use Mpdf\Language\LanguageToFontInterface;

/**
 * The fonts PDF reports use. Each locale in locales.json names its mPDF font family (`pdfFont`);
 * the release ships exactly those families plus the DejaVu families the templates' generic
 * sans-serif, serif and monospace resolve to. mPDF's own font choice for a language or script
 * is kept when that font ships, and text in any other script falls back to the base font.
 */
final class ReportFonts implements LanguageToFontInterface
{
    public const string BASE = 'dejavusanscondensed';

    private const array GENERIC = [self::BASE, 'dejavuserifcondensed', 'dejavusansmono'];

    /** @var array<string, string> primary language subtag => named family */
    private array $named = [];

    /** @var array<string, array<string, mixed>> */
    private array $fontData;

    private readonly LanguageToFont $mpdf;

    public function __construct()
    {
        foreach (LocaleService::getSupportedLocales() as $locale) {
            $this->named[self::language((string) $locale['locale'])] = (string) $locale['pdfFont'];
        }
        $this->fontData = self::fontData();
        $this->mpdf = new LanguageToFont();
    }

    /**
     * mPDF settings that keep every document to the shipped fonts.
     *
     * @return array<string, mixed>
     */
    public static function config(): array
    {
        return [
            'fontdata' => self::fontData(),
            'backupSubsFont' => [self::BASE],
            'backupSIPFont' => '',
            'languageToFont' => new self(),
        ];
    }

    /**
     * mPDF's font table cut to the shipped families.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function fontData(): array
    {
        $families = array_merge(self::GENERIC, array_column(LocaleService::getSupportedLocales(), 'pdfFont'));
        $data = array_intersect_key((new FontVariables())->getDefaults()['fontdata'], array_flip($families));
        // Sun-ExtB (supplementary-plane CJK such as 𠮷) would add about 9.5 MB to the compressed release, so those rare
        // characters print blank in PDF reports by design.
        unset($data['sun-exta']['sip-ext']);

        return $data;
    }

    /**
     * The font files the release ships, relative to mPDF's ttfonts directory.
     *
     * @return string[]
     */
    public static function files(): array
    {
        $files = [];
        foreach (self::fontData() as $font) {
            foreach (['R', 'B', 'I', 'BI'] as $style) {
                if (isset($font[$style])) {
                    $files[] = (string) $font[$style];
                }
            }
        }

        return array_values(array_unique($files));
    }

    /** @return array{0: bool, 1: string} */
    public function getLanguageOptions($llcc, $adobeCJK)
    {
        [$coreSuitable, $font] = $this->mpdf->getLanguageOptions($llcc, $adobeCJK);
        if ($font === '') {
            return [$coreSuitable, $font];
        }
        $font = $this->named[self::language((string) $llcc)] ?? $font;

        return [$coreSuitable, isset($this->fontData[$font]) ? $font : self::BASE];
    }

    private static function language(string $tag): string
    {
        return strtolower(preg_split('/[-_]/', $tag)[0]);
    }
}
