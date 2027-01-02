<?php

namespace ChurchCRM\dto;

use ChurchCRM\Service\CalendarTheme;
use ChurchCRM\Service\LocaleService;
use ChurchCRM\data\Countries;
use ChurchCRM\model\ChurchCRM\Config;
use ChurchCRM\model\ChurchCRM\ConfigQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\Map\PropertyTableMap;
use ChurchCRM\model\ChurchCRM\PropertyQuery;
use ChurchCRM\Service\PropertyService;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\Utils\MapTiles;
use Exception;
use Monolog\Level;
use Propel\Runtime\Propel;

class   SystemConfig
{
    // Built-in giving statement wording; getStatementWording() translates it when unchanged.
    private const string STATEMENT_OPENING = 'This letter shows our record of your contributions for';
    private const string STATEMENT_CLOSING = 'Thank you for your help in making a difference. We greatly appreciate your gift!';
    private const string STATEMENT_QUESTIONS = 'If you have any questions or corrections for this statement, please contact the church office.';
    private const string RECEIPT_CLOSING = 'Sincerely';

    /**
     * @var \ChurchCRM\model\ChurchCRM\Config[]|null
     */
    private static ?array $configs = null;

    public const array CALENDAR_FEED_SETTINGS = ['iCalendarFeedMonthsBack', 'iCalendarFeedMonthsAhead', 'iCalendarFeedMaxEvents'];

    private static function getSupportedLocales(): array
    {
        $locales = LocaleService::getSupportedLocales();
        $languagesChoices = [];
        foreach ($locales as $key => $value) {
            $languagesChoices[] = gettext($key) . ':' . $value['locale'];
        }

        return ['Choices' => $languagesChoices];
    }

    public static function getMonoLogLevels(): array
    {
        return [
            'Choices' => [
                'DEBUG:' . Level::Debug->value,
                'INFO:' . Level::Info->value,
                'WARNING:' . Level::Warning->value,
                'ERROR:' . Level::Error->value,
            ],
        ];
    }

    private static function getSmtpEncryptionChoices(): array
    {
        return ['Choices' => [gettext('None') . ': ', 'TLS:tls', 'SSL:ssl']];
    }

    private static function getMonthChoices(): array
    {
        return [
            'Choices' => [
                gettext('January') . ':1', gettext('February') . ':2', gettext('March') . ':3',
                gettext('April') . ':4', gettext('May') . ':5', gettext('June') . ':6',
                gettext('July') . ':7', gettext('August') . ':8', gettext('September') . ':9',
                gettext('October') . ':10', gettext('November') . ':11', gettext('December') . ':12',
            ],
        ];
    }

    private static function getGradePromotionMonthChoices(): array
    {
        return ['Choices' => array_merge([gettext('Off') . ':0'], self::getMonthChoices()['Choices'])];
    }

    private static function getFirstDayOfWeekChoices(): array
    {
        return [
            'Choices' => [
                gettext('Same as the language') . ':locale',
                gettext('Sunday') . ':0', gettext('Monday') . ':1', gettext('Tuesday') . ':2',
                gettext('Wednesday') . ':3', gettext('Thursday') . ':4', gettext('Friday') . ':5',
                gettext('Saturday') . ':6',
            ],
        ];
    }

    private static function getMapZoomChoices(): array
    {
        return [
            'Choices' => [
                gettext('Continent') . ':3', gettext('Country') . ':5', gettext('State') . ':7',
                gettext('City') . ':10', gettext('Neighborhood') . ':14', gettext('Street') . ':18',
            ],
        ];
    }

    public static function getNameChoices(): array
    {
        return [
            'Choices' => [
                gettext('Title FirstName MiddleName LastName') . ':0',
                gettext('Title FirstName MiddleInitial. LastName') . ':1',
                gettext('LastName, Title FirstName MiddleName') . ':2',
                gettext('LastName, Title FirstName MiddleInitial') . ':3',
                gettext('FirstName MiddleName LastName') . ':4',
                gettext('Title FirstName LastName') . ':5',
                gettext('LastName, Title FirstName') . ':6',
                gettext('LastName FirstName') . ':7',
                gettext('LastName, FirstName MiddleName') . ':8',
            ],
        ];
    }

    public static function getFamilyRoleChoices(): array
    {
        $roles = [];

        try {
            $familyRoles = ListOptionQuery::create()->getFamilyRoles();

            foreach ($familyRoles as $familyRole) {
                $roles[] = $familyRole->getOptionName() . ':' . $familyRole->getOptionId();
            }
        } catch (Exception) {
        }

        return ['Choices' => $roles];
    }

    public static function getInitialStyleChoices(): array
    {
        return [
            'Choices' => [
                gettext('One character from FirstName and one character from LastName') . ':0',
                gettext('Two characters from FirstName') . ':1',
            ],
        ];
    }

    public static function getTelemetryLevelChoices(): array
    {
        return [
            'Choices' => [
                gettext('Default') . ':default',
                gettext('Full') . ':full',
            ],
        ];
    }

