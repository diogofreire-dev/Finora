# Finora

[![CI](https://github.com/diogofreire-dev/Finora/actions/workflows/ci.yml/badge.svg)](https://github.com/diogofreire-dev/Finora/actions/workflows/ci.yml)

Aplicação web de finanças pessoais, feita em PHP e MySQL: cartões, gastos, orçamentos, lembretes de pagamento, poupanças e metas num só sítio.

**Online em <https://finora.diogofreire.is-a.dev>** (servidor próprio no Azure; ver [docs/DEPLOY_AZURE.md](docs/DEPLOY_AZURE.md)).

Começou como Prova de Aptidão Profissional de Diogo Freire e Jandro Antunes. Depois da PAP, continua a ser desenvolvida como projeto de portefólio e de aprendizagem, com especial atenção à segurança.

**[Experimentar sem conta](https://finora.diogofreire.is-a.dev/site/auth/demo.php)**: abre uma conta de exemplo com meses de dados, sem registo. É só de leitura (o servidor recusa qualquer alteração) e é reposta todas as noites.

![Página inicial da Finora, com o cartão 3D](docs/img/landing.webp)

| | |
|---|---|
| ![Painel: gasto do mês comparado com o mês anterior, categorias e próximos pagamentos](docs/img/painel.webp) | ![Cartões em tema escuro, com a carteira 3D](docs/img/cartoes-escuro.webp) |
| **Painel**: o mês num só ecrã | **Cartões** (tema escuro): carteira 3D feita em Blender |
| ![Poupanças com o mealheiro e os movimentos](docs/img/poupancas.webp) | ![Metas com a projeção do "eu do futuro"](docs/img/metas.webp) |
| **Poupanças**: o mealheiro enche com o que juntas | **Metas**: quanto vais ter no prazo, ao ritmo atual |

<p align="center">
  <img src="docs/img/telemovel-painel.webp" alt="Painel no telemóvel, em tema escuro" width="260">
  &nbsp;&nbsp;
  <img src="docs/img/telemovel-poupancas.webp" alt="Poupanças no telemóvel, em tema escuro" width="260">
</p>

<sub>Capturas da conta de demonstração, sem dados reais.</sub>

---

## O que faz

| | |
|---|---|
| **Dashboard** | Quanto gastaste este mês comparado com o mês anterior, para onde foi o dinheiro e os próximos pagamentos. |
| **Transações** | Registo por categoria e cartão, pesquisa, filtros por mês, e importação e exportação em CSV e JSON. |
| **Cartões** | Limite e saldo de cada cartão, com uma carteira 3D interativa (three.js, modelos feitos em Blender). |
| **Ler fatura** | Lê o QR code de uma fatura portuguesa com a câmara. Preenche valor, data e nome da empresa (pelo NIF, via VIES). |
| **Orçamentos** | Limite por categoria e por período, com o ritmo de gasto e alertas a 80% e a 100%. |
| **Lembretes** | Pagamentos recorrentes num calendário, com aviso no site ou por email antes de cada data. |
| **Poupanças e metas** | Um mealheiro de vidro que vai enchendo e metas com o valor que devias ter juntado até hoje. |
| **Investimentos e Bolsa** | Carteira com cotações automáticas, pesquisa de títulos e uma lista de títulos a seguir. |
| **Assistente** | Perguntas sobre os teus gastos, respondidas por um modelo de linguagem com os teus totais do mês. |
| **Notificações** | Sino no cabeçalho com avisos diários: pagamentos a vencer, orçamentos, metas e resumo do mês. |
| **Relatórios** | Exportação em PDF e CSV. |
| **Conta** | Login com email ou Google, foto de perfil, tema claro e escuro, tutorial em cada página. |
| **App no telemóvel** | Instalável a partir do browser (PWA), com ícone no ecrã inicial e ecrã próprio sem ligação. Nunca guarda no telemóvel páginas com dados da conta. |
| **Privacidade** | Política de privacidade, exportação dos dados e opção de apagar a conta (RGPD). |

## Segurança

A aplicação passou por uma auditoria baseada no OWASP Top 10. As correções estão documentadas nos pull requests.

- **SQL injection:** só prepared statements (PDO, com `EMULATE_PREPARES` desligado).
- **CSRF:** token em todos os pedidos POST, verificado num único sítio (`helpers/auth.php`).
- **Acesso a dados de outros (IDOR):** cada consulta é limitada ao utilizador da sessão, e os ids que vêm do browser são validados contra as listas do próprio utilizador.
- **Força bruta:** limite de tentativas no login, no registo, na recuperação de palavra-passe e na verificação de email. Os IPs são guardados só como hash.
- **Palavras-passe e tokens:** `password_hash`; os tokens de recuperação e de verificação são guardados como hash e expiram.
- **Sessões:** cookie `HttpOnly` e `SameSite`, novo ID de sessão no login, e as sessões de contas apagadas são terminadas. Mudar ou recuperar a palavra-passe termina todas as outras sessões da conta.
- **Reautenticação:** mudar o email ou a palavra-passe, ligar uma conta Google e apagar a conta pedem confirmação outra vez, para uma sessão roubada não chegar. Todas enviam um aviso por email; ao mudar o email, o aviso vai para o endereço antigo.
- **Segredos:** nenhuma chave no código. Ficam em `config/*.php`, que está fora do git, com ficheiros `.example.php` como modelo.
- **APIs externas:** são chamadas só a partir do servidor (a chave da IA nunca chega ao browser), com verificação de certificado TLS.
- **Prompt injection:** o Assistente usa ferramentas para ir buscar os dados, mas a segurança não depende de o modelo obedecer. As ferramentas são só de leitura, a conta vem sempre da sessão (nenhuma ferramenta recebe um `user_id`), os argumentos são validados e a resposta é limpa de sites, emails e telefones antes de chegar ao browser, onde é mostrada como texto. Num teste com o modelo verdadeiro, o modelo foi enganado e foi esta limpeza que travou o ataque. Detalhes e testes em [docs/SEGURANCA_IA.md](docs/SEGURANCA_IA.md).
- **XSS:** além de escapar tudo o que vai para o HTML, há uma Content-Security-Policy com nonce: cada pedido gera um valor aleatório e só correm os scripts que o têm, por isso um script injetado não corre. Sem `onclick=` nem outros eventos inline.
- **Cabeçalhos de segurança:** HSTS, `X-Frame-Options` e `frame-ancestors` (contra clickjacking), `nosniff`, `Referrer-Policy`, `Permissions-Policy` e `Cross-Origin-Opener-Policy`. Nota **A+** no securityheaders.com.
- **Pagamentos (Finora Pro):** o cartão é escrito na página do Stripe e nunca passa pela Finora. Cada webhook tem a assinatura HMAC verificada em tempo constante, eventos com mais de 5 minutos são recusados (replay) e cada evento só é tratado uma vez.
- **API para a app de telemóvel:** login no browser com PKCE (a app nunca vê a palavra-passe), um token por telemóvel guardado só como hash, que se desliga nas Definições, e uma compra repetida por falha de rede só fica registada uma vez. Endereços, exemplos e decisões em [docs/API.md](docs/API.md).
- **Conta de demonstração:** é partilhada por todos os visitantes, por isso é só de leitura **no servidor**: qualquer pedido que não seja GET é recusado antes de a página correr, mesmo que alguém o faça à mão. Tem limites por IP e é reposta todas as noites.
- **Ficheiros internos:** o `.htaccess` devolve 404 a `config/`, `database/`, `vendor/`, `cron/`, `tests/` e a ficheiros escondidos.

## Tecnologias

| Camada | |
|---|---|
| Servidor | PHP 8.2–8.3, Apache, Composer (local: XAMPP; online: Ubuntu no Azure, ver `docs/DEPLOY_AZURE.md`) |
| Base de dados | MySQL / MariaDB 10.4 |
| Interface | HTML, CSS, JavaScript, Bootstrap 5, Bootstrap Icons, Chart.js |
| 3D | three.js 0.170 (local em `site/js/lib/three`), modelos e renders em Blender |
| PDF | TCPDF |
| Serviços externos | Brevo (email), Groq (assistente), Google OAuth, VIES (nomes de empresas), Yahoo Finance e Frankfurter/BCE (cotações e câmbios) |

## Instalação local

Precisas do [XAMPP](https://www.apachefriends.org/) (Apache + PHP 8.2 + MariaDB) e do [Composer](https://getcomposer.org/).

> Usa o Apache do XAMPP e não o servidor embutido do PHP (`php -S`). As regras de segurança estão no `.htaccess`, que só o Apache lê. Sem elas, ficheiros como `config/db.php` ficariam acessíveis pelo browser.

**1. Clonar para a pasta do XAMPP**

```bash
cd /Applications/XAMPP/xamppfiles/htdocs   # no Windows: C:\xampp\htdocs
git clone https://github.com/diogofreire-dev/Finora.git
cd Finora
composer install
```

**2. Criar os ficheiros de configuração a partir dos exemplos**

```bash
cp config/db.example.php           config/db.php
cp config/brevo.example.php        config/brevo.php
cp config/google_oauth.example.php config/google_oauth.php
```

O `db.php` já vem pronto para o XAMPP (utilizador `root` sem palavra-passe). Os outros dois podem ficar com os valores de exemplo: a app funciona, mas sem emails nem login com Google (vê [Serviços opcionais](#serviços-opcionais)).

**3. Criar a base de dados**

```bash
/Applications/XAMPP/xamppfiles/bin/mysql -u root < database/schema.sql
```

O `schema.sql` pode correr-se mais do que uma vez: cria o que falta e nunca apaga dados.

**4. Criar uma conta de demonstração com dados**

```bash
/Applications/XAMPP/xamppfiles/bin/php database/seed_demo.php
```

Cria a conta `demo@finora.test` com 14 meses de transações, cartões, orçamentos, lembretes e poupanças. A palavra-passe aparece no fim (é nova em cada execução).

É também a conta do botão **Experimentar sem conta** (`site/auth/demo.php`): entra-se sem palavra-passe e a conta é só de leitura. O servidor recusa qualquer gravação (`site/helpers/demo.php`, chamado pelo `auth.php`). Tema, fundo e língua ficam só na sessão de quem está a ver. Em produção, o cron repõe-na todas as noites com `seed_demo.php --quiet`.

**5. Abrir**

Liga o Apache e o MySQL no XAMPP e abre <http://localhost/Finora/>.

### Serviços opcionais

| Serviço | Para quê | Onde configurar |
|---|---|---|
| [Brevo](https://app.brevo.com/settings/keys/api) | Emails de verificação, recuperação de palavra-passe e alertas | `config/brevo.php` (`BREVO_API_KEY`, `APP_URL`) |
| [Groq](https://console.groq.com/keys) | Assistente | `config/db.php` (`GROQ_API_KEY`) |
| [Google Cloud](https://console.cloud.google.com/apis/credentials) | Entrar com Google | `config/google_oauth.php` |

Sem a Brevo, as contas novas não recebem o email de verificação. Para testar localmente usa a conta demo.

Os lembretes por email são enviados por `cron/send_reminders.php`, que só corre no terminal:

```bash
0 8 * * * php /caminho/para/Finora/cron/send_reminders.php
```

As notificações dentro da app não precisam de cron: são geradas uma vez por dia, quando o utilizador abre a app.

### Testar

```bash
tests/smoke.sh http://localhost/Finora/site demo@finora.test 'palavra-passe-da-demo'
```

Entra com a conta demo e abre todas as páginas. Falha se alguma não responder ou mostrar um erro de PHP. Os outros testes da pasta `tests/` cobrem sessões, transações, a API e as ferramentas do Assistente; cada um diz no início como se usa. Só se correm no computador ou no CI, nunca em produção.

O GitHub Actions corre tudo em cada pull request, em PHP 8.2 e 8.3, juntamente com o `php -l` e o `gitleaks` (ver `.github/workflows/ci.yml`).

## Estrutura

```
config/        ligação à BD e chaves (os .php reais estão fora do git)
cron/          trabalho diário: lembretes por email e limpeza dos dados fora do prazo
database/      schema.sql, migrações e seed_demo.php
docs/          API, instalação no Azure, email, lembretes, NIF e segurança da IA (índice em docs/README.md)
tests/         smoke.sh (abre todas as páginas) e testes de sessões, transações, API e Assistente
site/
  api/         API da app para telemóvel (docs/API.md)
  auth/        login, registo, Google, recuperação e verificação
  pages/       uma página por funcionalidade
  helpers/     autenticação, CSRF, limites de tentativas, NIF, cotações, notificações…
  components/  cabeçalho, menu e notificações (comuns a todas as páginas)
  css/ js/     estilos e scripts; three.js em js/lib/three
  assets/      logótipos, modelos 3D (.glb) e renders
design/        ficheiros .blend dos modelos 3D
```

## Autores

**Diogo Freire** — [@diogofreire-dev](https://github.com/diogofreire-dev)
**Jandro Antunes** — [@Jandroantunes](https://github.com/Jandroantunes)

## Licença

[MIT](LICENSE)
