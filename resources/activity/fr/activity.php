<?php

// One sentence for every event the PHP code logs.
return [
    'admin' => [
        'fleet' => [
            'begin' => 'A lancé un travail sur plusieurs serveurs avec Fleet (:count, numéro :run)',
            'pause' => 'A mis en pause le travail numéro :run dans Fleet',
            'go' => 'A repris le travail numéro :run dans Fleet',
            'stop' => 'A interrompu le travail numéro :run dans Fleet',
            'labels' => 'A modifié les étiquettes de serveurs (:count)',
            'ends' => 'Date de fin fixée sur des serveurs avec Fleet (:count)',
            'ends_removed' => 'Dates de fin retirées avec Fleet (:count)',
            'ended_delete' => 'Fleet a supprimé un serveur arrivé à terme (:name)',
        ],
    ],
];
