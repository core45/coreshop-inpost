<?php

declare(strict_types=1);

return [

    'errors' => [
        'not_configured' => 'Zwroty InPost nie są skonfigurowane: ustaw INPOST_RETURNS_CLIENT_ID, INPOST_RETURNS_CLIENT_SECRET i INPOST_RETURNS_ORGANIZATION_ID w .env.',
        'no_order' => 'Zamówienie tej przesyłki już nie istnieje.',
        'sender_email' => 'Zamówienie nie ma adresu e-mail klienta, którego InPost wymaga do zarejestrowania zwrotu.',
        'sender_phone' => 'Zamówienie nie ma użytecznego numeru telefonu klienta (polski numer 9-cyfrowy albo międzynarodowy +...), którego InPost wymaga do zarejestrowania zwrotu.',
        'token' => 'Nie udało się zalogować do Zwrotów InPost (:reason). Nic nie zostało wysłane do InPost; sprawdź INPOST_RETURNS_CLIENT_ID, INPOST_RETURNS_CLIENT_SECRET i INPOST_RETURNS_SANDBOX, a potem spróbuj ponownie.',
        'unreachable' => 'Brak połączenia ze Zwrotami InPost. Spróbuj ponownie za chwilę.',
        'api' => 'InPost odrzucił zwrot (HTTP :status, :code): :message Szczegóły: :details',
    ],

    'mail' => [
        'subject' => 'Zwrot zamówienia :order',
        'intro' => 'Zarejestrowaliśmy w InPost zwrot Twojego zamówienia :order.',
        'code' => 'Twój kod zwrotu: :code',
        'code_help' => 'Wpisz ten kod w Paczkomacie InPost, aby nadać paczkę. Etykieta nie jest potrzebna.',
        'label_action' => 'Pobierz etykietę zwrotną',
        'label_help' => 'Wydrukuj etykietę, naklej ją na paczkę i nadaj paczkę w InPost.',
        'tracking_number' => 'Numer przesyłki zwrotnej: :number',
        'expires' => 'Nadaj paczkę do :date; potem zwrot wygasa.',
        'thanks' => 'Dziękujemy!',
    ],

    'label' => [
        'unavailable' => 'Etykieta zwrotna jest teraz niedostępna. Spróbuj ponownie za kilka minut.',
    ],

];
