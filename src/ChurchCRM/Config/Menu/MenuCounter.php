<?php

namespace ChurchCRM\Config\Menu;

class MenuCounter
{
    public function __construct(
        private $name,
        private $css,
        private $initValue = 0,
        private $title = '',
    ) {
    }

    /**
     * @return string
     */
    public function getName()
    {
        return $this->name;
    }

    /**
     * @return string
     */
    public function getCss()
    {
        return $this->css;
    }

    /**
     * @return int
     */
    public function getInitValue()
    {
        return $this->initValue;
    }

    /**
     * @return string
     */
    public function getTitle()
    {
        return $this->title;
    }
}