    /**
     * @return array<string, ConfigItem>
     */
    private static function buildConfigs(): array
    {
        $calendarViews = json_encode(['Choices' => [gettext('Month') . ':dayGridMonth', gettext('Week') . ':timeGridWeek', gettext('Day') . ':timeGridDay', gettext('Agenda') . ':listMonth']]);
        $unlimited = gettext('Unlimited') . ':0';
        $feedMonths = json_encode(['Choices' => [$unlimited, '1', '3', '6', '12', '24', '36']]);
        $feedEvents = json_encode(['Choices' => [$unlimited, '100', '250', '500', '1000', '2500', '5000', '10000']]);

        return [
            'sLogLevel'                            => new ConfigItem('sLogLevel', 'choice', '200', gettext('Event Log severity to write, used by ORM and App Logs'), '', json_encode(SystemConfig::getMonoLogLevels())),
            'sDirClassifications'                  => new ConfigItem('sDirClassifications', 'text', '1,2,4,5', gettext('Include only these classifications in the directory, comma separated')),
            'sDirRoleHead'                         => new ConfigItem('sDirRoleHead', 'choice', '1', gettext('Family roles treated as head of household in the directory and member sign-in.'), '', json_encode(SystemConfig::getFamilyRoleChoices())),
            'sDirRoleSpouse'                       => new ConfigItem('sDirRoleSpouse', 'choice', '2', gettext('Family roles treated as spouse in the directory and member sign-in.'), '', json_encode(SystemConfig::getFamilyRoleChoices())),
            'sDirRoleChild'                        => new ConfigItem('sDirRoleChild', 'choice', '3', gettext('Family roles treated as children in the directory.'), '', json_encode(SystemConfig::getFamilyRoleChoices())),
            'sAuthorizationMode'                   => new ConfigItem('sAuthorizationMode', 'choice', 'both', gettext('Whether old permissions still give access alongside roles. A church on roles only cannot go back.'), '', json_encode(['Choices' => [gettext('Roles and Legacy Permissions') . ':both', gettext('Roles Only') . ':roles-only']])),
            'iSessionTimeout'                      => new ConfigItem('iSessionTimeout', 'number', '3600', gettext('Signs out a user after this many seconds without activity. 0 never signs out.')),
            'iMinPasswordLength'                   => new ConfigItem('iMinPasswordLength', 'number', '8', ''),
            'iMinPasswordChange'                   => new ConfigItem('iMinPasswordChange', 'number', '4', gettext('How many characters a new password must differ from the old one. 0 turns this off.')),
            'aDisallowedPasswords'                 => new ConfigItem('aDisallowedPasswords', 'text', 'password,god,jesus,church,christian', gettext('Comma-separated passwords nobody may use.')),
            'iMaxFailedLogins'                     => new ConfigItem('iMaxFailedLogins', 'number', '5', gettext('Locks an account after this many failed sign-ins in a row. It unlocks after the lockout period, or when an administrator resets it. 0 turns lockout off.')),
            'iLoginLockoutMinutes'                 => new ConfigItem('iLoginLockoutMinutes', 'number', '15', gettext('How long a locked account stays locked. Failed sign-ins from one IP address are counted over the same period.')),
            'iMaxFailedLoginsPerIP'                => new ConfigItem('iMaxFailedLoginsPerIP', 'number', '20', gettext('Refuses sign-in from one IP address for the lockout period after this many failed sign-ins or password resets. 0 turns it off, for example when everyone connects through one proxy.')),
            'iPDFOutputType'                       => new ConfigItem('iPDFOutputType', 'choice', '1', '', '', json_encode(['Choices' => [gettext('Save File dialog') . ':1', gettext('Open in browser window') . ':2']])),
            'sPDFTempDir'                          => new ConfigItem('sPDFTempDir', 'text', '', gettext('Leave blank to use the system temporary directory. Otherwise, enter an existing writable directory protected from web access.'), '', '', false),
            'sDefaultCity'                         => new ConfigItem('sDefaultCity', 'text', '', gettext('Default City')),
            'sDefaultState'                        => new ConfigItem('sDefaultState', 'text', '', ''),
            'sDefaultCountry'                      => new ConfigItem('sDefaultCountry', 'choice', '', '', '', json_encode(['Choices' => Countries::getNames()])),
            'sToEmailAddress'                      => new ConfigItem('sToEmailAddress', 'text', '', gettext('Church email address automatically added as a removable recipient when composing emails from CRM')),
            'iSMTPTimeout'                         => new ConfigItem('iSMTPTimeout', 'number', '10', gettext('SMTP server timeout in seconds')),
            'sSMTPHost'                            => new ConfigItem('sSMTPHost', 'text', '', gettext('SMTP Server Address (mail.server.com:25)')),
            'bSMTPAuth'                            => new ConfigItem('bSMTPAuth', 'boolean', '0', gettext('Enable if your SMTP server requires a username and password')),
            'sSMTPUser'                            => new ConfigItem('sSMTPUser', 'text', '', gettext('SMTP Username')),
            'sSMTPPass'                            => new ConfigItem('sSMTPPass', 'password', '', gettext('SMTP Password')),
            'sLanguage'                            => new ConfigItem('sLanguage', 'choice', 'en_US', gettext('Internationalization (I18n) support'), '', json_encode(SystemConfig::getSupportedLocales())),
            'iFYMonth'                             => new ConfigItem('iFYMonth', 'choice', '1', gettext("The month that starts your organization's fiscal year"), '', json_encode(SystemConfig::getMonthChoices())),
            'iMaxTaxYears'                         => new ConfigItem('iMaxTaxYears', 'number', '5', gettext('Maximum number of tax year documents to show per family profile (0 = no limit)')),
            'iMapZoom'                             => new ConfigItem('iMapZoom', 'choice', '10', gettext('Initial zoom level when opening the map'), '', json_encode(SystemConfig::getMapZoomChoices())),
            'sCalendarDefaultView'                 => new ConfigItem('sCalendarDefaultView', 'choice', 'dayGridMonth', gettext('Default calendar view on desktop'), '', $calendarViews),
            'sCalendarMobileDefaultView'            => new ConfigItem('sCalendarMobileDefaultView', 'choice', 'listMonth', gettext('Default calendar view on phones'), '', $calendarViews),
            'sCalendarFirstDay'                    => new ConfigItem('sCalendarFirstDay', 'choice', 'locale', gettext('First day of the week on calendars'), '', json_encode(SystemConfig::getFirstDayOfWeekChoices())),
            'sCalendarTheme'                       => new ConfigItem('sCalendarTheme', 'choice', 'forma', gettext('Calendar Style'), '', json_encode(['Choices' => [gettext('Forma') . ':forma', gettext('Classic') . ':classic', gettext('Breezy') . ':breezy', gettext('Monarch') . ':monarch', gettext('Pulse') . ':pulse']])),
            'sCalendarColor'                       => new ConfigItem('sCalendarColor', 'choice', 'blue', gettext('Color'), '', json_encode(CalendarTheme::colorChoices())),
            'sCalendarPrintView'                   => new ConfigItem('sCalendarPrintView', 'choice', 'current', gettext('View used when printing the calendar'), '', json_encode(['Choices' => [gettext('Current View') . ':current', gettext('Month') . ':dayGridMonth', gettext('Week') . ':timeGridWeek', gettext('Agenda') . ':listMonth']])),
            'sCalendarPrintStyle'                  => new ConfigItem('sCalendarPrintStyle', 'choice', 'standard', gettext('Print layout density'), '', json_encode(['Choices' => [gettext('Standard') . ':standard', gettext('Compact') . ':compact']])),
            'iChurchLatitude'                      => new ConfigItem('iChurchLatitude', 'number', '', ''),
            'iChurchLongitude'                     => new ConfigItem('iChurchLongitude', 'number', '', ''),
            'bHidePersonAddress'                   => new ConfigItem('bHidePersonAddress', 'boolean', '1', gettext('When enabled, hides the address field for people not assigned to a family')),
            'bHideFriendDate'                      => new ConfigItem('bHideFriendDate', 'boolean', '0', gettext('Hide the Friend Date field in the Person Editor.')),
            'bHideDeceasedFromDirectory'            => new ConfigItem('bHideDeceasedFromDirectory', 'boolean', '1', gettext('Hide deceased members from the printed directory and CSV exports.')),
            'bHideFamilyNewsletter'                => new ConfigItem('bHideFamilyNewsletter', 'boolean', '0', gettext('Hide newsletter subscriptions in the Family Editor.')),
            'bHideWeddingDate'                     => new ConfigItem('bHideWeddingDate', 'boolean', '0', gettext('Hide the Wedding Date field in the Family Editor.')),
            'bHideLatLon'                          => new ConfigItem('bHideLatLon', 'boolean', '0', gettext('When enabled, hides the latitude/longitude fields in the Family Editor. Geocoding still runs in the background.')),
            'bSuggestAddressCorrections'           => new ConfigItem('bSuggestAddressCorrections', 'boolean', '1', gettext('When geocoding matches an address that differs from the stored one, show the difference for a person to accept or dismiss. Addresses are never changed automatically.')),
            'sGeocoderProviders'                   => new ConfigItem('sGeocoderProviders', 'choice', 'Nominatim', gettext('LocationIQ (worldwide, requires an API key) and Nominatim work worldwide.') . ' ' . gettext('US Census (United States) and Postcodes.io (United Kingdom) cover one country each, so Nominatim backs them up.') . ' ' . gettext('LocationIQ is skipped when sLocationIQApiKey is empty.') . ' ' . gettext('Choose None to turn geocoding off.') . ' ' . gettext('Street addresses are sent to these services.')),
            'sLocationIQApiKey'                    => new ConfigItem('sLocationIQApiKey', 'password', '', gettext('Optional API key for LocationIQ forward geocoding (free tier at locationiq.com).') . ' ' . gettext('Blank saves keep the stored key; remove LocationIQ from Geocoding service or clear the key via the config API (clear: true) to disable it.')),
            'sMapTileUrl'                          => new ConfigItem('sMapTileUrl', 'text', MapTiles::DEFAULT_URL, gettext('Where map images come from. Use an OpenStreetMap-based tile server address containing {z}, {x} and {y}.')),
            'bUseDonationEnvelopes'                => new ConfigItem('bUseDonationEnvelopes', 'boolean', '0', gettext('Enable the use of numbered donation envelopes for tracking contributions')),
            'bPersonEnvelopeNumbers'               => new ConfigItem('bPersonEnvelopeNumbers', 'boolean', '0', gettext("Give each person their own donation envelope number, separate from the family envelope. A person's number cannot match another person's, or a family's.")),
            'bUseScannedChecks'                    => new ConfigItem('bUseScannedChecks', 'boolean', '0', gettext('Allow scanned check images to be attached to deposit records')),
            'bRequireCheckNumber'                  => new ConfigItem('bRequireCheckNumber', 'boolean', '1', gettext('Require a check number when recording check payments on deposit entries. When off, a check can be saved with a blank or 0 check number, and those are not checked for duplicates.')),

            'sDistanceUnit'                        => new ConfigItem('sDistanceUnit', 'choice', 'miles', gettext('Unit used to measure distance, miles or km.'), '', '{"Choices":["' . gettext('miles') . '","' . gettext('kilometers') . '"]}'),
            'sTimeZone'                            => new ConfigItem('sTimeZone', 'choice', 'America/New_York', gettext('Time zone'), 'https://www.php.net/manual/en/timezones.php', json_encode(['Choices' => timezone_identifiers_list()])),
            'sFeb29Observance'                     => new ConfigItem('sFeb29Observance', 'choice', 'mar1', gettext('In years without February 29, observe February 29 birthdays and anniversaries on February 28, March 1, or not at all (leap years only). The recorded date never changes.'), '', json_encode(['Choices' => ['feb28', 'mar1', 'leap']])),
            'bForceUppercaseZip'                   => new ConfigItem('bForceUppercaseZip', 'boolean', '0', gettext('Save ZIP/postal codes in uppercase.')),
            'bEnableNonDeductible'                 => new ConfigItem('bEnableNonDeductible', 'boolean', '0', gettext('Allow recording of non-tax-deductible payments in the finance module')),
            'bFinanceShowGivenBy'                  => new ConfigItem('bFinanceShowGivenBy', 'boolean', '1', gettext('Show Given by when entering a pledge or payment, to credit it to one member of a family or to a person with no family.')),
            'bEnableSelfRegistration'              => new ConfigItem('bEnableSelfRegistration', 'boolean', '0', gettext('Allow visitors to create their own family record via the self-registration page')),
            'sPhoneFormat'                         => new ConfigItem('sPhoneFormat', 'text', '(999) 999-9999'),
            'sPhoneFormatWithExt'                  => new ConfigItem('sPhoneFormatWithExt', 'text', '(999) 999-9999 x99999'),
            'sPhoneFormatCell'                     => new ConfigItem('sPhoneFormatCell', 'text', '(999) 999-9999'),
            // Currency & Finance Formats (epic #8459)
            'sCurrencySymbol'                      => new ConfigItem('sCurrencySymbol', 'text', '$', gettext('Currency symbol to display next to monetary amounts (e.g. $, €, £, CHF, CAD $).')),
            'sCurrencyPosition'                    => new ConfigItem('sCurrencyPosition', 'choice', 'before', gettext('Position of the currency symbol relative to the amount.'), '', '{"Choices":["before","after"]}'),
            'sThousandsSeparator'                  => new ConfigItem('sThousandsSeparator', 'text', ',', gettext('Character used to separate thousands in monetary amounts (e.g. , or .)')),
            'sDecimalSeparator'                    => new ConfigItem('sDecimalSeparator', 'text', '.', gettext('Character used as the decimal point in monetary amounts (e.g. . or ,)')),

            'sDateFormatLong'                      => new ConfigItem('sDateFormatLong', 'text', 'm/d/Y'),
            'sDateFormatNoYear'                    => new ConfigItem('sDateFormatNoYear', 'text', 'm/d'),
            'sDateTimeFormat'                      => new ConfigItem('sDateTimeFormat', 'text', 'm/d/Y g:i a'),
            'sDateFilenameFormat'                  => new ConfigItem('sDateFilenameFormat', 'text', 'Ymd-Gis'),
            'sDatePickerFormat'                    => new ConfigItem('sDatePickerFormat', 'text', 'Y-m-d', gettext('Date format for the date picker. Default: Y-m-d. For example, French: d/m/Y.')),
            'sChurchName'                          => new ConfigItem('sChurchName', 'text', '', ''),
            'sChurchAddress'                       => new ConfigItem('sChurchAddress', 'text', '', ''),
            'sChurchCity'                          => new ConfigItem('sChurchCity', 'text', '', ''),
            'sChurchState'                         => new ConfigItem('sChurchState', 'text', '', ''),
            'sChurchZip'                           => new ConfigItem('sChurchZip', 'text', '', ''),
            'sChurchPhone'                         => new ConfigItem('sChurchPhone', 'text', '', ''),
            'sChurchEmail'                         => new ConfigItem('sChurchEmail', 'text', '', ''),
            
            'sGivingStatementMode'                 => new ConfigItem('sGivingStatementMode', 'choice', 'household', gettext('Who gets a giving statement: each household with all its gifts, each person with their own gifts, or both.'), '', json_encode(['Choices' => [gettext('Household') . ':household', gettext('Individual') . ':individual', gettext('Both') . ':both']])),
            'sGivingStatementPeriod'               => new ConfigItem('sGivingStatementPeriod', 'choice', 'calendar', gettext('The period a giving statement year covers: the calendar tax year (January 1 to December 31) or the church fiscal year.'), '', json_encode(['Choices' => [gettext('Calendar year (January to December)') . ':calendar', gettext('Church Fiscal Year') . ':fiscal']])),
            'sGivingStatementOpening'               => new ConfigItem('sGivingStatementOpening', 'text', self::STATEMENT_OPENING, gettext('Printed first on the giving statement, followed by the date range.'), '', '', false),
            'sGivingStatementClosing'               => new ConfigItem('sGivingStatementClosing', 'text', self::STATEMENT_CLOSING, gettext('Thank-you paragraph of the giving statement.'), '', '', false),
            'sGivingStatementQuestions'             => new ConfigItem('sGivingStatementQuestions', 'text', self::STATEMENT_QUESTIONS, gettext('Paragraph inviting questions in the giving statement.'), '', '', false),
            'sGivingStatementTerms'                 => new ConfigItem('sGivingStatementTerms', 'text', '', gettext('Statement terms printed on giving statements of a church outside the United States and Canada. Blank uses the default wording.'), '', '', false),

            'sCharityLegalName' => new ConfigItem('sCharityLegalName', 'text', '', gettext('Charity Legal Name')),
            'sCharityRegisteredAddress' => new ConfigItem('sCharityRegisteredAddress', 'text', '', gettext('Charity Registered Address')),
            'sCharityRegistrationNumber' => new ConfigItem('sCharityRegistrationNumber', 'text', '', gettext('Charity Registration Number')),
            'sReceiptIssueLocality' => new ConfigItem('sReceiptIssueLocality', 'text', '', gettext('City or town where receipts are issued, printed on official receipts. Leave blank to use the church city.')),
            'sReceiptClosing' => new ConfigItem('sReceiptClosing', 'text', self::RECEIPT_CLOSING, gettext('Closing printed before the signer on official receipts.')),
            'iCanadianReceiptPageSize'             => new ConfigItem('iCanadianReceiptPageSize', 'number', '50', gettext('How many families one page of the Canadian receipt review holds, from 1 to 100.')),
            'sTaxSignatureAsset'           => new ConfigItem('sTaxSignatureAsset', 'text', '', gettext('Private giving-statement signature asset identifier. Managed by signature upload.')),
            'sTaxSignatureStoragePath'             => new ConfigItem('sTaxSignatureStoragePath', 'text', '', gettext('Folder where the private giving-statement signature is stored. Leave blank to use the built-in private folder, Images/TaxSignatures, which blocks direct web access. To use another folder, enter an absolute path outside the ChurchCRM folder that the web server can write to.')),
            'sCanadianReceiptArchivePath'          => new ConfigItem('sCanadianReceiptArchivePath', 'text', '', gettext('Folder for the original PDF of each issued Canadian official receipt. Use an absolute path the web server can write to but never serves, on backed-up storage. Required to issue receipts.')),
            'sTaxSigner'                           => new ConfigItem('sTaxSigner', 'text', '', ''),
            'sReminder1'                           => new ConfigItem('sReminder1', 'text', 'This letter shows our record of your pledge and payments for fiscal year', gettext('Opening paragraph of the pledge reminder letter.'), '', '', false),
            'sReminderSigner'                      => new ConfigItem('sReminderSigner', 'text', '', ''),
            'sReminderNoPledge'                    => new ConfigItem('sReminderNoPledge', 'text', 'Pledges: We do not have record of a pledge for from you for this fiscal year.', gettext('Printed when a family has no pledge on record.'), '', '', false),
            'sReminderNoPayments'                  => new ConfigItem('sReminderNoPayments', 'text', 'Payments: We do not have record of a pledge for from you for this fiscal year.', gettext('Printed when a family has no payments on record.'), '', '', false),
            'sConfirm1'                            => new ConfigItem('sConfirm1', 'text', 'This letter shows the information we have in our database with respect to your family.  Please review, mark-up as necessary, and return this form to the church office.', '', '', '', false),
            'sConfirm2'                            => new ConfigItem('sConfirm2', 'text', 'Thank you very much for helping us to update this information.', '', '', '', false),
            'sConfirm3'                            => new ConfigItem('sConfirm3', 'text', '', '', '', '', false),
            'sConfirm4'                            => new ConfigItem('sConfirm4', 'text', '[  ] I no longer want to be associated with the church (check here to be removed from our records).', '', '', '', false),
            'sConfirm5'                            => new ConfigItem('sConfirm5', 'text', '', '', '', '', false),
            'sConfirm6'                            => new ConfigItem('sConfirm6', 'text', '', '', '', '', false),
            'sConfirmSigner'                       => new ConfigItem('sConfirmSigner', 'text', '', gettext('Name printed under the closing of letters and emails')),
            'sDirectoryDisclaimer1'                => new ConfigItem('sDirectoryDisclaimer1', 'text', "Every effort was made to ensure the accuracy of this directory.  If there are any errors or omissions, please contact the church office.\n\nThis directory is for the use of the people of", '', '', '', false),
            'sDirectoryDisclaimer2'                => new ConfigItem('sDirectoryDisclaimer2', 'text', ', and the information contained in it may not be used for business or commercial purposes.', '', '', '', false),
            // No settings control: read only when no letterhead is uploaded.
            'bDirLetterHead'                       => new ConfigItem('bDirLetterHead', 'text', '', gettext('Church Letterhead path and file')),
            'sZeroGivers'                          => new ConfigItem('sZeroGivers', 'text', 'This letter shows our record of your payments for', gettext('Printed after the date range in the opening line of the zero-givers letter.')),
            'sZeroGivers2'                         => new ConfigItem('sZeroGivers2', 'text', 'Thank you for your help in making a difference. We greatly appreciate your gift!', gettext('Thank-you paragraph of the zero-givers letter.')),
            'sZeroGivers3'                         => new ConfigItem('sZeroGivers3', 'text', 'If you have any questions or corrections to make to this report, please contact the church at the above number during business hours, 9am to 4pm, M-F.', gettext('Paragraph inviting questions in the zero-givers letter.')),
            'sQBDTSettings'                        => new ConfigItem('sQBDTSettings', 'json', '{"date1":{"x":"12","y":"42"},"date2X":"185","leftX":"64","topY":"7","perforationY":"97","amountOffsetX":"35","lineItemInterval":{"x":"49","y":"7"},"max":{"x":"200","y":"140"},"numberOfItems":{"x":"136","y":"68"},"subTotal":{"x":"197","y":"42"},"topTotal":{"x":"197","y":"68"},"titleX":"85"}', gettext('QuickBooks Deposit Ticket Settings')),
            'sChurchCountry'                       => new ConfigItem('sChurchCountry', 'choice', '', '', '', json_encode(['Choices' => Countries::getNames()])),
            'sConfirmSincerely'                    => new ConfigItem('sConfirmSincerely', 'text', 'Sincerely', gettext("Closing before the signer's name, for example Sincerely.")),
            'sDear'                                => new ConfigItem('sDear', 'text', 'Dear', gettext('Word before the name in letters and emails, for example Dear.')),
            'sDepositSlipType'                     => new ConfigItem('sDepositSlipType', 'choice', 'QBDT', '', '', '{"Choices":["QBDT (QuickBooks):QBDT"]}'),
            'iPersonNameStyle'                     => new ConfigItem('iPersonNameStyle', 'choice', '4', '', '', json_encode(SystemConfig::getNameChoices())),
            'iPersonInitialStyle'                  => new ConfigItem('iPersonInitialStyle', 'choice', '0', '', '', json_encode(SystemConfig::getInitialStyleChoices())),
            'bDisplayBillCounts'                   => new ConfigItem('bDisplayBillCounts', 'boolean', '1', gettext('Show a breakdown of bill denominations on the deposit slip report')),
            'sKioskVisibilityTimestamp'            => new ConfigItem('sKioskVisibilityTimestamp', 'text', '', gettext('Kiosk Visibility Timestamp')),
            'iKioskGuestClassification'            => new ConfigItem('iKioskGuestClassification', 'choice', '3', gettext('Classification given to walk-in guests registered on a kiosk')),
            'bEnableLostPassword'                  => new ConfigItem('bEnableLostPassword', 'boolean', '1', gettext('Show/Hide Lost Password Link on the login screen')),
            'sChurchWebSite'                       => new ConfigItem('sChurchWebSite', 'text', '', ''),
            'sChurchTaxId'                         => new ConfigItem('sChurchTaxId', 'text', '', gettext('Church tax ID (EIN) printed on contribution statements')),
            'sChurchX'                             => new ConfigItem('sChurchX', 'text', '', ''),
            'sChurchYouTube'                       => new ConfigItem('sChurchYouTube', 'text', '', ''),
            'sChurchFacebook'                      => new ConfigItem('sChurchFacebook', 'text', '', ''),
            'sChurchInstagram'                     => new ConfigItem('sChurchInstagram', 'text', '', ''),
            'sMemberPortalTheme'                   => new ConfigItem('sMemberPortalTheme', 'text', 'default', gettext('Folder name of the Member Portal theme to use, from Include/themes/. "default" is the system theme that ships with ChurchCRM.')),
            'bPortalDeveloperMode'                 => new ConfigItem('bPortalDeveloperMode', 'boolean', '0', gettext('Turn off the Member Portal template cache and print the name of each template in an HTML comment. For theme designers; leave off in normal use.')),
            'bPortalShowVolunteer'                 => new ConfigItem('bPortalShowVolunteer', 'boolean', '1', gettext('Show volunteering and team pages in the Member Portal.')),
            'bPortalAllowBirthdayEdit'             => new ConfigItem('bPortalAllowBirthdayEdit', 'boolean', '0', gettext("Let members change their own and their family members' birthdays in the Member Portal.")),
            'bPortalShowGiving'                    => new ConfigItem('bPortalShowGiving', 'boolean', '0', gettext('Show pledges on the Member Portal Giving page, so members can record and follow them. Needs the Finance module.')),
            // The calendars the Member Portal shows, as a JSON list of
            // {"type":"calendar"|"system","id":<int>} entries — church and
            // ministry calendars by `calendars.calendar_id`, system calendars
            // (Birthdays, Anniversaries, …) by their virtual id. Empty means
            // nothing is shared with members, which is what an upgraded
            // installation gets; Install.sql seeds the one church calendar a new
            // install starts with. Read and written through
            // ChurchCRM\Portal\PortalCalendarService, never by hand.
            'aPortalCalendars'                     => new ConfigItem('aPortalCalendars', 'json', '[]', gettext('Calendars the Member Portal shows to members, chosen on Admin → Member Portal → Calendars.')),
            'bPortalShowDirectory'                 => new ConfigItem('bPortalShowDirectory', 'boolean', '0', gettext('Show the member directory in the Member Portal.')),
            'aPortalDirectory'                     => new ConfigItem('aPortalDirectory', 'json', '{}', gettext('Who the Member Portal directory lists, who can see it and what it shows, chosen on Admin → Member Portal → Directory.')),
            // Member sign-in (#10463, design §11.1, §13). No category: their home
            // is the Admin → Member Portal → Sign-in tab.
            'bMemberSignIn'                        => new ConfigItem('bMemberSignIn', 'boolean', '0', gettext('Let members sign in to the Member Portal with their own email address. It can only be turned on while email sending works.')),
            'sWebRootLanding'                      => new ConfigItem('sWebRootLanding', 'choice', 'chooser', gettext('Where the site address takes someone who is signed out, while member sign-in is on. With member sign-in off it shows the sign-in choices.'), '', json_encode(['Choices' => [gettext('Sign-in choices') . ':chooser', gettext('Congregation login') . ':portal', gettext('Staff login') . ':staff']])),
            'sMemberSignInFamilyRoles'             => new ConfigItem('sMemberSignInFamilyRoles', 'text', '1,2', gettext('Family roles whose members may sign in to the Member Portal, as a comma-separated list of role IDs.')),
            'sMemberSignInClassifications'         => new ConfigItem('sMemberSignInClassifications', 'text', '', gettext('Classifications whose members may sign in to the Member Portal, as a comma-separated list of classification IDs.')),
            'iMemberSignInMinAge'                  => new ConfigItem('iMemberSignInMinAge', 'number', '13', gettext('Youngest age at which a person may sign in to the Member Portal. When the birth date is unknown, only a head of household or spouse qualifies.')),
            'iSignInLinkMinutes'                   => new ConfigItem('iSignInLinkMinutes', 'number', '120', gettext('How many minutes a Member Portal sign-in code and link stay valid.')),
            'iMemberSignInRequestsPerIP'           => new ConfigItem('iMemberSignInRequestsPerIP', 'number', '20', gettext('How many Member Portal sign-in emails one IP address can ask for in an hour. Set to 0 for no limit, for example when everyone reaches ChurchCRM through one address.')),
            'iPortalIdleMinutes'                   => new ConfigItem('iPortalIdleMinutes', 'number', '30', gettext('How many idle minutes end a Member Portal session.')),
            'iRememberDeviceDays'                  => new ConfigItem('iRememberDeviceDays', 'number', '14', gettext('How many days a device stays signed in to the Member Portal after the member chooses to stay signed in. Set to 0 to remove the choice.')),
            'bPortalPasskeys'                      => new ConfigItem('bPortalPasskeys', 'boolean', '1', gettext('Let members add passkeys and sign in to the Member Portal with them.')),
            'sMemberSignInNotificationRecipientIDs' => new ConfigItem('sMemberSignInNotificationRecipientIDs', 'text', '', gettext('People to email when someone could not sign in to the Member Portal')),
            'bAllowLoginAsPerson'                  => new ConfigItem('bAllowLoginAsPerson', 'boolean', '0', gettext("Let administrators open a person's Member Portal as that person, from the person's Actions menu, while member sign-in is on.")),
            'bLoginAsPersonCanWrite'               => new ConfigItem('bLoginAsPersonCanWrite', 'boolean', '0', gettext('Allow changes while an administrator uses Login as Person. When off, Login as Person is read-only.')),
            // Set by the 7.8.3 upgrade (design §12): how many self-service accounts it
            // removed. The Admin Dashboard asks to turn member sign-in on while it is
            // above 0; dismissing the notice or turning sign-in on sets it to 0.
            'iMemberSignInFormerAccounts'          => new ConfigItem('iMemberSignInFormerAccounts', 'number', '0'),
            'sChurchLogoURL'                       => new ConfigItem('sChurchLogoURL', 'text', '', gettext("Fallback logo URL for email templates, used only when no church logo has been uploaded on the Church Information page. The application's own pages ignore this setting and always use the uploaded logo or the default ChurchCRM logo. Must be an absolute http(s) URL. For best rendering across email clients, use a wide banner image at roughly a 3.5:1 aspect ratio (for example 350×100 px), PNG or JPG, served over HTTPS. Leave blank or enter an invalid value to fall back to the default ChurchCRM logo.")),
            'bCalendarStrictMonth'                 => new ConfigItem('bCalendarStrictMonth', 'boolean', '0', gettext('Leave out the days of the previous and next months from the month view.')),
            'bCalendarStrictPrint'                 => new ConfigItem('bCalendarStrictPrint', 'boolean', '0', gettext('Leave out the days of the previous and next months when a calendar is printed.')),
            'bEnableExternalCalendarAPI'           => new ConfigItem('bEnableExternalCalendarAPI', 'boolean', '0', gettext('Allow unauthenticated reads of events from the external calendar API')),
            'iCalendarFeedMonthsBack'              => new ConfigItem('iCalendarFeedMonthsBack', 'choice', '1', gettext('How far back to include past events. Unlimited removes the start date. Applies only when the public feed request omits start, end and max.'), '', $feedMonths),
            'iCalendarFeedMonthsAhead'             => new ConfigItem('iCalendarFeedMonthsAhead', 'choice', '12', gettext('How far ahead to include upcoming events. Unlimited removes the end date. Applies only when the public feed request omits start, end and max.'), '', $feedMonths),
            'iCalendarFeedMaxEvents'               => new ConfigItem('iCalendarFeedMaxEvents', 'choice', '1000', gettext('Maximum events to return. Unlimited removes the event cap. Applies only when the public feed request omits start, end and max.'), '', $feedEvents),
            'sCalendarEmbedOrigins'                => new ConfigItem('sCalendarEmbedOrigins', 'text', '*', gettext('Space-separated list of origins allowed to embed the public external calendar page in an <iframe> (CSP frame-ancestors). Default "*" allows any origin. Restrict to specific origins for tighter security, e.g. "https://mysite.org https://embed.example.com".')),
            
            'sNewPersonNotificationRecipientIDs'   => new ConfigItem('sNewPersonNotificationRecipientIDs', 'text', '', gettext('People to notify when a new family or person is added')),
            'sEventNotificationRecipientIDs'       => new ConfigItem('sEventNotificationRecipientIDs', 'text', '', gettext('People to email about the events turned on here')),
            'bEnableNewFamilyNotification'         => new ConfigItem('bEnableNewFamilyNotification', 'boolean', '0', gettext('Send an email when a new family is added')),
            'bEnableFamilyNoteNotification'        => new ConfigItem('bEnableFamilyNoteNotification', 'boolean', '0', gettext('Send an email when a note is added to a family')),
            'bEnablePersonChangedNotification'     => new ConfigItem('bEnablePersonChangedNotification', 'boolean', '0', gettext('Send an email when the details of a person change')),
            'bSearchIncludePersons'                => new ConfigItem('bSearchIncludePersons', 'boolean', '1', ''),
            'bSearchIncludeFamilies'               => new ConfigItem('bSearchIncludeFamilies', 'boolean', '1', ''),
            'bSearchIncludeFamilyHOH'              => new ConfigItem('bSearchIncludeFamilyHOH', 'boolean', '1', gettext('Show Family Head of Household Names')),
            'bSearchIncludeGroups'                 => new ConfigItem('bSearchIncludeGroups', 'boolean', '1', ''),
            'bSearchIncludeDeposits'               => new ConfigItem('bSearchIncludeDeposits', 'boolean', '1', ''),
            'bSearchIncludePayments'               => new ConfigItem('bSearchIncludePayments', 'boolean', '1', ''),
            'bSearchIncludeAddresses'              => new ConfigItem('bSearchIncludeAddresses', 'boolean', '1', ''),
            'bSearchIncludePersonsMax'             => new ConfigItem('bSearchIncludePersonsMax', 'text', '15', gettext('Maximum number of People')),
            'bSearchIncludeFamiliesMax'            => new ConfigItem('bSearchIncludeFamiliesMax', 'text', '15', gettext('Maximum number of Families')),
            'bSearchIncludeFamilyHOHMax'           => new ConfigItem('bSearchIncludeFamilyHOHMax', 'text', '15', gettext('Maximum number of Family H.O.H Names')),
            'bSearchIncludeGroupsMax'              => new ConfigItem('bSearchIncludeGroupsMax', 'text', '15', gettext('Maximum number of Groups')),
            'bSearchIncludeDepositsMax'            => new ConfigItem('bSearchIncludeDepositsMax', 'text', '5', gettext('Maximum number of Deposits')),
            'bSearchIncludePaymentsMax'            => new ConfigItem('bSearchIncludePaymentsMax', 'text', '5', gettext('Maximum number of Payments')),
            'bSearchIncludeAddressesMax'           => new ConfigItem('bSearchIncludeAddressesMax', 'text', '15', gettext('Maximum number of Addresses')),
            'iDoNotEmailPropertyId'                => new ConfigItem('iDoNotEmailPropertyId', 'ajax', '', gettext('Person property used to exclude members from email lists'), '', '/admin/api/system/properties/person'),
            'iDoNotSmsPropertyId'                  => new ConfigItem('iDoNotSmsPropertyId', 'ajax', '', gettext('Person property used to exclude members from SMS/text lists'), '', '/admin/api/system/properties/person'),
            'bEnforceCSP'                          => new ConfigItem('bEnforceCSP', 'boolean', '1', gettext('Enforce Content Security Policy (CSP) to help protect against cross-site scripting. When disabled, CSP violations are only reported.')),
            'bPHPMailerAutoTLS'                  => new ConfigItem('bPHPMailerAutoTLS', 'boolean', '0', gettext('Automatically enable SMTP encryption if offered by the relaying server.')),
            'sPHPMailerSMTPSecure'                 => new ConfigItem('sPHPMailerSMTPSecure', 'choice', ' ', gettext('Encryption to use: SSL (usually port 465) or TLS (usually port 587)'), '', json_encode(SystemConfig::getSmtpEncryptionChoices())),
            'bEnabledSundaySchool'                 => new ConfigItem('bEnabledSundaySchool', 'boolean', '1', gettext('Show or hide the Sunday School module in the sidebar navigation')),
            'bEnabledFinance'                      => new ConfigItem('bEnabledFinance', 'boolean', '1', gettext('Enable Finance menu')),
            'bEnabledEvents'                       => new ConfigItem('bEnabledEvents', 'boolean', '1', gettext('Show or hide the Events section in the main navigation menu')),
            'bEnabledFundraiser'                   => new ConfigItem('bEnabledFundraiser', 'boolean', '1', gettext('Enable the Fundraiser menu')),
            'iVolunteerReminderLeadHours'          => new ConfigItem('iVolunteerReminderLeadHours', 'number', '48', gettext('How many hours before a volunteer occurrence the reminder email is sent. Set to 0 to send no reminders at all. Delivery depends on background jobs running; see the Volunteer documentation for the recommended cron setup.')),
            'iVolunteerGapAlertLeadHours'          => new ConfigItem('iVolunteerGapAlertLeadHours', 'number', '48', gettext('How many hours before a volunteer occurrence its coordinators are told about positions still unfilled. Set to 0 to send no such alerts; reminders are not affected.')),
            'sVolunteerGapAlertBatchTime'          => new ConfigItem('sVolunteerGapAlertBatchTime', 'text', '07:00', gettext("The time of day (HH:MM, in the church's time zone) the daily email listing unfilled volunteer positions is sent to coordinators.")),
            'sLastVolunteerGapAlertBatchDate'      => new ConfigItem('sLastVolunteerGapAlertBatchDate', 'text', '', gettext('Internal: last date the daily email listing unfilled volunteer positions was sent (YYYY-MM-DD). Do not edit manually.')),
            'iVolunteerSchedulingHorizonWeeks'     => new ConfigItem('iVolunteerSchedulingHorizonWeeks', 'number', '8', gettext('How many weeks ahead volunteer occurrences are created for the events each schedule follows, from 1 to 52. A daily background job keeps every schedule filled up to this point.')),
            'iVolunteerDefaultEventTypeId'         => new ConfigItem('iVolunteerDefaultEventTypeId', 'number', '', gettext('The event type a ministry\'s new events start with. When empty, or when the type was deleted, the type named "Other" is used if there is one.')),
            'sLastVolunteerTopUpRunDate'           => new ConfigItem('sLastVolunteerTopUpRunDate', 'text', '', gettext('Internal: last date the volunteer schedules were topped up to the scheduling horizon (YYYY-MM-DD). Do not edit manually.')),
            'sLastVolunteerTopUpResult'            => new ConfigItem('sLastVolunteerTopUpResult', 'text', '', gettext('Internal: when the volunteer schedules were last topped up and how many occurrences that created. Do not edit manually.')),
            'bEnabledEmail'                        => new ConfigItem('bEnabledEmail', 'boolean', '1', gettext('Enable email sending from ChurchCRM. Required for password reset, notifications, and email links.')),
            'bEnableBirthdayEmails'                => new ConfigItem('bEnableBirthdayEmails', 'boolean', '0', gettext('Automatically send a birthday greeting email to people on their birthday')),
            'bEnableDepositPostedNotification'     => new ConfigItem('bEnableDepositPostedNotification', 'boolean', '0', gettext('Send an email to the Copy Church Email address when a deposit is closed')),
            'sLastBirthdayEmailRunDate'            => new ConfigItem('sLastBirthdayEmailRunDate', 'text', '', gettext('Internal: last date birthday emails were sent (YYYY-MM-DD). Do not edit manually.')),
            // School grades (#10189). The promotion date's home is Admin → People Settings.
            'iGradePromotionMonth'                 => new ConfigItem('iGradePromotionMonth', 'choice', '0', gettext('The month in which everyone with a grade moves up one grade. Off turns automatic promotion off.'), '', json_encode(self::getGradePromotionMonthChoices())),
            'iGradePromotionDay'                   => new ConfigItem('iGradePromotionDay', 'number', '1', gettext('The day of that month on which grades are promoted. A day past the end of the month means its last day.')),
            'iGradeListId'                         => new ConfigItem('iGradeListId', 'number', '6', gettext('Internal: the list that holds the grade names. Do not edit manually.')),
            'sGradePreset'                         => new ConfigItem('sGradePreset', 'text', 'us', gettext('Internal: the country whose grade names were last applied to the grade list. Do not edit manually.')),
            'sGradePromotionSetDate'               => new ConfigItem('sGradePromotionSetDate', 'text', '', gettext('Internal: the day the grade promotion date was last changed (YYYY-MM-DD). Do not edit manually.')),
            'sLastGradePromotionAt'                => new ConfigItem('sLastGradePromotionAt', 'text', '', gettext('Internal: date and time of the last grade promotion. Do not edit manually.')),
            'sLastGradePromotionResult'            => new ConfigItem('sLastGradePromotionResult', 'text', '', gettext('Internal: how the last grade promotion ran and how many people it moved. Do not edit manually.')),
            'sLastTimerJobsRunDateTime'            => new ConfigItem('sLastTimerJobsRunDateTime', 'text', '', gettext('Internal: last date and time the background timer jobs completed (YYYY-MM-DD HH:MM:SS). Do not edit manually.')),
            'iTimerJobsStaleHours'                 => new ConfigItem('iTimerJobsStaleHours', 'number', '26', gettext('Warn on the admin dashboard when the background timer jobs have not run for this many hours. 26 allows for a daily cron plus some drift. Set to 0 to disable the warning.')),
            'iSetupDashboardDays'                  => new ConfigItem('iSetupDashboardDays', 'number', '30', gettext('For this many days after installation, administrators sign in to the Setup Dashboard. Set to 0 to turn it off.')),
            'bSetupFinished'                       => new ConfigItem('bSetupFinished', 'boolean', '0', gettext('Internal: an administrator chose Finish setup on the Setup Dashboard. Do not edit manually.')),
            'iTimerJobsMinIntervalMinutes'         => new ConfigItem('iTimerJobsMinIntervalMinutes', 'number', '15', gettext('Minimum number of minutes between background timer-job runs triggered by a page load. Stops a busy Sunday morning from running the jobs once per page view. Does not apply to the command-line runner. Set to 0 to run on every page load.')),
            'sEmailPreheader'                      => new ConfigItem('sEmailPreheader', 'text', '', gettext('Optional short summary shown as inbox preview text beside the subject line. Leave blank to let the email client auto-generate from the body. Per-email types (password reset, new member, verification) set their own preheader; this is a fallback.')),
            'sGreeterCustomMsg1'                   => new ConfigItem('sGreeterCustomMsg1', 'text', '', gettext('Custom message for church greeter email 1, max 255 characters')),
            'sGreeterCustomMsg2'                   => new ConfigItem('sGreeterCustomMsg2', 'text', '', gettext('Custom message for church greeter email 2, max 255 characters')),
            'IncludeDataInNewPersonNotifications'  => new ConfigItem('IncludeDataInNewPersonNotifications', 'boolean', '0', gettext('Include contact and demographic data in new member email notification body')),
            'bSearchIncludeFamilyCustomProperties' => new ConfigItem('bSearchIncludeFamilyCustomProperties', 'boolean', '0', gettext('Include family custom properties in global search.')),
            'bReleaseUpdateEmails'                 => new ConfigItem('bReleaseUpdateEmails', 'boolean', '1', gettext('Email Admins About Updates')),
            'sReleaseEmailState'                   => new ConfigItem('sReleaseEmailState', 'text', ''),
            'bAllowPrereleaseUpgrade'              => new ConfigItem('bAllowPrereleaseUpgrade', 'boolean', '0', gettext("Allow system upgrades to releases marked as 'pre release' on GitHub")),
            'bSearchIncludeCalendarEvents'         => new ConfigItem('bSearchIncludeCalendarEvents', 'boolean', '1', ''),
            'bSearchIncludeCalendarEventsMax'      => new ConfigItem('bSearchIncludeCalendarEventsMax', 'text', '15', gettext('Maximum number of Calendar Events')),
            'bRequire2FA'                          => new ConfigItem('bRequire2FA', 'boolean', '0', ''),
            'i2FAGracePeriodDays'                  => new ConfigItem('i2FAGracePeriodDays', 'number', '7', gettext('Days users have to set up two-factor authentication after it becomes required. 0 enforces it at once. Shortening an active grace period can lock users out.')),
            'sTwoFASecretKey'                      => new ConfigItem('sTwoFASecretKey', 'password', '', gettext('Encryption key for storing 2FA secret keys in the database')),
            'bSendUserDeletedEmail'                => new ConfigItem('bSendUserDeletedEmail', 'boolean', '0', ''),
            'sInactiveClassification'              => new ConfigItem('sInactiveClassification', 'text', '', gettext('Comma separated list of classifications that should appear as inactive')),
            'sDefaultZip'                          => new ConfigItem('sDefaultZip', 'text', '', gettext('Default ZIP Code')),
            'sSystemID'                            => new ConfigItem('sSystemID', 'text', ''),

            'sTelemetryLevel'                      => new ConfigItem('sTelemetryLevel', 'choice', '', gettext('ChurchCRM sends the project one small report a day, plus a note when an install, an upgrade or an error happens. It is about the software, never your people, your giving or your church.'), '', json_encode(self::getTelemetryLevelChoices())),
            'sInstallDataProfile'                  => new ConfigItem('sInstallDataProfile', 'choice', 'production', '', '', json_encode(['production' => 'production', 'demo' => 'demo', 'test' => 'test'])),
            'sDemoImportantDatesState'              => new ConfigItem('sDemoImportantDatesState', 'text', '', ''),
            'aDemoPortalMembers'                   => new ConfigItem('aDemoPortalMembers', 'json', '{}', ''),
            'sSetupLocale'                         => new ConfigItem('sSetupLocale', 'text', ''),
            'sInstallSource'                       => new ConfigItem('sInstallSource', 'text', ''),
        ];
    }

