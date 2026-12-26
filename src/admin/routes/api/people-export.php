<?php

use ChurchCRM\Slim\Middleware\Request\Auth\PermissionRoleAuthMiddleware;

// Registered outside the administrator group: export.people is its own permission.
$app->get('/api/database/people/export/chmeetings', 'exportChMeetings')->add(new PermissionRoleAuthMiddleware('export.people'));
