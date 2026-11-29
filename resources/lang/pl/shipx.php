<?php

declare(strict_types=1);

return [

    'sending_method' => [
        'parcel_locker' => 'Nadanie w paczkomacie',
        'pop' => 'Nadanie w punkcie InPost (POP)',
        'dispatch_order' => 'Odbiór przez kuriera',
    ],

    'parcel_template' => [
        'small' => 'Gabaryt A (8 x 38 x 64 cm)',
        'medium' => 'Gabaryt B (19 x 38 x 64 cm)',
        'large' => 'Gabaryt C (41 x 38 x 64 cm)',
    ],

    'label_type' => [
        'normal' => 'Zwykła (A4)',
    ],

    'errors' => [
        'unreachable' => 'Brak połączenia z InPost. Spróbuj ponownie za chwilę.',
        'api' => 'InPost odrzucił żądanie (HTTP :status, :code): :message Szczegóły: :details',
        'not_configured' => 'InPost ShipX nie jest skonfigurowany: ustaw INPOST_SHIPX_TOKEN i INPOST_SHIPX_ORGANIZATION_ID w .env.',
        'missing_target_point' => 'Ta pozycja zamówienia nie ma paczkomatu docelowego.',
        'too_heavy' => 'Paczka waży :weight kg; paczkomat przyjmuje najwyżej :max kg.',
        'missing_dropoff_point' => 'Nadanie w punkcie InPost wymaga kodu punktu nadania w ustawieniach InPost.',
        'no_external_id' => 'Ta przesyłka nie ma jeszcze identyfikatora InPost.',
        'offers_unavailable' => 'InPost nie mógł przyjąć paczki: :reasons',
        'receiver_email' => 'Zamówienie nie ma adresu e-mail klienta, którego InPost wymaga dla paczki do paczkomatu.',
        'receiver_phone' => 'Zamówienie nie ma poprawnego polskiego numeru komórkowego (9 cyfr), którego InPost wymaga dla paczki do paczkomatu.',
        'insurance_currency' => 'InPost ubezpiecza paczki tylko w PLN; dla zamówień w innej walucie zostaw ubezpieczenie puste.',
        'reference_mismatch' => 'InPost ma już przesyłkę :id z tym numerem referencyjnym, ale z innymi danymi: :fields. Nie utworzono drugiej paczki. Jeśli :id to właściwa paczka, użyj „:adopt”. W przeciwnym razie użyj „:ignore”, anuluj przesyłkę :id w Managerze InPost (albo popraw zamówienie), a potem użyj „Ponów”.',
        'adopt_other_reference' => 'Przesyłka InPost :id nie ma już numeru referencyjnego tego zamówienia, więc nie została przejęta.',
        'adopt_cancelled' => 'Przesyłka InPost :id jest anulowana, więc nie została przejęta. Użyj „Ponów”, aby utworzyć nową paczkę.',
        'adopt_rejected' => 'Przesyłka InPost :id nie została przejęta: :reason',
        'cod_not_on_delivery' => 'Pobranie jest możliwe tylko dla nieopłaconych zamówień płatnych przy odbiorze.',
        'cancel_still_exists' => 'InPost odpowiedział „nie znaleziono” na anulowanie, ale przesyłka :id nadal istnieje (status :status). Nic nie zmieniono: sprawdź przesyłkę w Managerze InPost i spróbuj ponownie.',
        'cancel_unconfirmed' => 'InPost odpowiedział „nie znaleziono” na anulowanie przesyłki :id, a jej stanu nie udało się sprawdzić (:error). Nic nie zmieniono: spróbuj ponownie za chwilę.',
    ],

    'dispatch' => [
        'navigation_label' => 'Odbiory kurierskie InPost',
        'title' => 'Odbiory kurierskie InPost',
        'subheading' => 'Potwierdzone paczki InPost. Zaznacz paczki nadawane przez odbiór kurierski i zamów kuriera.',
        'columns' => [
            'order' => 'Zamówienie',
            'tracking_number' => 'Numer przesyłki',
            'target_point' => 'Paczkomat',
            'sending_method' => 'Sposób nadania',
            'dispatch_order' => 'Id zlecenia odbioru',
            'dispatch_order_number' => 'Numer odbioru InPost',
            'dispatch_order_status' => 'Status odbioru',
            'confirmed_at' => 'Potwierdzona',
        ],
        'actions' => [
            'order' => 'Zamów odbiór kurierski',
            'refresh' => 'Odśwież odbiór',
            'clear_pending' => 'Sprawdziłem w Managerze InPost',
            'clear_pending_description' => 'InPost nie odpowiedział przy zamawianiu tego odbioru. Usuń blokadę tylko wtedy, gdy Manager InPost nie pokazuje zlecenia odbioru tej paczki; potem paczkę można zamówić ponownie.',
        ],
        'notifications' => [
            'ordered' => 'Zamówiono odbiór kurierski :id',
            'refreshed' => 'Odbiór odświeżony',
            'failed' => 'Zamówienie odbioru kurierskiego nie powiodło się',
            'cleared' => 'Blokada odbioru usunięta: paczkę można zamówić ponownie',
            'not_cleared' => 'Nic nie usunięto: odbiór dostał w międzyczasie odpowiedź InPost albo został już odblokowany. Odśwież listę.',
        ],
        'errors' => [
            'count' => 'Zaznacz od 1 do :max paczek.',
            'not_eligible' => 'Przesyłki :id nie można odebrać: musi być potwierdzona, nadawana przez odbiór kurierski i jeszcze nie zamówiona.',
            'pickup_incomplete' => 'Adres odbioru w ustawieniach InPost jest niepełny: :fields.',
            'no_id' => 'InPost nie zwrócił identyfikatora zlecenia odbioru.',
            'none' => 'Ta przesyłka nie ma zlecenia odbioru kurierskiego.',
            'outcome_unknown' => 'InPost nie odpowiedział, więc odbiór mógł zostać zamówiony. Sprawdź w Managerze InPost: jeśli nie ma tam zlecenia odbioru tych paczek, użyj przy każdej z nich „Sprawdziłem w Managerze InPost” (dostępne minutę lub dwie po tym komunikacie), a potem zamów ponownie.',
            'database' => 'Baza danych nie przyjęła zmiany (zajęta lub zablokowana). Sprawdź status odbioru paczek, zanim spróbujesz ponownie.',
            'forbidden' => 'Nie możesz zmieniać jednego z zaznaczonych zamówień.',
        ],
    ],

];
