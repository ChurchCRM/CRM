# Correct a country's data

**TL;DR:** Edit the country's entry in `src/ChurchCRM/data/countries.json`, run its test, and open a PR that names your source.

Each country's dialing code, trunk prefix and regional formats live in one JSON file. The language (words, grammar, family-name plurals) lives in `src/locale/locales.json`, not here ([`i18n-localization.md`](../../.agents/skills/churchcrm/i18n-localization.md)).

## The entry

The key is the ISO 3166-1 alpha-2 code. Leave out any field you do not know; a missing field changes nothing for that country.

```json
"NO": {
  "name": "Norway (Norge)",
  "holidayName": "Norway",
  "dialingCode": "47",
  "trunkPrefix": "",
  "formats": {
    "dateFormatLong": "d.m.Y",
    "phoneFormatCell": "999 99 999",
    "currencySymbol": "kr",
    "currencyPosition": "after",
    "distanceUnit": "kilometers",
    "timeZone": "Europe/Oslo"
  }
}
```

| Field | Value |
|---|---|
| `name` | English name, then the native name in brackets. Keep the English part: `Countries::toISO()` matches it to resolve addresses saved by name |
| `holidayName` | The Yasumi provider name. Only for countries Yasumi covers |
| `dialingCode` | One to three digits, no `+` |
| `trunkPrefix` | The leading digits dropped when dialing from abroad (`0` in the UK, `8` in Russia). `""` when there are none. Required with `dialingCode` |

## Formats

Each key fills one setting in Admin → Localization & Formats (`Country::FORMAT_SETTINGS`).

| Key | Setting | Value |
|---|---|---|
| `dateFormatLong`, `dateTimeFormat`, `datePickerFormat` | `sDateFormatLong`, `sDateTimeFormat`, `sDatePickerFormat` | PHP date format with a day, month and year |
| `dateFormatNoYear` | `sDateFormatNoYear` | PHP date format |
| `phoneFormat`, `phoneFormatCell`, `phoneFormatWithExt` | `sPhoneFormat`, `sPhoneFormatCell`, `sPhoneFormatWithExt` | Inputmask pattern, `9` for a digit |
| `currencySymbol` | `sCurrencySymbol` | Up to 8 characters |
| `currencyPosition` | `sCurrencyPosition` | `before` or `after` |
| `thousandsSeparator`, `decimalSeparator` | `sThousandsSeparator`, `sDecimalSeparator` | One character each, set together, never the same |
| `distanceUnit` | `sDistanceUnit` | `miles` or `kilometers` |
| `timeZone` | `sTimeZone` | One of the country's PHP time zones. Leave it out when the country has several, so the admin picks one |
| `forceUppercaseZip` | `bForceUppercaseZip` | `true` or `false` |

The United States entry must match the settings' defaults, so a new US church sees no change.

## Check and submit

1. `node tests/php/run.js unit Data/CountryDataTest.php` checks every rule above. `npm run test:php` runs it with the rest of the unit suite.
2. Open a PR. In the body, link the source for each value (the national numbering plan, the ITU list, the central bank), and say what a church in that country saw before.
