<?php

// One sentence for every event the PHP code logs.
return [
    'admin' => [
        'fleet' => [
            'begin' => '用 Fleet 开始处理多台服务器（:count，编号 :run）',
            'pause' => '暂停了 Fleet 中编号 :run 的工作',
            'go' => '继续了 Fleet 中编号 :run 的工作',
            'stop' => '停止了 Fleet 中编号 :run 的工作',
            'labels' => '更改了服务器标签（:count）',
            'ends' => '通过 Fleet 为服务器设置了到期日期（:count）',
            'ends_removed' => '通过 Fleet 移除了到期日期（:count）',
            'ended_delete' => 'Fleet 删除了已到期的服务器（:name）',
        ],
    ],
];
