<?php

use ChurchCRM\dto\SystemURLs;
use ChurchCRM\model\ChurchCRM\FamilyCustomMaster;
use ChurchCRM\model\ChurchCRM\FamilyCustomMasterQuery;
use ChurchCRM\model\ChurchCRM\GroupQuery;
use ChurchCRM\model\ChurchCRM\ListOptionQuery;
use ChurchCRM\model\ChurchCRM\PersonCustomMasterQuery;
use ChurchCRM\Service\CustomFieldDefinitionService;
use ChurchCRM\Service\CustomFieldService;
use ChurchCRM\Slim\SlimUtils;
use ChurchCRM\Utils\CustomFieldUtils;
use ChurchCRM\Utils\InputUtils;
use ChurchCRM\view\PageHeader;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Message\ServerRequestInterface as Request;
use Slim\Exception\HttpBadRequestException;
use Slim\Views\PhpRenderer;

/**
 * The family custom field editor, served at /people/family-custom-fields. The person
 * editor is PersonCustomFieldsController.
 */
class CustomFieldsController
{
    private const int SECURITY_LIST_ID = 5;

    /**
     * @param array<string, mixed> $args
     */
    public static function show(Request $request, Response $response, array $args): Response
    {
        return self::render($response, $args['recordType']);
    }

    /**
     * @param array<string, mixed> $args
     */
    public static function submit(Request $request, Response $response, array $args): Response
    {
        $recordType = $args['recordType'];
        $body = (array) $request->getParsedBody();
        $service = new CustomFieldDefinitionService();
        $submitted = [];
        $addError = null;
        $errors = [];

        if (isset($body['saveChanges'])) {
            foreach ((array) ($body['fields'] ?? []) as $id => $values) {
                if (!is_array($values) || !is_string($values['name'] ?? null)) {
                    throw new HttpBadRequestException($request);
                }
                $submitted[$id] = [
                    'name' => $values['name'],
                    'fieldSecurity' => self::readSecurityOption($request, $values['fieldSecurity'] ?? null),
                ];
                if (isset($values['special'])) {
                    $submitted[$id]['special'] = self::readInteger($values['special']);
                }
            }
            $errors = $service->saveFamilyFields($submitted);
        } elseif (isset($body['addField'])) {
            $addError = $service->addFamilyField(
                (string) ($body['newFieldName'] ?? ''),
                self::readInteger($body['newFieldType'] ?? null),
                self::readSecurityOption($request, $body['newFieldSec'] ?? null),
            );
        }

        if ($errors === [] && $addError === null) {
            return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . self::page($recordType)['path']);
        }

        return self::render($response, $recordType, $addError, $errors, $submitted);
    }

    /**
     * @return array{path: string, title: string, subtitle: string, breadcrumb: string, existingTitle: string, emptyText: string, listMode: string}
     */
    private static function page(string $recordType): array
    {
        return match ($recordType) {
            'person' => [
                'path' => '/admin/people/custom-fields',
                'title' => gettext('Custom Person Fields Editor'),
                'subtitle' => gettext('Define custom fields to collect additional person data'),
                'breadcrumb' => gettext('Custom Person Fields'),
                'existingTitle' => gettext('Existing Custom Person Fields'),
                'emptyText' => gettext('No custom person fields have been added yet'),
                'listMode' => 'custom',
            ],
            'family' => [
                'path' => '/admin/people/family-custom-fields',
                'title' => gettext('Custom Family Fields Editor'),
                'subtitle' => gettext('Define custom fields to collect additional family data'),
                'breadcrumb' => gettext('Custom Family Fields'),
                'existingTitle' => gettext('Existing Custom Family Fields'),
                'emptyText' => gettext('No custom Family fields have been added yet'),
                'listMode' => 'famcustom',
            ],
        };
    }

    private static function readSecurityOption(Request $request, mixed $value): int
    {
        $option = self::readInteger($value);
        if ($option <= 0) {
            throw new HttpBadRequestException($request);
        }

        return $option;
    }

    private static function readInteger(mixed $value): int
    {
        return is_int($value) || is_string($value) ? InputUtils::filterInt($value) : 0;
    }

    /**
     * @param array<string, array{name?: string, special?: string}>              $errors    keyed by field id
     * @param array<string, array{name: string, fieldSecurity: int, special?: int}> $submitted refused values to show again
     */
    private static function render(Response $response, string $recordType, ?string $addError = null, array $errors = [], array $submitted = []): Response
    {
        $page = self::page($recordType);
        $query = $recordType === 'person' ? PersonCustomMasterQuery::create() : FamilyCustomMasterQuery::create();

        $fields = [];
        foreach ($query->orderByOrder()->find() as $field) {
            $id = (string) $field->getPrimaryKey();
            $fields[] = ($submitted[$id] ?? []) + [
                'id' => $id,
                'typeId' => (int) $field->getTypeId(),
                'name' => (string) $field->getName(),
                'special' => (int) ($field instanceof FamilyCustomMaster ? $field->getCustomSpecial() : $field->getSpecial()),
                'fieldSecurity' => (int) $field->getFieldSecurity(),
                'invalidColumn' => !CustomFieldService::isValidColumnName($id),
            ];
        }

        $securityOptions = [];
        foreach (ListOptionQuery::create()->filterById(self::SECURITY_LIST_ID)->orderByOptionSequence()->find() as $option) {
            $securityOptions[(int) $option->getOptionId()] = (string) $option->getOptionName();
        }

        $groups = [];
        foreach (GroupQuery::create()->orderByName()->find() as $group) {
            $groups[(int) $group->getId()] = (string) $group->getName();
        }

        return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'custom-fields.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => $page['title'],
            'sPageSubtitle' => $page['subtitle'],
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('People'), '/people/dashboard'],
                [$page['breadcrumb']],
            ]),
            'sPageHeaderButtons' => PageHeader::peopleSettingsButton(),
            'recordType' => $recordType,
            'formAction' => SystemURLs::getRootPath() . $page['path'],
            'existingTitle' => $page['existingTitle'],
            'emptyText' => $page['emptyText'],
            'listMode' => $page['listMode'],
            'fieldTypes' => CustomFieldUtils::getPropTypes(),
            'fields' => $fields,
            'securityOptions' => $securityOptions,
            'groups' => $groups,
            'addError' => $addError,
            'errors' => $errors,
        ]);
    }
}
