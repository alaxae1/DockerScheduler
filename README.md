# Docker Scheduler dla Unraid

Wtyczka Unraid do planowania uruchamiania, zatrzymywania i restartowania kontenerów Docker oraz stosów Docker Compose według harmonogramu. Interfejs znajdziesz w **Utilities → Docker Scheduler**.

- **Wersja:** 0.4.0
- **Wymagania:** Unraid 6.12.0 lub nowszy
- **Plik wtyczki:** [`DockerScheduler.plg`](DockerScheduler.plg)

## Funkcje

- Akcje jednorazowe w zadanym czasie: **start**, **stop**, **restart**.
- **Okna czasowe**: „działa w godzinach” (start → stop) i „wyłączony w godzinach” (stop → start), także przez północ (przesunięcie dnia końca).
- Wybór dni tygodnia i zakresu dat; poprawna obsługa zmiany czasu (DST).
- Cele: pojedynczy kontener, **stos Docker Compose** (wykrywany z `docker compose ls`, etykiet i katalogów Compose Managera) lub **grupa** kontenerów z opóźnieniem między nimi.
- **Zależności**: włączenie jednego kontenera włącza najpierw te, których potrzebuje (opcjonalnie zatrzymuje je razem z nim). Działa dla akcji wykonywanych przez wtyczkę, nie dla startu z zakładki Docker w Unraid.
- **Kontenery chronione**, których harmonogramy nie ruszą.
- **Tryb symulacji** (dry run), podgląd i symulacja pojedynczego harmonogramu, kalendarz najbliższych zdarzeń.
- **Historia** wykonanych akcji, powiadomienia Unraid o sukcesie i błędach.
- Opcjonalne uzgodnienie stanu okien po starcie Dockera (np. po restarcie serwera w środku okna).
- **Eksport i import** konfiguracji.
- Diagnostyka: sprawdza, czy wpis crona jest w systemowym crontabie i kiedy był ostatni tick. Gdy cron nie jest zarejestrowany, panel rejestruje go sam (a przycisk „Zarejestruj zegar teraz” pokazuje powód, jeśli się nie uda).
- Interfejs w stylu Dark Frosted Glass: motywy **Toń** (domyślny), Grafit, Szron, Obsydian i Zmierzch, 6 kolorów akcentu, gęstość komfortowa lub kompaktowa. Każda akcja ma stały kolor: zielony uruchamia, czerwony zatrzymuje, niebieski restartuje, morski oznacza okno pracy, bursztynowy okno wyłączenia, a fioletowy symulację.

Wtyczka nie działa w tle jako usługa (ręczna akcja z panelu uruchamia tylko krótkotrwały proces `ds-job`). Jeden wpis crona co minutę uruchamia `ds-tick`, który wykonuje zdarzenia przypadające od poprzedniego ticka. Wpis istnieje tylko wtedy, gdy wtyczka jest włączona i ma aktywne harmonogramy.

## Instalacja

