# CLAUDE.md

## Cel projektu
ChatWarden: bot moderujący czat na Discordzie i Twitchu oraz dwujęzyczny (PL/EN) panel WWW do jego ustawień, w PHP 8.3 bez frameworka, z własnym routingiem i MVC, bazą PostgreSQL i lokalnie uruchomionym modelem moderacji (Basal w GGUF). To prawdziwy produkt, a zarazem projekt na zajęcia.

## Struktura
- `public/index.php` — punkt wejścia aplikacji.
- `public/views/` — widoki HTML z fragmentami PHP; sekcja sama dołącza swoje pliki przez `$stylesheets[]` i `$scripts[]`. Wspólne fragmenty są w `components/`, konsola administratora w `admin/`, a HTML maili (tylko style inline) w `mail/`.
- `public/css/`, `public/js/` — style i skrypty pod tą samą ścieżką co widok, który je dołącza (np. `views/panel/logs.html.php` → `css/panel/logs.css`); wspólne style panelu w `css/panel.css`, globalne w `css/style.css`.
- `config/` — dane dla widoków i ustawienia; kod czyta je przez `App\Config::load('nazwa')`.
- `src/` — klasy wspólne w namespace `App`, m.in. `Routing.php` (dopasowanie tras i uruchamianie kontrolerów), `Database`, `Migrator`, `Secrets` (szyfrowanie tokenów kluczem `APP_KEY`), `HealthCache` (zapamiętany stan SMTP i modeli dla `/status` i panelu) oraz `SettingsCheck` (sprawdzanie `.env` dla `bin/doctor.php`).
- `src/controllers/` — kontrolery w namespace `App\Controller`, wszystkie na bazie `AppController` (renderowanie, sesja, CSRF, sprawdzanie Origin). Panel dzieli się na strony (`PanelController`), formularze kanałów (`ChannelController`), test wiadomości (`MessageCheckController`) i zgłoszenia błędów (`BugReportController`), ze wspólną bazą `AbstractPanelController`. Osobna konsola `/admin` z własnym logowaniem na hasło to `AdminController`.
- `src/discord/` — Discord: logowanie, REST, Gateway i uprawnienia, namespace `App\Discord`.
- `src/twitch/` — Twitch: logowanie, lista kanałów użytkownika i bot (EventSub, token konta bota), namespace `App\Twitch`; `config/platforms.php` mówi, czym platforma różni się w panelu (zaproszenie czy przycisk „Podłącz”, liczba czatów, wyjątki).
- `src/moderation/` — kolejka i pytania do modelu oraz `Moderator` (co robić z wiadomością łamiącą zasadę: oznaczyć, usunąć czy wyciszyć autora, z eskalacją za powtórki), wspólne dla platform, namespace `App\Moderation`; platforma podaje tylko, jak usunąć wiadomość i wyciszyć autora. `FeedbackExporter` eksportuje błędne decyzje do strojenia modeli.
- `src/mail/` — klient SMTP i cotygodniowy raport e-mail, namespace `App\Mail`.
- `src/repositories/` — zapytania SQL, namespace `App\Repository`; modele w `src/models/` (`App\Model`).
- `src/services/` — logika wydzielona z kontrolerów: dostęp do serwerów w panelu (`ServerAccess`), logowanie do `/admin` (`AdminAuth`), przyjmowanie zrzutów ekranu (`ImageUpload`), zapis adresu raportu tygodniowego z linkiem potwierdzającym (`ReportSettings`) i liczby moderacji wspólne dla przeglądu panelu i raportu e-mail (`ModerationStats`), namespace `App\Service`. Usługa testowana bez bazy dostaje repozytorium przez interfejs, np. `ReportSettingsStore`.
- `storage/uploads/` — prywatne zrzuty ekranu ze zgłoszeń błędów, poza `public/`, na wolumenie `uploads-data` i poza gitem.
- `database/` — migracje w `migrations/` oraz `dump.sql`: pełny schemat z syntetycznymi danymi demo.
- `bin/` — procesy CLI: boty Discorda i Twitcha, sprawdzanie wiadomości, pomiar modeli, eksport błędnych decyzji, migracje, diagnostyka (`doctor.php`), zakładanie konta administratora (`create-admin.php`), zadania cronu (`cleanup.php` codziennie, `send-reports.php` w poniedziałki) i uruchamianie testów.
- `tests/models/` — opisane wiadomości do pomiaru modeli przez `bin/measure.php`; zmiana pytań lub progów w `config/moderation.php` wymaga nowego pomiaru.
- `tests/` — testy jednostkowe bez zależności, namespace `Tests`; klasa `NazwaTest` rozszerza `TestCase`, a `bin/test.php` uruchamia jej metody `test…`.
- `tests/e2e/` — testy w przeglądarce (Node 22, `playwright-core`, lokalny Chrome lub Edge) na osobnym stosie `docker-compose.test.yaml`; `fake-server.mjs` udaje Discorda, Twitcha, model i SMTP, a `seed.php` przygotowuje dane.
- `docker/` i pliki Compose — `docker-compose.yaml` to główny stos (profil `dev` dodaje Mailpit i pgAdmin), `docker-compose.gpu.yaml` opcjonalnie uruchamia modele na karcie NVIDIA, a `docker-compose.test.yaml` służy testom E2E.
- `.github/workflows/ci.yml` — CI przy każdym pushu: składnia PHP, testy jednostkowe i E2E.

