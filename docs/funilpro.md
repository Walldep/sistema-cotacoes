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
2. Defina `APP_URL` no Railway com esse domínio. Os links retornados pela API (`url`) usam essa variável; sem ela, a URL é deduzida da requisição.
3. No painel do **Sistema 2** (`/estoque.php`), preencha:
   - **Token secreto**: o mesmo que o FunilPro vai enviar em `X-FunilPro-Token`.
   - **Webhook de saída**: a URL de entrada do fluxo FunilPro (opcional).
4. A página do FunilPro deve ser servida em **HTTPS** se a API também for (o navegador bloqueia chamadas HTTP a partir de páginas HTTPS).

## Formas de conectar o FunilPro

Existem três caminhos. Use o que o seu plano/editor do FunilPro permitir — todos gravam no mesmo banco e disparam a mesma baixa de estoque na aprovação.

| Caminho | Como funciona | Quando usar |
| --- | --- | --- |
| **A. Página pública `/solicitar.php`** | botão/redirecionamento do FunilPro abre a página; o cliente preenche e a cotação é criada no servidor | sempre funciona, não depende de blocos HTTP no FunilPro |
| **B. Requisição HTTP a partir da página** | bloco "Enviar para WhatsApp"/HTML da página chama `POST /api/funilpro.php` | se a página aceitar JavaScript próprio |
| **C. Requisição HTTP no fluxo do WhatsApp** | nó de requisição/webhook do fluxo chama a API | se o editor de fluxo tiver ação HTTP (ou via n8n/Make) |

### Caminho A — página pública de solicitação (recomendada para começar)

Página pronta, hospedada no próprio sistema, sem expor token no navegador:

```
https://SEU-DOMINIO.up.railway.app/solicitar.php
```

No FunilPro, use um **botão** ou **redirecionamento** para essa URL. O cliente informa nome, WhatsApp, veículo e peça; a cotação nasce em `cotando` e o cliente já vê código, valor estimado e link de acompanhamento.

Ao criar, a página mostra o botão **“Avisar a loja no WhatsApp”**. Preencha o **WhatsApp da loja** no painel do Sistema 2 (só dígitos com DDD, ex.: `11991234567`) para o botão abrir a conversa com o número certo e a mensagem já pronta com o código e o link da cotação. Sem esse campo, o botão abre o seletor de contatos do WhatsApp.

Aceita pré-preenchimento por query string (útil para o fluxo do WhatsApp mandar o link já com os dados):

```
/solicitar.php?nome=Maria&whatsapp=11991234567&marca=Honda&modelo=Civic&ano=2020&peca=OL-020&quantidade=4
```

O link também aparece no painel do Sistema 2, na seção **Sincronização FunilPro**.

> **Use em aba nova, não em iframe.** A página usa sessão/CSRF para proteger o formulário; dentro de um iframe de outro domínio o navegador pode bloquear o cookie e o envio falha com “Sessão expirada”. No FunilPro, escolha abrir o botão em nova aba (ou redirecionar a página inteira).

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
