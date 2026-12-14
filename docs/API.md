# API da Finora

A API serve a app da Finora para telemóvel. Responde em JSON e faz duas coisas: mostra os dados de uma conta
e deixa registar, editar e apagar transações.

Não é uma API pública: não há chaves para outras aplicações, e o login volta sempre à app da Finora.

- **Endereço:** `https://finora.diogofreire.is-a.dev/site/api/v1/`
- **Código:** [`site/api/`](../site/api) e [`site/helpers/api_tokens.php`](../site/helpers/api_tokens.php)

## Índice

1. [Endereços](#endereços)
2. [Entrar numa conta](#entrar-numa-conta)
3. [Regras de todos os pedidos](#regras-de-todos-os-pedidos)
4. [Ler](#ler)
5. [Registar, editar e apagar transações](#registar-editar-e-apagar-transações)
6. [Erros](#erros)
7. [Segurança](#segurança)
8. [Testes](#testes)

## Endereços

| Método | Endereço | O que faz |
|---|---|---|
| `POST` | `token` | Troca o código do login por um token |
| `DELETE` | `token` | Sai: o token deixa de servir |
| `GET` | `me` | A conta: nome, moeda, língua e plano |
| `GET` | `overview` | O que o painel mostra |
| `GET` | `transactions` | As transações de um mês, com filtros |
| `POST` | `transactions` | Regista uma transação |
| `PUT` | `transactions/{id}` | Edita uma transação |
| `DELETE` | `transactions/{id}` | Apaga uma transação |
| `GET` | `cards` | Os cartões, com o limite e o que está usado |
| `GET` | `budgets` | Os orçamentos, com o que já foi gasto |
| `GET` | `reminders` | Os lembretes de pagamento |
| `GET` | `savings` | O total poupado, as metas e os últimos movimentos |
| `GET` | `categories` | As categorias que se podem usar |

O resto faz-se só no site: mudar a palavra-passe ou o email, apagar a conta, pagar o Finora Pro, usar o
Assistente e gerir cartões, orçamentos, lembretes e poupanças. Um token roubado não chega a nada disso.

## Entrar numa conta

A app nunca vê a palavra-passe. A pessoa entra no browser, como no site, e a app recebe um token. É o método
*authorization code* com PKCE, o recomendado para apps ([RFC 8252](https://www.rfc-editor.org/rfc/rfc8252) e
[RFC 7636](https://www.rfc-editor.org/rfc/rfc7636)).

```mermaid
sequenceDiagram
    participant A as App
    participant B as Browser
    participant S as Finora
    A->>A: inventa o verifier e o state
    A->>B: abre app_authorize.php com o challenge
    B->>S: a pessoa entra e carrega em "Autorizar"
    S->>B: dev.is-a.diogofreire.finora:/auth?code=…&state=…
    B->>A: volta à app
    A->>S: POST token (code + verifier)
    S->>A: token
```

**1. Abrir a página de autorização** no browser do telemóvel (nunca numa WebView, onde a app podia ler a
palavra-passe):

```
https://finora.diogofreire.is-a.dev/site/pages/app_authorize.php?challenge=…&state=…&device=…
```

| Parâmetro | O que é |
|---|---|
| `challenge` | `base64url(sha256(verifier))`, 43 caracteres. O `verifier` é um segredo aleatório de 43 a 128 caracteres (`A-Z a-z 0-9 . _ ~ -`), novo em cada login |
| `state` | Valor aleatório de 16 a 128 caracteres (`A-Z a-z 0-9 _ -`). Volta igual, e a app tem de confirmar que é o mesmo |
| `device` | Nome do telemóvel, até 60 caracteres. É o que a pessoa vê em *Definições › Dispositivos ligados* |

**2. Receber o código.** O browser abre `dev.is-a.diogofreire.finora:/auth?code=…&state=…`. Este destino é fixo
no servidor. O código serve uma vez e dura 2 minutos.

**3. Trocar o código pelo token:**

```http
POST /site/api/v1/token
Content-Type: application/json

{"code": "…", "code_verifier": "…"}
```

<!-- exemplo: POST token -->
```json
{
  "token": "fnr_…",
  "token_type": "Bearer",
  "expires_at": "2027-03-14T13:37:00Z"
}
```

A pessoa recebe um email a avisar que um telemóvel foi ligado à conta.

**Guardar o token:** no cofre do sistema (Keystore no Android, Keychain no iOS), nunca em preferências
simples nem em registos.

**O token deixa de servir** quando acontece uma destas coisas, e a API passa a responder 401:

- 30 dias sem uso, ou 90 dias desde o login;
- a pessoa sai na app (`DELETE token`) ou desliga o telemóvel nas Definições;
- a palavra-passe muda;
- a conta liga mais de 10 telemóveis: sai o que está parado há mais tempo.

A conta de demonstração não pode autorizar telemóveis, porque é partilhada por todos os visitantes.

## Regras de todos os pedidos

- **Token:** sempre no cabeçalho `Authorization: Bearer fnr_…`. No endereço não é aceite, porque ficava nos
  registos do servidor.
- **Corpo:** um objeto JSON até 16 KB, com `Content-Type: application/json`.
- **Dinheiro:** em cêntimos inteiros, na moeda da conta (`currency` em `GET me`). `1250` são 12,50 €. Com casas
  decimais, 0,10 + 0,20 não dava 0,30.
- **Datas:** `AAAA-MM-DD`, e meses `AAAA-MM`, na hora de Lisboa. A única exceção é o `expires_at` do token, em UTC.
- **Textos:** vêm como a pessoa os escreveu e podem ter `<` ou `&`. Mostram-se como texto, nunca como HTML.
- **Campos novos:** a v1 pode ganhar campos. A app deve ignorar os que não conhece.
- **Limite:** 120 pedidos por minuto, por token. Acima disso responde 429, com `Retry-After` em segundos.

```bash
curl -H "Authorization: Bearer $TOKEN" https://finora.diogofreire.is-a.dev/site/api/v1/me
```

## Ler

Os valores são calculados pelo mesmo código que o site usa
([`site/helpers/account_data.php`](../site/helpers/account_data.php)), por isso a app e o site mostram sempre o mesmo.

### `GET me`

<!-- exemplo: GET me -->
```json
{
  "name": "Marta",
  "email": "marta@example.com",
  "currency": "EUR",
  "language": "pt-PT",
  "pro": false,
  "device": "Pixel 9"
}
```

### `GET overview`

O que o painel mostra, num só pedido: serve para abrir a app depressa.

<!-- exemplo: GET overview -->
```json
{
  "today": "2026-12-02",
  "month": {
    "month": "2026-12",
    "previous_month": "2026-11",
    "days": 31,
    "spent_cents": 69895,
    "previous_to_date_cents": 76907,
    "daily_cents": [65194, 69895],
    "previous_daily_cents": [67581, 76907]
  },
  "categories": [
    {"category": "Casa", "spent_cents": 65000, "count": 1}
  ],
  "recent_transactions": [
    {
      "id": 512,
      "amount_cents": 271,
      "description": "Pastelaria Versailles",
      "category": "Alimentação",
      "date": "2026-12-02",
      "card": {"id": 8, "name": "Conta ordenado"}
    }
  ],
  "main_budget": {
    "id": 3,
    "name": "Compras",
    "period": "monthly",
    "category": "Compras",
    "card": {"id": 8, "name": "Conta ordenado"},
    "amount_cents": 16000,
    "spent_cents": 13221,
    "left_cents": 2779,
    "percent": 82.6,
    "days_left": 30,
    "active": true,
    "state": "warn"
  },
  "active_budgets": 4,
  "due_reminders": [
    {
      "id": 21,
      "name": "Netflix",
      "amount_cents": 1399,
      "category": "Entretenimento",
      "card": {"id": 8, "name": "Conta ordenado"},
      "due_date": "2026-12-03",
      "days_until": 1,
      "recurrence": "monthly",
      "status": "upcoming"
    }
  ],
  "due_reminders_total": 3
}
```

| Campo | O que é |
|---|---|
| `month.daily_cents` | Gasto **acumulado**, um valor por dia, do dia 1 até hoje |
| `month.previous_daily_cents` | O mesmo para o mês anterior, completo (aqui está cortado) |
| `month.previous_to_date_cents` | Quanto já se tinha gasto no mesmo dia do mês anterior |
| `recent_transactions` | As últimas 6 |
| `main_budget` | O primeiro orçamento ativo, ou `null` |
| `due_reminders` | Em atraso ou a vencer nos próximos 7 dias, até 5. `due_reminders_total` conta todos |

### `GET transactions`

| Parâmetro | Por omissão | O que faz |
|---|---|---|
| `month` | o mês atual | `AAAA-MM` |
| `category` | todas | Nome exato da categoria |
| `card_id` | todos | Só as de um cartão |
| `q` | | Procura na descrição, até 80 caracteres |
| `limit` | 50 | Transações por página, no máximo 100 |
| `cursor` | | O `next_cursor` da resposta anterior |

<!-- exemplo: GET transactions -->
```json
{
  "month": "2026-12",
  "count": 27,
  "total_cents": 150663,
  "transactions": [
    {
      "id": 512,
      "amount_cents": 271,
      "description": "Pastelaria Versailles",
      "category": "Alimentação",
      "date": "2026-12-14",
      "card": {"id": 8, "name": "Conta ordenado"}
    }
  ],
  "next_cursor": "2026-12-14.512"
}
```

- `count` e `total_cents` são do mês inteiro com os filtros aplicados, e não só desta página.
- `category` e `card` podem ser `null`.
- Para ter a página seguinte, repete-se o pedido com os mesmos parâmetros e `cursor` igual ao `next_cursor`. Na
  última página o `next_cursor` é `null`. Com um cursor, uma compra registada a meio não repete nem salta linhas,
  como acontecia com números de página.

### `GET cards`

<!-- exemplo: GET cards -->
```json
{
  "cards": [
    {
      "id": 8,
      "name": "Santander Gold",
      "active": true,
      "color": "red",
      "bank": {"key": "santander", "name": "Santander", "color": "#EC0000"},
      "limit_cents": 100000,
      "used_cents": 11903,
      "available_cents": 88097,
      "spent_cents": 306330,
      "transactions": 62
    }
  ]
}
```

- `limit_cents` e `available_cents` são `null` num cartão sem limite (por exemplo, de débito).
- `available_cents` é negativo se o cartão passou o limite.
- `used_cents` é o que está por pagar no cartão; `spent_cents` é tudo o que já passou por ele.
- `bank` é `null` se a pessoa não escolheu um banco, e `bank.color` é `null` se o banco não tiver cor definida.

### `GET budgets`

Os ativos primeiro.

<!-- exemplo: GET budgets -->
```json
{
  "budgets": [
    {
      "id": 3,
      "name": "Compras",
      "period": "monthly",
      "category": "Compras",
      "card": {"id": 8, "name": "Conta ordenado"},
      "amount_cents": 16000,
      "spent_cents": 13221,
      "left_cents": 2779,
      "percent": 82.6,
      "days_left": 18,
      "active": true,
      "state": "warn"
    }
  ]
}
```

- `period`: `weekly`, `monthly` ou `yearly`.
- `state`: `ok`, `warn` (80% ou mais, ou a gastar mais depressa do que o período avança), `over` (passou) ou
  `paused`.
- `category` e `card` são `null` quando o orçamento conta tudo.

### `GET reminders`

Os que estão por pagar primeiro.

<!-- exemplo: GET reminders -->
```json
{
  "due_this_month_cents": 37698,
  "paid_this_month_cents": 74789,
  "reminders": [
    {
      "id": 21,
      "name": "Netflix",
      "amount_cents": 1399,
      "category": "Entretenimento",
      "card": {"id": 8, "name": "Conta ordenado"},
      "due_date": "2026-12-15",
      "days_until": 1,
      "recurrence": "monthly",
      "status": "upcoming"
    }
  ]
}
```

- `recurrence`: `once`, `weekly`, `monthly` ou `yearly`.
- `status`: `overdue` (em atraso), `upcoming` (até 7 dias), `future`, `paid` ou `inactive`.
- `due_this_month_cents` vai de hoje ao fim do mês. Os que estão em atraso não entram.

### `GET savings`

<!-- exemplo: GET savings -->
```json
{
  "total_cents": 438823,
  "without_goal_cents": 60823,
  "goals": [
    {
      "id": 5,
      "name": "Viagem ao Japão",
      "target_cents": 320000,
      "saved_cents": 154000,
      "target_date": "2027-10-14",
      "expected_cents": 183382
    }
  ],
  "recent_moves": [
    {
      "id": 90,
      "amount_cents": 16000,
      "note": "Sobrou do ordenado",
      "date": "2026-12-03",
      "goal": {"id": 5, "name": "Viagem ao Japão"}
    }
  ]
}
```

- `expected_cents`: quanto a meta já devia ter hoje para chegar a tempo.
- `recent_moves`: os últimos 30. Um valor negativo é dinheiro retirado. `note` e `goal` podem ser `null`.

### `GET categories`

<!-- exemplo: GET categories -->
```json
{
  "categories": [
    {"category": "Alimentação", "label": "Food"}
  ]
}
```

`category` é o nome que se envia e recebe nos outros pedidos. `label` é o que se mostra, na língua da conta
(aqui, inglês).

## Registar, editar e apagar transações

As regras são as do site ([`site/helpers/transactions.php`](../site/helpers/transactions.php)): o saldo do cartão é
acertado na mesma operação e o limite é respeitado.

### `POST transactions`

```http
POST /site/api/v1/transactions
Authorization: Bearer fnr_…
Content-Type: application/json
Idempotency-Key: …
```

<!-- pedido: POST transactions -->
```json
{
  "amount_cents": 1250,
  "description": "Almoço",
  "category": "Alimentação",
  "date": "2026-12-14",
  "card_id": 8
}
```

| Campo | Regras |
|---|---|
| `amount_cents` | Inteiro, maior que zero |
| `description` | 3 a 255 caracteres |
| `category` | Uma das de `GET categories`, ou `null` |
| `date` | `AAAA-MM-DD`, até hoje |
| `card_id` | Um cartão da conta, ou `null` |

Os cinco campos vão sempre, mesmo os que são `null`. Um campo a mais é recusado.

Resposta, com o código 201:

<!-- exemplo: POST transactions -->
```json
{
  "transaction": {
    "id": 513,
    "amount_cents": 1250,
    "description": "Almoço",
    "category": "Alimentação",
    "date": "2026-12-14",
    "card": {"id": 8, "name": "Santander Gold"}
  }
}
```

#### Compras repetidas: `Idempotency-Key`

No telemóvel é normal a ligação cair depois de o servidor gravar e antes de a resposta chegar. A app não sabe
se gravou. Se enviasse outra vez sem mais nada, a compra ficava registada duas vezes.

Por isso cada compra nova leva uma chave inventada pela app: 16 a 64 caracteres (`A-Z a-z 0-9 _ -`), por exemplo
um UUID. A app guarda-a com a compra por enviar e usa **sempre a mesma** quando repete o pedido.

| Situação | Resposta |
|---|---|
| Primeira vez | 201 e a transação |
| A mesma chave outra vez | 200 e a transação que já existe |
| A mesma chave, mas a compra foi apagada entretanto | 410 `already_deleted`: a app tira-a da fila |
| A mesma chave com outros dados | 422 `idempotency_key_reused`: é um erro da app |
| O pedido foi recusado (por exemplo, acima do limite) | A chave não fica gasta |

O servidor reconhece uma repetição durante 30 dias. A app pode repetir sem receio depois de uma falha de rede,
um 429 ou um 500.

### `PUT transactions/{id}`

Os mesmos cinco campos e as mesmas regras. Substitui tudo: um campo em falta é recusado, para não se confundir
com "apagar este valor". Responde 200 e a transação.

<!-- exemplo: PUT transactions/{id} -->
```json
{
  "transaction": {
    "id": 513,
    "amount_cents": 1400,
    "description": "Almoço",
    "category": "Alimentação",
    "date": "2026-12-14",
    "card": {"id": 8, "name": "Santander Gold"}
  }
}
```

### `DELETE transactions/{id}`

Responde 204, sem corpo, e o valor é descontado do cartão. Se a transação já não existir responde 404: ao repetir
um pedido, a app pode tratá-lo como "já está apagada".

## Erros

Um erro tem sempre esta forma. O `code` é para a app decidir o que fazer. A `message` vem na língua da conta e
pode ser mostrada à pessoa.

<!-- exemplo: erro 422 -->
```json
{
  "error": {
    "code": "invalid_fields",
    "message": "O valor deve ser maior que zero.",
    "fields": {"amount_cents": "O valor deve ser maior que zero."}
  }
}
```

`fields` só vem com `invalid_fields` e diz o que está errado em cada campo.

| HTTP | `code` | Quando | O que a app faz |
|---|---|---|---|
| 400 | `invalid_request` | JSON, parâmetro ou campo que não é válido | Corrigir a app |
| 400 | `invalid_grant` | O código do login já foi usado, expirou ou não corresponde | Começar o login outra vez |
| 400 | `idempotency_key_required` | Falta a chave, ou não tem a forma certa | Corrigir a app |
| 401 | `unauthorized` | O token não serve | Apagar o token e pedir login |
| 404 | `not_found` | Não existe, ou é de outra conta | Atualizar a lista |
| 405 | `method_not_allowed` | O método não se usa nesse endereço | Corrigir a app |
| 410 | `already_deleted` | A compra foi registada e depois apagada | Tirá-la da fila |
| 413 | `too_large` | O corpo passa os 16 KB | Corrigir a app |
| 415 | `unsupported_media_type` | O corpo não é JSON | Corrigir a app |
| 422 | `invalid_fields` | Um campo está mal preenchido | Mostrar o erro no campo |
| 422 | `over_limit` | A compra passa o limite do cartão | Mostrar a mensagem |
| 422 | `idempotency_key_reused` | A chave já foi usada com outros dados | Corrigir a app |
| 429 | `too_many_requests` | Pedidos a mais | Esperar o `Retry-After` e repetir |
| 500 | `server_error` | Erro do servidor | Repetir mais tarde, com a mesma chave |

## Segurança

| Risco | Defesa |
|---|---|
| A app fica com a palavra-passe | Login no browser: a app só recebe um código |
| Outra app apanha o código | PKCE: sem o `verifier`, o código não serve. Serve uma vez e dura 2 minutos |
| O código é copiado e usado outra vez | O token que saiu dele é cancelado |
| O código é enviado para outro sítio | O destino é fixo no servidor, nunca vem do pedido |
| Alguém lê a base de dados ou um backup | Tokens, códigos e chaves guardados só como SHA-256 |
| Um telemóvel é roubado | Desliga-se nas Definições. Mudar a palavra-passe desliga todos |
| Um token roubado | Não muda a palavra-passe nem o email e não apaga a conta |
| Ver ou mudar dados de outra conta | A conta vem do token, nunca do pedido. O que é de outra conta responde 404, como se não existisse |
| Outro site usa a API através do browser | Sem cookies e sem cabeçalhos CORS |
| Adivinhar códigos | 20 trocas falhadas por IP em 10 minutos |

**Porque o token não é um JWT:** um JWT vale até expirar. Para o cancelar na hora, o servidor tinha de guardar uma
lista de cancelados, e aí perdia-se a vantagem. Um valor aleatório procurado na base de dados é mais simples e
cancela-se logo.

## Testes

Correm em cada pull request. Precisam da base de dados e do site a correr, criam contas `@finora.test` e
apagam-nas no fim. **Não os corras em produção.**

| Teste | O que verifica |
|---|---|
| `tests/api_test.php` | Login, PKCE, tokens, prazos e limites |
| `tests/api_read_test.php` | Os valores, iguais aos do site e só da própria conta |
| `tests/api_write_test.php` | Registar, editar e apagar, também com pedidos ao mesmo tempo |
| `tests/api_docs_test.php` | Este documento: endereços, exemplos e códigos de erro iguais aos da API |
| `tests/retention_test.php` | Os prazos de conservação da política de privacidade |

```bash
PHP_CLI_SERVER_WORKERS=6 php -S 127.0.0.1:8000 -t .
```

```bash
php tests/api_docs_test.php http://127.0.0.1:8000/site
```
