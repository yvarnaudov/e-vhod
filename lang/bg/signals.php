<?php

return [
    'created' => 'Сигналът е записан.',
    'updated' => 'Сигналът е обновен.',
    'deleted' => 'Сигналът е изтрит.',
    'status_changed' => 'Статусът е променен.',
    'assigned' => 'Изпълнителят е записан.',
    'commented' => 'Коментарът е добавен.',
    'assignee_invalid' => 'Изпълнител може да бъде само активен потребител на организацията.',
    'mail' => [
        'greeting' => 'Здравейте!',
        'location' => 'Място: :location',
        'status' => ['subject' => 'Промяна по сигнал „:title“', 'line' => 'Сигналът ви „:title“ за :building вече е със статус: :status.'],
        'new' => ['subject' => 'Нов сигнал „:title“', 'line' => 'От портала е подаден нов сигнал „:title“ за :building.'],
        'assigned' => ['subject' => 'Възложен ви е сигнал „:title“', 'line' => 'На вас е възложен сигналът „:title“ за :building (статус: :status).'],
    ],
];
