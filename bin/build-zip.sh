#!/usr/bin/env bash
# Crée calendrier-maison.zip, prêt à téléverser dans Extensions › Ajouter.
set -euo pipefail
cd "$(dirname "$0")/.."
OUT="${1:-$(pwd)/calendrier-maison.zip}"
TMP="$(mktemp -d)"
mkdir -p "$TMP/calendrier-maison"
cp -r calendrier-maison.php uninstall.php readme.txt README.md includes assets "$TMP/calendrier-maison/"
(cd "$TMP" && zip -qr "$OUT" calendrier-maison)
rm -rf "$TMP"
echo "$OUT"
