<?php

// One sentence for every event the PHP code logs.
return [
    'admin' => [
        'fleet' => [
            'begin' => 'Hat mit Fleet eine Arbeit an vielen Servern begonnen (:count, Nummer :run)',
            'pause' => 'Hat die Arbeit Nummer :run in Fleet angehalten',
            'go' => 'Hat die Arbeit Nummer :run in Fleet fortgesetzt',
            'stop' => 'Hat die Arbeit Nummer :run in Fleet abgebrochen',
            'labels' => 'Hat Etiketten an Servern geändert (:count)',
            'ends' => 'Enddatum für Server mit Fleet gesetzt (:count)',
            'ends_removed' => 'Enddaten mit Fleet entfernt (:count)',
            'ended_delete' => 'Fleet hat einen abgelaufenen Server gelöscht (:name)',
        ],
    ],
];
