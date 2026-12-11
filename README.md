# ChatWarden

Bot moderujący czat na **Discordzie** i **Twitchu** oraz dwujęzyczny (PL/EN) panel WWW do jego konfiguracji. Bot czyta wiadomości na wybranych kanałach, pyta lokalnie uruchomiony model AI (`Basal-2.0-mini` lub `Basal-omni-pico` w GGUF), czy łamią zasady kanału, i automatycznie je **oznacza**, **usuwa** lub **czasowo wycisza** autora (z opcjonalną eskalacją za powtarzające się naruszenia — bez automatycznych stałych banów).

Aplikacja jest napisana w **PHP 8.3** bez frameworka, z własnym routingiem i MVC, korzysta z **PostgreSQL 18** i uruchamia się w **Docker Compose**.

## Spis treści

- [Najważniejsze funkcje](#najważniejsze-funkcje)
- [Zrzuty ekranu](#zrzuty-ekranu)
- [Przepływ aplikacji](#przepływ-aplikacji)
- [Architektura](#architektura)
  - [Kontenery i przepływ danych](#kontenery-i-przepływ-danych)
  - [Warstwy kodu i kierunek zależności](#warstwy-kodu-i-kierunek-zależności)
- [Baza danych (ERD)](#baza-danych-erd)
- [Wymagania](#wymagania)
- [Uruchomienie](#uruchomienie)
  - [Modele AI: CPU, NVIDIA GPU i macOS](#modele-ai-cpu-nvidia-gpu-i-macos-apple-silicon)
- [Dane demonstracyjne](#dane-demonstracyjne)
- [Discord](#discord)
- [Twitch](#twitch)
  - [Konto bota Twitcha](#konto-bota-twitcha)
- [Usługi Docker](#usługi-docker)
- [Wdrożenie na serwer (HTTPS)](#wdrożenie-na-serwer-https)
  - [Serwer z innymi stronami](#serwer-z-innymi-stronami)
  - [Dobrze wiedzieć](#dobrze-wiedzieć)
- [Bezpieczeństwo i prywatność (Security Bingo)](#bezpieczeństwo-i-prywatność-security-bingo)
- [Dostępność (WCAG)](#dostępność-wcag)
- [Narzędzia CLI (`bin/`)](#narzędzia-cli-bin)
  - [Diagnostyka konfiguracji i usług](#diagnostyka-konfiguracji-i-usług)
  - [Migracje, eksport bazy i konto admina](#migracje-eksport-bazy-databasedumpsql-i-konto-admina)
  - [Sprawdzenie jednej wiadomości i pomiar modeli](#sprawdzenie-jednej-wiadomości-i-pomiar-modeli)
  - [Eksport błędnych decyzji do strojenia modelu](#eksport-błędnych-decyzji-do-strojenia-modelu)
  - [Testy jednostkowe, E2E i CI](#testy-jednostkowe-e2e-i-ci)
  - [Ręczne uruchomienie czyszczenia i wysyłki podsumowań (cron)](#ręczne-uruchomienie-czyszczenia-i-wysyłki-podsumowań-cron)

## Najważniejsze funkcje

- **Moderacja na Discordzie i Twitchu:** cztery kategorie (`rasizm`, `nękanie`, `przekleństwa`, `spam i oszustwa`), cztery poziomy czułości (`wył.`, `luźno`, `średnio`, `surowo`) oraz trzy akcje (`oznacz`, `usuń`, `wycisz` na 1 min – 24 godz.). Wyłączone kategorie są pomijane przed zapytaniem do modelu, więc nie zwiększają czasu odpowiedzi.
- **Eskalacja za powtórki:** automatyczna zamiana `usuń` → `wycisz` przy 2., 3. lub 5. naruszeniu autora w ruchomym oknie czasowym (10 min – 7 dni).
- **Wyjątki:** na Discordzie pomijanie właściciela, administratorów (domyślnie włączone) oraz wybranych ról; na Twitchu automatyczne pomijanie właściciela kanału i moderatorów po odznakach czatu.
- **Odporność i wydajność botów:** sprawiedliwa kolejka round-robin per kanał, 512-elementowy cache LRU wyników w RAM (klucze SHA-256 bez przechowywania tekstu czystych wiadomości), limit czasu oczekiwania 15 s, nieblokujące ponowienia HTTP 429 (`Retry-After` / `Ratelimit-Reset`), rozgrzewanie modeli przy starcie oraz wznawianie sesji Discord Gateway (`OP 6 RESUME`) z pomijaniem wiadomości starszych niż 15 s.
- **Panel WWW:**
  - **Przegląd:** status bota i modeli (w tym wykrywanie brakujących uprawnień na Discordzie oraz `/mod` na Twitchu), liczniki dla 7/30 dni, dzienny wykres słupkowy (zablokowane + oznaczone), wykres radarowy kategorii, ranking najczęstszych naruszeń oraz okno **Raport e-mail** do konfiguracji i testowej wysyłki cotygodniowych podsumowań przez SMTP / Mailpit (z jednorazowym linkiem potwierdzającym adres `/report/verify` oraz limitami wysyłki per serwer w bazie danych).
  - **Kanały:** do 2 kanałów na serwer Discorda (lub czat kanału na Twitchu), wybór języka i modelu na karcie kanału, pauzowanie/odłączanie, ostrzeżenie gdy bot jest offline lub brakuje mu uprawnień oraz karta wyjątków (przełącznik administratorów + role).
  - **Limity:** reguły kategorii, sekcja powtórek i wyciszenia (eskalacja, okno zliczania, czas wyciszenia) oraz okno **Sprawdź wiadomość** do testowania dowolnego tekstu na żywo bez wysyłania go na czat.
  - **Logi:** filtrowanie po kanale, kategorii, akcji i błędnych decyzjach, paginacja, permalinki zdarzeń oraz przycisk **Oznacz jako błędną decyzję** (wyłącza pomyłkę z eskalacji i rankingu).
  - **Zgłoś błąd (przycisk w panelu bocznym):** okno modalne otwierane na bieżącej stronie z formularzem zgłoszenia (limit 5 zgłoszeń na serwer na 24 godziny w bazie) i opcjonalnym zrzutem ekranu (`PNG`/`JPG`/`WEBP`, do 5 MB, weryfikacja rozmiaru, rozszerzenia, realnego MIME przez `finfo` i wymiarów, ponowne kodowanie przez GD w celu usunięcia metadanych EXIF/GPS, losowa nazwa pliku poza `public/` oraz automatyczne usuwanie wpisów i plików po 90 dniach).
- **Niezależny panel administracyjny (`/admin`):** osobne logowanie (`/admin/login`) oparte o bazę PostgreSQL (`admin_users` + Argon2id / `password_verify()` + `password_needs_rehash()`, limit żądań `POST /admin/login` w Nginx, bez powiązania z Discordem i Twitchem). Wszystkie chronione trasy (`/admin`, `/admin/bugs/*`) zwracają `403 Forbidden` dla zalogowanych użytkowników z `/app` i przekierowują gości na `/admin/login` (zalogowanie na `/admin/login` tworzy osobną sesję administratora). Konsola zawiera wyłącznie dwie zakładki oparte o widoki SQL: **Zgłoszenia błędów** (`bug_report_overview`, podgląd prywatnych zrzutów ekranu z `Cache-Control: no-store`, zmiana statusu `open`/`resolved`, usuwanie z potwierdzeniem) oraz **Błędne decyzje** (`wrong_decision_events`, przegląd pomyłek modeli z językiem zapisanym w chwili decyzji).
- **Strony publiczne:** strona główna, `/help` (poradnik PL/EN), `/status` (żywy stan bazy, SMTP, botów i modeli), `/privacy` i `/terms`.

## Zrzuty ekranu

Zrzuty pochodzą ze stosu testowego E2E (`docker-compose.test.yaml`), do którego dodano syntetyczne zdarzenia z ostatnich 7 dni. Nie ma na nich prawdziwych serwerów, osób ani wiadomości. Panel jest w wersji polskiej, w ciemnym motywie, a Przegląd także w jasnym.

![Strona główna: hasło, przyciski do panelu i animacja oka z wiadomościami, które bot przepuszcza lub blokuje](readme/screenshots/home.png)

| | |
|---|---|
| **Przegląd:** stan bota i modelu, liczniki z 7 dni, wykresy akcji i złamanych zasad, autorzy, którzy najczęściej łamią zasady | **Przegląd w jasnym motywie** |
| ![Przegląd w ciemnym motywie](readme/screenshots/overview.png) | ![Przegląd w jasnym motywie](readme/screenshots/overview-light.png) |
| **Serwery:** wybór serwera po zalogowaniu przez Discorda lub Twitcha | **Kanały:** do dwóch kanałów z własnym językiem i modelem oraz wyjątki dla administratorów i ról |
| ![Lista serwerów z serwerem Test Guild](readme/screenshots/servers.png) | ![Karty kanałów general i off-topic oraz karta wyjątków](readme/screenshots/channels.png) |
| **Limity:** poziom i akcja dla każdej kategorii, eskalacja za powtórki i czas wyciszenia | **Logi:** decyzje bota z filtrami i oznaczeniem błędnych decyzji |
| ![Limity kanałów general i off-topic](readme/screenshots/limits.png) | ![Lista zdarzeń moderacji od najnowszych](readme/screenshots/logs.png) |
| **Konsola administratora (`/admin`):** zgłoszenia błędów i błędne decyzje modeli | |
| ![Konsola administratora z trzema zgłoszeniami błędów](readme/screenshots/admin.png) | |

**Na telefonie** (390 × 844 px): menu panelu jest nad treścią, karty i przełączniki zajmują całą szerokość ekranu, a żaden widok nie przewija się w poziomie. Kanały, Limity i Logi są przewinięte do nagłówka strony.

| | | |
|---|---|---|
| **Strona główna** | **Serwery** | **Przegląd** |
| <img src="readme/screenshots/mobile-home.png" width="250" alt="Strona główna na telefonie: logo, hasło, przyciski do panelu i animacja oka"> | <img src="readme/screenshots/mobile-servers.png" width="250" alt="Lista serwerów na telefonie z menu panelu nad treścią"> | <img src="readme/screenshots/mobile-overview.png" width="250" alt="Przegląd na telefonie: stan bota i modelu"> |
| **Kanały** | **Limity** | **Logi** |
| <img src="readme/screenshots/mobile-channels.png" width="250" alt="Karty kanałów general i off-topic na telefonie"> | <img src="readme/screenshots/mobile-limits.png" width="250" alt="Poziomy i akcje dla kategorii na kanale general na telefonie"> | <img src="readme/screenshots/mobile-logs.png" width="250" alt="Filtry i lista zdarzeń moderacji na telefonie"> |

## Przepływ aplikacji

Główny proces od pierwszej wizyty do decyzji bota:

1. **Logowanie:** na stronie głównej użytkownik klika **Otwórz panel** i na `/login` wybiera Discorda albo Twitcha. Logowanie odbywa się przez OAuth platformy, więc ChatWarden nie przechowuje haseł użytkowników.
2. **Wybór serwera** (`/app/servers`): panel pokazuje tylko serwery Discorda, którymi użytkownik może zarządzać (właściciel, rola z uprawnieniem Administrator albo Manage Server), a na Twitchu jego kanał i kanały, które moderuje. Na Discordzie bota zaprasza się linkiem z panelu, a na Twitchu właściciel kanału klika **Podłącz** i konto bota zostaje moderatorem.
3. **Kanały** (`/app/channels`): na serwerze Discorda użytkownik wybiera do dwóch kanałów, a na Twitchu moderowany jest czat kanału. Każdy kanał ma własny język i model: `Basal-mini` rozumie polski i angielski, a szybszy `Basal-pico` tylko angielski. Na tej samej stronie ustawia się wyjątki dla administratorów i wybranych ról.
4. **Limity** (`/app/limits`): dla każdej kategorii użytkownik wybiera poziom (`wył.`, `luźno`, `średnio`, `surowo`) i akcję (`oznacz`, `usuń`, `wycisz`), a do tego eskalację za powtórki i czas wyciszenia. Okno **Sprawdź wiadomość** pozwala sprawdzić dowolny tekst bez wysyłania go na czat.
5. **Moderacja:** bot (`discord-bot` przez Gateway, `twitch-bot` przez EventSub) odbiera wiadomość z podłączonego kanału, pomija autorów z wyjątków i dodaje wiadomość do kolejki. Model ocenia ją tylko w kategoriach włączonych na tym kanale. Gdy wynik przekracza próg wybranego poziomu z `config/moderation.php`, bot oznacza wiadomość, usuwa ją albo wycisza autora. Po kilku usunięciach tego samego autora w oknie zliczania usunięcie zamienia się w wyciszenie. Każda decyzja trafia do tabeli `moderation_events`.
6. **Kontrola:** **Przegląd** (`/app`) pokazuje stan bota i modelu, liczniki i wykresy, a **Logi** (`/app/logs`) pokazują każdą decyzję. Pomyłkę modelu można oznaczyć jako **Błędną decyzję**: nie liczy się wtedy do eskalacji ani rankingu, a `bin/export-feedback.php` eksportuje ją do strojenia modeli.
7. **Raport e-mail:** po potwierdzeniu adresu linkiem z wiadomości usługa `cron` wysyła w każdy poniedziałek podsumowanie tygodnia.
8. **Zgłoszenia błędów:** przycisk **Zgłoś błąd** w panelu wysyła opis z opcjonalnym zrzutem ekranu. Operator przegląda zgłoszenia i błędne decyzje w osobnej konsoli `/admin`, do której loguje się hasłem.
9. **Retencja:** codzienne czyszczenie usuwa ze zdarzeń treść wiadomości i autora po 30 dniach, a serwer, z którego bot odszedł, kasuje 30 dni po odejściu.

## Architektura

### Kontenery i przepływ danych

```mermaid
flowchart LR
    Browser["Przeglądarka (Panel PL/EN)"] --> Nginx["server (Nginx + CSP)"]
    Nginx --> PHP["php (PHP-FPM 8.3 MVC)"]
    PHP --> DB[("db (PostgreSQL 18)")]
    PHP -->|test wiadomości| Basal["basal-mini / basal-pico (GGUF)"]
    PHP -->|raport testowy| Mail["mailpit / SMTP"]

    Discord["Discord Gateway (WS)"] <--> DBot["discord-bot"]
    Twitch["Twitch EventSub (WS)"] <--> TBot["twitch-bot"]
    DBot --> Basal
    TBot --> Basal
    DBot --> DB
    TBot --> DB

    Cron["cron (03:15 czyszczenie · pn 08:00 raporty)"] --> DB
    Cron --> Mail
```

### Warstwy kodu i kierunek zależności

Strzałka `A --> B` znaczy „A używa B”. Między warstwami zależności idą w dół: od punktów wejścia przez kontrolery, boty i zadania cron do logiki, a z niej do repozytoriów i bazy. Gdy wystarcza zwykły odczyt lub zapis, warstwa obsługi żądań sięga do repozytoriów wprost.

```mermaid
flowchart TB
    subgraph IN["Wejście"]
        direction TB
        HTTP["public/index.php<br/>żądania HTTP"]
        CLI["bin/*.php<br/>procesy CLI"]
    end

    subgraph MID["Obsługa żądań i procesy"]
        direction TB
        subgraph WEB["WWW (MVC)"]
            direction LR
            Router["Routing<br/>metoda HTTP + wzorzec adresu"] --> Ctrl["Kontrolery App\Controller<br/>AppController: sesja, CSRF, Origin"] --> View["Widoki public/views<br/>HTML, $e() i $t()"]
        end
        Events["Boty<br/>DiscordGateway + DiscordEvents,<br/>TwitchEventSub + TwitchEvents"]
        Jobs["Zadania cron i narzędzia<br/>cleanup, send-reports, migrate,<br/>create-admin, doctor, check-message,<br/>measure, export-feedback"]
    end

    subgraph LOGIC["Logika"]
        direction TB
        Svc["Usługi App\Service<br/>ServerAccess, AdminAuth, ImageUpload,<br/>ReportSettings, ModerationStats"]
        Mod["Moderacja App\Moderation<br/>ModerationQueue, MessageClassifier,<br/>Moderator + Discord/TwitchModerator"]
        Mail["Poczta App\Mail<br/>SmtpClient, WeeklyReport"]
        Api["Klienci API platform<br/>DiscordClient, DiscordBotClient,<br/>TwitchClient, TwitchBotClient"]
    end

    subgraph DATA["Dane"]
        direction LR
        Repo["Repozytoria App\Repository<br/>jedyne miejsce z SQL"] --> Model["Modele App\Model<br/>Channel, ChannelRule, ModerationEvent,<br/>BugReport, AdminUser"]
    end

    PG[("PostgreSQL")]
    Ext["Discord i Twitch API,<br/>basal-serve, SMTP"]

    HTTP --> WEB
    CLI --> Events
    CLI --> Jobs
    MID --> LOGIC
    MID -->|"proste odczyty i zapisy"| DATA
    LOGIC --> DATA
    DATA -->|"PDO z App\Database,<br/>zapytania z parametrami"| PG
    LOGIC --> Ext
```

- **Kontroler** przygotowuje dane i wybiera widok; nie zawiera SQL ani HTML. Widok dostaje gotowe dane i czyta co najwyżej stałe klas (np. statusy kanału), nigdy bazy.
- **Repozytoria** to jedyne miejsce z zapytaniami SQL. Wyjątki to `Migrator`, który wykonuje pliki migracji, i blokady `pg_advisory_lock` w `bin/cleanup.php` oraz `bin/send-reports.php`. Repozytoria zwracają modele albo proste tablice.
- **Moderacja** jest wspólna dla obu platform: `Moderator` decyduje, czy oznaczyć, usunąć czy wyciszyć, a `DiscordModerator` i `TwitchModerator` podają tylko, jak usunąć wiadomość i wyciszyć autora na swojej platformie.
- **Usługa testowana bez bazy** dostaje repozytorium przez interfejs: `ReportSettings` zależy od `ReportSettingsStore`, który w aplikacji implementuje `ServerRepository`, a w testach atrapa.
- **W obrębie warstwy logiki** moduły korzystają ze siebie nawzajem, np. `ReportSettings` wysyła link potwierdzający przez `App\Mail`, a `WeeklyReport` liczy statystyki przez `ModerationStats`.
- **Transakcje** obejmujące kilka tabel prowadzą repozytoria, nie kontrolery: np. `ChannelRepository::createFirstWithServer()` zapisuje serwer, jego kanał i reguły kanału razem albo wcale.
- **Wspólne klasy** `App\Config` (pliki z `config/`), `Lang`, `Log`, `Secrets` i `HealthCache` są dostępne dla każdej warstwy, więc nie mają strzałek.

## Baza danych (ERD)

Schemat z `database/migrations/` (pełny eksport w `database/dump.sql`). `servers` to serwer Discorda albo kanał Twitcha, a `channels` to czat moderowany na nim: na Discordzie do dwóch (`slot` 1 lub 2), na Twitchu jeden. Zdarzenie moderacji zapisuje nazwę i ID kanału z chwili decyzji, bo slot można później przepiąć na inny kanał.

```mermaid
erDiagram
    servers ||--o{ channels : "ma 0-2 (slot 1, 2)"
    servers ||--o{ server_exempt_roles : "pomija role"
    servers ||--o{ bug_reports : "zgłoszenia"
    channels ||--o{ channel_rules : "reguła na kategorię"
    channels ||--o{ channel_checks : "licznik na dzień"
    channels ||--o{ moderation_events : "decyzje bota"

    servers {
        bigint id PK
        text platform UK "discord | twitch"
        text platform_server_id UK
        text name
        server_status status "active | removed"
        boolean admins_exempt
        boolean bot_is_moderator "Twitch: czy bot ma /mod"
        text report_email "NULL = raport wyłączony"
        chat_language report_language
        timestamptz report_email_verified_at
        text report_verify_token_hash "SHA-256 linku"
        timestamptz report_verify_sent_at
        timestamptz report_verify_expires_at
        timestamptz report_sent_at
        timestamptz report_manual_sent_at
        timestamptz created_at
        timestamptz updated_at
    }
    channels {
        bigint id PK
        bigint server_id FK,UK
        smallint slot UK "1 | 2"
        text platform_channel_id UK
        text name
        moderation_model model "basal-pico tylko z en"
        chat_language language
        channel_status status "active | paused"
        integer timeout_seconds "60-86400"
        smallint escalation_after "0 | 2 | 3 | 5"
        integer escalation_window_minutes "10-10080"
        timestamptz created_at
        timestamptz updated_at
    }
    channel_rules {
        bigint channel_id PK,FK
        moderation_category category PK "racism | harassment | profanity | scam"
        moderation_level level "off | relaxed | balanced | strict"
        moderation_action action "flag | delete | timeout"
        timestamptz updated_at
    }
    channel_checks {
        bigint channel_id PK,FK
        date day PK
        integer checked
    }
    moderation_events {
        bigint id PK
        bigint channel_id FK
        text platform_channel_id "kanał w chwili decyzji"
        text channel_name
        text author_platform_id "NULL po 30 dniach"
        text author_name "NULL po 30 dniach"
        text content "NULL po 30 dniach"
        moderation_category category
        moderation_level level
        text model
        moderation_action action
        float8 score
        text failure "powód nieudanej akcji"
        chat_language language
        boolean is_wrong "oznaczona jako błędna"
        timestamptz marked_wrong_at
        timestamptz created_at
    }
    server_exempt_roles {
        bigint server_id PK,FK
        text platform_role_id PK
    }
    bug_reports {
        bigint id PK
        bigint server_id FK
        text reporter_name
        text title "3-120 znaków"
        text description "10-2000 znaków"
        text screenshot_path "losowa nazwa w storage/uploads/"
        bug_report_status status "open | resolved"
        timestamptz created_at
        timestamptz updated_at
    }
    admin_users {
        bigint id PK
        text username UK "małe litery, 3-64"
        text password_hash "Argon2id lub bcrypt"
        timestamptz created_at
        timestamptz updated_at
    }
    bot_accounts {
        text platform PK "twitch"
        text platform_user_id
        text name
        text refresh_token "zaszyfrowany APP_KEY"
        text access_token "zaszyfrowany APP_KEY"
        timestamptz access_expires_at
        timestamptz created_at
        timestamptz updated_at
    }
    rate_limits {
        text bucket "np. IP + login"
        timestamptz hit_at
    }
    service_status {
        text service PK "discord-bot | twitch-bot"
        timestamptz seen_at "heartbeat"
    }
    schema_migrations {
        text name PK
        timestamptz applied_at
    }
```

`UK` oznacza unikalne pary kolumn: (`platform`, `platform_server_id`), (`server_id`, `slot`) i (`server_id`, `platform_channel_id`). Tabele `admin_users`, `bot_accounts`, `rate_limits`, `service_status` i `schema_migrations` nie mają kluczy obcych: konto administratora jest niezależne od platform, a pozostałe obsługują bota, limity żądań i migracje. Widoki `bug_report_overview` i `wrong_decision_events` łączą zgłoszenia i błędne decyzje z serwerem oraz kanałem na potrzeby konsoli `/admin`.

**Akcje na referencjach.** Wszystkie klucze obce mają `ON DELETE CASCADE`, bo dane podrzędne nie mają znaczenia bez rodzica, a zostawione byłyby danymi o autorach wiadomości bez właściciela:

- odłączenie kanału na Discordzie (`ChannelRepository::delete()`) jednym `DELETE` usuwa też jego reguły, dzienne liczniki i logi moderacji z nazwami autorów i treścią wiadomości;
- `cron` usuwa serwer 30 dni po odejściu bota (`ServerRepository::deleteRemovedWithScreenshots()`), a razem z nim jego kanały (z ich danymi jak wyżej), wyjątki ról i zgłoszenia błędów. Ścieżki zrzutów ekranu, których baza sama nie skasuje, są odczytywane w tej samej transakcji, a `bin/cleanup.php` usuwa pliki z dysku dopiero po jej zatwierdzeniu.

`RESTRICT` blokowałby te usunięcia, dopóki aplikacja nie posprząta ręcznie każdej tabeli. `SET NULL` nie pasuje, bo `channel_id` i `server_id` są `NOT NULL`: zdarzenie bez kanału nie należałoby do żadnego serwera, więc nikt nie mógłby go zobaczyć ani usunąć. `ON UPDATE` zostaje domyślne, bo klucze `servers.id` i `channels.id` są `GENERATED ALWAYS AS IDENTITY` i nigdy się nie zmieniają.

## Wymagania

- **Docker z Compose v2** (polecenie `docker compose`): Docker Desktop na Windowsie (z WSL2) i macOS albo Docker Engine na Linuksie. PHP 8.3, PostgreSQL 18 i modele działają w kontenerach, więc nic więcej nie trzeba instalować.
- **Procesor i pamięć:** modele liczą domyślnie na CPU. Na 6 rdzeniach `Basal-pico` sprawdza około 46 wiadomości na minutę (1,3 s na wiadomość) i zajmuje 1,6 GB RAM, a `Basal-mini` około 22 na minutę (2,7 s) i zajmuje 2,5 GB RAM. Oba modele naraz to około 4 GB, dlatego zalecane są co najmniej 4 rdzenie i 8 GB RAM dla całego stosu. Na Windowsie i macOS tyle pamięci trzeba przydzielić Dockerowi.
- **Dysk i internet:** przy pierwszym starcie kontenery modeli pobierają z Hugging Face pliki GGUF o łącznym rozmiarze 2,4 GB (mini 1,7 GB, pico 0,8 GB). W trybie CPU zalecane jest co najmniej 10 GB wolnego miejsca. Nakładka GPU buduje obraz z CUDA o rozmiarze około 12 GB, wspólny dla obu modeli, więc wymaga około 20 GB.
- **Opcjonalnie karta NVIDIA:** z co najmniej 2,5 GB wolnej pamięci VRAM dla `Basal-mini` i 1 GB dla `Basal-pico`, przez Docker Desktop z WSL2 albo NVIDIA Container Toolkit (szczegóły w sekcji [Modele AI](#modele-ai-cpu-nvidia-gpu-i-macos-apple-silicon)).
- **Wolne porty:** `8080` dla aplikacji i `5433` dla PostgreSQL. Można je zmienić zmiennymi `APP_PORT` i `POSTGRES_PORT`, a pełna lista usług jest w sekcji [Usługi Docker](#usługi-docker).
- **Konta deweloperskie:** do logowania i działającego bota potrzebna jest aplikacja w Discord Developer Portal albo Twitch Developer Console (sekcje [Discord](#discord) i [Twitch](#twitch)). Panel można obejrzeć bez nich na stosie testowym (sekcja [Dane demonstracyjne](#dane-demonstracyjne)).
- **SMTP** do raportów e-mail. Lokalnie wystarczy Mailpit z profilu `dev`.
- **Do testów E2E:** Node.js 22 i Chrome albo Edge.

## Uruchomienie

```shell
cp .env.example .env
docker compose up --build -d
# opcjonalnie z narzędziami deweloperskimi (Mailpit + pgAdmin):
docker compose --profile dev up --build -d
```

Przed pierwszym startem:

1. Wygeneruj w `.env` klucz `APP_KEY` poleceniem `openssl rand -base64 32` (szyfruje tokeny konta bota Twitcha w bazie; aplikacja odrzuca krótszy niż 32 losowe bajty).
2. Zmień domyślne hasła (`POSTGRES_PASSWORD` / `DB_PASSWORD`, `PGADMIN_DEFAULT_PASSWORD`) i opcjonalnie uzupełnij `APP_OPERATOR` oraz `APP_CONTACT` wyświetlane w `/privacy` i `/terms`.
3. Sprawdź całą konfigurację jednym poleceniem:

```shell
docker compose exec -T php php bin/doctor.php
```

Aplikacja działa pod adresem http://localhost:8080. Przy starcie usługa `migrate` przygotowuje autoloader Composera i wykonuje migracje schematu, a pozostałe usługi czekają na jej zakończenie. Przy pierwszym uruchomieniu kontenery `basal-mini` i `basal-pico` pobierają pliki GGUF z Hugging Face do wolumenu `basal-models`.

### Modele AI: CPU, NVIDIA GPU i macOS (Apple Silicon)

#### 1. CPU — domyślny tryb (Windows, Linux / VPS bez GPU, macOS)
```shell
docker compose up --build -d
```
Działa identycznie na każdym systemie (`x86_64` oraz `arm64`, bez sterowników GPU). Bot wysyła domyślnie do `2` równoległych zapytań do modelu (`MODERATION_PARALLEL_REQUESTS=2`).

#### 2. NVIDIA GPU (Windows z Docker Desktop + WSL2 lub Linux z NVIDIA Container Toolkit)
```shell
docker compose -f docker-compose.yaml -f docker-compose.gpu.yaml up --build -d
```
Nakładka `docker-compose.gpu.yaml` buduje obrazy z `docker/basal/Dockerfile.gpu` (wheel `cu124` dla `llama-cpp-python`) na tych samych przypiętych plikach `Q8_0.gguf`. Wyniki modelu na GPU są zbliżone do wyników na CPU, ale nie identyczne, a progi w `config/moderation.php` zmierzono na CPU, więc przy stałej pracy na GPU trzeba je zmierzyć ponownie (`bin/measure.php`).

Bot dalej wysyła 2 zapytania naraz: `--mode gguf` liczy jedno zapytanie naraz, więc więcej równoległych zapytań nie przyspiesza GPU (RTX 3060: mini około 760, a pico około 650 wiadomości/min), a tylko wydłuża czas jednej wiadomości.

Oba kontenery modeli, na CPU i na GPU, uruchamiają `basal-serve` z opcją `--deterministic`, więc każde zapytanie jest liczone osobno. Domyślnie `basal-serve` łączy czekające zapytania w jedną partię, a wtedy wynik zależy od tego, ile zapytań czeka naraz: przy 4 zapytaniach naraz wyniki mini przesuwały się nawet o 0,10. Progi w `config/moderation.php` zmierzono przy wysyłaniu po jednej wiadomości, a z `--deterministic` wyniki są takie same przy każdym obciążeniu i bez utraty szybkości.

- Przy starcie kontenera skrypt powłoki `docker/basal/entrypoint.sh` sprawdza wolny VRAM przez `nvidia-smi`:
  - `basal-mini` wymaga domyślnie **2500 MiB** (`BASAL_MINI_MIN_VRAM_MB`),
  - `basal-pico` startuje dopiero po załadowaniu `basal-mini` (`condition: service_healthy`) i sprawdza pozostały wolny VRAM — wymaga **1000 MiB** (`BASAL_PICO_MIN_VRAM_MB`).
- Jeśli karta jest chwilowo zajęta (np. uruchomiona gra) albo GPU nie ma wystarczającej ilości wolnej pamięci, dany kontener automatycznie ustawia `CUDA_VISIBLE_DEVICES=""` i bezpiecznie spada na CPU bez błędu OOM. Możesz też wymusić tryb zmienną `BASAL_DEVICE=cuda` albo `BASAL_DEVICE=cpu`.

#### 3. macOS z procesorami Apple Silicon (M1 / M2 / M3 / M4)
Docker na macOS uruchamia kontenery w maszynie wirtualnej Linuxa bez dostępu do GPU (Metal), więc zwykłe `docker compose up --build -d` liczy modele na CPU (`arm64`).

Żeby wykorzystać GPU z serii M, uruchom `basal-serve` natywnie na macOS poza Dockerem (np. na portach `8001` i `8002`). W trybie `--mode gguf` model liczy `llama-cpp-python`, które na Apple Silicon używa Metal; MLX nie jest potrzebne.

```shell
# raz: te same wersje co w docker/basal/Dockerfile, llama-cpp-python w wersji z Metal
pip install llama-cpp-python==0.3.36 --only-binary llama-cpp-python --extra-index-url https://abetlen.github.io/llama-cpp-python/whl/metal
pip install "basal @ https://github.com/rkinas/basal/archive/refs/tags/v2.4.1.tar.gz"

# każdy model w osobnym terminalu:
basal-serve --model Remek/basal-2.0-mini-GGUF --revision 162d336b27b29939ea0978c925492752f8d1b7c7 --mode gguf --gguf "$(hf download Remek/basal-2.0-mini-GGUF basal-2.0-mini-Q8_0.gguf --revision 162d336b27b29939ea0978c925492752f8d1b7c7 --quiet)" --host 127.0.0.1 --port 8001
basal-serve --model Remek/basal-omni-pico-GGUF --revision c125629c09ca8fcaa62113e0f12ba5abc5e14896 --mode gguf --gguf "$(hf download Remek/basal-omni-pico-GGUF basal-omni-pico-Q8_0.gguf --revision c125629c09ca8fcaa62113e0f12ba5abc5e14896 --quiet)" --host 127.0.0.1 --port 8002
```

Następnie w `.env` wskaż Dockerowi lokalnego hosta i uruchom stos bez kontenerów CPU Basala:
```env
BASAL_MINI_URL=http://host.docker.internal:8001
BASAL_PICO_URL=http://host.docker.internal:8002
```
```shell
docker compose up --build -d --scale basal-mini=0 --scale basal-pico=0
```

## Dane demonstracyjne

Repozytorium zawiera dwa zestawy danych demonstracyjnych. Oba są w pełni syntetyczne, bez prawdziwych serwerów, osób, haseł i tokenów.

**`database/dump.sql`**: pełny schemat bazy z danymi demo, do odtworzenia na pustej bazie poleceniem z sekcji [Migracje, eksport bazy i konto admina](#migracje-eksport-bazy-databasedumpsql-i-konto-admina).

| Dane | Zawartość |
|---|---|
| Serwer Discorda **Demo Community** | Kanał `#general` (polski, `Basal-mini`, wyciszenie na 10 min, eskalacja przy 3. usunięciu w ciągu godziny) i `#english-chat` (angielski, `Basal-pico`, wyciszenie na 5 min, eskalacja przy 2. usunięciu w ciągu 24 godz.), wyjątek dla jednej roli i potwierdzony adres raportu `demo-reports@example.com` |
| Kanał Twitcha **DemoStreamer** | Czat po angielsku, `Basal-mini`, bez eskalacji |
| Reguły | Na każdym kanale: rasizm średnio → wycisz, nękanie średnio → usuń, przekleństwa luźno → oznacz, spam i oszustwa średnio → usuń |
| Zdarzenia moderacji | 6 decyzji z 6–7 grudnia 2026 r. na `#general`, w tym 2 oznaczone jako błędne decyzje, oraz dzienne liczniki sprawdzonych wiadomości |
| Zgłoszenia błędów | 2, jedno otwarte i jedno rozwiązane |

Dump nie zawiera kont administratora ani tokenów botów. Po założeniu konta poleceniem `bin/create-admin.php` konsola `/admin` pokazuje zgłoszenia błędów i błędne decyzje z dumpu. Serwery z dumpu mają wymyślone identyfikatory, więc nie pojawią się w panelu po zalogowaniu prawdziwym kontem Discorda czy Twitcha. Ich dane można przejrzeć w bazie, np. w pgAdmin.

**Stos testowy E2E** pozwala przejść cały panel bez pliku `.env`, kont deweloperskich i prawdziwych modeli:

```shell
docker compose -p chatwarden-test -f docker-compose.test.yaml up -d --build --wait
# panel: http://127.0.0.1:18080 (adres 127.0.0.1, nie localhost, bo na niego wskazuje APP_URL tego stosu)
docker compose -p chatwarden-test -f docker-compose.test.yaml down -v   # usunięcie stosu razem z danymi
```

Atrapa `tests/e2e/fake-server.mjs` zastępuje Discorda, Twitcha, model i SMTP. Logowanie przez Discorda od razu loguje jako **Test Mod** z serwerem **Test Guild**, na którym kanał `#general` ma 3 przykładowe zdarzenia. Logowanie przez Twitcha loguje jako **TestStreamer**, który moderuje kanał **FriendStream**. Do konsoli `/admin` służy konto `admin` z hasłem `TestAdmin123!`. Dane przygotowuje `tests/e2e/seed.php`, a zrzuty ekranu powyżej pochodzą z tego stosu.

## Discord

Logowanie do panelu i bot korzystają z jednej aplikacji w [Discord Developer Portal](https://discord.com/developers/applications) (**New Application**):

1. **OAuth2:** skopiuj **Client ID** do `DISCORD_CLIENT_ID`, a sekret po **Reset Secret** do `DISCORD_CLIENT_SECRET`. W **Redirects** dodaj adres powrotu, czyli `APP_URL` z dopisanym `/auth/discord/callback`, i kliknij **Save Changes** na dole strony:
   - lokalnie: `http://localhost:8080/auth/discord/callback`
   - na serwerze: `https://twoja-domena/auth/discord/callback`

   Oba adresy mogą być na liście jednocześnie.
2. **Bot:** skopiuj token po **Reset Token** do `DISCORD_BOT_TOKEN` i włącz **Message Content Intent**. **Public Bot** zostaw włączone, bo inaczej bota doda do serwera tylko właściciel aplikacji. **Requires OAuth2 Code Grant** zostaw wyłączone, bo link zaproszenia z panelu nie przechodzi przez pełne OAuth2. Zapisz zmiany.

Adres powrotu musi się zgadzać z `APP_URL` znak w znak: ten sam protokół, ta sama domena (z `www` albo bez) i bez ukośnika na końcu. Komunikat Discorda „Nieprawidłowy parametr redirect_uri OAuth2” oznacza, że tego adresu nie ma na liście. Adres, który wysyła aplikacja, widać w parametrze `redirect_uri` w pasku adresu strony z błędem. Po zmianie `.env` uruchom `docker compose up -d`.

Link zaproszenia w panelu prosi o uprawnienia `View Channel`, `Manage Messages` i `Moderate Members` (bez stałego bana). Jeśli bot straci któreś z nich na podłączonym kanale, zakładki **Przegląd** i **Kanały** wyświetlają ostrzeżenie z dokładną nazwą brakującego uprawnienia.

## Twitch

Logowanie przez Twitcha i bot Twitcha korzystają z jednej aplikacji w [Twitch Developer Console](https://dev.twitch.tv/console/apps) (**Register Your Application**; Twitch wymaga do tego włączonego uwierzytelniania dwuskładnikowego na koncie):

1. **OAuth Redirect URLs:** dodaj `APP_URL` z dopisanym `/auth/twitch/callback`:
   - lokalnie: `http://localhost:8080/auth/twitch/callback`
   - na serwerze: `https://twoja-domena/auth/twitch/callback`

   Ten jeden adres obsługuje logowanie, przycisk **Podłącz** i autoryzację konta bota. Twitch przyjmuje `http://` tylko dla `localhost`.
2. **Client Type:** **Confidential**, bo aplikacja używa sekretu. Kategoria może być dowolna, np. Chat Bot.
3. Po utworzeniu otwórz **Manage**: skopiuj **Client ID** do `TWITCH_CLIENT_ID`, a sekret po **New Secret** do `TWITCH_CLIENT_SECRET`.

Adres powrotu musi się zgadzać z `APP_URL` tak samo jak na Discordzie. Po zmianie `.env` uruchom `docker compose up -d`.

### Konto bota Twitcha

Bot działa jako osobne konto na Twitchu (np. `ChatWardenBot`):

1. Wpisz jego login w `.env` jako `TWITCH_BOT_LOGIN` i uruchom `docker compose up -d`.
2. Zaloguj się tym kontem na Twitchu i otwórz `APP_URL/auth/twitch/bot`. Zapisane zostanie wyłącznie konto pasujące do `TWITCH_BOT_LOGIN`, a tokeny trafiają do tabeli `bot_accounts` zaszyfrowane kluczem wyprowadzonym z `APP_KEY` (`src/Secrets.php`).
3. Usługa `twitch-bot` sama wykryje autoryzowane konto (w ciągu minuty) i zacznie subskrybować aktywne kanały przez EventSub (`wss://eventsub.wss.twitch.tv/ws`).
4. Gdy właściciel kliknie **Podłącz** w panelu, aplikacja jednorazowo dodaje bota jako moderatora (zakres `channel:manage:moderators`) i od razu unieważnia token zgody. Jeśli ktoś cofnie moderatora (`/unmod`), panel pokazuje komendę `/mod` w Przeglądzie i zakładce Czat.

Żeby zmienić konto bota Twitcha na inne, usuń poprzednie z bazy:

```shell
docker compose exec db psql -U app -d app -c "DELETE FROM bot_accounts WHERE platform = 'twitch'"
```

## Usługi Docker

| Usługa | Rola | Adres / Healthcheck |
| --- | --- | --- |
| `server`, `php` | strona i panel (nginx + PHP-FPM) | http://localhost:8080 (`healthcheck`) |
| `caddy` | HTTPS przed `server` (profil `caddy` w nakładce `docker-compose.prod.yaml`, sekcja [Wdrożenie](#wdrożenie-na-serwer-https)) | porty `80` i `443` |
| `discord-bot` | bot Discorda (`docker compose logs -f discord-bot`) | heartbeat w `service_status` |
| `twitch-bot` | bot Twitcha (`docker compose logs -f twitch-bot`) | heartbeat w `service_status` |
| `cron` | codzienne czyszczenie o 03:15 UTC (`bin/cleanup.php`) i poniedziałkowe podsumowania e-mail o 08:00 UTC (`bin/send-reports.php`) | `docker compose logs cron` |
| `basal-mini` | model PL + EN (`Basal-2.0-mini` GGUF), sieć wewnętrzna | `/health` (`healthcheck`) |
| `basal-pico` | szybszy model EN (`Basal-omni-pico` GGUF), sieć wewnętrzna | `/health` (`healthcheck`) |
| `migrate` | jednorazowo przy starcie: autoloader + migracje SQL | — |
| `db` | PostgreSQL 18, schemat w `database/migrations/` | `127.0.0.1:5433` (`pg_isready`) |
| `pgadmin-wdpai` | pgAdmin (`--profile dev`, tylko localhost) | http://localhost:5050 |
| `mailpit` | lokalna skrzynka testowa SMTP (`--profile dev`, włączana ręcznie przez `SMTP_HOST=mailpit`, port `1025`, tylko localhost) | http://localhost:8025 |

## Wdrożenie na serwer (HTTPS)

Na serwerze działa ten sam stos z nakładką `docker-compose.prod.yaml`. Nginx z ChatWarden jest dostępny tylko pod `127.0.0.1:APP_PORT`, a PostgreSQL pod `127.0.0.1:5433`. Modele domyślnie nie startują, bo nakładka zakłada, że działają na osobnej maszynie, np. z kartą GPU. HTTPS zapewnia jedno z dwóch:

- **Własny [Caddy](https://caddyserver.com/)** (profil `caddy`) na serwerze tylko dla ChatWarden. Sam pobiera i odnawia certyfikat Let's Encrypt dla domeny z `APP_URL`, przekierowuje HTTP na HTTPS kodem `308` i wysyła nagłówek `Strict-Transport-Security`.
- **Proxy, które już działa na serwerze** i obsługuje na portach 80 i 443 inne strony. Kieruje ono żądania domeny ChatWarden pod `127.0.0.1:APP_PORT` (zob. [Serwer z innymi stronami](#serwer-z-innymi-stronami)).

Potrzebny jest Linux z Docker Engine i Compose 2.24.4 lub nowszym oraz domena z rekordem A wskazującym na serwer. Własny Caddy potrzebuje otwartych portów 80 i 443 (443 także po UDP, dla HTTP/3). Bez modeli stos zużywa niewiele: bez ruchu Nginx, PHP i PostgreSQL zajmują razem około 75 MB RAM.

1. Sklonuj repozytorium i utwórz `.env` z `.env.example` (`chmod 600 .env`). Poza krokami z sekcji [Uruchomienie](#uruchomienie) ustaw:

   | Zmienna | Wartość |
   |---|---|
   | `COMPOSE_FILE` | `docker-compose.yaml:docker-compose.prod.yaml`, żeby każde polecenie `docker compose` na serwerze używało nakładki |
   | `COMPOSE_PROFILES` | `caddy` na serwerze tylko dla ChatWarden. Puste, gdy porty 80 i 443 obsługuje już inne proxy. Dodatkowy profil `local-models` uruchamia modele na tym serwerze, np. `caddy,local-models` |
   | `APP_PORT` | port Nginx na `127.0.0.1`, domyślnie `8080`. Na serwerze z innymi stronami wybierz wolny, np. `8090` |
   | `APP_URL` | `https://twoja-domena`, bez ukośnika na końcu |
   | `APP_OPERATOR`, `APP_CONTACT` | operator usługi i adres kontaktowy pokazywane w `/privacy` i `/terms` |
   | `SMTP_*` | prawdziwy serwer poczty, np. `SMTP_PORT=587` i `SMTP_ENCRYPTION=starttls` |
   | `BASAL_MINI_URL`, `BASAL_PICO_URL` | adresy modeli na drugiej maszynie. Przy profilu `local-models` zostaw je puste |

2. Dodaj adresy powrotu z domeną serwera (szczegóły w sekcjach [Discord](#discord) i [Twitch](#twitch)):
   - Discord Developer Portal, OAuth2 → Redirects: `https://twoja-domena/auth/discord/callback`, potem **Save Changes**;
   - Twitch Developer Console, OAuth Redirect URLs: `https://twoja-domena/auth/twitch/callback`.
3. Uruchom stos, sprawdź konfigurację i załóż konto administratora:

   ```shell
   docker compose up -d --build
   docker compose exec -T php php bin/doctor.php
   docker compose exec php php bin/create-admin.php admin
   ```

4. Zaloguj się na Twitchu kontem bota i otwórz `https://twoja-domena/auth/twitch/bot` (sekcja [Konto bota Twitcha](#konto-bota-twitcha)).

### Serwer z innymi stronami

Gdy porty 80 i 443 obsługuje już Nginx zainstalowany na serwerze, ChatWarden dostaje w nim własny vhost, np. `/etc/nginx/sites-available/chatwarden`. Port w `proxy_pass` musi się zgadzać z `APP_PORT`:

```nginx
server {
    listen 80;
    listen [::]:80;
    server_name twoja-domena;

    # zrzuty ekranu w zgłoszeniach błędów mają do 5 MiB, a domyślny limit Nginx to 1 MiB
    client_max_body_size 6m;
    add_header Strict-Transport-Security "max-age=31536000" always;

    location / {
        proxy_pass http://127.0.0.1:8090;
        proxy_set_header Host $host;
        proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    }
}
```

Potem włącz vhost i dodaj certyfikat:

```shell
sudo ln -s /etc/nginx/sites-available/chatwarden /etc/nginx/sites-enabled/
sudo nginx -t && sudo systemctl reload nginx
sudo certbot --nginx -d twoja-domena --redirect
```

Certbot dopisuje do vhosta port 443 z certyfikatem i przekierowanie z HTTP na HTTPS, a później sam odnawia certyfikat. Przy innym proxy (Apache, Caddy, Traefik) zasada jest ta sama: domena ChatWarden trafia pod `127.0.0.1:APP_PORT` z nagłówkiem `X-Forwarded-For`.

### Dobrze wiedzieć

- **Zapora:** porty publikowane przez Dockera omijają reguły `ufw`, dlatego nakładka publikuje Nginx i PostgreSQL tylko na `127.0.0.1`. Publiczne są jedynie porty Caddy'ego albo proxy serwera.
- **Adres klienta:** Caddy albo proxy serwera przekazuje go w `X-Forwarded-For`. Nginx ufa temu nagłówkowi tylko z sieci prywatnych, czyli od proxy, i bierze z niego ostatni adres, dopisany przez proxy, a nie przez klienta. Dzięki temu limity żądań i log nieudanych logowań do `/admin` widzą prawdziwe IP. Przy własnym Caddym bez IPv6 w sieci Dockera klienci łączący się przez IPv6 docierają z adresu bramy Dockera i dzielą jeden limit, więc w takim przypadku nie dodawaj rekordu AAAA.
- **Aktualizacja:** `git pull`, a potem ponownie `docker compose up -d --build`. Nowe migracje wykona usługa `migrate`.
- **Kopie zapasowe:** codziennie zapisuj zrzut bazy poza serwerem, np. `docker compose exec -T db sh -c 'pg_dump -U "$POSTGRES_USER" -Fc "$POSTGRES_DB"' > chatwarden.dump`, a także wolumen `uploads-data` i kopię `.env`. Bez tego samego `APP_KEY` zapisanego tokenu konta bota Twitcha nie da się odczytać.

## Bezpieczeństwo i prywatność (Security Bingo)

Karta Security Bingo z zajęć ma 25 pól. Panel nie ma rejestracji ani własnych haseł, bo użytkownicy logują się przez Discorda lub Twitcha, więc pola o rejestracji nie dotyczą projektu. Pola o logowaniu hasłem dotyczą konsoli `/admin`, która ma osobne konta w tabeli `admin_users`. Testy jednostkowe uruchamia `bin/test.php`, a testy E2E `tests/e2e/run.mjs` (zob. [Testy jednostkowe, E2E i CI](#testy-jednostkowe-e2e-i-ci)).

|   | A | B | C | D | E |
|---|---|---|---|---|---|
| **1** | ✅ SQL injection | ✅ Brak enumeracji kont | ✅ Walidacja e-maila | ✅ Repozytoria przez DI | ✅ Tylko HTTPS |
| **2** | ✅ Logowanie tylko przez POST | ✅ CSRF w logowaniu | ➖ CSRF w rejestracji | ✅ Limity długości | ✅ Hash haseł |
| **3** | ✅ Hasła poza logami | ✅ Nowe ID sesji | ✅ HttpOnly | ✅ Secure | ✅ SameSite |
| **4** | ✅ Limit prób logowania | ✅ Złożoność hasła | ➖ Duplikat przy rejestracji | ✅ Escaping (XSS) | ✅ Bez stack trace |
| **5** | ✅ Kody HTTP | ✅ Hasło poza widokami | ✅ Minimum danych | ✅ Wylogowanie | ✅ Log nieudanych logowań |

✅ zrobione · ➖ nie dotyczy (brak rejestracji)

| Pole | Jak to zrobiono | Dowód |
|---|---|---|
| **A1** ✅ Ochrona przed SQL injection | Każde zapytanie przekazuje dane przez `prepare()` i `execute()` z parametrami. PDO działa z `ATTR_EMULATE_PREPARES => false`, więc parametry trafiają do PostgreSQL osobno od treści zapytania. | `src/Database.php`, `src/repositories/`, np. `AdminUserRepository::findByUsername()` |
| **B1** ✅ Nie zdradzam, czy konto istnieje | Zły login i złe hasło dają ten sam komunikat: „Nieprawidłowa nazwa użytkownika lub hasło”. Przy nieznanym loginie `password_verify()` sprawdza hash-atrapę, więc różnicy nie widać też w czasie odpowiedzi. | `AdminController::login()`, `AdminAuth::verifyPassword()`, `admin.login.invalid` w `config/lang/`; E2E „Standalone /admin enforces 403…”, krok 3 |
| **C1** ✅ Walidacja formatu e-maila po stronie serwera | Do `/admin` loguje się nazwą użytkownika, a nie e-mailem. Adres e-mail podaje się przy raporcie tygodniowym i serwer sprawdza go przez `filter_var(..., FILTER_VALIDATE_EMAIL)`, zanim cokolwiek zapisze w bazie. | `SmtpClient::isValidEmail()`, `ReportSettings`; `ReportSettingsTest::testInvalidAddressIsRejectedBeforeTheDatabase` |
| **D1** ✅ Repozytoria przez DI | Zamiast singletona projekt używa wstrzykiwania zależności, na które karta też pozwala. Kontroler tworzy jedno połączenie PDO na żądanie (`$this->pdo ??= ...`) i przekazuje je repozytoriom w konstruktorze. Usługa dostaje repozytorium przez interfejs, więc test podstawia atrapę bez bazy. | `AbstractPanelController::database()`, `ReportSettings` z interfejsem `ReportSettingsStore`; `ReportSettingsTest` |
| **E1** ✅ Logowanie tylko przez HTTPS | Na serwerze przed Nginxem stoi Caddy z nakładki albo proxy, które obsługuje inne strony na tym samym serwerze. Przekierowuje każde żądanie HTTP na HTTPS, odnawia certyfikat i wysyła `Strict-Transport-Security`, więc przeglądarka przez rok łączy się z serwisem tylko po HTTPS, a Nginx z ChatWarden słucha tylko na `127.0.0.1`. Przy `APP_URL` z `https://` cookie sesji dostaje flagę `Secure` (D3). Lokalnie aplikacja działa po HTTP pod `http://localhost:8080` (sekcja [Wdrożenie](#wdrożenie-na-serwer-https)). | `docker/caddy/Caddyfile`, `docker-compose.prod.yaml`, `AppController::isHttps()` |
| **A2** ✅ Logowanie przyjmuje dane tylko przez POST | Router rejestruje trasy osobno dla każdej metody: `GET /admin/login` tylko wyświetla formularz, a `POST /admin/login` go obsługuje. Inna metoda nie pasuje do żadnej trasy i dostaje `404`. Panel w ogóle nie przyjmuje haseł, bo logowanie odbywa się na stronie Discorda lub Twitcha, a wylogowanie działa tylko przez POST. | `public/index.php`, `Routing`; `RoutingTest::testOtherMethodOrUnknownPathMatchesNothing` |
| **B2** ✅ CSRF token w formularzu logowania | Formularz `/admin/login` dostaje token CSRF jeszcze przed zalogowaniem. Serwer porównuje go przez `hash_equals()` i odrzuca żądanie bez tokenu albo z innej strony kodem `403`. Przy logowaniu przez Discorda i Twitcha tę rolę pełni losowy parametr `state`. Ten sam token chroni wszystkie formularze i żądania `fetch` w panelu. | `public/views/admin/login.html.php`, `AppController::hasValidCsrfToken()`, `AuthController::stateMatches()`; `AppControllerTest::testMissingWrongOrNonStringCsrfTokenIsRefused`, `AuthControllerTest::testOtherStateIsRefused`, E2E „POST without valid CSRF token is rejected with 403” |
| **C2** ➖ CSRF token w formularzu rejestracji | Nie dotyczy: aplikacja nie ma rejestracji. Konta panelu pochodzą z Discorda lub Twitcha, a konto administratora zakłada operator poleceniem `bin/create-admin.php`. | `bin/create-admin.php` |
| **D2** ✅ Ograniczam długość wejścia | Pola logowania mają `maxlength`, a serwer odrzuca za długie hasło jeszcze przed hashowaniem, więc nie da się nim obciążyć serwera. Limity mają też tytuł i opis zgłoszenia błędu oraz testowa wiadomość, a zrzut ekranu może mieć najwyżej 5 MB. | `AdminAuth::verifyPassword()`, `BugReportController`, `MessageCheckController`, `ImageUpload`; `ImageUploadTest::testEmptyAndOversizedFilesAreRejected` |
| **E2** ✅ Hasła przechowywane jako hash | Hasła są hashowane algorytmem Argon2id przez `password_hash()`. Starszy hash jest przeliczany przy logowaniu (`password_needs_rehash()`), a przy bcrypcie hasło dłuższe niż 72 bajty nie jest po cichu obcinane. | `AdminAuth::hashPassword()`, `AdminController::login()`; `AdminAuthTest::testHashAndVerifyAcceptMatchingPasswordAndRejectWrongOrNullHash`, `AdminAuthTest::testPasswordsLongerThan72BytesAreNotSilentlyTruncated` |
| **A3** ✅ Hasła nigdy nie trafiają do logów | Żaden wpis w logu nie zawiera hasła, a `Log::error()` zapisuje tylko kontekst i pierwszą linię przyczyny błędu. `bin/create-admin.php` czyta hasło ze STDIN z wyłączonym echem i ostrzega przed podaniem go w argumentach polecenia. | `src/Log.php`, `bin/create-admin.php`; `LogTest::testErrorLogsOnlyTheFirstLineOfTheReason` |
| **B3** ✅ Regeneracja ID sesji po logowaniu | Po każdym udanym logowaniu, do panelu i do `/admin`, wywoływane jest `session_regenerate_id(true)`. PHP działa z `use_strict_mode`, więc nie przyjmie identyfikatora sesji, którego sam nie utworzył. | `AdminController::login()`, `AuthController::logIn()`, `AppController::startSession()` |
| **C3** ✅ Cookie sesyjne z flagą HttpOnly | Każda sesja startuje z `cookie_httponly => true`, więc JavaScript nie odczyta identyfikatora sesji. | `AppController::startSession()` |
| **D3** ✅ Cookie sesyjne z flagą Secure | Flaga `Secure` jest ustawiana, gdy żądanie przychodzi przez HTTPS albo `APP_URL` zaczyna się od `https://`, np. za proxy. Na lokalnym `http://localhost` jej nie ma, bo przeglądarka nie wysłałaby wtedy cookie. | `AppController::startSession()`, `AppController::isHttps()`; `AppControllerTest::testRequestOverHttpsKeepsCookiesOffPlainHttp`, `AppControllerTest::testHttpsAddressBehindAProxyKeepsCookiesOffPlainHttp` |
| **E3** ✅ Cookie z ustawionym SameSite | `SameSite=Lax`. Przy `Strict` przeglądarka nie wysłałaby cookie po powrocie z Discorda lub Twitcha i logowanie by się nie udało. Żądania POST z innych stron i tak zatrzymuje token CSRF i sprawdzanie `Origin`. | `AppController::startSession()` |
| **A4** ✅ Limit prób logowania | Po 5 nieudanych próbach dla pary login + IP albo 10 z jednego IP w ciągu minuty serwer odmawia logowania do końca tej minuty. Liczniki są w tabeli `rate_limits`, więc nowa sesja ich nie zeruje. Dodatkowo Nginx odpowiada `429` na zbyt wiele POST-ów na `/admin/login`. | `AdminController::login()`, `RateLimitRepository`, `docker/nginx/nginx.conf`; `AdminAuthTest::testFailedLoginsFromOneIpCannotLockTheUsernameOutForOtherIps`, `AdminAuthTest::testOneIpSharesItsBucketAcrossUsernames` |
| **B4** ✅ Walidacja złożoności hasła | Hasło administratora musi mieć co najmniej 10 znaków i najwyżej 128 bajtów, a nazwa od 3 do 64 znaków z dozwolonego zestawu. `bin/create-admin.php` odrzuca słabsze dane przed zapisem. | `AdminAuth::validateNewCredentials()`, `bin/create-admin.php`; `AdminAuthTest::testNormalizeUsernameAndSessionFingerprint` |
| **C4** ➖ Przy rejestracji sprawdzam, czy konto już istnieje | Nie dotyczy: aplikacja nie ma rejestracji. Login administratora jest unikalny (`UNIQUE` w `admin_users`), a `bin/create-admin.php` dla istniejącego loginu zmienia hasło zamiast zakładać drugie konto. | `AdminUserRepository::upsert()` |
| **D4** ✅ Escaping w widokach (XSS) | Widoki wypisują dane przez `$e()`, czyli `htmlspecialchars()` z `ENT_QUOTES` i UTF-8. JS nie wstawia danych z serwera jako HTML, awatary z obcych domen lub ze znacznikami są odrzucane, a CSP blokuje skrypty inline i z innych domen. | `AppController::render()`, `public/views/`, `docker/nginx/nginx.conf`; `TwitchClientTest::testPictureFromAnotherHostOrWithMarkupIsDropped` |
| **E4** ✅ Bez stack trace dla użytkownika | Przy `display_errors = Off` błędy trafiają do logów kontenera, a użytkownik widzi stronę błędu `500` bez szczegółów. PHP nie ujawnia też swojej wersji (`expose_php = Off`). | `docker/php/app.ini`, `public/index.php` |
| **A5** ✅ Sensowne kody HTTP | `400` dla złego lub zużytego linku potwierdzającego, `403` przy braku tokenu CSRF, żądaniu z innej strony i wejściu do `/admin` bez uprawnień, `404` dla nieznanej trasy lub identyfikatora, `429` po przekroczeniu limitów żądań i `500` przy błędzie serwera. | `AppController`, `DefaultController`, `public/index.php`, `docker/nginx/nginx.conf`; E2E „unknown routes return styled 404…”, „POST without valid CSRF token is rejected with 403”, „Standalone /admin enforces 403 for regular users…” |
| **B5** ✅ Hasło nie trafia do widoków | Widok logowania dostaje tylko tytuł strony i ewentualny kod błędu. Po nieudanej próbie serwer przekierowuje z powrotem na formularz, więc hasło nie wraca w odpowiedzi. Sesja administratora nie trzyma ani hasła, ani hasha, tylko id, nazwę i skrót hasha, dzięki któremu zmiana hasła kończy otwarte sesje. | `AdminController::loginForm()`, `public/views/admin/login.html.php`, `AdminAuth::sessionFingerprint()` |
| **C5** ✅ Minimalny zestaw danych o użytkowniku | Logowanie pobiera tylko `id, username, password_hash`, a w kodzie nie ma `SELECT *`. Od Discorda aplikacja prosi tylko o zakresy `identify guilds`, a sesja panelu trzyma platformę, id, nazwę i adres awatara. | `AdminUserRepository::findByUsername()`, `AuthController::discord()`, `AppController::loggedInUser()` |
| **D5** ✅ Poprawne wylogowanie | Wylogowanie to POST z tokenem CSRF. Serwer czyści `$_SESSION`, wygasza cookie i wywołuje `session_destroy()`, więc ani przycisk Wstecz, ani ponowione żądanie nie przywracają dostępu. | `AppController::endSession()`, `AuthController::logout()`, `AdminController::logout()`; E2E „logout ends the session and protects /app again”, „Standalone /admin enforces 403…”, krok 5 |
| **E5** ✅ Logowanie nieudanych prób do audytu | Każda odrzucona próba logowania, czyli złe dane albo blokada po zbyt wielu próbach (A4), zapisuje w logu jedną linię z loginem i adresem IP, bez hasła. Login, którego nie może mieć żadne konto, nie jest cytowany, więc tekst wpisany w formularz nie podrobi wpisu w logu. Wpisy widać w `docker compose logs php`. | `AdminController::refusedLoginLogLine()`, `Log::audit()`; `AdminAuthTest::testRefusedLoginIsLoggedWithTheUsernameAndIp`, `AdminAuthTest::testInputThatCouldForgeALogEntryIsNotQuoted` |

Poza kartą projekt ma też:

- **Autoryzację po stronie serwera:** każdy formularz panelu na nowo sprawdza uprawnienia na Discordzie lub Twitchu, a trasy `/admin*` zwracają `403` zalogowanym użytkownikom panelu (`AbstractPanelController::requireForm()`, `ServerAccess`, `ServerAccessTest`).
- **Bezpieczny upload:** zrzut ekranu ze zgłoszenia przechodzi kontrolę rozmiaru, rozszerzenia, typu MIME (`finfo`) i wymiarów, jest ponownie kodowany bez EXIF i GPS, dostaje losową nazwę i trafia do `storage/uploads/`, poza `public/` (`ImageUpload`, `ImageUploadTest`).
- **Nagłówki HTTP:** `Content-Security-Policy`, `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy` i `Permissions-Policy` (`docker/nginx/nginx.conf`).
- **Limity żądań:** Nginx odpowiada `429` także przy zbyt wielu POST-ach na `/app/check-message` i `/app/bugs` oraz wejściach na `/status`, a test wiadomości ma dodatkowy licznik w bazie.
- **Sekrety:** hasła, tokeny i klucze są tylko w `.env`, poza gitem i obrazami Dockera, a tokeny konta bota Twitcha są w bazie zaszyfrowane kluczem z `APP_KEY` (`src/Secrets.php`, `SecretsTest`).
- **Retencję danych:** czyste wiadomości nigdy nie trafiają na dysk ani do logów. Usługa `cron` po 30 dniach usuwa treść i dane autora ze zdarzeń (zostają anonimowe statystyki) oraz serwery nieaktywne od ponad 30 dni, a po 90 dniach zgłoszenia błędów razem ze zrzutami ekranu.

Po zmianie `nginx.conf` albo `app.ini` przebuduj kontenery: `docker compose up --build -d`.

## Dostępność (WCAG)

Raport z narzędzia **Lighthouse 13.5.0** (Chrome DevTools, kategoria Accessibility, tryb Desktop) z **10 grudnia 2026 r.** Strony sprawdzono w obu motywach na stosie testowym E2E (`docker-compose.test.yaml`), więc raporty zawierają wyłącznie dane syntetyczne. Pełne raporty HTML, do otwarcia w przeglądarce, są w [`readme/wcag/10-12-2026/`](readme/wcag/10-12-2026/).

![Wynik 100 w kategorii Accessibility dla strony Limity](readme/wcag/10-12-2026/lighthouse_accessibility_audit_limits.png)

| Widok | Adres | Ciemny motyw | Jasny motyw |
|---|---|---|---|
| Strona główna | `/` | 100 | 100 |
| Serwery | `/app/servers` | 96 → 100 | 100 |
| Przegląd | `/app` | 100 | 100 |
| Kanały | `/app/channels` | 100 | 100 |
| Limity | `/app/limits` | 96 → 100 | 100 |
| Logi | `/app/logs` | 100 | 100 |
| Konsola administratora | `/admin` | 100 | 100 |

Wynik 100 oznacza, że przechodzą wszystkie automatyczne testy Lighthouse, m.in. etykiety formularzy, teksty alternatywne obrazów, nazwy przycisków i linków, atrybut `lang` oraz kontrast. Lighthouse sprawdza tylko widoczny stan strony, więc dla stanów, których raport nie złapał, kontrast zmierzono też w przeglądarce.

Naprawione problemy (wszystkie dotyczyły kontrastu, który WCAG 1.4.3 wymaga na poziomie co najmniej 4,5:1):

- **Limity (96):** opcje, które w danej chwili nic nie zmieniają, np. akcja przy regule „Bez nadzoru”, były przyciemnione przez `opacity: 0.45` i miały kontrast od 2,2 do 3,9:1. Teraz zamiast przezroczystości mają przerywaną ramkę, wyciszone etykiety i szare zaznaczenie, a kontrast wynosi co najmniej 4,5:1.
- **Serwery (96):** przed wyborem serwera linki w panelu bocznym są zablokowane i miały kolor `--color-disabled` (2,9:1). Teraz mają `--color-muted` (6,0:1). Końcowy raport tej strony powstał już po wyborze serwera, więc tę poprawkę potwierdza pomiar w przeglądarce.
- **Jasny motyw:** zielony i czerwony były zbyt jasne. Pigułki stanu miały kontrast 4,0:1, napis „Moderowany” 3,9:1, a komunikat błędu i czerwone przyciski 4,3:1. Problem wykrył pomiar w przeglądarce jeszcze przed audytem jasnego motywu. Kolory zmieniono na `#0A7A54` i `#CC2240`.
- **Konsola `/admin` (ciemny motyw):** biały tekst na fioletowym tle przycisku logowania i liczników zakładek miał kontrast 2,5:1. Teraz jest ciemny.
- **Strona główna:** nazwy niedostępnych modeli zmieniono z `--color-disabled` na `--color-muted`. Ozdobne numery kroków dostały `aria-hidden="true"`, bo kolejność podaje już lista `<ol>`.

Raporty HTML zawierają przeglądarkę raportów Lighthouse, © Google LLC / The Lighthouse Authors, na licencji [Apache-2.0](https://www.apache.org/licenses/LICENSE-2.0).

## Narzędzia CLI (`bin/`)

### Diagnostyka konfiguracji i usług
```shell
# pełne sprawdzenie: .env, Postgres, migracje, SMTP / Mailpit, modele, Discord API i stan botów
docker compose exec -T php php bin/doctor.php
# tylko statyczna walidacja .env (bez sieci i bazy)
docker compose exec -T php php bin/doctor.php --offline
```

### Migracje, eksport bazy (`database/dump.sql`) i konto admina
```shell
# wgranie brakujących migracji SQL
docker compose exec -T php php bin/migrate.php

# utworzenie lub zmiana hasła konta administratora (/admin/login) — hasło ze STDIN; w terminalu ukryte i wpisywane dwa razy
docker compose exec php php bin/create-admin.php admin

# odtworzenie pełnego schematu i bezpiecznych danych demonstracyjnych na pustej bazie
docker compose exec -T db psql -U app -d app -v ON_ERROR_STOP=1 < database/dump.sql

# odświeżenie dump.sql po nowej migracji: eksport z tymczasowej bazy zbudowanej z obecnego dump.sql,
# nigdy z lokalnej bazy app, w której są prawdziwe serwery i zdarzenia
docker compose exec -T db createdb -U app chatwarden_dump
docker compose exec -T db psql -U app -d chatwarden_dump -q -v ON_ERROR_STOP=1 < database/dump.sql
docker compose exec -T -e DB_NAME=chatwarden_dump php php bin/migrate.php
docker compose exec -T db pg_dump -U app -d chatwarden_dump --clean --if-exists --no-owner --no-privileges \
  --exclude-table-data=public.admin_users --exclude-table-data=public.bot_accounts > database/dump.sql
docker compose exec -T db dropdb -U app chatwarden_dump
```
Nowe migracje dodaje się jako kolejne pliki `database/migrations/0019_nazwa.sql` bez `BEGIN`/`COMMIT` — każda wykonuje się raz w osobnej transakcji. Plik `database/dump.sql` zawiera kompletny schemat (typy ENUM, wyzwalacze `set_updated_at()`, widoki `bug_report_overview` i `wrong_decision_events`, zapis `schema_migrations`) oraz wyłącznie syntetyczne dane demo bez haseł i tokenów OAuth (konto administratora zakłada się lokalnie poleceniem `bin/create-admin.php`).

### Sprawdzenie jednej wiadomości i pomiar modeli
```shell
# szybki test jednej wiadomości na domyślnym modelu
docker compose exec -T php php bin/check-message.php pl "treść wiadomości"

# pomiar trafności i kalibracja progów na tests/models/<lang>.php
docker compose exec -T php php bin/measure.php basal-mini pl
docker compose exec -T php php bin/measure.php basal-mini pl --racism="Czy ta wiadomość ..."
```

### Eksport błędnych decyzji do strojenia modelu
```shell
# zdarzenia oznaczone w panelu jako "Błędna decyzja" jako wpisy dla tests/models/<lang>.php
docker compose exec -T php php bin/export-feedback.php pl --model=basal-mini
# lub w formacie JSON Lines
docker compose exec -T php php bin/export-feedback.php en --format=jsonl
```

### Testy jednostkowe, E2E i CI
```shell
# testy jednostkowe (bez bazy i sieci)
docker compose exec -T php php bin/test.php
# wybrane testy po fragmencie nazwy
docker compose exec -T php php bin/test.php Moderator

# przeglądarkowe testy E2E i kontrola 320 px na osobnym stosie Docker (nie rusza .env ani pg-data)
npm --prefix tests/e2e ci --no-audit --no-fund
docker compose -p chatwarden-test -f docker-compose.test.yaml up -d --build --wait
node tests/e2e/run.mjs
docker compose -p chatwarden-test -f docker-compose.test.yaml down -v
```
Testy jednostkowe w `tests/*Test.php` działają bez zewnętrznych zależności, bazy i sieci. Testy przeglądarkowe w `tests/e2e/run.mjs` uruchamiają headless Chrome/Edge (`playwright-core`) przeciwko izolowanemu stosowi `docker-compose.test.yaml` z lekkim serwerem atrapowym `tests/e2e/fake-server.mjs` (Discord i Twitch OAuth/API, `basal-serve` oraz SMTP, z obsługą symulacji awarii i wygasłych tokenów). GitHub Actions (`.github/workflows/ci.yml`) przy każdym pushu i PR uruchamia lint PHP, `php bin/test.php` oraz pełną paczkę E2E (w tym weryfikację braku poziomego przewijania przy 320 px w EN i PL).

### Ręczne uruchomienie czyszczenia i wysyłki podsumowań (cron)
```shell
docker compose exec -T php php bin/cleanup.php --dry-run
docker compose exec -T php php bin/cleanup.php

# podgląd i wymuszenie wysyłki cotygodniowych raportów e-mail (przy SMTP_HOST=mailpit i --profile dev trafiają do Mailpit: http://localhost:8025)
docker compose exec -T php php bin/send-reports.php --dry-run
docker compose exec -T php php bin/send-reports.php --force
```
