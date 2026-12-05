<?php

use ChurchCRM\Slim\Middleware\CSRFMiddleware;
use ChurchCRM\Slim\Middleware\SessionOnlyMiddleware;

require_once __DIR__ . '/../../controllers/PersonCustomFieldsController.php';

$app->get('/people/custom-fields', [PersonCustomFieldsController::class, 'show'])
    ->add(new SessionOnlyMiddleware());
$app->post('/people/custom-fields', [PersonCustomFieldsController::class, 'submit'])
    ->add(new CSRFMiddleware('person_custom_fields'))
    ->add(new SessionOnlyMiddleware());
