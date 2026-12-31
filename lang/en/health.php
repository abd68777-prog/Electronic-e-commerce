<?php

return [
    'down' => 'Services not working: :services',
    'separator' => ', ',
    'services' => [
        'database' => 'database',
        'cache' => 'cache',
        'queue' => 'queue worker',
        'scheduler' => 'scheduler',
    ],
];
