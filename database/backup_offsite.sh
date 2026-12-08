#!/usr/bin/env bash
# database/backup_offsite.sh — envia uma cópia CIFRADA do backup do dia para fora do servidor (Azure Blob Storage).
#
# Porquê: os backups diários ficam no disco da própria VM. Se a VM ou o disco se perderem, perdem-se
# também as cópias. Este script põe uma cópia noutra região da Azure.
#
# Segurança:
#   - cifra com age e a CHAVE PÚBLICA do Diogo (AGE_RECIPIENT). A chave privada nunca está no servidor:
#     quem entrar no servidor consegue enviar cópias novas, mas não consegue ler as que já foram enviadas;
#   - o token SAS só tem a permissão "Create" (não lê, não lista, não apaga) e só funciona a partir do IP
#     do servidor. Fica em /root/.finora-backup-sas (600, root) e nunca aparece nos registos;
#   - o token vai para o curl pela entrada padrão (--config -), não na linha de comandos, porque os
#     argumentos dos processos (ps, /proc/*/cmdline) são visíveis para os outros utilizadores, incluindo o www-data;
#   - a Azure apaga as cópias ao fim de 13 dias (regra de lifecycle), como promete a política de privacidade.
#
# Configuração (no servidor): /etc/finora-backup.conf, com
#   STORAGE_ACCOUNT=nome-da-conta     CONTAINER=backups     AGE_RECIPIENT=age1…
#
# Uso:  sudo bash database/backup_offsite.sh            (cron: todos os dias às 3h15, depois do backup das 3h)
#       sudo DRY_RUN=1 bash database/backup_offsite.sh  (cifra e mostra o que enviaria, sem enviar)
set -euo pipefail

CONF="${FINORA_BACKUP_CONF:-/etc/finora-backup.conf}"
SAS_FILE="${FINORA_BACKUP_SAS:-/root/.finora-backup-sas}"
DIR="${FINORA_BACKUP_DIR:-/var/backups/finora}"
log() { echo "[$(date '+%F %T')] offsite: $*"; }

command -v age >/dev/null || { log "✗ falta o age (apt install age)"; exit 1; }
[[ -r "$CONF" ]] || { log "✗ falta $CONF"; exit 1; }
# shellcheck disable=SC1090
source "$CONF"
: "${STORAGE_ACCOUNT:?}" "${CONTAINER:=backups}" "${AGE_RECIPIENT:?}"
[[ "$STORAGE_ACCOUNT" =~ ^[a-z0-9]{3,24}$ ]] || { log "✗ STORAGE_ACCOUNT inválido"; exit 1; }
[[ "$CONTAINER" =~ ^[a-z0-9-]{3,63}$ ]] || { log "✗ CONTAINER inválido"; exit 1; }
[[ "$AGE_RECIPIENT" =~ ^age1[a-z0-9]{50,70}$ ]] || { log "✗ AGE_RECIPIENT não parece uma chave pública age"; exit 1; }

# O backup diário mais recente (o das 3h)
src="$(ls -t "$DIR"/pap-*.sql.gz 2>/dev/null | head -1 || true)"
[[ -n "$src" ]] || { log "✗ nenhum backup diário em $DIR"; exit 1; }
gzip -t "$src" || { log "✗ $(basename "$src") está estragado: não envio"; exit 1; }

tmp="$(mktemp /tmp/finora-offsite.XXXXXX)"
trap 'rm -f "$tmp"' EXIT
age -r "$AGE_RECIPIENT" -o "$tmp" "$src"
blob="$(basename "$src" .sql.gz)-$(date +%H%M%S).sql.gz.age"   # nome novo a cada envio: o token não pode reescrever
size="$(stat -c %s "$tmp" 2>/dev/null || stat -f %z "$tmp")"

if [[ -n "${DRY_RUN:-}" ]]; then
  log "(simulação) cifrado $(basename "$src") → $blob ($size bytes); enviaria para https://$STORAGE_ACCOUNT.blob.core.windows.net/$CONTAINER/"
  exit 0
fi

[[ -r "$SAS_FILE" && -s "$SAS_FILE" ]] || { log "✗ falta o token em $SAS_FILE"; exit 1; }
sas="$(tr -d '\r\n' < "$SAS_FILE")"; sas="${sas#\?}"
code="$(printf 'url = "https://%s.blob.core.windows.net/%s/%s?%s"\n' "$STORAGE_ACCOUNT" "$CONTAINER" "$blob" "$sas" |
  curl -sS --config - -o /dev/null -w '%{http_code}' --max-time 300 --retry 3 --retry-all-errors \
       -X PUT -H 'x-ms-blob-type: BlockBlob' -H 'x-ms-version: 2023-11-03' --data-binary @"$tmp" || true)"
unset sas
if [[ "$code" == 201 ]]; then
  log "✓ enviado $blob ($size bytes, cifrado)"
else
  log "✗ a Azure respondeu HTTP ${code:-sem resposta} ao enviar $blob (token caducado? IP? permissões?)"; exit 1
fi