    /**
     * @param \ChurchCRM\model\ChurchCRM\Config[]|null $configs the stored rows
     * @param bool $pruneUnknown delete rows no ConfigItem declares. Only Bootstrapper
     *                           passes true, once the database is current, so an
     *                           upgrade script can still read a retired key
     */
    public static function init($configs = null, bool $pruneUnknown = false): void
    {
        self::$configs = self::buildConfigs();
        if (!empty($configs)) {
            self::scrapeDBConfigs($configs, $pruneUnknown);
        }
    }

    public static function isInitialized(): bool
    {
        return isset(self::$configs);
    }

    /**
     * @param \ChurchCRM\model\ChurchCRM\Config[] $configs
     */
    private static function scrapeDBConfigs($configs, bool $pruneUnknown): void
    {
        foreach ($configs as $config) {
            if (isset(self::$configs[$config->getName()])) {
                //if the current config set defined by code contains the current config retrieved from the db, then cache it
                self::$configs[$config->getName()]->setDBConfigObject($config);
            } elseif ($pruneUnknown) {
                //there's a config item in the DB that doesn't exist in the current code.
                //don't delete dynamic keys like plugin.* configs - they're managed by plugins
                // Preserve the pre-rename wording snapshot for downgrades.
                $downgradeKeys = ['sTaxReport1', 'sTaxReport2', 'sTaxReport3'];
                if (!str_starts_with($config->getName(), 'plugin.') && !in_array($config->getName(), $downgradeKeys, true)) {
                    $config->delete();
                }
            }
        }
    }

