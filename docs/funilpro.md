# Integração com FunilPro (página + fluxo de WhatsApp)

Fluxo completo:

```
Página FunilPro (formulário)
        │  POST /api/funilpro.php        (cria a cotação)
        ▼
Sistema 1 (cotação) ──► Sistema 2 (estoque)
        │  POST /api/funilpro.php        (aprova/atualiza status)
        ▼
Webhook de saída ──► fluxo do FunilPro   (notifica cliente/equipe)
```

O Sistema de Cotações é o **backoffice**: a página/WhatsApp do FunilPro iniciam a operação; aqui ficam a cotação, o status e a baixa de estoque.

## Requisitos

1. **URL pública**: o FunilPro roda na nuvem e **não alcança** `http://sistema-cotacoes.test`. Use o domínio do Railway (Settings → Networking → Generate Domain), por exemplo `https://sistema-cotacoes-production.up.railway.app`.
2. **HTTPS**: o sistema publica tudo em `https://`. Em produção, `http://` é redirecionado para `https://` com **301** e o site envia `Strict-Transport-Security` (HSTS). Defina `APP_URL` com a URL em `https://`. Use `FORCE_HTTPS=0` no Railway para desativar o redirecionamento. Local (`localhost`, `127.0.0.1`, `*.test`, `*.local`) não é afetado.
3. Defina `APP_URL` no Railway com esse domínio. Os links retornados pela API (`url`) usam essa variável; sem ela, a URL é deduzida da requisição.
3. No painel do **Sistema 2** (`/estoque.php`), preencha:
   - **Token secreto**: o mesmo que o FunilPro vai enviar em `X-FunilPro-Token`.
   - **Webhook de saída**: a URL de entrada do fluxo FunilPro (opcional).
4. A página do FunilPro deve ser servida em **HTTPS** se a API também for (o navegador bloqueia chamadas HTTP a partir de páginas HTTPS).

## Passo 1 — a página cria a cotação

No bloco de envio do formulário da página (ou ação "requisição HTTP" do FunilPro, se existir), envie `POST` JSON:

```http
POST https://SEU-DOMINIO.up.railway.app/api/funilpro.php
Content-Type: application/json
X-FunilPro-Token: SEU_TOKEN

{
  "cliente": {
    "nome": "Maria Oliveira",
    "telefone": "(11) 99123-4567",
    "email": "maria@email.com",
    "cpf_cnpj": ""
  },
  "veiculo": {
    "placa": "FGH-4E56",
    "marca": "Honda",
    "modelo": "Civic EXL 2.0",
    "ano": 2020
  },
  "itens": [
    { "codigo_peca": "OL-020", "quantidade": 4 },
    { "codigo_peca": "FO-311", "quantidade": 1 },
    { "descricao": "Peça não cadastrada", "quantidade": 1, "valor_unitario": 0 }
  ],
  "observacoes": "Solicitação feita pela página do FunilPro",
  "status": "cotando"
}
```

Regras: `cliente.nome` é obrigatório; `itens` pode ser omitido (vira um item "Solicitação de orçamento"); se `codigo_peca` existir no estoque, descrição e preço são preenchidos automaticamente.

Resposta `201`:

```json
{
  "ok": true,
  "cotacao_id": 9,
  "codigo": "COT-2026-0009",
  "status": "cotando",
  "status_label": "Cotando",
  "valor_total": 488.0,
  "alertas_estoque_baixo": [],
  "url": "https://SEU-DOMINIO.up.railway.app/cotacao.php?id=9"
}
```

Guarde `codigo` (e `url`) em variáveis do fluxo. Para a página em JavaScript:

```html
<script>
document.querySelector('#form-cotacao').addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = new FormData(event.target);
  const resposta = await fetch('https://SEU-DOMINIO.up.railway.app/api/funilpro.php', {
    method: 'POST',
    headers: {
      'Content-Type': 'application/json',
      'X-FunilPro-Token': 'SEU_TOKEN'
    },
    body: JSON.stringify({
      cliente: { nome: form.get('nome'), telefone: form.get('whatsapp') },
      veiculo: { placa: form.get('placa'), marca: form.get('marca'), modelo: form.get('modelo'), ano: Number(form.get('ano') || 0) },
      itens: [{ codigo_peca: form.get('peca'), quantidade: Number(form.get('quantidade') || 1) }]
    })
  });
  const dados = await resposta.json();
  if (!resposta.ok || !dados.ok) {
    alert(dados.erro || 'Não foi possível registrar a cotação.');
    return;
  }
  // Aponte para a página de detalhe ou siga o fluxo de WhatsApp
  window.location.href = dados.url;
});
</script>
```

