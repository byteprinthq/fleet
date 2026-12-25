<?php

// One sentence for every event the PHP code logs.
return [
    'admin' => [
        'fleet' => [
            'begin' => 'Начал(а) работу со многими серверами во Fleet (:count, номер :run)',
            'pause' => 'Поставил(а) на паузу работу номер :run во Fleet',
            'go' => 'Продолжил(а) работу номер :run во Fleet',
            'stop' => 'Остановил(а) работу номер :run во Fleet',
            'labels' => 'Изменил(а) метки серверов (:count)',
            'ends' => 'Назначена дата окончания серверам через Fleet (:count)',
            'ends_removed' => 'Даты окончания убраны через Fleet (:count)',
            'ended_delete' => 'Fleet удалил сервер с истёкшим сроком (:name)',
        ],
    ],
];
