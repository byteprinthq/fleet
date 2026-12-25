<?php

// One sentence for every event the PHP code logs.
return [
    'admin' => [
        'fleet' => [
            'begin' => 'Empezó un trabajo con muchos servidores en Fleet (:count, número :run)',
            'pause' => 'Pausó el trabajo número :run en Fleet',
            'go' => 'Continuó el trabajo número :run en Fleet',
            'stop' => 'Detuvo el trabajo número :run en Fleet',
            'labels' => 'Cambió etiquetas de servidores (:count)',
            'ends' => 'Fecha de fin puesta a servidores con Fleet (:count)',
            'ends_removed' => 'Fechas de fin quitadas con Fleet (:count)',
            'ended_delete' => 'Fleet eliminó un servidor vencido (:name)',
        ],
    ],
];
