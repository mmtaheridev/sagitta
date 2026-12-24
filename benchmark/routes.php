<?php

declare(strict_types=1);

/**
 * Shared route table used by every router in run.php: a flat list of
 * ['name' => string, 'method' => string, 'path' => string].
 *
 * Paths use the placeholder notation Sagitta and FastRoute share ({id},
 * {id:[0-9]+}, trailing {path*} catch-alls); run.php translates it for the
 * routers that spell things differently. The mix reflects a mid-size REST API:
 * static routes at several depths, single and multi-placeholder dynamic routes,
 * a constrained placeholder, a catch-all, and GET/POST/PUT/PATCH/DELETE spread
 * over overlapping paths.
 *
 * Entries named probe.* are the ones the benchmark scenarios request: the
 * first, middle and last routes of the table, so best, average and worst
 * positions are all measured.
 */

$routes = [];

// -- best-case probes: first two entries in the table --------------------
$routes[] = ['name' => 'probe.static.first', 'method' => 'GET', 'path' => '/health'];
$routes[] = ['name' => 'probe.dynamic.first', 'method' => 'GET', 'path' => '/api/v1/users/{id}'];

// -- a handful of top-level static routes, no version prefix -------------
$routes[] = ['name' => 'root', 'method' => 'GET', 'path' => '/'];
$routes[] = ['name' => 'status', 'method' => 'GET', 'path' => '/status'];
$routes[] = ['name' => 'ping', 'method' => 'GET', 'path' => '/ping'];
$routes[] = ['name' => 'api.version', 'method' => 'GET', 'path' => '/api/v1'];

// -- top-level resources, each under its own first path segment ----------
$topLevelResources = ['gadgets', 'gizmos', 'doodads', 'sprockets', 'contraptions'];
$routes[] = ['name' => 'widgets.index', 'method' => 'GET', 'path' => '/widgets'];
$routes[] = ['name' => 'probe.dynamic.distinct', 'method' => 'GET', 'path' => '/widgets/{id}'];
foreach ($topLevelResources as $resource) {
    $routes[] = ['name' => "{$resource}.index", 'method' => 'GET', 'path' => "/{$resource}"];
    $routes[] = ['name' => "{$resource}.show", 'method' => 'GET', 'path' => "/{$resource}/{id}"];
}

// -- users resource, fleshed out beyond the probe entry above ------------
$routes[] = ['name' => 'users.index', 'method' => 'GET', 'path' => '/api/v1/users'];
$routes[] = ['name' => 'users.store', 'method' => 'POST', 'path' => '/api/v1/users'];
$routes[] = ['name' => 'users.update', 'method' => 'PUT', 'path' => '/api/v1/users/{id}'];
$routes[] = ['name' => 'users.patch', 'method' => 'PATCH', 'path' => '/api/v1/users/{id}'];
$routes[] = ['name' => 'users.destroy', 'method' => 'DELETE', 'path' => '/api/v1/users/{id}'];
$routes[] = ['name' => 'users.profile', 'method' => 'GET', 'path' => '/api/v1/users/{id:[0-9]+}/profile'];

// -- first block of CRUD resources, registered before the middle probes --
$resourcesBeforeMiddle = [
    'posts', 'comments', 'orders', 'products', 'categories', 'tags', 'invoices',
    'teams', 'projects', 'tasks', 'notifications', 'sessions', 'webhooks',
    'reviews', 'coupons',
];

foreach ($resourcesBeforeMiddle as $resource) {
    $routes[] = ['name' => "{$resource}.index", 'method' => 'GET', 'path' => "/api/v1/{$resource}"];
    $routes[] = ['name' => "{$resource}.store", 'method' => 'POST', 'path' => "/api/v1/{$resource}"];
    $routes[] = ['name' => "{$resource}.show", 'method' => 'GET', 'path' => "/api/v1/{$resource}/{id}"];
    $routes[] = ['name' => "{$resource}.update", 'method' => 'PUT', 'path' => "/api/v1/{$resource}/{id}"];
    $routes[] = ['name' => "{$resource}.patch", 'method' => 'PATCH', 'path' => "/api/v1/{$resource}/{id}"];
    $routes[] = ['name' => "{$resource}.destroy", 'method' => 'DELETE', 'path' => "/api/v1/{$resource}/{id}"];
}