    public static function getConfigItem(string $name)
    {
        return self::$configs[$name] ?? null;
    }

    /**
     * Return the tooltip string for a single setting, or '' if not found.
     * Centralises tooltip retrieval so templates don't need per-route arrays.
     */
    public static function getTooltip(string $name): string
    {
        $item = self::$configs[$name] ?? null;
        return $item ? $item->getTooltip() : '';
    }

    /**
     * Return the choices for a 'choice' setting as [{value, label}, ...].
     * Parses the ConfigItem data JSON (format: {"Choices":["Label:value",...]}).
     * Returns an empty array if the setting has no choices.
     */
    public static function getChoices(string $name): array
    {
        $item = self::$configs[$name] ?? null;
        if (!$item || !$item->getData()) {
            return [];
        }
        try {
            $data = json_decode($item->getData(), true, 512);
        } catch (\JsonException) {
            return [];
        }
        if (!is_array($data) || !isset($data['Choices'])) {
            return [];
        }
        $choices = [];
        foreach ($data['Choices'] as $entry) {
            if (str_contains($entry, ':')) {
                [$label, $value] = explode(':', $entry, 2);
                $choices[] = ['value' => $value, 'label' => $label];
            } else {
                $choices[] = ['value' => $entry, 'label' => $entry];
            }
        }
        // Keep an existing custom limit selectable until the administrator replaces it.
        if (in_array($name, self::CALENDAR_FEED_SETTINGS, true)) {
            $current = (string) $item->getValue();
            if (ctype_digit($current) && !in_array($current, array_column($choices, 'value'), true)) {
                $choices[] = ['value' => $current, 'label' => gettext('Custom') . ' (' . $current . ')'];
            }
        }

        return $choices;
    }

