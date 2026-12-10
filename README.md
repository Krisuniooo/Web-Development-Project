# ChatWarden

Bot moderujący czat na **Discordzie** i **Twitchu** oraz dwujęzyczny (PL/EN) panel WWW do jego konfiguracji. Bot czyta wiadomości na wybranych kanałach, pyta lokalnie uruchomiony model AI (`Basal-2.0-mini` lub `Basal-omni-pico` w GGUF), czy łamią zasady kanału, i automatycznie je **oznacza**, **usuwa** lub **czasowo wycisza** autora (z opcjonalną eskalacją za powtarzające się naruszenia — bez automatycznych stałych banów).

Aplikacja jest napisana w **PHP 8.3** bez frameworka, z własnym routingiem i MVC, korzysta z **PostgreSQL 18** i uruchamia się w **Docker Compose**.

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

Bot dalej wysyła 2 zapytania naraz: `--mode gguf` liczy jedno zapytanie naraz, więc więcej równoległych zapytań nie przyspiesza GPU (RTX 3060: mini około 1000 wiadomości/min), a tylko wydłuża czas jednej wiadomości.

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

## Discord

Logowanie do panelu i bot wymagają aplikacji w [Discord Developer Portal](https://discord.com/developers/applications). W `.env` uzupełnij:

- `DISCORD_CLIENT_ID` i `DISCORD_CLIENT_SECRET` — z zakładki OAuth2; dodaj adres powrotu `APP_URL/auth/discord/callback`.
- `DISCORD_BOT_TOKEN` — z zakładki Bot (`Reset Token`); na tej samej stronie włącz **Message Content Intent**.

Link zaproszenia w panelu prosi o uprawnienia `View Channel`, `Manage Messages` i `Moderate Members` (bez stałego bana). Jeśli bot straci któreś z nich na podłączonym kanale, zakładki **Przegląd** i **Kanały** wyświetlają ostrzeżenie z dokładną nazwą brakującego uprawnienia. Po zmianie `.env` uruchom ponownie: `docker compose up -d`.

## Twitch

Logowanie przez Twitcha wymaga aplikacji w [Twitch Developer Console](https://dev.twitch.tv/console/apps). W `.env` uzupełnij `TWITCH_CLIENT_ID` i `TWITCH_CLIENT_SECRET`, a w konsoli dodaj adres powrotu `APP_URL/auth/twitch/callback`.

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
| `discord-bot` | bot Discorda (`docker compose logs -f discord-bot`) | heartbeat w `service_status` |
| `twitch-bot` | bot Twitcha (`docker compose logs -f twitch-bot`) | heartbeat w `service_status` |
| `cron` | codzienne czyszczenie o 03:15 UTC (`bin/cleanup.php`) i poniedziałkowe podsumowania e-mail o 08:00 UTC (`bin/send-reports.php`) | `docker compose logs cron` |
| `basal-mini` | model PL + EN (`Basal-2.0-mini` GGUF), sieć wewnętrzna | `/health` (`healthcheck`) |
| `basal-pico` | szybszy model EN (`Basal-omni-pico` GGUF), sieć wewnętrzna | `/health` (`healthcheck`) |
| `migrate` | jednorazowo przy starcie: autoloader + migracje SQL | — |
| `db` | PostgreSQL 18, schemat w `database/migrations/` | `127.0.0.1:5433` (`pg_isready`) |
| `pgadmin-wdpai` | pgAdmin (`--profile dev`, tylko localhost) | http://localhost:5050 |
| `mailpit` | lokalna skrzynka testowa SMTP (`--profile dev`, włączana ręcznie przez `SMTP_HOST=mailpit`, port `1025`, tylko localhost) | http://localhost:8025 |

## Bezpieczeństwo i prywatność

- **Nagłówki HTTP (`docker/nginx/nginx.conf`):** ścisłe `Content-Security-Policy` (skrypty/style/ikony Font Awesome wyłącznie z `'self'`, obrazki tylko z `'self'`, Discorda i `static-cdn.jtvnw.net`, `form-action 'self'`), `X-Frame-Options: DENY`, `X-Content-Type-Options: nosniff`, `Referrer-Policy` i `Permissions-Policy`.
- **Sesje i formularze:** panel nie ma własnych kont ani haseł, bo logowanie idzie przez Discorda lub Twitcha; hasła (Argon2id) ma wyłącznie osobna konsola `/admin`. Sesja `HttpOnly`, `SameSite=Lax` i `Secure` na HTTPS (`APP_URL=https://...`), walidacja pochodzenia (`Sec-Fetch-Site` / `Origin`) oraz token CSRF per sesja (`hash_equals()`).
- **Limity żądań:** Nginx odpowiada `429` przy zbyt wielu POST-ach na `/admin/login`, `/app/check-message` i `/app/bugs` oraz wejściach na `/status`. Logowanie do `/admin` i sprawdzanie wiadomości mają dodatkowo licznik w bazie (`rate_limits`), którego nie obejdzie nowa sesja.
- **Uprawnienia:** przed każdą zmianą ustawień panel świeżo weryfikuje uprawnienia na Discordzie lub Twitchu (`ServerAccess`).
- **Retencja i logi:** czyste wiadomości nigdy nie trafiają na dysk ani do logów systemowych. Usługa `cron` usuwa po 30 dniach treść i dane autora ze zdarzeń (zostawiając anonimowe statystyki), serwery nieaktywne od ponad 30 dni (wraz ze zrzutami ekranu z ich zgłoszeń) oraz zgłoszenia błędów i ich zrzuty ekranu starsze niż 90 dni.

Po zmianie `nginx.conf` albo `app.ini` przebuduj kontenery: `docker compose up --build -d`.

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
