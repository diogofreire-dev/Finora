# Lembretes e notificações

A Finora avisa de duas formas: **emails de lembrete**, enviados por um cron, e **notificações na app**
(o sino no cabeçalho), geradas quando a pessoa abre a Finora.

## Lembretes de pagamento (email)

Cada lembrete (`payment_reminders`, página `site/pages/reminders.php`) tem:

- `notify_days_before`: quantos dias antes avisar (0, 1, 3 ou 7);
- `notify_method`: `email`, `site` ou `both`.

O `cron/send_reminders.php` corre todos os dias às 08:00 (ver `/etc/cron.d/finora` em
[DEPLOY_AZURE.md](DEPLOY_AZURE.md)). Escolhe os lembretes ativos que vencem dentro do prazo e que ainda
não foram avisados hoje (`last_notification_sent`) e:

- com `email` ou `both`, envia o email pela Brevo (ver [EMAIL_SYSTEM.md](EMAIL_SYSTEM.md));
- com `site` ou `both`, cria uma notificação do tipo `payment_reminder`.

O script só corre pela linha de comandos, nunca por um pedido web. Registo: `/var/log/finora/cron.log`
no servidor. Para testar no computador:

```bash
php cron/send_reminders.php
```

## Notificações na app (o sino)

Ficam em `notifications` e são geradas por `site/helpers/notifications.php`, **sem cron**: na primeira
página que cada pessoa abre em cada dia, `notif_generate()` verifica a conta e cria os avisos.

| Tipo | Quando |
|---|---|
| `payment_due` / `payment_overdue` | Pagamento a vencer ou em atraso |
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
