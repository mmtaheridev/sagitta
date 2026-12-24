<?php

declare(strict_types=1);

/**
 * Route tables for the mixed-traffic benchmark: a small one, the shared table
 * from routes.php, and a large generated one. Every resource gets eight routes
 * (list, create, show, update, delete, edit, nested, and a constrained two-part
 * route), spread over three prefixes.
 *
 * @return array<string, list<array{name:string,method:string,path:string}>> keyed by route count
 */
function mixedTables(): array
{
    $words = ['alpha', 'bravo', 'cargo', 'delta', 'echo', 'fleet', 'gamma', 'hotel', 'index', 'joint', 'kappa', 'lunar', 'metal',
        'north', 'ocean', 'piano', 'quart', 'river', 'solar', 'tango', 'union', 'vivid', 'water', 'xenon', 'yield', 'zebra'];
    $generate = static function (int $resources) use ($words): array {
        $routes = [];
        for ($i = 0; $i < $resources; $i++) {
            $name = $words[$i % 26] . ($i > 25 ? '-' . $words[intdiv($i, 26)] : '');
            $prefix = ['', '/api/v2', '/admin'][$i % 3];
            $shapes = [['GET', ''], ['POST', ''], ['GET', '/{id}'], ['PUT', '/{id}'], ['DELETE', '/{id}'], ['GET', '/{id}/edit'],
                ['GET', '/{id}/notes/{note}'], ['GET', '/{slug}/by/{who:[a-z]+}']];
            foreach ($shapes as $j => [$method, $suffix]) {
                $routes[] = ['name' => "r{$i}.{$j}", 'method' => $method, 'path' => "{$prefix}/{$name}{$suffix}"];
            }
        }

        return $routes;
    };

    $tables = [];
    foreach ([$generate(3), require __DIR__ . '/routes.php', $generate(125)] as $routes) {
        $tables[count($routes) . ' routes'] = $routes;
    }

    return $tables;
}
