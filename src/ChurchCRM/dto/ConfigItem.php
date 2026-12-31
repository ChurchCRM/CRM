<?php

namespace ChurchCRM\dto;

use ChurchCRM\model\ChurchCRM\Config;

class ConfigItem
{
    private $name;
    private $value;
    private $type;
    private $default;
    private $tooltip;
    private $url;
    private $data;
    private $dbConfigItem;
    private $section;
    private $category;
    private $sanitizeInput;

    public function __construct($name, $type, $default, $tooltip = '', $url = '', $data = '', $sanitizeInput = true)
    {
        $this->name = $name;
        $this->type = $type;
        $this->default = $default;
        $this->tooltip = $tooltip;
        $this->data = $data;
        $this->url = $url;
        $this->sanitizeInput = $sanitizeInput;
    }

    public function getName()
    {
        return $this->name;
    }

    public function getUrl()
    {
        return $this->url;
    }

    public function setDBConfigObject($dbConfigItem): void
    {
        $this->dbConfigItem = $dbConfigItem;
        $this->value = $dbConfigItem->getValue();
    }

    /** Aligns the request-local value with the stored row after a rolled-back save; null means no row. */
    public function restoreCommitted(?Config $row): void
    {
        $this->dbConfigItem = $row;
        $this->value = $row?->getValue();
    }

    public function getDBConfigObject()
    {
        return $this->dbConfigItem;
    }

    public function getValue()
    {
        if (isset($this->value)) {
            return $this->value;
        } else {
            return $this->default;
        }
    }

    public function getBooleanValue(): bool
    {
        return boolval($this->getValue());
    }

    public function setValue($value): void
    {
        if ($value == $this->getDefault()) {
          //if the value is being set to the default value
            if (isset($this->dbConfigItem)) { //and the item exists
            //delete the item
                $this->dbConfigItem->delete();
                $this->dbConfigItem = null;
            }
            $this->value = null;
        } else {
            //if the value is being set to a non-default value
            if (!isset($this->dbConfigItem)) {
                //create the item if it doesn't exist
                $this->dbConfigItem = new Config();
                $this->dbConfigItem->setName($this->getName());
            }
            //set the values, and save it
            $this->dbConfigItem->setValue($value);
            $this->dbConfigItem->save();
            $this->value = $value;
        }
    }

    public function getDefault()
    {
        return $this->default;
    }

    public function getType()
    {
        return $this->type;
    }

    public function getTooltip()
    {
        return $this->tooltip;
    }

    public function getSection()
    {
        return $this->section;
    }

    public function getCategory()
    {
        return $this->category;
    }

    public function getData()
    {
        return $this->data;
    }

    public function shouldSanitizeInput(): bool
    {
        return $this->sanitizeInput;
    }
}
