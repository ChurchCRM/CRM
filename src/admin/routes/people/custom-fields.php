<?php

use ChurchCRM\Slim\Middleware\CSRFMiddleware;

require_once __DIR__ . '/../../controllers/PersonCustomFieldsController.php';

$app->get('/people/custom-fields', [PersonCustomFieldsController::class, 'show']);
$app->post('/people/custom-fields', [PersonCustomFieldsController::class, 'submit'])
    ->add(new CSRFMiddleware('person_custom_fields'));
