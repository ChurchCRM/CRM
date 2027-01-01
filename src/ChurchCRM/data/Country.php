<?php

namespace ChurchCRM\data;

class Country implements \JsonSerializable
{
    /** Each format key in countries.json and the SystemConfig setting it fills. */
    public const array FORMAT_SETTINGS = [
        'dateFormatLong'     => 'sDateFormatLong',
        'dateFormatNoYear'   => 'sDateFormatNoYear',
        'dateTimeFormat'     => 'sDateTimeFormat',
        'datePickerFormat'   => 'sDatePickerFormat',
        'phoneFormat'        => 'sPhoneFormat',
        'phoneFormatCell'    => 'sPhoneFormatCell',
        'phoneFormatWithExt' => 'sPhoneFormatWithExt',
        'currencySymbol'     => 'sCurrencySymbol',
        'currencyPosition'   => 'sCurrencyPosition',
        'thousandsSeparator' => 'sThousandsSeparator',
        'decimalSeparator'   => 'sDecimalSeparator',
        'distanceUnit'       => 'sDistanceUnit',
        'timeZone'           => 'sTimeZone',
        'forceUppercaseZip'  => 'bForceUppercaseZip',
    ];

    /**
     * @param array<string, string|bool> $formats keyed by FORMAT_SETTINGS keys; a missing key leaves that setting alone
     */
    public function __construct(
        private readonly string $countryCode,
        private readonly string $countryName,
        private readonly ?string $countryNameYasumi = null,
        private readonly ?string $dialingCode = null,
        private readonly ?string $trunkPrefix = null,
        private readonly array $formats = [],
    ) {
    }

    /** @param array<string, mixed> $data one entry of countries.json */
    public static function fromArray(string $countryCode, array $data): self
    {
        return new self(
            $countryCode,
            $data['name'],
            $data['holidayName'] ?? null,
            $data['dialingCode'] ?? null,
            $data['trunkPrefix'] ?? null,
            array_intersect_key($data['formats'] ?? [], self::FORMAT_SETTINGS),
        );
    }

    public function getCountryCode(): string
    {
        return $this->countryCode;
    }

    public function getCountryName(): string
    {
        return $this->countryName;
    }

    public function getCountryNameYasumi(): ?string
    {
        return $this->countryNameYasumi;
    }

    /** The international calling code without '+' ('47' for Norway), or null when unknown. */
    public function getDialingCode(): ?string
    {
        return $this->dialingCode;
    }

    /** The digits a local number starts with that are dropped when dialing from abroad ('0', '8', '1'); '' when the country has none, null when unknown. */
    public function getTrunkPrefix(): ?string
    {
        return $this->trunkPrefix;
    }

    /** @return array<string, string|bool> */
    public function getFormats(): array
    {
        return $this->formats;
    }

    /**
     * The country's formats as SystemConfig values, keyed by setting name.
     *
     * @return array<string, string>
     */
    public function getFormatSettings(): array
    {
        $settings = [];
        foreach ($this->formats as $key => $value) {
            $settings[self::FORMAT_SETTINGS[$key]] = is_bool($value) ? ($value ? '1' : '0') : (string) $value;
        }

        return $settings;
    }

    /** @return string[] the time zone identifiers PHP lists for this country */
    public function getTimeZones(): array
    {
        return \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, $this->countryCode);
    }

    public function jsonSerialize(): array
    {
        return [
            'name' => $this->countryName,
            'code' => $this->countryCode,
        ];
    }
}
