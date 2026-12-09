<?php

use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\SessionOnlyMiddleware;

require_once __DIR__ . '/../../controllers/PersonCustomFieldsController.php';
require_once __DIR__ . '/../../controllers/CustomFieldsController.php';

$app->get('/people/custom-fields', [PersonCustomFieldsController::class, 'show'])
    ->add(new SessionOnlyMiddleware());
$app->post('/people/custom-fields', [PersonCustomFieldsController::class, 'submit'])
    ->add(new CSRFMiddleware('person_custom_fields'))
    ->add(new SessionOnlyMiddleware());

$app->get('/people/family-custom-fields', [CustomFieldsController::class, 'show'])
    ->setArgument('recordType', 'family')
    ->add(new SessionOnlyMiddleware());
$app->post('/people/family-custom-fields', [CustomFieldsController::class, 'submit'])
    ->setArgument('recordType', 'family')
    ->add(new CSRFMiddleware('family_custom_fields'))
    ->add(new SessionOnlyMiddleware());
