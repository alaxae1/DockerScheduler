# Changelog

Wszystkie istotne zmiany w projekcie są opisane w tym pliku.
Format oparty na [Keep a Changelog](https://keepachangelog.com/pl/1.1.0/), wersjonowanie zgodne z [Semantic Versioning](https://semver.org/lang/pl/).

## [0.4.0] — 2026-12-26

### Dodano i zmieniono
- **Zależności między kontenerami.** W „Grupy i ochrona” ustawisz, co ma się włączać razem z daną pozycją, np. detailing-garaz → searxng. Wymagane pozycje startują jako pierwsze, także z grupy i harmonogramu. Opcja „zatrzymuj razem” wyłącza je, gdy nikt inny ich nie używa. Pętle są odrzucane przy zapisie.
- **Nowe kolory „Toń”** (domyślne): pełne powierzchnie zamiast rozmyć i stały kolor każdego kontenera. Poprzedni wygląd wybierzesz w Ustawienia → Wygląd.
- **Mniej przewijania.** Pulpit to zwarta lista z jednym głównym przyciskiem na pozycję i grupami pod ręką. „Grupy i ochrona” mieszczą się w dwóch kolumnach, a ochronę przełącza się bez otwierania okna.
- **Edytor grupy** pokazuje kolejność i wybór kontenerów obok siebie. Kolejność zmienisz przeciąganiem, strzałkami lub klawiaturą.
- API: `save_dependency`, pole `dependencies` w konfiguracji, eksporcie i imporcie.

### Naprawiono
- Lista prześwitywała pod przyciskami w stopce okien.
- Przyciski akcji miały białe ikony zamiast koloru akcji.
- Przycisk „Zatrzymaj” był nieaktywny dla wstrzymanych kontenerów.

## [0.3.4] — 2026-12-26

### Naprawiono
- **Zatrzymywanie i uruchamianie dużych grup kończyło się błędem w panelu.** Cała akcja mieściła się w jednym żądaniu, a serwer WWW (nginx) domyślnie przerywa je po 60 s. Ręczne akcje działają teraz w tle (`bin/ds-job`), a panel odpytuje o wynik i na bieżąco odświeża stan. Zamknięcie karty nie przerywa akcji.
- Harmonogramy, które przypadły podczas długiej akcji (ponad 10 minut), przepadały. Teraz są nadrabiane zaraz po niej.
- Kontener wstrzymany (Pause) nie dawał się uruchomić ani zatrzymać.
- Stosy z Compose Managera z myślnikiem, spacją lub kropką w nazwie były rozpoznawane pod inną nazwą, więc widać było duplikat, a start mógł utworzyć drugą kopię stosu. Harmonogramy zapisane pod dawną nazwą nadal działają.
- Stosy z Compose Managera nie były widoczne, dopóki nie zmieniono jego ustawień (brak `PROJECTS_FOLDER` w pliku cfg). Wskazany plik `.env` (`envpath`) jest przekazywany przy tworzeniu stosu.
- Gdy Docker nie odpowiadał, panel co drugi odczyt pokazywał pustą listę bez błędu, a po akcji potrafił pokazać stan sprzed niej.
- Zapasowa rejestracja zegara wczytywała crontab nie z tego katalogu, z którego czyta go Unraid (`crontab -c /etc/cron.d`).
- Uszkodzony `config.json` (np. po zaniku prądu) oznaczał utratę harmonogramów i grup. Zapis jest wymuszany na pendrive, a poprzednia wersja zostaje w `config.json.bak` i jest wczytywana automatycznie.

## [0.3.3] — 2026-12-06

### Naprawiono
- Ręczne „Zatrzymaj”/„Restart” nie były wykonywane dla pozycji oznaczonych jako chronione (ochrona dotyczy tylko harmonogramu). Teraz wymagają potwierdzenia z informacją o ochronie.
- Brak stanu ładowania podczas długich akcji: spinner, etykiety „Zatrzymywanie…”, blokada podwójnego kliknięcia, odświeżanie w tle nie przerywa akcji.
- Komunikaty: nazwy pozycji w potwierdzeniu, dłuższe wyświetlanie błędów, weryfikacja stanu po akcji, komunikat przy HTTP 403.

### Testy
- Rozszerzono `tests/run.php` o regresje dla wszystkich akcji API oraz kontrolę spójności frontendu z API.

## [0.3.2] — 2026-12-06

### Naprawiono
- **Przyciski „Uruchom”, „Zatrzymaj”, „Restart”, „Uruchom grupę” i „Zatrzymaj grupę” nie działały.** Pole `action` z czasownikiem (start/stop/restart) nadpisywało nazwę wywołania API (`act`), więc serwer odpowiadał „Nieznana akcja”. Czasownik idzie teraz w polu `op`, a nazwa wywołania nie może zostać nadpisana.
- **Zegar (cron) nie rejestrował się w systemie.** Gdy plik `DockerScheduler.cron` już istniał, a rejestracja przy instalacji się nie udała, zapis harmonogramu nic nie robił. Teraz:
  - `Cron::sync` ponawia rejestrację, gdy wpisu nie ma w crontabie,
  - panel sam próbuje zarejestrować zegar przy odczycie stanu (najwyżej raz na minutę),
  - rejestracja jest ponawiana w tle 15 s po instalacji oraz po starcie serwera i Dockera,
  - plan B: gdy `update_cron` zawiedzie, wpis jest dopisywany bezpośrednio do crontaba roota.
- Zegar jest uznawany za aktywny również wtedy, gdy ostatni tick był w ciągu 2,5 minuty (koniec fałszywych alarmów).

### Dodano
- Przycisk **„Zarejestruj zegar teraz”** w czerwonym banerze oraz wyświetlanie powodu niepowodzenia rejestracji.
- Testy automatyczne (`tests/run.php`) uruchamiane w CI.

## [0.3.1] — 2026-12-06

### Dodano
- Przycisk „Uruchom grupę” uruchamia wszystkie pozycje natychmiast, pomijając skonfigurowane opóźnienie między kontenerami i stosami.

## [0.3.0] — 2026-12-01

### Zmieniono — nowy wygląd panelu „Grafit”
- Nowy domyślny motyw **Grafit**: neutralne grafitowe tło z niebieskim akcentem. Szron, Obsydian i Zmierzch nadal są dostępne w **Ustawienia → Wygląd**.
- Przy pierwszym otwarciu po aktualizacji panel jednorazowo przełącza się na Grafit z niebieskim akcentem. Gęstość i widok kart zostają bez zmian, a poprzedni motyw można przywrócić w Ustawieniach.
- **Kolory akcji** są wspólne dla wszystkich motywów: Uruchom jest zielone, Zatrzymaj czerwone, Restart niebieski, Okno pracy morskie, Okno wyłączenia bursztynowe, a Symulacja fioletowa. Przyciski mają podbarwione tło i obramowanie, a nie tylko kolorową ikonę.
- **Czytelność:** jaśniejsze opisy i nagłówki tabel (wyższy kontrast), większa czcionka bazowa (15 px), mocniejsze pigułki stanu z obramowaniem i wyraźny licznik w zakładkach. Aktywna zakładka ma podkreślenie w kolorze akcentu.

### Dodano
- **Kafelki na pulpicie:** Działa, Zatrzymane, Aktywne harmonogramy i Następne zdarzenie. Kafelki stanu działają jak filtry, a pozostałe prowadzą do Harmonogramów i Kalendarza.
- W nagłówku jest **stan zegara** („Zegar aktywny · 12 s temu”, „Zegar nie tyka”, „Wtyczka wyłączona”) oraz plakietki ze strefą czasową i wersją.
- **Harmonogramy:** ikona typu celu, kolorowa plakietka akcji, duża godzina następnego zdarzenia z odliczaniem („za 3 h 30 min”) i plakietka „Wstrzymany”. Przyciski akcji mają kolory: Symulacja fioletowy, Edytuj akcent, Usuń czerwony.
- **Karty kontenerów:** przyciski Uruchom, Zatrzymaj i Restart z podpisami i w kolorach akcji, a najbliższe zdarzenie w wyróżnionym polu.

### Naprawiono
- Na telefonie przycisk „Nowy harmonogram” wychodził poza ekran. Odśwież jest teraz samą ikoną.
- Pole wyszukiwania na pulpicie zajmowało cały wiersz i spychało przełącznik widoku do następnej linii.

### Dodano (repozytorium)
- Wtyczka `DockerScheduler.plg` w repozytorium wraz ze źródłami w `src/`.
- W pliku `.plg` adres `pluginURL` (raw.githubusercontent.com tego repozytorium) i link do zgłoszeń (`support`), dzięki czemu Unraid może sprawdzać aktualizacje w **Plugins**.
- Skrypt `build.sh` budujący `.plg` ze źródeł w sposób deterministyczny oraz tryb `--check`.
- GitHub Actions: walidacja XML, składni PHP/bash i zgodności `.plg` z `src/`.

## [0.2.2]

### Naprawiono
- **Harmonogramy w ogóle się nie wykonywały.** `/usr/local/sbin/update_cron` w Unraid zaczyna się od `#/bin/bash` (bez `!`), a wtyczka uruchamiała polecenia bez powłoki, więc wywołanie po cichu się nie udawało i wpis `ds-tick` nigdy nie trafiał do crontaba. Teraz `update_cron` jest uruchamiany jawnie przez `/bin/bash`.
- Diagnostyka pokazywała „aktywny”, bo sprawdzała tylko plik `.cron` na pendrive. Teraz sprawdza, czy wpis jest w systemowym crontabie, pokazuje czas ostatniego ticka i wyświetla czerwony baner, gdy harmonogramy nie mogą się wykonać (lub żółty, gdy zegar przestał tykać).
- Komunikaty z pustą nazwą akcji („Symulacja: wykonano by „”) — zmienna PHP przed polskim cudzysłowem była błędnie interpretowana.

[Unreleased]: https://github.com/alaxae1/DockerScheduler/compare/v0.3.1...HEAD
[0.3.1]: https://github.com/alaxae1/DockerScheduler/compare/v0.3.0...v0.3.1
[0.3.0]: https://github.com/alaxae1/DockerScheduler/compare/v0.2.2...v0.3.0
[0.2.2]: https://github.com/alaxae1/DockerScheduler/releases/tag/v0.2.2
