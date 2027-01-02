<?php

use ChurchCRM\data\Countries;
use ChurchCRM\dto\SystemConfig;
use ChurchCRM\Service\Geocoding\CensusGeocoder;
use ChurchCRM\Service\Geocoding\GeocoderChain;
use ChurchCRM\Service\Geocoding\LocationIQProvider;
use ChurchCRM\Service\Geocoding\PostcodesIoProvider;
use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\Person;
use ChurchCRM\model\ChurchCRM\PersonQuery;
use ChurchCRM\Service\GradePromotionService;
use ChurchCRM\Service\MemberSignInSettingsService;
use ChurchCRM\Utils\AddressDefaults;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Views\PhpRenderer;

$app->get('/people', function (Request $request, Response $response): Response {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    $sectionDefinitions = [
        'peopleNewMembers' => [gettext('New Members & Greeting'), 'fa-solid fa-user-plus', [
            'sNewPersonNotificationRecipientIDs', 'IncludeDataInNewPersonNotifications', 'sGreeterCustomMsg1', 'sGreeterCustomMsg2',
            'sDefaultCountry', 'sDefaultState', 'sDefaultCity', 'sDefaultZip',
        ]],
        'peopleNotifications' => [gettext('Event Notifications'), 'fa-solid fa-bell', [
            'sEventNotificationRecipientIDs', 'bEnableNewFamilyNotification', 'bEnableFamilyNoteNotification', 'bEnablePersonChangedNotification',
        ]],
        'peoplePeople' => [gettext('People'), 'fa-solid fa-user', [
            'iPersonNameStyle', 'iPersonInitialStyle', 'bHidePersonAddress', 'bHideFriendDate', 'bHideDeceasedFromDirectory',
        ]],
        'peopleFamilies' => [gettext('Families'), 'fa-solid fa-people-roof', [
            'sDirRoleHead', 'sDirRoleSpouse', 'sDirRoleChild', 'bHideWeddingDate', 'bHideFamilyNewsletter', 'bForceUppercaseZip',
        ]],
        'peopleGrades' => [gettext('Grade Promotion'), 'fa-solid fa-graduation-cap', [
            'iGradePromotionMonth', 'iGradePromotionDay',
        ]],
        'peopleMap' => [gettext('Map Settings'), 'fa-solid fa-map', [
            'iMapZoom', 'sMapTileUrl', 'bHideLatLon', 'sGeocoderProviders', 'sLocationIQApiKey', 'bSuggestAddressCorrections',
        ]],
        'peopleDirectory' => [gettext('Directory'), 'fa-solid fa-address-book', [
            'sDirectoryDisclaimer1', 'sDirectoryDisclaimer2',
        ]],
        'peopleConfirmation' => [gettext('Confirmation Letter'), 'fa-solid fa-envelope', [
            'sDear', 'sConfirm1', 'sConfirm2', 'sConfirm3', 'sConfirm4', 'sConfirm5', 'sConfirm6', 'sConfirmSincerely', 'sConfirmSigner',
        ]],
    ];

    // Short labels; the legacy sentence stays as the help text.
    $labels = [
        'iPersonNameStyle'                     => gettext('Name Format'),
        'iPersonInitialStyle'                  => gettext('Initials Format'),
        'bHidePersonAddress'                   => gettext('Hide Address Without Family'),
        'bHideFriendDate'                      => gettext('Hide Friend Date'),
        'bHideWeddingDate'                     => gettext('Hide Wedding Date'),
        'bForceUppercaseZip'                   => gettext('Uppercase ZIP/Postal Codes'),
        'bHideDeceasedFromDirectory'           => gettext('Hide Deceased from Directory'),
        'sDirRoleHead'                         => gettext('Head of Household Role'),
        'sDirRoleSpouse'                       => gettext('Spouse Role'),
        'sDirRoleChild'                        => gettext('Child Role'),
        'bHideFamilyNewsletter'                => gettext('Hide Newsletter Subscriptions'),
        'sNewPersonNotificationRecipientIDs'   => gettext('Notification Recipients'),
        'sEventNotificationRecipientIDs'       => gettext('Notification Recipients'),
        'bEnableNewFamilyNotification'         => gettext('New Family'),
        'bEnableFamilyNoteNotification'        => gettext('New Family Note'),
        'bEnablePersonChangedNotification'     => gettext('Person Details Changed'),
        'IncludeDataInNewPersonNotifications'  => gettext('Include Details in Notifications'),
        'sGreeterCustomMsg1'                   => gettext('Greeter Message 1'),
        'sGreeterCustomMsg2'                   => gettext('Greeter Message 2'),
        'sDefaultCountry'                      => gettext('Default Country'),
        'sDefaultState'                        => gettext('Default State'),
        'sDefaultCity'                         => gettext('Default City'),
        'sDefaultZip'                          => gettext('Default ZIP Code'),
        'iMapZoom'                             => gettext('Default Map View'),
        'sMapTileUrl'                          => gettext('Map Tile Server'),
        'bHideLatLon'                          => gettext('Hide Latitude/Longitude'),
        'sGeocoderProviders'                   => gettext('Geocoding service'),
        'sLocationIQApiKey'                    => gettext('LocationIQ API Key'),
        'bSuggestAddressCorrections'           => gettext('Suggest address corrections from geocoding'),
        'sDear'                                => gettext('Greeting'),
        'sConfirmSincerely'                    => gettext('Closing'),
        'sConfirmSigner'                       => gettext('Signer'),
        'sConfirm1'                            => sprintf(gettext('Letter Text %d'), 1),
        'sConfirm2'                            => sprintf(gettext('Letter Text %d'), 2),
        'sConfirm3'                            => sprintf(gettext('Letter Text %d'), 3),
        'sConfirm4'                            => sprintf(gettext('Letter Text %d'), 4),
        'sConfirm5'                            => sprintf(gettext('Letter Text %d'), 5),
        'sConfirm6'                            => sprintf(gettext('Letter Text %d'), 6),
        'sDirectoryDisclaimer1'                => sprintf(gettext('Disclaimer %d'), 1),
        'sDirectoryDisclaimer2'                => sprintf(gettext('Disclaimer %d'), 2),
        'iGradePromotionMonth'                 => gettext('Promotion Month'),
        'iGradePromotionDay'                   => gettext('Promotion Day'),
    ];

    $sections = [];
    foreach ($sectionDefinitions as $id => [$title, $icon, $keys]) {
        $settings = array_map(function (array $setting) use ($labels): array {
            $setting['label'] = $labels[$setting['name']] ?? $setting['label'];
            if ($setting['tooltip'] === $setting['label']) {
                unset($setting['tooltip']);
            }

            if ($setting['name'] === 'sDefaultCountry') {
                $setting['type'] = 'country';
                unset($setting['choices']);
                $setting['tooltip'] = gettext('Used for new records and for geocoding when a record has no country.');
            }

            if ($setting['name'] === 'sDefaultState') {
                $setting['type'] = 'state';
                $setting['country'] = 'sDefaultCountry';
                unset($setting['tooltip']);
            }

            if (in_array($setting['name'], ['sGreeterCustomMsg1', 'sGreeterCustomMsg2', 'sConfirm1', 'sConfirm2', 'sConfirm3', 'sConfirm4', 'sConfirm5', 'sConfirm6', 'sDirectoryDisclaimer1', 'sDirectoryDisclaimer2'], true)) {
                $setting['type'] = 'textarea';
            }
            if ($setting['name'] === GeocoderChain::CONFIG_KEY) {
                $setting['type'] = 'ranking';
                $setting['choices'] = [
                    ['value' => '', 'label' => gettext('None (geocoding off)')],
                    ['value' => 'Nominatim', 'label' => gettext('Nominatim (worldwide)')],
                    ['value' => LocationIQProvider::NAME . ', Nominatim', 'label' => gettext('LocationIQ (worldwide, API key), Nominatim as backup')],
                ];
                // A country's own service is offered there, or elsewhere only while it is the saved choice.
                $country = Countries::toISO(AddressDefaults::country());
                $saved = trim(SystemConfig::getValue(GeocoderChain::CONFIG_KEY));
                $national = [
                    ['US', CensusGeocoder::NAME, gettext('US Census (United States), Nominatim as backup'), gettext('US Census only (United States, no backup)')],
                    ['GB', PostcodesIoProvider::NAME, gettext('Postcodes.io (United Kingdom), Nominatim as backup'), gettext('Postcodes.io only (United Kingdom, no backup)')],
                ];
                foreach ($national as [$iso, $provider, $label, $onlyLabel]) {
                    if (in_array($country, ['', $iso], true) || str_starts_with($saved, $provider)) {
                        $setting['choices'][] = ['value' => $provider . ', Nominatim', 'label' => $label];
                        $setting['choices'][] = ['value' => $provider, 'label' => $onlyLabel];
                    }
                }
            }
            if (in_array($setting['name'], ['sNewPersonNotificationRecipientIDs', 'sEventNotificationRecipientIDs'], true)) {
                $ids = array_filter(explode(',', SystemConfig::getValue($setting['name'])), is_numeric(...));
                $setting['type'] = 'persons';
                $setting['selected'] = array_map(
                    fn ($person): array => ['id' => $person->getId(), 'text' => $person->getFullName()],
                    iterator_to_array(PersonQuery::create()->filterById($ids)->find()),
                );
            }

            return $setting;
        }, SystemConfig::getSettingsConfig($keys));

        if ($id === 'peopleNewMembers') {
            $withHeading = [];
            foreach ($settings as $setting) {
                if ($setting['name'] === 'sDefaultCountry') {
                    $withHeading[] = [
                        'name' => 'newRecordDefaultsHeading',
                        'type' => 'heading',
                        'label' => gettext('New Record Defaults'),
                        'buttonId' => 'copy-church-address',
                        'buttonLabel' => gettext('Copy from Church Info'),
                        'buttonIcon' => 'fa-solid fa-church',
                    ];
                }
                $withHeading[] = $setting;
            }
            $settings = $withHeading;
        }

        $sections[] = ['id' => $id, 'title' => $title, 'icon' => $icon, 'settings' => $settings];
    }

    $pageArgs = [
        'sRootPath'     => SystemURLs::getRootPath(),
        'sPageTitle'    => gettext('People Settings'),
        'aBreadcrumbs'  => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('People Settings')],
        ]),
        'sections'      => $sections,
        'gradePromotion' => gradePromotionSummary(),
        'memberSignIn'  => ['on' => SystemConfig::getBooleanValue('bMemberSignIn'), 'emailProblem' => (new MemberSignInSettingsService())->emailProblem()],
        'listLinks'     => array_values(array_filter([
            [gettext('Person Classifications'), '/admin/system/options?mode=classes', 'fa-tags'],
            [gettext('Person Properties'), '/people/properties/p', 'fa-person-half-dress'],
            [gettext('Person Custom Fields'), '/admin/people/custom-fields', 'fa-sliders'],
            [gettext('Important Date Types'), '/admin/people/important-dates', 'fa-calendar-day'],
            [gettext('Grades'), '/admin/system/options?mode=grades', 'fa-graduation-cap'],
            [gettext('Family Roles'), '/admin/system/options?mode=famroles', 'fa-people-roof'],
            [gettext('Family Properties'), '/people/properties/f', 'fa-people-roof'],
            [gettext('Family Custom Fields'), '/admin/people/family-custom-fields', 'fa-sliders'],
        ])),
    ];

    return $renderer->render($response, 'people.php', $pageArgs);
});

