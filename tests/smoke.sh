#!/usr/bin/env bash
# tests/smoke.sh — entra na Finora como um utilizador real e abre todas as páginas.
# Falha se alguma não responder 200 ou mostrar um erro/aviso de PHP.
#
# Uso:  tests/smoke.sh <url-da-pasta-site> <email> <palavra-passe>
#   ex: tests/smoke.sh http://localhost/Finora/site demo@finora.test 'Demo-…'
set -euo pipefail

BASE="${1:?url da pasta site}"; EMAIL="${2:?email}"; PASS="${3:?palavra-passe}"
JAR="$(mktemp)"; trap 'rm -f "$JAR"' EXIT
ERRORS='Fatal error|Parse error|Warning:|Notice:|Deprecated:|Uncaught|SQLSTATE'
# Código PHP ou chaves no HTML: acontece se um ficheiro de config/ perder o "<?php" e for mostrado como texto
LEAKS='<\?php|define\(|xkeysib-|gsk_[A-Za-z0-9]{20}|GOCSPX-'
fail=0

check() {   # check <caminho> [estado esperado]
  local path="$1" want="${2:-200}" body code
  body="$(curl -s -b "$JAR" -c "$JAR" -w '\n%{http_code}' "$BASE/$path")"
  code="${body##*$'\n'}"; body="${body%$'\n'*}"
  if [[ "$code" != "$want" ]]; then
    echo "✗ $path → HTTP $code (esperado $want)"; fail=1
  elif grep -qE "$ERRORS" <<<"$body"; then
    echo "✗ $path → erro de PHP:"; grep -oE "($ERRORS).{0,160}" <<<"$body" | head -2; fail=1
  elif grep -qE "$LEAKS" <<<"$body"; then
    echo "✗ $path → mostra código PHP ou uma chave (o valor não é impresso)"; fail=1
  else
    echo "✓ $path"
  fi
}

# Páginas públicas
for p in index.php privacidade.php termos.php auth/login.php auth/register.php auth/forgot_password.php; do check "$p"; done