    /**
     * Get settings configuration for a list of setting names
     * @param array $settingNames Array of setting names
     * @return array Array of setting configurations
     */
    public static function getSettingsConfig(array $settingNames): array
    {
        $configurations = [];
        foreach ($settingNames as $settingName) {
            $configItem = self::getConfigItem($settingName);
            if ($configItem) {
                // Use the first line of tooltip as label, full tooltip as tooltip
                $tooltip = $configItem->getTooltip() === '' ? '' : gettext($configItem->getTooltip());
                $label = strtok($tooltip, "\n") ?: trim(preg_replace('/(?<!^)[A-Z]/', ' $0', preg_replace('/^[a-z]+/', '', $settingName)));
                
                $entry = [
                    'name' => $settingName,
                    'type' => self::mapConfigTypeToSettingType($configItem->getType()),
                    'label' => $label,
                    'tooltip' => $tooltip
                ];
                if ($entry['type'] === 'choice') {
                    $entry['choices'] = self::getChoices($settingName);
                }

                $configurations[] = $entry;
            }
        }

        return $configurations;
    }

    /**
     * Map SystemConfig types to settings panel types
     */
    private static function mapConfigTypeToSettingType(string $configType): string
    {
        return match ($configType) {
            'number' => 'number',
            'boolean' => 'boolean',
            'choice' => 'choice',
            'password' => 'password',
            default => 'text',
        };
    }

