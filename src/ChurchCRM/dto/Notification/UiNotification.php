<?php

namespace ChurchCRM\dto\Notification;

use JsonSerializable;

class UiNotification implements JsonSerializable
{
    public function __construct(
        private string $id,
        private string $dismissSettingKey,
        private string $title,
        private string $message = '',
        private string $url = '',
        private string $type = 'info',
        private string $icon = 'info-circle',
        private string $details = '',
    ) {
    }

    public function getId(): string
    {
        return $this->id;
    }

    public function getDismissSettingKey(): string
    {
        return $this->dismissSettingKey;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getMessage(): string
    {
        return $this->message;
    }

    public function getUrl(): string
    {
        return $this->url;
    }

    public function getDetails(): string
    {
        return $this->details;
    }

    public function getType(): string
    {
        return $this->type;
    }

    public function getIcon(): string
    {
        return $this->icon;
    }

    public function jsonSerialize(): array
    {
        return [
            'id'                => $this->id,
            'dismissSettingKey' => $this->dismissSettingKey,
            'title'             => $this->title,
            'message'           => $this->message,
            'url'               => $this->url,
            'type'              => $this->type,
            'icon'              => $this->icon,
        ];
    }
}
