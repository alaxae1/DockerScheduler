#!/usr/bin/env bash
# Buduje DockerScheduler.plg ze źródeł w src/ (paczka tar.gz osadzona w .plg jako base64).
#
# Użycie:
#   ./build.sh           przebudowuje paczkę w DockerScheduler.plg i synchronizuje wersję z src/include/Version.php
#   ./build.sh --check   tylko sprawdza, czy .plg odpowiada src/ (kod wyjścia 1, gdy nie) — używane w CI
#
# Budowanie jest deterministyczne (stała data, właściciel 0:0, sortowanie nazw, gzip -n),
# więc te same źródła dają bajt w bajt ten sam plik .plg.
set -euo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
PLG="$ROOT/DockerScheduler.plg"
SRC="$ROOT/src"
MTIME='2026-01-01 00:00:00 UTC'

mode="build"
case "${1:-}" in
  "") ;;
  --check) mode="check" ;;
  -h|--help) sed -n '2,9p' "$0"; exit 0 ;;
  *) echo "Nieznana opcja: $1" >&2; exit 2 ;;
esac

for tool in tar gzip base64 python3; do
  command -v "$tool" >/dev/null || { echo "Brak narzędzia: $tool" >&2; exit 2; }
done
[ -f "$PLG" ] || { echo "Brak pliku $PLG" >&2; exit 2; }
[ -d "$SRC" ] || { echo "Brak katalogu $SRC" >&2; exit 2; }

version="$(sed -n "s/.*const PLUGIN = '\([^']*\)'.*/\1/p" "$SRC/include/Version.php")"
[[ "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]] || { echo "Nie odczytano wersji z src/include/Version.php" >&2; exit 2; }

# Uprawnienia jak w instalacji: pliki 0644, katalogi 0755, skrypty bin/ i event/ 0755.
payload="$(
  tar -C "$SRC" --sort=name --format=gnu --owner=0 --group=0 --numeric-owner \
      --mtime="$MTIME" --mode='u+rwX,go+rX,go-w' -cf - . | gzip -n -6 | base64 -w0
)"

PAYLOAD="$payload" VERSION="$version" MODE="$mode" python3 -I - "$PLG" <<'PY'
import os, re, sys
path = sys.argv[1]
payload, version, mode = os.environ["PAYLOAD"], os.environ["VERSION"], os.environ["MODE"]
text = open(path, encoding="utf-8").read()

block = re.compile(r'(<FILE Name="/tmp/&name;-&version;\.b64">\s*<INLINE>\n)(.*?)(\n</INLINE>)', re.S)
ver = re.compile(r'(<!ENTITY version\s+")([^"]*)(">)')
m_block, m_ver = block.search(text), ver.search(text)
if not m_block or not m_ver:
    sys.exit("Nie znaleziono bloku paczki lub encji wersji w .plg")

if mode == "check":
    errors = []
    if m_block.group(2).strip() != payload:
        errors.append("paczka w .plg nie odpowiada src/ — uruchom ./build.sh")
    if m_ver.group(2) != version:
        errors.append(f"wersja w .plg ({m_ver.group(2)}) różni się od Version.php ({version})")
    if errors:
        sys.exit("BŁĄD: " + "; ".join(errors))
    print(f"OK: DockerScheduler.plg {version} jest zgodny z src/")
    sys.exit(0)

text = block.sub(lambda m: m.group(1) + payload + m.group(3), text, count=1)
text = ver.sub(lambda m: m.group(1) + version + m.group(3), text, count=1)
open(path, "w", encoding="utf-8", newline="\n").write(text)
print(f"Zbudowano DockerScheduler.plg {version}")
PY
