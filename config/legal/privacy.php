<?php

declare(strict_types=1);

// The privacy policy, by language. It describes what the code really does, so a change in what is stored,
// for how long or who gets it needs a change here too, with a new date.
// A block is a paragraph, or a list of points; {app}, {operator} and {contact} come from config/app.php.
return [
    'updated' => '2026-12-08',
    'pl' => [
        [
            'heading' => 'Kto odpowiada za Twoje dane',
            'blocks' => [
                '{app} to bot moderujący czat na Discordzie i Twitchu oraz panel do jego ustawień. Ta polityka opisuje, jakie dane zbieramy przez stronę, panel i boty, po co je zbieramy i jak długo je przechowujemy.',
                'Administratorem danych jest {operator}. W sprawach danych osobowych napisz na {contact}.',
            ],
        ],
        [
            'heading' => 'Osoby, które logują się do panelu',
            'blocks' => [
                'Logowanie do panelu użytkownika (/app) odbywa się przez Discorda albo Twitcha — nie prowadzimy dla użytkowników własnych kont ani haseł. Osobne konta z hashowanym hasłem w bazie danych posiadają wyłącznie administratorzy aplikacji korzystający z panelu /admin. Po zalogowaniu do /app wybrana platforma przekazuje nam:',
                [
                    'identyfikator, nazwę i adres awatara Twojego konta,',
                    'listę serwerów Discorda albo kanałów Twitcha, którymi możesz zarządzać, z ich nazwami i ikonami.',
                ],
                'Te dane trzymamy wyłącznie w sesji na serwerze, a nie w bazie danych. Znikają, gdy się wylogujesz albo gdy sesja wygaśnie.',
                'Token dostępu od Discorda wykorzystujemy jednorazowo przy logowaniu i nigdzie go nie zapisujemy. Na Twitchu token dostępu zostaje wyłącznie w sesji na serwerze (nigdy w bazie ani w ciasteczku) do wylogowania albo wygaśnięcia, bo tylko nim możemy sprawdzać, czy nadal moderujesz dany kanał; przy wylogowaniu i ponownym logowaniu unieważniamy go na Twitchu. Gdy właściciel podłącza kanał Twitcha, jednorazowy token dodania bota jako moderatora jest używany od razu i natychmiast unieważniany.',
                'Gdy korzystasz z panelu, sprawdzamy na wybranej platformie, czy nadal możesz zarządzać wybranym serwerem albo kanałem. Tekst wpisany w pole testowe w zakładce Limity trafia do modelu moderacji i nie jest zapisywany.',
            ],
        ],
        [
            'heading' => 'Uczestnicy czatu na moderowanych kanałach',
            'blocks' => [
                'Bot czyta wiadomości tylko na podłączonych kanałach: na Discordzie najwyżej na dwóch na serwer, a na Twitchu na czacie podłączonego kanału, na którym bot jest moderatorem. Każdą wiadomość ocenia model moderacji działający na naszym serwerze. Treści wiadomości nie przekazujemy żadnej innej firmie.',
                'Wiadomości, które nie łamią zasad kanału, nie są zapisywane. Liczymy tylko, ile wiadomości sprawdzono na kanale danego dnia.',
                'Gdy wiadomość łamie zasadę kanału, bot ją oznacza, usuwa albo wycisza autora (także po powtarzających się naruszeniach) i zapisuje to zdarzenie:',
                [
                    'treść wiadomości oraz identyfikator i nazwę jej autora,',
                    'kanał, identyfikator wiadomości i czas,',
                    'złamaną zasadę, ocenę modelu i wykonaną akcję, a gdy akcja się nie udała, przyczynę podaną przez platformę.',
                ],
                'Zdarzenia widzą w panelu osoby, które mogą zarządzać danym serwerem albo kanałem. Jeśli moderator serwera oznaczy konkretne zdarzenie jako błędną decyzję modelu, to zdarzenie (w tym treść wiadomości i nazwę autora przez maksymalnie 30 dni, zanim zostaną automatycznie usunięte) widzą również administratorzy {app} w panelu /admin w celu diagnozy i poprawy jakości modeli moderacji. Na Discordzie przy autorach, którzy najczęściej łamią zasady, panel pokazuje ich awatar, pobierany na bieżąco z Discorda i niezapisywany w bazie danych.',
                'Model ocenia wiadomości automatycznie i może się mylić. Jeśli Twoja wiadomość została usunięta niesłusznie, zgłoś to osobom zarządzającym serwerem lub kanałem albo napisz do nas.',
            ],
        ],
        [
            'heading' => 'Dane serwerów i kanałów',
            'blocks' => [
                'O serwerach i kanałach podłączonych do bota zapisujemy identyfikator, nazwę, status obecności bota (a na Twitchu informację, czy bot jest moderatorem), ustawienia podłączonych kanałów, wyjątki ról na Discordzie oraz — wyłącznie jeśli administrator serwera dobrowolnie go wpisze — adres e-mail i język do cotygodniowych podsumowań statystyk. Nowy lub zmieniony adres wymaga potwierdzenia jednorazowym linkiem ważnym 24 godziny (w bazie zapisujemy wyłącznie skrót SHA-256 tokenu), a podsumowania można w każdej chwili wyłączyć, czyszcząc pole w zakładce Przegląd. Tokeny własnego konta bota Twitcha przechowujemy w bazie zaszyfrowane.',
            ],
        ],
        [
            'heading' => 'Zgłoszenia błędów',
            'blocks' => [
                'Gdy osoba zarządzająca serwerem lub kanałem wyśle zgłoszenie błędu przez okno „Zgłoś błąd” w panelu, zapisujemy powiązanie z serwerem, identyfikator i nazwę zgłaszającego na platformie, tytuł, opis problemu oraz opcjonalnie przesłany zrzut ekranu. Każdy przesłany obraz jest ponownie kodowany przy zapisie, aby usunąć metadane EXIF (m.in. lokalizację GPS i informacje o urządzeniu), i zapisywany prywatnie poza katalogiem publicznym pod losową nazwą pliku.',
                'Zgłoszenia błędów i dołączone do nich zrzuty ekranu widzą wyłącznie administratorzy {app} w panelu /admin. Przechowujemy je maksymalnie przez 90 dni (po tym czasie codzienne zadanie usuwa wpis z bazy wraz z plikiem zrzutu z dysku), albo krócej — do usunięcia przez administratora bądź automatycznego usunięcia serwera po 30 dniach od usunięcia bota (w każdym przypadku usuwany jest również plik zrzutu); można też wcześniej poprosić o ich usunięcie, pisząc na {contact}.',
            ],
        ],
        [
            'heading' => 'Jak długo przechowujemy dane',
            'blocks' => [
                [
                    'Dane konta w panelu i token sesji Twitcha: do wylogowania albo wygaśnięcia sesji.',
                    'Treść i autor wiadomości w zdarzeniu: 30 dni. Potem je usuwamy, a reszta zdarzenia, czyli zasada, akcja, ocena i czas, zostaje do statystyk.',
                    'Zgłoszenia błędów wraz ze zrzutami ekranu: maksymalnie 90 dni (lub krócej, jeśli administrator usunie je wcześniej albo serwer zostanie usunięty 30 dni po usunięciu bota; pliki zrzutów są usuwane z dysku razem ze zgłoszeniem).',
                    'Serwer lub kanał razem z jego ustawieniami, zdarzeniami, licznikami oraz powiązanymi zgłoszeniami błędów i zrzutami ekranu: do 30 dni po usunięciu bota.',
                    'Logi techniczne serwera z adresem IP, czasem i adresem zapytania: tylko tak długo, jak to potrzebne do usuwania błędów i ochrony przed nadużyciami.',
                ],
            ],
        ],
        [
            'heading' => 'Podstawa prawna',
            'blocks' => [
                [
                    'Logowanie i panel: świadczenie usługi, o którą prosisz (art. 6 ust. 1 lit. b RODO).',
                    'Moderacja czatu: prawnie uzasadniony interes osób zarządzających serwerem lub kanałem i jego społeczności w bezpiecznym czacie (art. 6 ust. 1 lit. f RODO).',
                    'Logi techniczne: prawnie uzasadniony interes w bezpiecznym i sprawnym działaniu usługi (art. 6 ust. 1 lit. f RODO).',
                ],
            ],
        ],
        [
            'heading' => 'Komu przekazujemy dane',
            'blocks' => [
                [
                    'Discord albo Twitch (zależnie od używanej platformy): przez te platformy działają logowanie i boty, więc obowiązują też ich polityki prywatności.',
                    'Dostawca serwera, na którym działa {app}.',
                ],
                'Ikony interfejsu są serwowane bezpośrednio z naszego serwera, bez zewnętrznych sieci CDN. Discord i Twitch działają w Stanach Zjednoczonych, więc dane mogą być przetwarzane poza Europejskim Obszarem Gospodarczym. Nie sprzedajemy danych i nie wykorzystujemy ich do reklam.',
            ],
        ],
        [
            'heading' => 'Ciasteczka i pamięć przeglądarki',
            'blocks' => [
                [
                    'Ciasteczko sesji: tylko po zalogowaniu, utrzymuje zalogowanie.',
                    'Ciasteczko lang: wybrany język, przez rok od jego wyboru.',
                    'Wpis theme w pamięci przeglądarki: wybrany motyw jasny albo ciemny.',
                ],
                'Nie używamy ciasteczek analitycznych ani reklamowych.',
            ],
        ],
        [
            'heading' => 'Twoje prawa',
            'blocks' => [
                'Masz prawo dostępu do swoich danych, ich sprostowania i usunięcia, ograniczenia przetwarzania oraz sprzeciwu wobec przetwarzania. Napisz na {contact} i podaj identyfikator swojego konta na Discordzie albo Twitchu, bo tylko po nim możemy znaleźć Twoje dane.',
                'Masz też prawo złożyć skargę do Prezesa Urzędu Ochrony Danych Osobowych.',
            ],
        ],
        [
            'heading' => 'Zmiany',
            'blocks' => [
                'Gdy zmienimy tę politykę, zaktualizujemy datę na górze strony.',
            ],
        ],
    ],
    'en' => [
        [
            'heading' => 'Who is responsible for your data',
            'blocks' => [
                '{app} is a bot that moderates chat on Discord and Twitch, with a panel for its settings. This policy describes the data we collect through the site, the panel and the bots, why we collect it and how long we keep it.',
                'The data controller is {operator}. For anything about personal data, write to {contact}.',
            ],
        ],
        [
            'heading' => 'People who log in to the panel',
            'blocks' => [
                'Logging in to the user panel (/app) works through Discord or Twitch — we do not keep accounts or passwords for panel users. Only application administrators who access the separate /admin console have database accounts with hashed passwords. After you log in to /app, the platform gives us:',
                [
                    'the ID, name and avatar address of your account,',
                    'the list of Discord servers or Twitch channels you can manage, with their names and icons.',
                ],
                'We keep this data only in your session on the server, not in a database. It is gone when you log out or the session expires.',
                'We use Discord\'s access token once while you log in and never store it. On Twitch, the access token stays only in your server session (never in the database or a cookie) until logout or expiry, because only it lets us check whether you still moderate a channel; we revoke it on Twitch when you log out or log in again. When a channel owner connects a Twitch channel, the one-time token used to add the bot as a moderator is revoked immediately.',
                'While you use the panel, we ask the platform whether you can still manage the chosen server or channel. Text you type into the test box on the Limits tab goes to the moderation model and is not stored.',
            ],
        ],
        [
            'heading' => 'People who chat on moderated channels',
            'blocks' => [
                'The bot reads messages only on connected channels: at most two per server on Discord, and on Twitch the chat of a connected channel where the bot is a moderator. A moderation model running on our server judges every message. We do not pass the content of messages to any other company.',
                'Messages that break no rule of the channel are not stored. We only count how many messages were checked on a channel each day.',
                'When a message breaks a rule of the channel, the bot flags it, deletes it or times out the author (including after repeated offences) and stores the event:',
                [
                    'the content of the message and the ID and name of its author,',
                    'the channel, the ID of the message and the time,',
                    'the rule it broke, the model\'s score and the action taken, and when the action failed, the reason the platform gave.',
                ],
                'The events are shown in the panel to the people who can manage that server or channel. When a server moderator marks a specific event as a wrong decision, {app} administrators can also review that flagged event (including its message content and author for up to 30 days, until automatically stripped) in /admin to diagnose and improve the moderation models. On Discord, next to the authors who break the rules most often, the panel shows their avatar, fetched from Discord when the page opens and not stored in a database.',
                'The model judges messages automatically and can be wrong. If your message was deleted by mistake, tell the people who manage the server or channel, or write to us.',
            ],
        ],
        [
            'heading' => 'Data about servers and channels',
            'blocks' => [
                'For connected servers and channels, we store their ID, name, whether the bot is still active there (and on Twitch whether the bot is a moderator), connected channels with their settings, Discord role exemptions, and — only if a server manager explicitly opts in — an email address and language for weekly statistics summaries. Every new or changed address must be confirmed via a single-use link valid for 24 hours (only the SHA-256 hash of the token is stored), and summaries can be turned off anytime by clearing the field on the Overview tab. The Twitch bot\'s own account tokens are stored encrypted in the database.',
            ],
        ],
        [
            'heading' => 'Bug reports',
            'blocks' => [
                'When a server or channel manager submits a report through the "Report a bug" dialog in the panel, we store its server reference, the reporter\'s platform ID and display name, the summary, the description, and any optional screenshot. Uploaded images are re-encoded on upload to strip EXIF/GPS and other embedded metadata, then stored privately outside the public directory under a random filename.',
                'Bug reports and attached screenshots are visible only to {app} administrators in /admin. We keep them for up to 90 days (after which the daily cleanup job deletes both the database record and the screenshot file from disk), or less if deleted earlier by an administrator or when the server is automatically deleted 30 days after the bot is removed (the screenshot file is deleted in every case); you can also request earlier deletion via {contact}.',
            ],
        ],
        [
            'heading' => 'How long we keep data',
            'blocks' => [
                [
                    'Your account data in the panel and Twitch session token: until you log out or the session ends.',
                    'The content and author of a message in an event: 30 days. After that we delete them, and the rest of the event, that is the rule, the action, the score and the time, stays for statistics.',
                    'Bug reports and attached screenshots: up to 90 days (or less if deleted earlier by an administrator, or when the server is deleted 30 days after the bot is removed; screenshot files are deleted from disk alongside the report).',
                    'A server or channel with its settings, events, counts, bug reports and attached screenshot files: until 30 days after the bot was removed from it.',
                    'Technical server logs with the IP address, time and address of a request: only as long as needed to fix errors and prevent abuse.',
                ],
            ],
        ],
        [
            'heading' => 'Legal basis',
            'blocks' => [
                [
                    'Logging in and the panel: providing the service you ask for (Article 6(1)(b) GDPR).',
                    'Chat moderation: the legitimate interest of the people who manage the server or channel and of its community in a safe chat (Article 6(1)(f) GDPR).',
                    'Technical logs: the legitimate interest in a safe and working service (Article 6(1)(f) GDPR).',
                ],
            ],
        ],
        [
            'heading' => 'Who receives data',
            'blocks' => [
                [
                    'Discord or Twitch (depending on the platform you use): logging in and the bots work through those platforms, so their privacy policies apply too.',
                    'The provider of the server {app} runs on.',
                ],
                'Interface icons are served directly from our own server without external CDNs. Discord and Twitch operate in the United States, so data may be processed outside the European Economic Area. We do not sell data or use it for advertising.',
            ],
        ],
        [
            'heading' => 'Cookies and browser storage',
            'blocks' => [
                [
                    'The session cookie: only after you log in, keeps you logged in.',
                    'The lang cookie: the language you chose, for a year after you chose it.',
                    'The theme entry in browser storage: the light or dark theme you chose.',
                ],
                'We use no analytics or advertising cookies.',
            ],
        ],
        [
            'heading' => 'Your rights',
            'blocks' => [
                'You have the right to access your data, to have it corrected or deleted, to restrict its processing and to object to it. Write to {contact} and give the ID of your Discord or Twitch account, since that is the only way we can find your data.',
                'You also have the right to complain to a data protection authority; in Poland that is the President of the Personal Data Protection Office.',
            ],
        ],
        [
            'heading' => 'Changes',
            'blocks' => [
                'When we change this policy, we update the date at the top of the page.',
            ],
        ],
    ],
];
