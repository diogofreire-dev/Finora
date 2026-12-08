#!/usr/bin/env bash
# cron/heartbeat.sh — corre um trabalho agendado e diz ao healthchecks.io como correu.
#
# Porquê: se um trabalho noturno falhar (backup, envio para a Azure, lembretes), o erro fica só no
# cron.log e ninguém o vê. O healthchecks.io espera um sinal a cada execução; se o sinal não chegar à
# hora esperada, ou chegar com erro, manda um email ao Diogo. Como quem dá o alarme é um serviço de
# fora, o aviso chega mesmo que o servidor esteja desligado.
#
# Uso (no cron, como root):  bash cron/heartbeat.sh <nome> <comando> [argumentos…]
#   ex.: bash cron/heartbeat.sh offsite bash /var/www/finora/database/backup_offsite.sh
#
# - Envia <url>/start antes de começar (o healthchecks.io mede a duração e apanha trabalhos encravados)
#   e <url>/<código de saída> no fim (0 = correu bem; outro número = falhou).
# - Não envia a saída do trabalho: pode ter nomes de utilizadores (ex.: os lembretes).
# - Os endereços ficam em /root/.finora-heartbeats (600, root), uma linha por trabalho: nome=https://hc-ping.com/…
#   Quem tiver um endereço pode mandar sinais falsos de "correu bem", por isso não aparecem nos argumentos
#   dos processos (vão para o curl pela entrada padrão) nem nos registos.
# - Se não houver endereço para o trabalho, ou o healthchecks.io não responder, o trabalho corre na mesma.
set -u

name="${1:?nome do trabalho}"; shift
[[ $# -gt 0 ]] || { echo "heartbeat: falta o comando"; exit 2; }
CONF="${FINORA_HEARTBEATS:-/root/.finora-heartbeats}"

url=""
if [[ -r "$CONF" ]]; then
  url="$(awk -F= -v n="$name" '$1 == n { sub(/^[^=]*=/, ""); print; exit }' "$CONF" | tr -d '\r\n ')"
  [[ "$url" =~ ^https://hc-ping\.com/[A-Za-z0-9_-]+(/[A-Za-z0-9_-]+)?$ ]] || url=""
fi

signal() {   # signal <start|código>
  [[ -n "$url" ]] || return 0
  printf 'url = "%s/%s"\n' "$url" "$1" | curl -fsS --config - -o /dev/null -m 10 --retry 3 2>/dev/null || true
}

signal start
"$@"
code=$?
signal "$code"
exit "$code"
