<?php

declare(strict_types=1);

// Bilingual setup and troubleshooting guide shown on /help.
// A block is a paragraph or a bullet list; {app} is replaced with config/app.php's product name.
return [
    'en' => [
        [
            'heading' => 'Setting up Discord',
            'blocks' => [
                'Log in with a Discord account that owns the server or has the Manage Server permission, then open the Servers tab and click Add bot.',
                [
                    'Keep View Channel, Manage Messages, and Moderate Members enabled when inviting {app} so it can read chat, delete messages, and time out repeat offenders.',
                    'Once invited, select the server and open Channels. You can moderate up to two text channels per server, each with its own language and model.',
                    'Use Who the bot leaves alone under Channels to exempt server administrators (enabled by default) or specific roles such as moderators.',
                ],
            ],
        ],
        [
            'heading' => 'Setting up Twitch',
            'blocks' => [
                'On Twitch, each channel is its own chat. Log in with your Twitch account and open Channels to see your own channel and any channels you moderate.',
                [
                    'Only the channel owner can click Connect. Connecting asks Twitch for one-time consent to make the bot a moderator automatically.',
                    'If Twitch refuses (for example because the bot has VIP or too many moderators exist), the channel still connects and the panel shows the exact /mod command to run in chat.',
                    'Broadcasters and channel moderators are skipped automatically based on Twitch chat badges; any moderator can change settings once the channel is connected.',
                ],
            ],
        ],
        [
            'heading' => 'Levels, actions, and escalation',
            'blocks' => [
                'On the Limits tab, configure each category (Racism, Harassment, Profanity, Spam & scams) with a sensitivity level (Off, Relaxed, Balanced, Strict) and an action:',
                [
                    'Flag: records the message in Logs without deleting or punishing it — useful for testing rules on a live chat first.',
                    'Delete: removes the offending message immediately.',
                    'Timeout: deletes the message and temporarily mutes the author for the channel\'s chosen timeout duration (1 min to 24 h). {app} never issues automatic permanent bans.',
                    'Escalate Delete to Timeout: optionally upgrades Delete to a Timeout on the 2nd, 3rd, or 5th offence within a rolling window (10 min to 7 d).',
                ],
                'Use the Check a message button at the top of Limits to test any text against all levels without sending anything to your chat.',
            ],
        ],
        [
            'heading' => 'Handling false positives (Wrong decision)',
            'blocks' => [
                'Automated moderation models can make mistakes, especially with gaming slang, quotes, or inside jokes.',
                'Open Logs, expand an event (or open its permalink), and click Mark as wrong decision. Overturned events immediately stop counting toward repeat-offender escalation and the top-offenders list on Overview.',
            ],
        ],
        [
            'heading' => 'Common issues',
            'blocks' => [
                [
                    'Missing Discord permissions: Overview and Channels warn you whenever {app} lacks View Channel, Manage Messages, or Moderate Members. Check both server role permissions and per-channel overwrites.',
                    'Timeouts fail with Missing Permissions: Discord forbids timing out the server owner, administrators, or anyone whose highest role sits above {app}\'s role. Drag {app}\'s role higher in Server Settings → Roles if needed.',
                    'Twitch bot not a moderator: if someone ran /unmod on the bot, it stops checking that chat and shows the /mod command in Overview and Chat. Re-modding restores moderation within a minute.',
                    'Basal-pico is English-only: Polish channels always use Basal-mini, because Basal-pico is trained and calibrated for English only.',
                    'Data retention: clean messages are never stored. Text and author details of moderated events are automatically stripped after 30 days, keeping only anonymous counts for charts.',
                ],
            ],
        ],
    ],
    'pl' => [
        [
            'heading' => 'Konfiguracja Discorda',
            'blocks' => [
                'Zaloguj się kontem Discorda, które jest właścicielem serwera lub ma uprawnienie Zarządzanie serwerem, otwórz zakładkę Serwery i kliknij Dodaj bota.',
                [
                    'Podczas zapraszania {app} zostaw włączone uprawnienia Wyświetlanie kanału, Zarządzanie wiadomościami i Moderowanie członków, żeby bot mógł czytać czat, usuwać wiadomości i wyciszać recydywistów.',
                    'Po zaproszeniu wybierz serwer i otwórz zakładkę Kanały. Możesz moderować do dwóch kanałów tekstowych na serwer, każdy z własnym językiem i modelem.',
                    'W sekcji Kogo bot pomija w zakładce Kanały ustawisz pomijanie administratorów (domyślnie włączone) oraz wybranych ról, np. moderatorów.',
                ],
            ],
        ],
        [
            'heading' => 'Konfiguracja Twitcha',
            'blocks' => [
                'Na Twitchu każdy kanał ma jeden czat. Zaloguj się kontem Twitcha i otwórz zakładkę Kanały, żeby zobaczyć własny kanał i kanały, które moderujesz.',
                [
                    'Kanał może podłączyć tylko jego właściciel klikając Podłącz. Aplikacja prosi wtedy Twitcha o jednorazową zgodę na automatyczne dodanie bota jako moderatora.',
                    'Jeśli Twitch odmówi (np. bot ma rolę VIP albo osiągnięto limit moderatorów), kanał i tak zostanie podłączony, a panel pokaże dokładną komendę /mod do wpisania na czacie.',
                    'Właściciel kanału i moderatorzy są pomijani automatycznie po odznakach czatu; po podłączeniu ustawienia kanału może zmieniać każdy jego moderator.',
                ],
            ],
        ],
        [
            'heading' => 'Poziomy, akcje i eskalacja',
            'blocks' => [
                'W zakładce Limity ustawiasz dla każdej kategorii (Rasizm, Nękanie, Przekleństwa, Spam i oszustwa) poziom czułości (Wył., Luźno, Średnio, Surowo) oraz akcję:',
                [
                    'Oznacz: zapisuje zdarzenie w Logach bez usuwania wiadomości — idealne do przetestowania zasad na żywym czacie.',
                    'Usuń: natychmiast usuwa wiadomość łamiącą zasadę.',
                    'Wycisz: usuwa wiadomość i czasowo wycisza autora na wybrany czas (od 1 min do 24 godz.). {app} nigdy nie nakłada automatycznych stałych banów.',
                    'Eskaluj usunięcie na wyciszenie: opcjonalnie zamienia Usuń na Wycisz przy 2., 3. lub 5. naruszeniu w ruchomym oknie czasowym (od 10 min do 7 dni).',
                ],
                'Na górze zakładki Limity znajduje się przycisk Sprawdź wiadomość, który pozwala przetestować dowolny tekst na wszystkich poziomach bez wysyłania czegokolwiek na czat.',
            ],
        ],
        [
            'heading' => 'Pomyłki bota (Błędna decyzja)',
            'blocks' => [
                'Automatyczne modele mogą się mylić, szczególnie przy slangu z gier, cytatach albo żartach społeczności.',
                'Otwórz Logi, rozwiń zdarzenie (lub otwórz jego stronę) i kliknij Oznacz jako błędną decyzję. Takie zdarzenie od razu przestaje się liczyć do eskalacji za powtórki oraz listy najczęstszych naruszeń w Przeglądzie.',
            ],
        ],
        [
            'heading' => 'Najczęstsze problemy',
            'blocks' => [
                [
                    'Brakujące uprawnienia na Discordzie: Przegląd i Kanały ostrzegają, gdy {app} nie ma Wyświetlania kanału, Zarządzania wiadomościami albo Moderowania członków. Sprawdź uprawnienia roli bota oraz nadpisania na samym kanale.',
                    'Wyciszenie kończy się błędem Missing Permissions: Discord nie pozwala wyciszać właściciela serwera, administratorów ani osób, których najwyższa rola jest nad rolą bota. W razie potrzeby przeciągnij rolę {app} wyżej w Ustawienia serwera → Role.',
                    'Bot Twitcha nie jest moderatorem: jeśli ktoś użył /unmod, bot przestaje sprawdzać czat i wyświetla komendę /mod w Przeglądzie oraz zakładce Czat. Po ponownym nadaniu moderatora wraca w ciągu minuty.',
                    'Basal-pico działa tylko po angielsku: polskie kanały zawsze korzystają z Basal-mini, bo Basal-pico jest skalibrowany wyłącznie dla języka angielskiego.',
                    'Przechowywanie danych: czyste wiadomości nigdy nie są zapisywane. Treść i autor zdarzeń moderacji znikają automatycznie po 30 dniach — zostają tylko anonimowe statystyki.',
                ],
            ],
        ],
    ],
];