> O token em JavaScript fica visível no código da página. Se o FunilPro tiver uma ação HTTP **servidor-a-servidor**, use ela; nesse caso o token não é exposto.

## Passo 2 — aprovação pelo WhatsApp

Quando o cliente aprovar (botão, palavra-chave, webhook do WhatsApp), envie `POST`:

```http
POST https://SEU-DOMINIO.up.railway.app/api/funilpro.php
Content-Type: application/json
X-FunilPro-Token: SEU_TOKEN

{ "codigo": "COT-2026-0009", "status": "aprovado" }
```

Resposta:

```json
{
  "ok": true,
  "codigo": "COT-2026-0009",
  "status": "aprovado",
  "status_label": "Aprovado",
  "itens_baixados": [{ "codigo_peca": "OL-020", "estoque_anterior": 6, "estoque_atual": 2, "estoque_minimo": 4 }],
  "alertas_estoque_baixo": [{ "codigo_peca": "OL-020", "estoque_atual": 2, "estoque_minimo": 4 }],
  "url": "https://SEU-DOMINIO.up.railway.app/cotacao.php?id=9"
}
```

`status` aceita: `cotando`, `aguardando_cliente` (ou "aguardando cliente"), `aprovado`/`aprovada`, `separado`, `entregue`, `cancelado`. Só `aprovado` dispara baixa de estoque (idempotente: reenviar o mesmo status não baixa de novo).

Sugestão de mensagens no fluxo:
- aprovação com sucesso → "Pedido aprovado! Separação iniciada." + link `url`;
- se `alertas_estoque_baixo` não estiver vazio → avisar o time interno com os códigos em falta.

## Sequência sugerida no fluxo do WhatsApp

1. **Boas-vindas** → pedir nome, veículo (marca/modelo/ano/placa) e peça/quantidade.
2. **`GET /api/funilpro.php?telefone=...`** → se já existir cotação em aberto, reaproveitar; senão:
3. **`POST /api/funilpro.php`** (JSON do Passo 1) → guardar `codigo` e `url` na resposta.
4. **`POST /api/funilpro.php`** com `{ "codigo": "...", "status": "aguardando_cliente" }` + enviar a mensagem com o link `url`.
5. **Cliente responde "sim/aprovo"** → **`POST`** com `{ "codigo": "...", "status": "aprovado" }` → estoque baixa e o sistema devolve `itens_baixados` e `alertas_estoque_baixo`.
6. **Notificar o time** se houver alerta de estoque mínimo.

Se o editor do fluxo não tiver um bloco de requisição HTTP, use uma ponte:

- **n8n / Make / Zapier**: webhook do FunilPro → nó HTTP Request → nossa API (guarde o token no nó).
- **WhatsApp Cloud API**: em vez do FunilPro, aponte o webhook da Meta para um endpoint nosso (`/api/whatsapp.php`, a implementar) que conversa com o cliente e chama a API internamente.

## Pedido automático direto do fluxo do WhatsApp (nó HTML)

O fluxo `funil-wpp.php` guarda as respostas no navegador (`localStorage`) e as envia como **mensagem de WhatsApp** — ele não tem webhook. Para o pedido cair sozinho no Sistema 1, use um **nó HTML** no fim do fluxo com o formulário pronto de [`funilpro-pedido.html`](funilpro-pedido.html).

Como funciona:

1. O cliente responde marca, modelo, ano, motorização, peça, preferência, entrega e urgência.
2. Ao confirmar, o nó HTML lê as respostas, mostra um resumo e pede **nome + WhatsApp**.
3. Envia `POST /api/funilpro.php` → a cotação nasce no Sistema 1 com status `cotando`.
4. Mostra o **código** e o link de acompanhamento.
5. O botão “Enviar no WhatsApp” abre a conversa da loja com o resumo **já incluindo o código e o link**.

### Passo a passo no editor do FunilPro