$app->get('/people/important-dates', function (Request $request, Response $response): Response {
    $renderer = new PhpRenderer(__DIR__ . '/../views/');

    return $renderer->render($response, 'important-date-types.php', [
        'sRootPath'     => SystemURLs::getRootPath(),
        'sPageTitle'    => gettext('Important Date Types'),
        'sPageSubtitle' => gettext('Yearly dates your church records on people and families, such as baptisms and dedications'),
        'aBreadcrumbs'  => PageHeader::breadcrumbs([
            [gettext('People'), '/people/dashboard'],
            [gettext('People Settings'), '/admin/people'],
            [gettext('Important Date Types')],
        ]),
    ]);
});

/**
 * @return array{lastAt: string, lastRun: ?string, promotedThisYear: bool, lastBy: ?string, lastResult: ?array, nextDateText: string, preview: array{moved: int, finished: int}}
 */
function gradePromotionSummary(): array
{
    $status = GradePromotionService::status();
    $result = $status['lastResult'];
    $lastBy = null;
    if ($result !== null) {
        $userId = (int) ($result['userId'] ?? 0);
        $lastBy = $userId === Person::SCHEDULED_TASK
            ? gettext('Scheduled Task')
            : (PersonQuery::create()->findPk($userId)?->getFullName() ?? gettext('Unknown'));
    }

    return [
        'lastAt' => $status['lastAt'],
        'lastRun' => $status['lastRunText'],
        'promotedThisYear' => $status['promotedThisYear'],
        'lastBy' => $lastBy,
        'lastResult' => $result,
        'nextDateText' => $status['nextDateText'],
        'preview' => $status['preview'],
    ];
}
