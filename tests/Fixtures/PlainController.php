<?php

declare(strict_types=1);

namespace Sagitta\Tests\Fixtures;

/** Fixture controller with no route attributes, used to test Router::attach() against a class that contributes nothing. */
final class PlainController
{
    public function index(): string
    {
        return 'index';
    }
}