    public static function getValue(string $name)
    {
        if (!isset(self::$configs[$name])) {
            // For dynamic config keys (like plugin.*), query the database directly
            if (str_starts_with($name, 'plugin.')) {
                $dbConfig = ConfigQuery::create()->findOneByName($name);
                return $dbConfig ? $dbConfig->getValue() : '';
            }
            throw new \Exception(gettext('An invalid configuration name has been requested') . ': ' . $name);
        }

        return self::$configs[$name]->getValue();
    }

    /**
     * Returns the config value escaped for use in HTML attributes (value="...", placeholder="...", data-*="...").
     */
    /**
     * Giving statement wording for the letter. Wording the church has not changed is the
     * built-in text in the current gettext language, so call this inside
     * Bootstrapper::inChurchLocale() to print it in the church's language. Wording the church
     * wrote is returned exactly as written.
     */
    public static function getStatementWording(string $name): string
    {
        $value = (string) self::getValue($name);
        if ($value !== (string) self::getConfigItem($name)->getDefault()) {
            return $value;
        }

        // Literal gettext() calls so the locale build extracts these; they match the defaults above.
        return match ($name) {
            'sGivingStatementOpening' => gettext('This letter shows our record of your contributions for'),
            'sGivingStatementClosing' => gettext('Thank you for your help in making a difference. We greatly appreciate your gift!'),
            'sGivingStatementQuestions' => gettext('If you have any questions or corrections for this statement, please contact the church office.'),
            'sReceiptClosing' => gettext('Sincerely'),
            default => throw new \InvalidArgumentException('Not a giving statement wording setting: ' . $name),
        };
    }

