<?php

use CodeIgniter\Router\RouteCollection;

/** @var RouteCollection $routes */
$routes->group('v1', static function (RouteCollection $routes): void {
    $routes->post('render', 'V1\Render::index');
    $routes->get('health', 'V1\Health::index');
});

$routes->set404Override('App\Controllers\V1\NotFound::index');
