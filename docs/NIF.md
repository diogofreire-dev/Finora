# Nome da loja a partir do NIF

Quando o **Ler fatura** (Finora Pro) lê o QR de uma fatura, a Finora tenta descobrir o nome da loja
pelo NIF. O pedido vai para `site/pages/get_company_by_nif.php`, que usa `nif_lookup()` em
`site/helpers/nif_lookup.php`.

## Por que ordem procura

1. **O nome que esta pessoa já deu a este NIF** (transações dela lidas por QR). Responde `"source": "teu"`.
2. **A lista de lojas portuguesas comuns** que está no código. Responde `"source": "fallback"`.
3. **A cache `nif_empresas`**, partilhada por todos, só com nomes vindos do VIES. Responde `"source": "cache"`.
4. **O VIES**, o serviço oficial e gratuito da Comissão Europeia para validar números de IVA. Não
   precisa de chave e devolve o nome das empresas registadas para IVA (quase todas as lojas). Espera
   no máximo 8 segundos. Responde `"source": "vies"` e o nome fica guardado na cache.

Se nada responder, o campo fica vazio e a pessoa escreve o nome.

## Segurança

- **Só o servidor escreve na cache**, e só com o que veio do VIES. Se um utilizador pudesse escrever lá,
  mudava o nome de uma empresa para todos (cache poisoning).
- **Limite de pedidos:** 30 pesquisas por sessão em cada 10 minutos. Na conta de demonstração há também
  um limite por IP de 20 em cada 10 minutos (`DEMO_EXTERNAL_LIMITS` em `site/helpers/demo.php`).
- O NIF tem de ter exatamente 9 dígitos; qualquer outra coisa é recusada antes de sair da Finora.