# Os scripts de linha de comandos não podem correr a partir da internet (criam contas e gastam quota da IA)
for p in ../tests/browser.php ../cron/send_reminders.php ../database/seed_demo.php; do check "$p" 404; done
for f in "$(dirname "$0")"/*.php; do
  grep -q "PHP_SAPI !== 'cli'" "$f" || { echo "✗ $f → falta a guarda PHP_SAPI no início"; fail=1; }
done

# Content-Security-Policy com nonce (helpers/security_headers.php): o cabeçalho existe e o nonce
# do cabeçalho é o mesmo que está nos <script> da página
csp_page="$(curl -s -D - "$BASE/index.php")"
csp_nonce="$(grep -i '^content-security-policy:' <<<"$csp_page" | grep -oE "'nonce-[A-Za-z0-9+/=]+'" | head -1 | sed -E "s/'nonce-(.*)'/\1/" || true)"
if [[ -z "$csp_nonce" ]]; then
  echo "✗ index.php → sem Content-Security-Policy com nonce"; fail=1
elif ! grep -qF "nonce=\"$csp_nonce\"" <<<"$csp_page"; then
  echo "✗ index.php → os <script> não têm o nonce do cabeçalho"; fail=1
else
  echo "✓ Content-Security-Policy com nonce"
fi

# App instalável (PWA): o manifesto e o service worker existem e o service worker é JavaScript
man="$(curl -s -w '\n%{http_code}' "$BASE/manifest.webmanifest")"
sw_type="$(curl -s -o /dev/null -w '%{http_code} %{content_type}' "$BASE/sw.js")"
if [[ "${man##*$'\n'}" == 200 && "$man" == *'"start_url"'* && "$sw_type" == 200*javascript* ]]; then
  echo "✓ PWA: manifest.webmanifest e sw.js"
else
  echo "✗ PWA: manifesto (${man##*$'\n'}) ou service worker ($sw_type) em falta"; fail=1
fi

# Sem sessão, as páginas da app redirecionam para o login
check dashboard.php 302

# Login com o token CSRF do formulário, como faria o browser
token="$(curl -s -b "$JAR" -c "$JAR" "$BASE/auth/login.php" | grep -oE 'name="csrf_token" value="[a-f0-9]+"' | head -1 | sed -E 's/.*value="([a-f0-9]+)"/\1/')"
[[ -n "$token" ]] || { echo "✗ não encontrei o token CSRF no login"; exit 1; }
loc="$(curl -s -b "$JAR" -c "$JAR" -o /dev/null -w '%{redirect_url}' \
  --data-urlencode "csrf_token=$token" --data-urlencode "email=$EMAIL" --data-urlencode "password=$PASS" \
  "$BASE/auth/login.php")"
[[ "$loc" == *dashboard.php* ]] || { echo "✗ login falhou (redirecionou para: ${loc:-nada})"; exit 1; }
echo "✓ login"

# Páginas com sessão
for p in dashboard.php pages/transactions.php pages/create_transaction.php pages/cards.php pages/add_card.php \
         pages/budgets.php pages/add_budget.php pages/reminders.php pages/savings.php pages/futuro.php \
         pages/analytics.php pages/investments.php pages/bolsa.php pages/notifications.php pages/settings.php \
         pages/dados.php pages/ai.php pages/persona.php pages/scan_fatura.php pages/welcome.php pages/pro.php; do
  check "$p"
done

# Conta de demonstração (helpers/demo.php): tem de ser só de leitura
if [[ "$EMAIL" == "demo@finora.test" ]]; then
  t2="$(curl -s -b "$JAR" -c "$JAR" "$BASE/pages/settings.php" | grep -oE 'name="csrf_token" value="[a-f0-9]+"' | head -1 | sed -E 's/.*value="([a-f0-9]+)"/\1/' || true)"
  # Formulário normal: não grava e volta para trás (303)
  code="$(curl -s -b "$JAR" -c "$JAR" -o /dev/null -w '%{http_code}' --data-urlencode "csrf_token=$t2" \
    --data-urlencode "action=update_income" --data-urlencode "monthly_income=1" "$BASE/pages/settings.php")"
  [[ "$code" == 303 ]] && echo "✓ demo: formulário recusado (303)" || { echo "✗ demo: um POST de formulário devolveu $code (esperado 303)"; fail=1; }
  # fetch() à espera de JSON (ex.: assistente IA): 403 com a explicação
  body="$(curl -s -b "$JAR" -c "$JAR" -w '\n%{http_code}' -H "X-CSRF-Token: $t2" -H 'Accept: application/json' \
    --data-urlencode "message=olá" "$BASE/pages/fdata.php")"
  [[ "${body##*$'\n'}" == 403 && "$body" == *'"demo":true'* ]] && echo "✓ demo: pedido à IA recusado (403)" || { echo "✗ demo: o pedido à IA não foi recusado"; fail=1; }
  # A janela "Isto não foi registado" vem na página depois de um formulário recusado.
  # (A página vai primeiro para uma variável: com pipefail, "curl | grep -q" falha quando o grep fecha cedo.)
  page="$(curl -s -b "$JAR" -c "$JAR" "$BASE/pages/settings.php")"
  grep -q 'id="demoDialog"[^>]*data-open' <<<"$page" \
    && echo "✓ demo: janela \"não foi registado\" depois do formulário" || { echo "✗ demo: a janela \"não foi registado\" não apareceu"; fail=1; }
  # "Experimentar sem conta" entra direto no painel
  JAR2="$(mktemp)"
  loc="$(curl -s -b "$JAR2" -c "$JAR2" -o /dev/null -w '%{redirect_url}' "$BASE/auth/demo.php")"
  [[ "$loc" == *dashboard.php* ]] && echo "✓ demo: Experimentar sem conta" || { echo "✗ demo: auth/demo.php redirecionou para ${loc:-nada}"; fail=1; }
  # Notificações: "marcar todas como lidas" numa visita não muda nada para outra visita
  notif() {   # notif <jar> <ação> → número de notificações por ler, como o sino o vê
    local jar="$1" tok
    tok="$(curl -s -b "$jar" -c "$jar" "$BASE/pages/notifications.php" | grep -oE 'name="csrf_token" value="[a-f0-9]+"' | head -1 | sed -E 's/.*value="([a-f0-9]+)"/\1/' || true)"
    curl -s -b "$jar" -c "$jar" -H 'Accept: application/json' --data-urlencode "csrf_token=$tok" --data-urlencode "action=$2" \
      "$BASE/pages/notifications.php" | grep -oE '"unread":[0-9]+' | cut -d: -f2
  }
  before="$(notif "$JAR2" none)"; after_a="$(notif "$JAR2" read_all)"
  JAR3="$(mktemp)"; curl -s -b "$JAR3" -c "$JAR3" -o /dev/null "$BASE/auth/demo.php"; other="$(notif "$JAR3" none)"
  rm -f "$JAR2" "$JAR3"
  if [[ -z "$before" || "$before" == 0 ]]; then
    echo "✓ demo: notificações (sem nenhuma por ler para testar)"
  elif [[ "$after_a" == 0 && "$other" == "$before" ]]; then
    echo "✓ demo: notificações lidas só nesta visita ($before por ler na outra)"
  else
    echo "✗ demo: notificações partilhadas entre visitas (antes $before, depois ${after_a:-?}, outra visita ${other:-?})"; fail=1
  fi
fi

exit $fail
