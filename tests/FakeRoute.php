<?php

namespace Perfbase\Slim\Tests;

class FakeRoute
{
    private string $pattern;

    private ?string $name;

    public function __construct(string $pattern, ?string $name = null)
    {
        $this->pattern = $pattern;
        $this->name = $name;
    }

    public function getPattern(): string
    {
        return $this->pattern;
    }

    public function getName(): ?string
    {
        return $this->name;
    }
}
