<?php

use ChurchCRM\dto\SystemURLs;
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

class PersonCustomFieldsController
{
    private const int SECURITY_LIST_ID = 5;

    public static function show(Request $request, Response $response): Response
    {
        return self::render($response);
    }

    public static function submit(Request $request, Response $response): Response
    {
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
            $errors = $service->savePersonFields($submitted);
        } elseif (isset($body['addField'])) {
            $addError = $service->addPersonField(
                (string) ($body['newFieldName'] ?? ''),
                self::readInteger($body['newFieldType'] ?? null),
                self::readSecurityOption($request, $body['newFieldSec'] ?? null),
            );
        }

        if ($errors === [] && $addError === null) {
            return SlimUtils::renderRedirect($response, SystemURLs::getRootPath() . '/admin/people/custom-fields');
        }

        return self::render($response, $addError, $errors, $submitted);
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
    private static function render(Response $response, ?string $addError = null, array $errors = [], array $submitted = []): Response
    {
        $fields = [];
        foreach (PersonCustomMasterQuery::create()->orderByOrder()->find() as $field) {
            $fields[] = ($submitted[$field->getId()] ?? []) + [
                'id' => $field->getId(),
                'typeId' => (int) $field->getTypeId(),
                'name' => (string) $field->getName(),
                'special' => (int) $field->getSpecial(),
                'fieldSecurity' => (int) $field->getFieldSecurity(),
                'invalidColumn' => !CustomFieldService::isValidColumnName($field->getId()),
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

        return (new PhpRenderer(__DIR__ . '/../views/'))->render($response, 'person-custom-fields.php', [
            'sRootPath' => SystemURLs::getRootPath(),
            'sPageTitle' => gettext('Custom Person Fields Editor'),
            'sPageSubtitle' => gettext('Define custom fields to collect additional person data'),
            'aBreadcrumbs' => PageHeader::breadcrumbs([
                [gettext('People'), '/people/dashboard'],
                [gettext('Custom Person Fields')],
            ]),
            'sPageHeaderButtons' => PageHeader::peopleSettingsButton(),
            'fieldTypes' => CustomFieldUtils::getPropTypes(),
            'fields' => $fields,
            'securityOptions' => $securityOptions,
            'groups' => $groups,
            'addError' => $addError,
            'errors' => $errors,
        ]);
    }
}
