#!/usr/bin/env bash
# database/backup_daily.sh — backup diário da base de dados (cron, como root, às 3h).
#
# Antes isto era uma linha no /etc/cron.d/finora. Passou para um script para:
#   - falhar a sério se o mysqldump falhar (pipefail): antes, um dump vazio podia ficar como se fosse bom;
#   - escrever primeiro num ficheiro temporário e só no fim lhe dar o nome final (um backup a meio
#     nunca parece completo);
#   - devolver um código de saída que o cron/heartbeat.sh possa avisar.
# Guarda 14 dias de cópias, incluindo as de antes de cada atualização (a política de privacidade promete isso).
set -euo pipefail
umask 077

DIR="${FINORA_BACKUP_DIR:-/var/backups/finora}"
DB="${FINORA_DB:-pap}"
out="$DIR/$DB-$(date +%F).sql.gz"
tmp="$out.tmp"
trap 'rm -f "$tmp"' EXIT

mysqldump --single-transaction "$DB" | gzip > "$tmp"
gzip -t "$tmp"
mv -f "$tmp" "$out"
find "$DIR" -name '*.sql.gz' -mtime +14 -delete
echo "[$(date '+%F %T')] backup: $(basename "$out") ($(du -h "$out" | cut -f1)), $(ls "$DIR"/*.sql.gz | wc -l | tr -d ' ') cópias guardadas"
