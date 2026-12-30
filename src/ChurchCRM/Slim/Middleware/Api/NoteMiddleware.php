<?php

namespace ChurchCRM\Slim\Middleware\Api;

use ChurchCRM\Authentication\AuthenticationManager;
use ChurchCRM\model\ChurchCRM\NoteQuery;

class NoteMiddleware extends AbstractEntityMiddleware
{
    protected function getRouteParamName(): string
    {
        return 'noteId';
    }

    protected function getAttributeName(): string
    {
        return 'note';
    }

    protected function loadEntity(string $id): mixed
    {
        $note = NoteQuery::create()->findPk((int) $id);

        // A private note the user may not read is not found, so its existence stays private.
        return $note?->isVisibleTo(AuthenticationManager::getCurrentUser()) ? $note : null;
    }

    protected function getNotFoundMessage(): string
    {
        return gettext('Note not found.');
    }
}
