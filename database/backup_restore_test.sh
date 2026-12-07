#!/usr/bin/env bash
# database/backup_restore_test.sh — prova que os backups da Finora se conseguem restaurar.
#
# Um backup que nunca foi restaurado não é um backup. Este script, no servidor e como root:
#   1. verifica que todos os ficheiros .sql.gz da pasta de backups estão inteiros (gzip -t);
#   2. restaura o backup mais recente para uma base de dados temporária;
#   3. compara as tabelas e o número de linhas com a base de dados verdadeira;
#   4. apaga a base de dados temporária (mesmo que algo falhe a meio).
# Os dados nunca saem do servidor e nada é escrito na base de dados verdadeira.
#
# Uso:  sudo bash database/backup_restore_test.sh [pasta] [base de dados]
#       (por omissão /var/backups/finora e pap). Sai com código 1 se o restauro falhar.
set -euo pipefail

DIR="${1:-/var/backups/finora}"
DB="${2:-pap}"
TMP="${DB}_restauro_teste"

[[ $EUID -eq 0 ]] || { echo "Corre como root (sudo): os backups só são legíveis pelo root."; exit 1; }
[[ "$TMP" =~ ^[A-Za-z0-9_]+$ ]] || { echo "Nome de base de dados inválido."; exit 1; }

# 1. Ficheiros inteiros
total=0; bad=0
for f in "$DIR"/*.sql.gz; do
  [[ -e "$f" ]] || break
  total=$((total + 1))
  gzip -t "$f" 2>/dev/null || { echo "✗ ficheiro estragado: $(basename "$f")"; bad=$((bad + 1)); }
done
(( total > 0 )) || { echo "✗ nenhum backup em $DIR"; exit 1; }
echo "$( (( bad == 0 )) && echo ✓ || echo ✗) $total backups, $bad estragados"

# 2. Restaurar o mais recente (diário ou de antes de um deploy)
latest="$(ls -t "$DIR"/*.sql.gz | head -1)"
echo "· a restaurar $(basename "$latest") ($(du -h "$latest" | cut -f1)) para $TMP"
trap 'mysql -e "DROP DATABASE IF EXISTS \`$TMP\`"' EXIT
mysql -e "DROP DATABASE IF EXISTS \`$TMP\`; CREATE DATABASE \`$TMP\` CHARACTER SET utf8mb4"
# O dump não traz CREATE DATABASE/USE, por isso entra na base temporária e não toca na verdadeira
# (sem grep -q: com pipefail, o grep a sair cedo fazia o gzip falhar e o aviso nunca aparecia)
if gzip -dc "$latest" | grep -iE '^(CREATE DATABASE|USE )' >/dev/null; then
  echo "✗ o backup tem CREATE DATABASE/USE: restaurá-lo podia escrever na base verdadeira. Parei."; exit 1
fi
gzip -dc "$latest" | mysql "$TMP"
echo "✓ restauro sem erros"

# 3. Comparar tabelas e linhas
count() {   # count <base> → "tabela linhas" por linha, ordenado
  mysql -N -e "SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA='$1' AND TABLE_TYPE='BASE TABLE' ORDER BY 1" |
    while read -r t; do echo "$t $(mysql -N -e "SELECT COUNT(*) FROM \`$1\`.\`$t\`")"; done
}
live="$(count "$DB")"; rest="$(count "$TMP")"
missing="$(comm -23 <(cut -d' ' -f1 <<<"$live") <(cut -d' ' -f1 <<<"$rest"))"
if [[ -n "$missing" ]]; then echo "✗ tabelas que não vieram no backup: $(tr '\n' ' ' <<<"$missing")"; exit 1; fi
echo "✓ $(wc -l <<<"$rest" | tr -d ' ') tabelas, todas presentes"
# Linhas: o backup é de horas atrás, por isso pequenas diferenças são normais (contas novas, notificações…)
printf '  %-28s %10s %10s\n' tabela backup agora
join <(sort <<<"$rest") <(sort <<<"$live") | while read -r t b a; do
  case "$t" in users|transactions|cards|budgets|payment_reminders|savings|future_goals|subscriptions)
    printf '  %-28s %10s %10s\n' "$t" "$b" "$a";;
  esac
done
if (( bad > 0 )); then echo "✗ restauro ok, mas há $bad backups estragados (ver acima)"; exit 1; fi
echo "✓ teste de restauro concluído (a base $TMP é apagada agora)"