## Zasady pracy
- Zachowuj `declare(strict_types=1)` w plikach PHP.
- Nie dodawaj frameworków ani zależności bez zgody; jedyna obecna to `playwright-core` w `tests/e2e/`, tylko do testów.
- Kontroler przygotowuje dane, a widok odpowiada za prezentację.
- Dane wyświetlane w HTML zabezpieczaj w widokach przez `$e()` (`htmlspecialchars()`), a teksty interfejsu przez `$t()`.
- Nie powielaj danych między PHP a JS: źródłem jest `config/`, a JS dostaje je z widoku przez atrybuty `data-*`.
- Każdy formularz i żądanie POST w zalogowanej części wysyła token CSRF: pole `csrf` z `$csrfToken` w widoku albo nagłówek `X-CSRF-Token` w `fetch`; kontroler sprawdza go przez `hasValidCsrfToken()`.
- Wprowadzaj małe zmiany i nie modyfikuj plików niezwiązanych z zadaniem.

## Uruchamianie i weryfikacja
- Start: `docker compose up --build -d`; usługa `migrate` przygotowuje autoloader i schemat bazy. Mailpit i pgAdmin: `docker compose --profile dev up --build -d`.
- Konfiguracja i usługi: `docker compose exec -T php php bin/doctor.php` (`--offline` sprawdza tylko `.env`).
- Zmiana schematu: nowy plik `database/migrations/NNNN_opis.sql` bez `BEGIN`/`COMMIT` (każdy wykonuje się w osobnej transakcji), bez edycji wykonanych już migracji; potem odśwież `database/dump.sql`.
- Składnia: `docker compose exec -T php php -l ścieżka/do/pliku.php`
- Testy: `docker compose exec -T php php bin/test.php`
- Testy E2E (osobny stos, nie rusza `.env` ani `pg-data`):
  ```shell
  npm --prefix tests/e2e ci --no-audit --no-fund
  docker compose -p chatwarden-test -f docker-compose.test.yaml up -d --build --wait
  node tests/e2e/run.mjs
  docker compose -p chatwarden-test -f docker-compose.test.yaml down -v
  ```
- Nowy folder z namespace dopisz do `autoload.psr-4` w `composer.json` i uruchom `docker compose run --rm migrate composer dump-autoload` (kontenery `php`, botów i `cron` mają kod tylko do odczytu; zapisywać może tylko `migrate`).
- Po zmianie trasy sprawdź poprawny adres i odpowiedź 404.
- Przed zakończeniem pokaż `git diff` i podsumuj zmienione pliki.

## Bezpieczeństwo
- Nie odczytuj ani nie commituj sekretów z `.env`.
- `database/dump.sql` i dane testowe zawierają wyłącznie dane syntetyczne: bez prawdziwych serwerów, wiadomości, haseł i tokenów.
- Nie wykonuj destrukcyjnych poleceń bez potwierdzenia.
- Nie zmieniaj wygenerowanych plików w `vendor/`.
