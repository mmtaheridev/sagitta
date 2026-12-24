<?php

declare(strict_types=1);

namespace Sagitta\Tests\Fixtures;

use Sagitta\RouteAttribute as Route;

/** Fixture controller exercising Router::attach()'s attribute-scanning path in RoutingCorrectnessTest. */
final class AttributeController
{
    #[Route('GET', '/attr/{id}')]
    public function show(string $id): string
    {
        return $id;
    }

    #[Route(['GET', 'POST'], '/attr/create')]
    public function create(): string
    {
        return 'create';
    }
}
