<?php

return [
    'system' => 'System',
    'columns' => [
        'at' => 'Date and time',
        'actor' => 'Who',
        'kind' => 'Kind',
        'action' => 'Action',
        'subject_type' => 'Item type',
        'subject' => 'Item',
        'changes' => 'Changes',
        'ip' => 'IP',
    ],
    'kinds' => [
        'create' => 'Added',
        'update' => 'Updated',
        'status' => 'Status changed',
        'remove' => 'Deleted, cancelled or disabled',
        'access' => 'Access refused',
    ],
];
