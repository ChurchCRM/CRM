<?php

namespace ChurchCRM\dto;

use ChurchCRM\data\Countries;
use ChurchCRM\data\Country;
use ChurchCRM\model\ChurchCRM\UserSetting;
use ChurchCRM\Service\LocaleService;

class LocaleInfo
{
    private const array MESSAGES_FALLBACK = ['en_US.UTF-8', 'en_US.utf8', 'en_GB.UTF-8', 'en_GB.utf8'];

    public $systemLocale;
    public $locale;
    public $language;
    public $country;
    public $dataTables;
    private $name;
    private $localeCode;
    private $localeConfig;
    
    /**
     * Static cache for translation data from locale-stats.json
     * Loaded once per request/session since file doesn't change
     * @var array<int, array<string, mixed>>|null
     */
    private static $translationDataCache = null;

    /**
     * @param UserSetting|string|null $userLocale a staff account's `ui.locale` setting, or a member's language
     */
    public function __construct($locale, $userLocale)
    {
        if ($userLocale instanceof UserSetting) {
            $userLocale = $userLocale->getValue();
        }

        $catalog = [];
        foreach (LocaleService::getSupportedLocales() as $name => $config) {
            $catalog[$config['locale']] = ['name' => $name] + $config;
        }

        $this->systemLocale = isset($catalog[(string) $locale]) ? (string) $locale : LocaleService::DEFAULT_LOCALE;
        $this->locale = isset($catalog[(string) $userLocale]) ? (string) $userLocale : $this->systemLocale;

        $config = $catalog[$this->locale];
        $this->name = $config['name'];
        unset($config['name']);
        $this->language = $config['languageCode'];
        $this->country = $config['countryCode'];
        $this->dataTables = $config['dataTables'] ?? null;
        $this->localeCode = $config['localeCode'];
        $this->localeConfig = $config;
    }

    /**
     * GNU gettext reads the catalog named by LANGUAGE but ignores LANGUAGE while LC_MESSAGES is C/POSIX
     * (C.UTF-8 included). A host without this OS locale would show every string in English, so LC_MESSAGES
     * moves to an installed English UTF-8 locale instead.
     *
     * @return string|false the OS locale now in effect, or false when this host does not have it
     */
    public function activate(): string|false
    {
        putenv('LANGUAGE=' . $this->locale);
        $set = setlocale(LC_ALL, $this->locale . '.UTF-8', $this->locale . '.utf8', $this->locale);
        if ($set === false) {
            setlocale(LC_MESSAGES, ...self::MESSAGES_FALLBACK);
        }

        return $set;
    }

    /**
     * Whether a language without its own OS locale can still show its translations through the
     * LC_MESSAGES fallback in activate().
     */
    public static function hasMessagesFallback(): bool
    {
        $previous = setlocale(LC_MESSAGES, '0');
        $fallback = setlocale(LC_MESSAGES, ...self::MESSAGES_FALLBACK);
        if ($previous !== false) {
            setlocale(LC_MESSAGES, $previous);
        }

        return $fallback !== false;
    }

    /**
     * @return mixed
     */
    public function getSystemLocale()
    {
        return $this->systemLocale;
    }

    /**
     * @return string
     */
    public function getName()
    {
        return $this->name;
    }

    /**
     * @return string
     */
    public function getLocaleCode()
    {
        return $this->localeCode;
    }

    public function getLocale()
    {
        return $this->locale;
    }

    public function getShortLocale(): string
    {
        return substr($this->getLocale(), 0, 2);
    }

    public function getLanguageCode()
    {
        return $this->language;
    }

    public function getDataTables()
    {
        return $this->dataTables;
    }

    /** BCP 47 tag (`en-US`), for `Intl`-style APIs, mPDF and the `lang` attribute. */
    public function getLanguageTag(): string
    {
        return str_replace('_', '-', $this->locale);
    }

    /**
     * The locale keys every page shell hands to `window.CRM`.
     *
     * @return array<string, mixed>
     */
    public function getClientConfig(): array
    {
        return [
            'lang' => $this->getLanguageCode(),
            'isRTL' => $this->isRTL(),
            'systemLocale' => $this->getSystemLocale(),
            'locale' => $this->getLocale(),
            'shortLocale' => $this->getShortLocale(),
        ];
    }

