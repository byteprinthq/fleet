<?php

// One sentence for every event the PHP code logs.
return [
    'admin' => [
        'fleet' => [
            'begin' => 'Began work on many servers with Fleet (:count, number :run)',
            'pause' => 'Paused the work number :run in Fleet',
            'go' => 'Went on with the work number :run in Fleet',
            'stop' => 'Stopped the work number :run in Fleet',
            'labels' => 'Changed labels on servers (:count)',
            'ends' => 'Set an end date on servers with Fleet (:count)',
            'ends_removed' => 'Removed end dates with Fleet (:count)',
            'ended_delete' => 'Fleet deleted a server whose time was up (:name)',
        ],
    ],
];
