<?php

namespace ChurchCRM\Plugins\HelloWorld;

use ChurchCRM\Plugin\AbstractPlugin;
use ChurchCRM\Plugin\Hook\HookManager;
use ChurchCRM\Plugin\Hooks;

class HelloWorldPlugin extends AbstractPlugin
{
    public function getId(): string
    {
        return 'hello-world';
    }

    public function getName(): string
    {
        return 'Hello World';
    }

    public function getDescription(): string
    {
        return 'Cypress fixture that logs when a person is created.';
    }

    public function boot(): void
    {
        HookManager::addAction(Hooks::PERSON_CREATED, function (): void {
            $this->log('Hello World: person created');
        });
    }
}