    /**
     * Convert ISO-8859-1 bytes returned by localeconv() on non-UTF-8 OS locales
     * (for example, 0xA0 non-breaking space in fr_FR) into valid UTF-8 so JSON
     * serialization and input validation stay consistent.
     *
     * @param array<string, mixed> $localeInfo
     * @return array<string, mixed>
     */
    public static function normalizeLocaleStrings(array $localeInfo): array
    {
        foreach ($localeInfo as $key => $value) {
            if (is_string($value) && $value !== '' && !mb_check_encoding($value, 'UTF-8')) {
                $localeInfo[$key] = mb_convert_encoding($value, 'UTF-8', 'ISO-8859-1');
            }
        }

        return $localeInfo;
    }

    /**
     * Get the full locale configuration array for JavaScript
     * @return array<string, mixed>
     */
    public function getLocaleConfigArray(): array
    {
        return $this->localeConfig ?? [];
    }

    /** The country this locale is written for (de_AT is Austria), or null when its code is not in the country list. */
    public function getCountry(): ?Country
    {
        return Countries::getAll()[$this->country] ?? null;
    }

    /**
     * Get lowercase country code for flag icons (e.g., 'us', 'de', 'fr')
     */
    public function getCountryFlagCode(): string
    {
        return strtolower($this->country ?? 'us');
    }

    /**
     * Check if translation completion percentage should be displayed
     * (only for locales not marked with skip_audit)
     */
    public function shouldShowTranslationPercentage(): bool
    {
        // Don't show for locales marked with skip_audit flag (non-translation locales)
        if ($this->localeConfig && isset($this->localeConfig['skip_audit']) && $this->localeConfig['skip_audit'] === true) {
            return false;
        }

        return true;
    }

    /**
     * Get the translation completion percentage from the repository audit.
     * Returns 100 if locale is English or not found.
     */
    public function getTranslationPercentage(): int
    {
        if (!$this->shouldShowTranslationPercentage()) {
            return 100;
        }

        $translationData = self::loadTranslationData();

        foreach ($translationData as $poLocale) {
            if (strtolower($this->localeCode ?? '') === strtolower($poLocale['code'])) {
                return (int) $poLocale['percentage'];
            }
        }

        return 0;
    }

    /**
     * Load translation data from the locale statistics file with static caching
     * File is loaded once per request since it doesn't change during execution
     * Throws exception if file is missing (indicates broken installation)
     * @return array<int, array<string, mixed>>
     */
    private static function loadTranslationData(): array
    {
        // Return cached data if already loaded
        if (self::$translationDataCache !== null) {
            return self::$translationDataCache;
        }

        // Load locale-stats.json - throw exception if missing (broken installation)
        $localeStatsPath = SystemURLs::getDocumentRoot() . '/locale/locale-stats.json';
        $poLocalesFile = file_get_contents($localeStatsPath);
        $poLocales = json_decode($poLocalesFile, true, 512);

        if (!isset($poLocales['result']['languages']) || !is_array($poLocales['result']['languages'])) {
            self::$translationDataCache = [];
            return [];
        }

        self::$translationDataCache = $poLocales['result']['languages'];
        return self::$translationDataCache;
    }

    /**
     * Check if translation badge should be shown (non-English and < 90% complete)
     */
    public function shouldShowTranslationBadge(): bool
    {
        return $this->shouldShowTranslationPercentage() && $this->getTranslationPercentage() < 90;
    }

    /**
     * Check if the current locale uses right-to-left text direction
     * (e.g., Arabic, Hebrew)
     */
    public function isRTL(): bool
    {
        return isset($this->localeConfig['isRTL']) && $this->localeConfig['isRTL'] === true;
    }

    /**
     * Language label in its own script (e.g. "Deutsch", "中文（简体）", "العربية").
     * Falls back to the English display key when the locales.json entry
     * has no nativeName (forward-compatible with older data files).
     */
    public function getNativeName(): string
    {
        $native = $this->localeConfig['nativeName'] ?? null;
        if (is_string($native) && $native !== '') {
            return $native;
        }

        return $this->name ?? '';
    }

    /**
     * Geographic region for grouped pickers — one of:
     * Americas, Europe, Asia, Africa, Middle East, Oceania.
     * Returns empty string when the entry is missing the field.
     */
    public function getRegion(): string
    {
        $region = $this->localeConfig['region'] ?? null;

        return is_string($region) ? $region : '';
    }
}
