# Sistema de Cotações (PHP + SQLite)

Sistema web funcional em PHP 8+ para listagem, filtragem, busca e alteração de status de cotações de peças para clientes e seus veículos.

## Estrutura do Projeto

- `database/schema.sql` — Modelo relacional com as tabelas `clientes`, `veiculos`, `cotacoes` e `itens_cotacao`.
- `config/database.php` — Conexão PDO com SQLite (`database/cotacoes.sqlite`), criação automática das tabelas e carga inicial de 8 cotações de exemplo.
- `src/helpers.php` — Mapa de status, formatação de moeda/data, normalização de busca e proteção CSRF.
- `src/cotacoes_repository.php` — Consultas parametrizadas de listagem, contagem por status, detalhe, itens e atualização de status.
- `public/index.php` — Tela de lista de cotações com filtro por status e busca por nome do cliente.
- `public/cotacao.php` — Tela de detalhe da cotação com dados do cliente, veículo, itens e alteração de status.
- `public/estoque.php` — Sistema 2: estoque, movimentações, alertas e configuração da integração.
- `public/solicitar.php` — Página pública de solicitação de orçamento (link/botão do FunilPro).
- `public/api/funilpro.php` — API de integração (criar, consultar e atualizar status das cotações).
- `public/assets/style.css` — Estilos da interface.

## Como Executar

1. Certifique-se de ter o **PHP 8+** instalado com a extensão `pdo_sqlite` habilitada no `php.ini`.
2. Na pasta raiz do projeto (`sistema-cotacoes`), inicie o servidor embutido do PHP:
   ```bash
   php -S localhost:8000 -t public
   ```
3. Acesse no navegador:
   - `http://localhost:8000`

Na primeira requisição, o arquivo `database/cotacoes.sqlite` é criado automaticamente com as 8 cotações de exemplo.

## Docker / Railway

A imagem usa `php:8.5-apache` com DocumentRoot em `public/` e mantém o SQLite em um volume persistente.

1. Crie um **Volume** no serviço do Railway montado em `/data`.
2. Variáveis de ambiente:
   - `DB_PATH=/data/cotacoes.sqlite` (padrão da imagem; pode apontar para `/data` e o arquivo é criado lá dentro).
   - `APP_URL=https://SEU-DOMINIO.up.railway.app` (usada nos links devolvidos pela API do FunilPro).
   - `PORT` é definida automaticamente pelo Railway.
3. Deploy: o Railway detecta o `Dockerfile` na raiz do repositório. O `schema.sql` permanece na imagem (é lido a cada conexão para criar as tabelas ausentes), enquanto `cotacoes.sqlite` fica no volume e sobrevive a novos deploys.

Para testar localmente:

```bash
docker build -t sistema-cotacoes .
docker run --rm -p 8080:8080 -v "$PWD/dados:/data" sistema-cotacoes
```

O arquivo `database/cotacoes.sqlite` local **não** entra na imagem nem no Git (veja `.dockerignore` e `.gitignore`).

## Integração FunilPro (página + WhatsApp)

Guia passo a passo em [`docs/funilpro.md`](docs/funilpro.md): criação da cotação a partir da página, aprovação pelo WhatsApp com baixa automática de estoque, webhook de saída e tratamento de erros. A API fica em `/api/funilpro.php` e o painel de configuração em `/estoque.php`.

### Página pública de solicitação

Se o editor do FunilPro não tiver ação de requisição HTTP, use a página pronta `public/solicitar.php`:

- Produção: `https://SEU-DOMINIO.up.railway.app/solicitar.php`
- Local: `http://sistema-cotacoes.test/solicitar.php`

No FunilPro, basta um botão ou redirecionamento para essa URL. Ela aceita pré-preenchimento (`?nome=...&whatsapp=...&peca=OL-020&quantidade=2`) e cria a cotação no servidor, sem expor o token no navegador.
