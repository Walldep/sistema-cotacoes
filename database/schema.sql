-- Modelo de dados: Sistema 1 (Cotações) + Sistema 2 (Estoque e Integração FunilPro)
-- Compatível com SQLite

CREATE TABLE IF NOT EXISTS clientes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    nome VARCHAR(150) NOT NULL,
    telefone VARCHAR(30) NULL,
    email VARCHAR(150) NULL,
    cpf_cnpj VARCHAR(20) NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS veiculos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cliente_id INTEGER NOT NULL,
    placa VARCHAR(10) NULL,
    marca VARCHAR(80) NOT NULL,
    modelo VARCHAR(100) NOT NULL,
    ano INTEGER NULL,
    chassi VARCHAR(30) NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (cliente_id) REFERENCES clientes(id) ON DELETE CASCADE
);

CREATE TABLE IF NOT EXISTS cotacoes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    codigo VARCHAR(30) NOT NULL UNIQUE,
    cliente_id INTEGER NOT NULL,
    veiculo_id INTEGER NOT NULL,
    status VARCHAR(30) NOT NULL DEFAULT 'cotando'
        CHECK (status IN ('cotando', 'aguardando_cliente', 'aprovado', 'separado', 'entregue', 'cancelado')),
    observacoes TEXT NULL,
    valor_total DECIMAL(10, 2) NOT NULL DEFAULT 0.00,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (cliente_id) REFERENCES clientes(id) ON DELETE RESTRICT,
    FOREIGN KEY (veiculo_id) REFERENCES veiculos(id) ON DELETE RESTRICT
);

CREATE TABLE IF NOT EXISTS itens_cotacao (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    cotacao_id INTEGER NOT NULL,
    codigo_peca VARCHAR(50) NULL,
    descricao VARCHAR(200) NOT NULL,
    quantidade INTEGER NOT NULL CHECK (quantidade > 0),
    valor_unitario DECIMAL(10, 2) NOT NULL CHECK (valor_unitario >= 0),
    subtotal DECIMAL(10, 2) NOT NULL CHECK (subtotal >= 0),
    FOREIGN KEY (cotacao_id) REFERENCES cotacoes(id) ON DELETE CASCADE
);

-- Sistema 2: Estoque e movimentações ligadas às cotações do Sistema 1
CREATE TABLE IF NOT EXISTS produtos (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    codigo_peca VARCHAR(50) NOT NULL UNIQUE,
    descricao VARCHAR(200) NOT NULL,
    preco_unitario DECIMAL(10, 2) NOT NULL DEFAULT 0.00 CHECK (preco_unitario >= 0),
    estoque_atual INTEGER NOT NULL DEFAULT 0 CHECK (estoque_atual >= 0),
    estoque_minimo INTEGER NOT NULL DEFAULT 2 CHECK (estoque_minimo >= 0),
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS movimentacoes_estoque (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    produto_id INTEGER NOT NULL,
    cotacao_id INTEGER NULL,
    tipo VARCHAR(20) NOT NULL CHECK (tipo IN ('entrada', 'saida')),
    quantidade INTEGER NOT NULL CHECK (quantidade > 0),
    observacao TEXT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    FOREIGN KEY (produto_id) REFERENCES produtos(id) ON DELETE CASCADE,
    FOREIGN KEY (cotacao_id) REFERENCES cotacoes(id) ON DELETE SET NULL
);

-- Integração FunilPro (configurações de webhook/token e histórico de sincronização)
CREATE TABLE IF NOT EXISTS configuracoes (
    chave VARCHAR(100) PRIMARY KEY,
    valor TEXT NULL,
    atualizado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS integracao_logs (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    origem VARCHAR(30) NOT NULL,
    evento VARCHAR(80) NOT NULL,
    codigo_cotacao VARCHAR(30) NULL,
    payload_json TEXT NULL,
    status_http INTEGER NULL,
    resposta TEXT NULL,
    criado_em DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_veiculos_cliente_id ON veiculos(cliente_id);
CREATE INDEX IF NOT EXISTS idx_cotacoes_cliente_id ON cotacoes(cliente_id);
CREATE INDEX IF NOT EXISTS idx_cotacoes_veiculo_id ON cotacoes(veiculo_id);
CREATE INDEX IF NOT EXISTS idx_cotacoes_status ON cotacoes(status);
CREATE INDEX IF NOT EXISTS idx_itens_cotacao_id ON itens_cotacao(cotacao_id);
CREATE INDEX IF NOT EXISTS idx_itens_codigo_peca ON itens_cotacao(codigo_peca);
CREATE INDEX IF NOT EXISTS idx_mov_produto_id ON movimentacoes_estoque(produto_id);
CREATE INDEX IF NOT EXISTS idx_mov_cotacao_id ON movimentacoes_estoque(cotacao_id);
