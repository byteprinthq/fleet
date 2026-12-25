<?php

// The letters about end dates.
return [
    'hello' => 'Здравствуйте, :name!',
    'open' => 'Открыть сервер',
    'soon_subject' => ':server заканчивается :ends',
    'soon_text' => 'Ваш сервер :server на :app заканчивается :ends. Без продления он будет приостановлен :suspends. Попросите администраторов продлить его.',
    'ended_subject' => 'Срок :server истёк',
    'ended_text' => 'Срок сервера :server на :app истёк :ends. Он работает до :suspends, затем будет приостановлен, если не продлить.',
    'suspended_subject' => ':server приостановлен',
    'suspended_text' => 'Ваш сервер :server на :app приостановлен, так как его срок истёк :ends. Файлы сохранены. Попросите администраторов продлить его.',
    'will_delete' => 'Без продления он будет удалён со всеми файлами :deletes.',
    'deleted_subject' => ':server удалён',
    'deleted_text' => 'Ваш сервер :server на :app удалён вместе с файлами. Его срок истёк :ends, и он не был продлён.',
];