    public static function getValueForAttr(string $name): string
    {
        return InputUtils::escapeAttribute(self::getValue($name));
    }

    /**
     * Returns the config value safely encoded for use in JavaScript literals or JSON blobs.
     * Output includes surrounding quotes, e.g.: "United States"
     */
    public static function getValueForJs(string $name): string
    {
        return json_encode(self::getValue($name));
    }

    /**
     * Returns the config value escaped for use in HTML text content (textarea body, labels, etc.).
     */
    public static function getValueForHtml(string $name): string
    {
        return InputUtils::escapeHTML(self::getValue($name));
    }

    public static function getBooleanValue(string $name): bool
    {
        if (!isset(self::$configs[$name])) {
            // For dynamic config keys (like plugin.*), delegate to getValue() which handles DB lookup
            return boolval(self::getValue($name));
        }

        return self::$configs[$name]->getBooleanValue();
    }

    public static function getIntValue(string $name): int
    {
        if (!isset(self::$configs[$name])) {
            // For dynamic config keys (like plugin.*), delegate to getValue() which handles DB lookup
            return (int) self::getValue($name);
        }

        return (int) self::$configs[$name]->getValue();
    }

    public static function setValue(string $name, $value, bool $serverManaged = false): void
    {
        if ($name === 'aDemoPortalMembers' && !$serverManaged) {
            throw new \InvalidArgumentException('Demo portal members are set during demo import.');
        }

        if ($name === 'sDemoImportantDatesState' && !$serverManaged) {
            throw new \InvalidArgumentException('The important dates import state is set during demo import.');
        }

        if ($name === 'sSetupLocale' && (!$serverManaged || self::getValue($name) !== '')) {
            throw new \InvalidArgumentException('The setup locale is set during installation.');
        }

        if ($name === 'sTaxSignatureAsset' && !$serverManaged) {
            throw new \InvalidArgumentException(gettext('Use signature upload or removal to change this setting.'));
        }

        if (!isset(self::$configs[$name])) {
            // For dynamic config keys (like plugin.*), handle directly via database
            if (str_starts_with($name, 'plugin.')) {
                // Find or create the config row by name
                $dbConfig = ConfigQuery::create()->findOneByName($name);
                if (!$dbConfig) {
                    $dbConfig = new Config();
                    $dbConfig->setName($name);
                }
                $dbConfig->setValue($value);
                $dbConfig->save();
                return;
            }
            throw new \Exception(gettext('An invalid configuration name has been requested') . ': ' . $name);
        }

        $configItem = self::$configs[$name];

        // If this config item is declared as JSON, validate and sanitize it before saving
        if ($configItem->getType() === 'json') {
            try {
                $decoded = InputUtils::validateJson($value);
            } catch (\InvalidArgumentException $e) {
                throw new \Exception(gettext('Invalid JSON provided for configuration') . ': ' . $name . ' - ' . $e->getMessage(), previous: $e);
            }

            // Recursively sanitize any string values to reduce XSS risk
            $sanitized = InputUtils::sanitizeJsonStrings($decoded);

            try {
                $value = json_encode($sanitized);
            } catch (\JsonException $e) {
                throw new \Exception(gettext('Unable to re-encode JSON for configuration') . ': ' . $name . ' - ' . $e->getMessage(), previous: $e);
            }
        }

        // Input-level defense: strip tags from text configs marked for sanitization.
        // NOTE: this does NOT replace output escaping. Every output context must still
        // apply context-appropriate escaping (htmlspecialchars for HTML attributes/text,
        // json_encode with HEX flags for JS contexts, etc.).
        if ($configItem->getType() === 'text' && $configItem->shouldSanitizeInput()) {
            $value = InputUtils::sanitizeText($value);
        }

        if (in_array($name, PropertyService::PROPERTY_SETTINGS, true) && $value !== '' && $value !== null && $value !== '0' && $value !== 0) {
            $connection = Propel::getWriteConnection(PropertyTableMap::DATABASE_NAME);
            $connection->transaction(function () use ($value, $configItem, $connection): void {
                $propertyId = InputUtils::filterInt($value);
                $activeId = PropertyQuery::create()->filterByProId($propertyId)
                    ->filterByProClass(PropertyService::CLASS_PERSON)->filterByProActive(true)
                    ->lockForUpdate()->select('ProId')->findOne($connection);
                if ($activeId === null) {
                    throw new \DomainException(gettext('Property not found'));
                }
                $configItem->setValue((string) $activeId);
            });

            return;
        }

        $configItem->setValue($value);
    }

    


