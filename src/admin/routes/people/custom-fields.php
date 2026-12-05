<?php

use ChurchCRM\Slim\Middleware\CSRFMiddleware;

require_once __DIR__ . '/../../controllers/CustomFieldsController.php';

foreach (['person' => '/people/custom-fields', 'family' => '/people/family-custom-fields'] as $recordType => $path) {
    $app->get($path, [CustomFieldsController::class, 'show'])
        ->setArgument('recordType', $recordType);
    $app->post($path, [CustomFieldsController::class, 'submit'])
        ->setArgument('recordType', $recordType)
        ->add(new CSRFMiddleware($recordType . '_custom_fields'));
}
