#!/usr/bin/env bash
# Prepara la cartella da copiare sul server, a partire dal commit corrente.
#   bash deploy/pacchetto.sh <versione installata> <cartella di destinazione>
# Le impronte della versione installata permettono ad aggiorna.sh di accorgersi
# delle modifiche fatte a mano sul server prima di sovrascriverle.
set -Eeuo pipefail
PRIMA="${1:?commit o ramo della versione installata}"
OUT="$(realpath -m "${2:?cartella di destinazione}")"
cd "$(dirname "$0")/.."
[ ! -e "$OUT" ] || { echo "$OUT esiste gia'"; exit 1; }
mkdir -p "$OUT"
git archive HEAD app deploy | tar -x -C "$OUT"
T="$(mktemp -d)"
trap 'rm -rf -- "${T:?}"' EXIT
git archive "$PRIMA" app | tar -x -C "$T"
( cd "$T/app" && find . -type f -printf '%P\0' | sort -z | xargs -0 sha256sum ) > "$OUT/VERSIONE-PRIMA.sha256"
( cd "$OUT" && find app deploy -type f -print0 | sort -z | xargs -0 sha256sum ) > "$OUT/SHA256SUMS"
git rev-parse HEAD > "$OUT/COMMIT"
echo "pacchetto in $OUT ($(git rev-parse --short HEAD), da $(git rev-parse --short "$PRIMA"))"