> [!IMPORTANT]
> Instalacja z adresu URL działa tylko wtedy, gdy repozytorium jest **publiczne**. Unraid pobiera plik z `raw.githubusercontent.com` bez logowania, więc dla repozytorium prywatnego dostanie błąd 404. W takim przypadku użyj [instalacji z pliku](#instalacja-z-pliku-repozytorium-prywatne-lub-brak-internetu).

### Z adresu URL (zalecane)

1. W Unraid otwórz **Plugins → Install Plugin**.
2. Wklej adres:
   ```
   https://raw.githubusercontent.com/alaxae1/DockerScheduler/main/DockerScheduler.plg
   ```
3. Kliknij **Install** i poczekaj na komunikat „Docker Scheduler 0.4.0 zainstalowany”.
4. Otwórz **Utilities → Docker Scheduler**.

### Z pliku (repozytorium prywatne lub brak internetu)

Plik `.plg` zawiera całą wtyczkę (paczka jest osadzona w środku), więc instalacja nie wymaga dostępu do internetu.

1. Pobierz `DockerScheduler.plg` z repozytorium.
2. Skopiuj go na pendrive Unraid do `/boot/config/plugins/` (np. przez udział SMB `flash`: `\\tower\flash\config\plugins\`).
3. Zainstaluj na jeden z dwóch sposobów:
   - **Plugins → Install Plugin**, wpisz ścieżkę `/boot/config/plugins/DockerScheduler.plg` i kliknij **Install**, albo
   - w terminalu Unraid: `plugin install /boot/config/plugins/DockerScheduler.plg`

## Aktualizacja

- **Instalacja z URL:** **Plugins → Check for Updates**, a potem **Update** przy Docker Scheduler. Unraid porównuje wersję z plikiem pod `pluginURL`.
- **Instalacja z pliku:** podmień `/boot/config/plugins/DockerScheduler.plg` na nowszy i zainstaluj ponownie jak wyżej.

Aktualizacja wymienia tylko pliki wtyczki w `/usr/local/emhttp/plugins/DockerScheduler`. Konfiguracja w `/boot/config/plugins/DockerScheduler/config.json` pozostaje nietknięta. Przed aktualizacją możesz zrobić kopię przez **Eksport** w interfejsie.

**Powrót do poprzedniej wersji:** pobierz `DockerScheduler.plg` z wybranego tagu lub commita (np. `https://raw.githubusercontent.com/alaxae1/DockerScheduler/<tag>/DockerScheduler.plg`) i zainstaluj go z pliku. Unraid nie pozwala „zaktualizować” do niższej wersji przez **Check for Updates**, więc najpierw usuń wtyczkę (konfiguracja zostaje), a potem zainstaluj starszą.

## Odinstalowanie

**Plugins → Installed Plugins → Docker Scheduler → Remove**. Usuwane są pliki wtyczki i wpis crona. Konfiguracja (`/boot/config/plugins/DockerScheduler/config.json`) zostaje na pendrive, więc ponowna instalacja przywróci harmonogramy. Aby usunąć ją całkowicie, skasuj katalog `/boot/config/plugins/DockerScheduler` ręcznie.

## Pliki na serwerze

| Ścieżka | Zawartość |
| --- | --- |
| `/boot/config/plugins/DockerScheduler.plg` | plik wtyczki (Unraid instaluje go ponownie przy każdym starcie) |
| `/boot/config/plugins/DockerScheduler/config.json` | konfiguracja i harmonogramy (trwała, na pendrive) |
| `/boot/config/plugins/DockerScheduler/config.json.bak` | poprzednia wersja konfiguracji (wczytywana, gdy `config.json` jest uszkodzony) |
| `/boot/config/plugins/DockerScheduler/DockerScheduler.cron` | wpis crona (tylko przy aktywnych harmonogramach) |
| `/usr/local/emhttp/plugins/DockerScheduler/` | pliki wtyczki (w RAM, odtwarzane przy starcie) |
| `/tmp/DockerScheduler/` | stan ticków i blokady (w RAM) |

## Bezpieczeństwo

- Interfejs i API (`api.php`) są dostępne tylko po zalogowaniu do webGUI Unraid. Każde żądanie POST jest chronione tokenem CSRF Unraid.
- API przyjmuje wyłącznie znane akcje, a dane wejściowe (nazwy kontenerów i stosów, godziny, daty, identyfikatory) są walidowane.
- Polecenia `docker` są uruchamiane bez powłoki, z tablicą argumentów.

## Rozwój

```
.
├── DockerScheduler.plg   # plik wtyczki z osadzoną paczką (tar.gz, base64)
├── build.sh              # buduje .plg ze źródeł
└── src/                  # źródła wtyczki = zawartość /usr/local/emhttp/plugins/DockerScheduler
    ├── DockerScheduler.page
    ├── api.php
    ├── assets/           # interfejs (CSS/JS)
    ├── bin/              # ds-tick (cron), ds-boot (start/odtworzenie crona), ds-job (ręczne akcje w tle)
    ├── event/            # zdarzenia Unraid: disks_mounted, docker_started
    └── include/          # logika PHP (harmonogramy, Docker, Compose, konfiguracja, API)
```

Zmiany wprowadzaj w `src/`, a potem przebuduj plik wtyczki:

```bash
./build.sh          # osadza src/ w DockerScheduler.plg i ustawia wersję z src/include/Version.php
./build.sh --check  # sprawdza, czy .plg odpowiada src/ (to samo robi CI)
```

Budowanie jest deterministyczne, więc te same źródła dają identyczny plik `.plg`.

### Wydanie nowej wersji

1. Podnieś wersję w `src/include/Version.php` (Semantic Versioning).
2. Uzupełnij sekcję `<CHANGES>` w `DockerScheduler.plg` i plik `CHANGELOG.md`.
3. Uruchom `./build.sh` i zatwierdź zmiany.
4. Po scaleniu do `main` oznacz commit tagiem `vX.Y.Z`. Serwery z instalacją z URL zobaczą aktualizację w **Plugins → Check for Updates**.
