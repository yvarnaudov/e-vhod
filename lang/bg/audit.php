<?php

return [
    'system' => 'Система',
    'actions' => [
        'created' => 'Създаване', 'updated' => 'Промяна', 'deleted' => 'Изтриване', 'permissions_changed' => 'Промяна на права',
        'person_exported' => 'Експорт на лични данни', 'person_anonymised' => 'Анонимизиране',
        'two_factor_enabled' => 'Включен двуфакторен вход', 'two_factor_disabled' => 'Изключен двуфакторен вход',
        'two_factor_recovery_regenerated' => 'Нови резервни кодове', 'two_factor_recovery_used' => 'Вход с резервен код',
        'two_factor_policy' => 'Правило за двуфакторен вход',
        'passkey_added' => 'Добавен passkey', 'passkey_added_automatically' => 'Автоматично запазен passkey', 'passkey_removed' => 'Премахнат passkey',
    ],
    'types' => [
        'payment' => 'Плащане', 'charge' => 'Задължение', 'expense' => 'Разход', 'fee_schedule' => 'Такса', 'ownership' => 'Собственост',
        'occupancy' => 'Обитаване', 'person' => 'Лице', 'privacy_request' => 'Заявка за лични данни', 'unit' => 'Обект', 'building' => 'Сграда', 'bank_account' => 'Банкова сметка', 'epay_merchant' => 'ePay търговец',
        'assembly' => 'Общо събрание', 'role' => 'Роля', 'tenant_membership' => 'Потребител', 'supplier' => 'Доставчик',
        'document' => 'Документ', 'announcement' => 'Съобщение', 'survey' => 'Анкета', 'animal' => 'Животно', 'unit_absence' => 'Период без ползване',
        'user' => 'Профил', 'tenant' => 'Организация',
    ],
    'fields' => [
        'name' => 'Име', 'title' => 'Заглавие', 'description' => 'Описание', 'amount_minor' => 'Сума', 'opening_balance_minor' => 'Начално салдо',
        'currency' => 'Валута', 'status' => 'Статус', 'due_date' => 'Падеж', 'period' => 'Период', 'void_reason' => 'Причина за анулиране',
        'received_on' => 'Дата на плащане', 'method' => 'Начин', 'reference' => 'Основание', 'receipt_number' => 'Разписка', 'note' => 'Бележка',
        'voided_at' => 'Анулирано на', 'unit_id' => 'Обект', 'building_id' => 'Сграда', 'person_id' => 'Лице', 'user_id' => 'Потребител', 'role_id' => 'Роля',
        'share_numerator' => 'Дял (числител)', 'share_denominator' => 'Дял (знаменател)', 'valid_from' => 'От', 'valid_to' => 'До',
        'phone' => 'Телефон', 'email' => 'Имейл', 'notes' => 'Бележки', 'gdpr_consent_at' => 'Съгласие за обработка', 'address' => 'Адрес',
        'number' => 'Номер', 'floor' => 'Етаж', 'area' => 'Площ', 'ideal_parts' => 'Идеални части', 'iban' => 'IBAN', 'bank_name' => 'Банка',
        'account_holder' => 'Титуляр', 'permissions' => 'Права', 'scheduled_at' => 'Насрочено за', 'location' => 'Място', 'held_at' => 'Проведено на',
        'closed_at' => 'Закрито на', 'cancel_reason' => 'Причина за отмяна', 'incurred_on' => 'Дата на разхода', 'paid_on' => 'Платено на',
        'approved_by' => 'Одобрено от', 'approved_at' => 'Одобрено на', 'calc_method' => 'Метод на изчисление', 'active' => 'Активна', 'category' => 'Категория',
        'visibility' => 'Видимост', 'pinned' => 'Закачено', 'is_default' => 'По подразбиране', 'species' => 'Вид', 'vet_passport_number' => '№ на ветеринарния паспорт',
        'taken_out' => 'Извежда се', 'registered_on' => 'Вписано на', 'removed_on' => 'Премахнато на', 'from_on' => 'От', 'to_on' => 'До',
        'declaration_filed_on' => 'Декларация подадена на', 'fee_multiplier' => 'Множител на таксата', 'fee_exempt_until' => 'Освободен от такса до',
        'two_factor' => 'Двуфакторен вход', 'count' => 'Остават резервни кодове',
    ],
];