// -- average-case probes: roughly the middle of the table ----------------
$routes[] = ['name' => 'probe.static.middle', 'method' => 'GET', 'path' => '/api/v1/health-check'];
$routes[] = ['name' => 'probe.dynamic.middle', 'method' => 'GET', 'path' => '/api/v1/orders/{id}/status'];
$routes[] = [
    'name' => 'probe.multi.deep',
    'method' => 'GET',
    'path' => '/api/v1/users/{userId}/orders/{orderId}/comments/{commentId}',
];

// a couple more multi-param nested routes, for realism beyond the single probe.
$routes[] = [
    'name' => 'posts.comments.show',
    'method' => 'GET',
    'path' => '/api/v1/posts/{postId}/comments/{commentId}',
];
$routes[] = [
    'name' => 'teams.projects.tasks.show',
    'method' => 'GET',
    'path' => '/api/v1/teams/{teamId}/projects/{projectId}/tasks/{taskId}',
];

// -- second block of CRUD resources, registered after the middle probes --
$resourcesAfterMiddle = [
    'shipments', 'payments', 'subscriptions', 'addresses', 'attachments',
    'images', 'videos', 'audio-tracks', 'playlists', 'albums', 'artists',
    'venues', 'events', 'tickets', 'discounts', 'wallets', 'transactions',
    'warehouses',
];

foreach ($resourcesAfterMiddle as $resource) {
    $routes[] = ['name' => "{$resource}.index", 'method' => 'GET', 'path' => "/api/v1/{$resource}"];
    $routes[] = ['name' => "{$resource}.store", 'method' => 'POST', 'path' => "/api/v1/{$resource}"];
    $routes[] = ['name' => "{$resource}.show", 'method' => 'GET', 'path' => "/api/v1/{$resource}/{id}"];
    $routes[] = ['name' => "{$resource}.update", 'method' => 'PUT', 'path' => "/api/v1/{$resource}/{id}"];
    $routes[] = ['name' => "{$resource}.patch", 'method' => 'PATCH', 'path' => "/api/v1/{$resource}/{id}"];
    $routes[] = ['name' => "{$resource}.destroy", 'method' => 'DELETE', 'path' => "/api/v1/{$resource}/{id}"];
}

// -- a constrained placeholder inside a segment and a catch-all, near the tail --
$routes[] = ['name' => 'files.report', 'method' => 'GET', 'path' => '/api/v1/files/report-{id:[0-9]+}.pdf'];
$routes[] = ['name' => 'files.catchAll', 'method' => 'GET', 'path' => '/api/v1/files/{path*}'];

// -- a few fixed static routes: auth, admin -------------------------------
$routes[] = ['name' => 'auth.login', 'method' => 'POST', 'path' => '/api/v1/auth/login'];
$routes[] = ['name' => 'auth.logout', 'method' => 'POST', 'path' => '/api/v1/auth/logout'];
$routes[] = ['name' => 'auth.refresh', 'method' => 'POST', 'path' => '/api/v1/auth/refresh'];
$routes[] = ['name' => 'admin.dashboard', 'method' => 'GET', 'path' => '/api/v1/admin/dashboard'];

// -- worst-case probes: last two entries in the table ---------------------
$routes[] = ['name' => 'probe.dynamic.last', 'method' => 'GET', 'path' => '/api/v1/audits/{id}/detail'];
$routes[] = ['name' => 'probe.static.last', 'method' => 'GET', 'path' => '/api/v1/audits/export'];

return $routes;