1. Adicione um nó do tipo **HTML** (nome sugerido: “Confirmar pedido”).
2. Cole todo o conteúdo de `docs/funilpro-pedido.html`.
3. No início do `<script>`, ajuste:
   - `lojaWhatsApp`: número da loja com DDI, só dígitos (ex.: `5511991234567`);
   - `funilId`: o ID do funil (já vem `X8I9rI`).
4. Ligue a opção **“✅ Sim, enviar agora!”** do nó de confirmação a esse nó HTML.
5. Se mantiver o nó antigo **“Enviar para WhatsApp”** (Vendedor), corrija o número dele também — o valor de exemplo `11999999999` não existe.
6. Teste no celular: finalize o fluxo, preencha nome/WhatsApp e confira se a cotação aparece no Sistema 1.

> O parser lê as respostas ancorando nas opções conhecidas do fim do fluxo, então funciona mesmo se o cliente usar “Corrigir informações” ou já tiver respondido antes no mesmo aparelho. Se você mudar as perguntas ou as opções, ajuste as listas `OPCOES` no script.

> A página roda em `funilpro.com.br` e chama a API em outro domínio: o CORS já está liberado no endpoint. O token pode ficar vazio (criação aberta); se preencher o token no painel, o nó HTML precisa enviá-lo no header — evite, pois ficaria visível no código da página.

## Passo 3 — webhook de saída (Sistema → FunilPro)

Ao mudar qualquer status (inclusive aprovação/baixa), o sistema envia `POST` para a URL configurada no painel do Sistema 2, com o header `X-FunilPro-Token` (o mesmo token) e este corpo:

```json
{
  "evento": "cotacao.status_alterado",
  "origem": "sistema_cotacoes",
  "cotacao": { "id": 9, "codigo": "COT-2026-0009", "status": "aprovado", "status_label": "Aprovado", "status_anterior": "aguardando_cliente", "valor_total": 488.0, "observacoes": "...", "atualizado_em": "2026-12-03 14:20:00" },
  "cliente": { "nome": "Maria Oliveira", "telefone": "(11) 99123-4567", "email": "...", "cpf_cnpj": null },
  "veiculo": { "marca": "Honda", "modelo": "Civic EXL 2.0", "ano": 2020, "placa": "FGH-4E56", "chassi": null },
  "itens": [{ "codigo_peca": "OL-020", "descricao": "Óleo Sintético 0W20 1L", "quantidade": 4, "valor_unitario": 62.0, "subtotal": 248.0 }],
  "estoque": { "baixa_realizada": true, "alertas_estoque_baixo": [] },
  "enviado_em": "2026-12-03T14:20:00-03:00"
}
```

No FunilPro, crie um webhook de entrada no fluxo e cole a URL no painel do Sistema 2. O envio tem timeout de 5s e não é reenviado se falhar; cada tentativa aparece em **Sistema 2 → Logs de integração**.

## Consultas úteis (GET)

```bash
# lista cotações + alertas de estoque
GET /api/funilpro.php

# detalhe por código ou telefone
GET /api/funilpro.php?codigo=COT-2026-0009
GET /api/funilpro.php?telefone=11991234567

# estoque
GET /api/funilpro.php?acao=estoque
GET /api/funilpro.php?acao=alertas
```

## Problemas comuns

| Sintoma | Causa |
| --- | --- |
| `401 Token de integração inválido` | token diferente do salvo no Sistema 2 (ou header ausente) |
| `422 Nome do cliente é obrigatório` | enviar `cliente.nome` ou `nome` |
| Falha de CORS/fetch no navegador | página em HTTPS chamando API HTTP, ou domínio bloqueado; use a URL pública do Railway |
| `404 Cotação não encontrada` | `codigo` ainda não existe (a criação falhou antes) |
| FunilPro não alcança a API | usou `sistema-cotacoes.test`; troque pela URL pública |
| Webhook não chega | URL inválida/vazia no painel do Sistema 2, ou endpoint do FunilPro exigindo token igual |

## Boas práticas

- Use o mesmo token no header de entrada e na validação do webhook de saída; troque-o se a página for pública.
- Evite duplicar: envie a criação uma única vez por sessão (ou consulte `?telefone=` antes).
- O banco SQLite fica no volume `/data`; mudanças de status e baixas são gravadas imediatamente e persistem em novos deploys.
- Acompanhe falhas em **Sistema 2 → Logs de integração** (últimos 20 eventos).
