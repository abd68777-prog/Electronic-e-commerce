<?php

return [

    /*
    | Public routes (no login): GET {route_prefix}/governorates and GET {route_prefix}/governorates/{id}/districts.
    */
    'route_prefix' => env('LOCATIONS_ROUTE_PREFIX', 'api/v1/locations'),

    'route_middleware' => ['api'],

    /*
    | Middleware for the admin routes (built later in T23).
    */
    'admin_middleware' => ['api', 'auth:sanctum'],

];
