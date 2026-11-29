<?php

declare(strict_types=1);

return [

    'navigation_label' => 'Ustawienia InPost',
    'title' => 'Ustawienia InPost',
    'subheading' => 'Jak ten sklep nadaje paczki do paczkomatów InPost. Zapisywane są tylko wartości inne niż domyślne (z config lub .env): pole puste albo ustawione na wartość domyślną korzysta z wartości domyślnej, także gdy ta później się zmieni. Token API zostaje w .env i nie jest tu pokazywany.',
    'save' => 'Zapisz ustawienia',
    'saved' => 'Zapisano ustawienia InPost',

    'sections' => [
        'sending' => 'Nadawanie i etykiety',
        'cod' => 'Pobranie',
        'sender' => 'Nadawca',
        'pickup' => 'Adres odbioru przez kuriera',
        'order_status' => 'Status zamówienia',
    ],

    'fields' => [
        'sending_method' => 'Domyślny sposób nadania',
        'dropoff_point' => 'Kod punktu nadania',
        'parcel_template' => 'Domyślny gabaryt paczki',
        'insurance_amount' => 'Domyślne ubezpieczenie',
        'label_format' => 'Format etykiety',
        'label_type' => 'Rozmiar etykiety',
        'cod_enabled' => 'Pobranie w paczkomacie',
        'cod_max_amount' => 'Najwyższa kwota pobrania',
        'order_status_sync' => 'Aktualizuj status zamówienia według przesyłki i wysyłaj link do śledzenia',
        'name' => 'Imię i nazwisko',
        'company' => 'Firma',
        'street' => 'Ulica',
        'building_number' => 'Numer budynku',
        'city' => 'Miasto',
        'postcode' => 'Kod pocztowy',
        'phone' => 'Telefon',
        'email' => 'E-mail',
    ],

    'help' => [
        'sending_method' => 'Wybierany domyślnie przy tworzeniu przesyłki; można go zmienić dla każdej przesyłki.',
        'dropoff_point' => 'Paczkomat lub punkt InPost, w którym nadajesz paczki, np. KRA01M. Wymagany przy nadaniu w POP.',
        'parcel_template' => 'Używany, gdy produkty nie mają wymiarów; w przeciwnym razie proponowany jest najmniejszy pasujący gabaryt.',
        'cod_max_amount' => 'Zamówień powyżej tej kwoty nie można opłacić w paczkomacie. Sprawdź limit w umowie z InPost.',
        'sender' => 'Drukowany na etykiecie jako nadawca. Wymagany, gdy ustawiony jest token ShipX.',
        'pickup' => 'Skąd kurier odbiera paczki nadawane przez odbiór kurierski.',
        'order_status_sync' => 'Potwierdzona przesyłka ustawia zamówienie jako Wysłane i wysyła link do śledzenia; doręczona ustawia Dostarczone.',
    ],

    'hint' => [
        'default' => 'Domyślne',
        'stored' => 'Ustawione tutaj',
    ],

    'validation' => [
        'postcode' => 'Podaj polski kod pocztowy, np. 00-001.',
        'phone' => 'Podaj polski numer telefonu (9 cyfr).',
    ],

];
