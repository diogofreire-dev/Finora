# Lembretes e notificações

A Finora avisa de duas formas: **emails de lembrete**, enviados por um cron, e **notificações na app**
(o sino no cabeçalho), geradas quando a pessoa abre a Finora.

## Lembretes de pagamento (email)

Cada lembrete (`payment_reminders`, página `site/pages/reminders.php`) tem:

- `notify_days_before`: quantos dias antes avisar (0, 1, 3 ou 7);
- `notify_method`: `email`, `site` ou `both`.

Quem avisa depende do método:

| Método | Email (cron) | Sino (`payment_due`) |
|---|---|---|
| Email (`email`) | sim | não |
| Notificação (`site`) | não | sim |
| Ambos (`both`) | sim | sim |

O `cron/send_reminders.php` corre todos os dias às 08:00 (ver `/etc/cron.d/finora` em
[DEPLOY_AZURE.md](DEPLOY_AZURE.md)) e **só envia emails**, pela Brevo (ver [EMAIL_SYSTEM.md](EMAIL_SYSTEM.md)).
Escolhe os lembretes ativos, por pagar, com o método `email` ou `both`, que vencem dentro do prazo e
que ainda não foram avisados hoje (`last_notification_sent`).

O aviso no sino é criado só pelo `helpers/notifications.php` (secção seguinte), uma vez por pagamento.
Até novembro de 2026 o cron também criava avisos do tipo `payment_reminder`, um por dia, e o mesmo
pagamento aparecia repetido no sino.

O script só corre pela linha de comandos, nunca por um pedido web. Registo: `/var/log/finora/cron.log`
no servidor, só com o número de cada lembrete, sem nomes nem emails.

No fim, o mesmo trabalho apaga os dados que já passaram do prazo da política de privacidade
(`site/helpers/retention.php`).

Para testar no computador (envia emails verdadeiros, se houver lembretes a avisar):

```bash
php cron/send_reminders.php
```

## Notificações na app (o sino)

Ficam em `notifications` e são geradas por `site/helpers/notifications.php`, **sem cron**: na primeira
página que cada pessoa abre em cada dia, `notif_generate()` verifica a conta e cria os avisos.

| Tipo | Quando |
|---|---|
| `payment_due` | Pagamento a vencer, nos lembretes com o método Notificação ou Ambos |
| `payment_overdue` | Pagamento em atraso (em todos os lembretes: não há email para isto) |
| `budget_warning` / `budget_exceeded` | Orçamento a 80 % ou ultrapassado |
| `card_over_limit` | Cartão acima do limite |
| `goal_behind` / `goal_done` | Meta atrasada ou cumprida |
| `savings_milestone` | Novo marco nas poupanças |
| `market_move` | Variação do dia de 5 % ou mais na bolsa (desligado por omissão) |
| `month_summary` | Resumo do mês anterior |

- Cada tipo liga-se ou desliga-se em **Definições › Notificações**.
- Cada aviso tem uma `dedupe_key` única por utilizador, por isso o mesmo aviso nunca entra duas vezes.
- O link de cada notificação é decidido pelo tipo, em `notif_link()`; nunca se guarda um URL vindo de fora.
- As notificações lidas com mais de 180 dias são apagadas.