    /** Re-reads one setting from the database, so a request-local value that a rolled-back save changed matches what is stored. */
    public static function reloadCommitted(string $name): void
    {
        self::$configs[$name]?->restoreCommitted(ConfigQuery::create()->findOneByName($name));
    }

    public static function hasValidMailServerSettings(): bool
    {
        $hasValidSettings = true;
        if (empty(self::getValue('sSMTPHost'))) {
            $hasValidSettings = false;
        }

        if (SystemConfig::getBooleanValue('bSMTPAuth') && (empty(self::getValue('sSMTPUser')) || empty(self::getValue('sSMTPPass')))) {
            $hasValidSettings = false;
        }

        return $hasValidSettings;
    }

    /**
     * Single source of truth for whether the system can actually send email.
     * Requires both the admin toggle (bEnabledEmail) and a valid SMTP config.
     * Callers should use this instead of checking either flag in isolation,
     * so password-reset / verify / notification UIs can hide consistently.
     */
    public static function isEmailEnabled(): bool
    {
        return self::getBooleanValue('bEnabledEmail') && self::hasValidMailServerSettings();
    }

    /**
     * @deprecated Use PluginManager to check Vonage plugin status instead.
     *             Will be removed in a future version.
     */
    public static function hasValidSMSServerSettings(): bool
    {
        return (!empty(self::getValue('plugin.vonage.apiKey'))) && (!empty(self::getValue('plugin.vonage.apiSecret'))) && (!empty(self::getValue('plugin.vonage.fromNumber')));
    }

    /**
     * @deprecated Use PluginManager to check OpenLP plugin status instead.
     *             Will be removed in a future version.
     */
    public static function hasValidOpenLPSettings(): bool
    {
        return !empty(self::getValue('plugin.openlp.serverUrl'));
    }

    public static function debugEnabled(): bool
    {
        return intval(self::getValue('sLogLevel')) == Level::Debug->value;
    }
}
