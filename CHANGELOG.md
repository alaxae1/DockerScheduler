# Changelog

Wszystkie istotne zmiany w projekcie są opisane w tym pliku.
Format oparty na [Keep a Changelog](https://keepachangelog.com/pl/1.1.0/), wersjonowanie zgodne z [Semantic Versioning](https://semver.org/lang/pl/).

## [Unreleased]

### Dodano
- Wtyczka `DockerScheduler.plg` w repozytorium wraz ze źródłami w `src/`.
- W pliku `.plg` adres `pluginURL` (raw.githubusercontent.com tego repozytorium) i link do zgłoszeń (`support`), dzięki czemu Unraid może sprawdzać aktualizacje w **Plugins**.
- Skrypt `build.sh` budujący `.plg` ze źródeł w sposób deterministyczny oraz tryb `--check`.
- GitHub Actions: walidacja XML, składni PHP/bash i zgodności `.plg` z `src/`.

## [0.2.2]

### Naprawiono
- **Harmonogramy w ogóle się nie wykonywały.** `/usr/local/sbin/update_cron` w Unraid zaczyna się od `#/bin/bash` (bez `!`), a wtyczka uruchamiała polecenia bez powłoki, więc wywołanie po cichu się nie udawało i wpis `ds-tick` nigdy nie trafiał do crontaba. Teraz `update_cron` jest uruchamiany jawnie przez `/bin/bash`.
- Diagnostyka pokazywała „aktywny”, bo sprawdzała tylko plik `.cron` na pendrive. Teraz sprawdza, czy wpis jest w systemowym crontabie, pokazuje czas ostatniego ticka i wyświetla czerwony baner, gdy harmonogramy nie mogą się wykonać (lub żółty, gdy zegar przestał tykać).
- Komunikaty z pustą nazwą akcji („Symulacja: wykonano by „”) — zmienna PHP przed polskim cudzysłowem była błędnie interpretowana.

[Unreleased]: https://github.com/alaxae1/DockerScheduler/compare/v0.2.2...HEAD
[0.2.2]: https://github.com/alaxae1/DockerScheduler/releases/tag/v0.2.2
