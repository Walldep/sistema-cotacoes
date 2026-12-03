<?php

declare(strict_types=1);

require_once __DIR__ . '/../src/helpers.php';

/**
 * Retorna a instância PDO conectada ao SQLite, criando tabelas e dados de exemplo na primeira execução.
 */
function obterConexao(): PDO
{
    static $pdo = null;

    // Em produção força HTTPS antes de qualquer saída.
    forcarHttps();

    if ($pdo instanceof PDO) {
        return $pdo;
    }

    if (!extension_loaded('pdo_sqlite')) {
        http_response_code(500);
        exit('Erro de configuração: a extensão PHP "pdo_sqlite" não está habilitada no php.ini.');
    }

    $caminhoDb = getenv('DB_PATH');
    if ($caminhoDb === false || trim($caminhoDb) === '') {
        $caminhoDb = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'cotacoes.sqlite';
    } else {
        $caminhoDb = trim($caminhoDb);

        // Aceita tanto o caminho completo do arquivo quanto o diretório do volume.
        if (is_dir($caminhoDb) || in_array(substr($caminhoDb, -1), ['/', '\\'], true)) {
            $caminhoDb = rtrim($caminhoDb, '/\\') . DIRECTORY_SEPARATOR . 'cotacoes.sqlite';
        } elseif (!preg_match('/\.(sqlite3?|db)$/i', $caminhoDb)) {
            $caminhoDb .= DIRECTORY_SEPARATOR . 'cotacoes.sqlite';
        }
    }

    $diretorioDb = dirname($caminhoDb);
    if (!is_dir($diretorioDb)) {
        mkdir($diretorioDb, 0775, true);
    }

    $dsn = 'sqlite:' . $caminhoDb;
    $opcoes = [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
        PDO::ATTR_EMULATE_PREPARES => false,
    ];

    $pdo = class_exists(\Pdo\Sqlite::class)
        ? new \Pdo\Sqlite($dsn, null, null, $opcoes)
        : new PDO($dsn, null, null, $opcoes);

    $pdo->exec('PRAGMA foreign_keys = ON;');

    // Função auxiliar para busca case-insensitive e sem acentos no SQLite
    $funcaoNormalizar = static function (?string $texto): string {
        return normalizarTexto((string) $texto);
    };

    if ($pdo instanceof \Pdo\Sqlite) {
        $pdo->createFunction('normalizar_texto', $funcaoNormalizar, 1);
    } else {
        $pdo->sqliteCreateFunction('normalizar_texto', $funcaoNormalizar, 1);
    }

    criarEstruturaBanco($pdo);
    popularDadosExemplo($pdo);
    popularProdutosExemplo($pdo);

    return $pdo;
}

function criarEstruturaBanco(PDO $pdo): void
{
    $schemaPath = dirname(__DIR__) . DIRECTORY_SEPARATOR . 'database' . DIRECTORY_SEPARATOR . 'schema.sql';
    $sql = file_get_contents($schemaPath);

    if ($sql === false) {
        throw new RuntimeException('Não foi possível ler o arquivo database/schema.sql.');
    }

    $pdo->exec($sql);
}

function popularDadosExemplo(PDO $pdo): void
{
    $totalCotacoes = (int) $pdo->query('SELECT COUNT(*) FROM cotacoes')->fetchColumn();
    if ($totalCotacoes > 0) {
        return;
    }

    $exemplos = [
        [
            'cliente' => [
                'nome' => 'João da Silva',
                'telefone' => '(11) 98765-4321',
                'email' => 'joao.silva@email.com',
                'cpf_cnpj' => '123.456.789-00',
            ],
            'veiculo' => [
                'placa' => 'ABC-1D23',
                'marca' => 'Volkswagen',
                'modelo' => 'Gol 1.6 MSI',
                'ano' => 2018,
                'chassi' => '9BWAB45U8JP012345',
            ],
            'cotacao' => [
                'codigo' => 'COT-2026-0001',
                'status' => 'cotando',
                'observacoes' => 'Cliente pediu opções originais ou linha Bosch para freio dianteiro.',
                'criado_em' => '2026-12-01 09:15:00',
                'atualizado_em' => '2026-12-01 09:30:00',
            ],
            'itens' => [
                ['codigo_peca' => 'PF-1042', 'descricao' => 'Jogo Pastilha de Freio Dianteira', 'quantidade' => 1, 'valor_unitario' => 145.00],
                ['codigo_peca' => 'DF-2088', 'descricao' => 'Disco de Freio Ventilado 256mm', 'quantidade' => 2, 'valor_unitario' => 165.00],
                ['codigo_peca' => 'FF-004',  'descricao' => 'Fluido de Freio DOT 4 500ml', 'quantidade' => 1, 'valor_unitario' => 38.50],
            ],
        ],
        [
            'cliente' => [
                'nome' => 'Maria Oliveira Santos',
                'telefone' => '(11) 99123-4567',
                'email' => 'maria.oliveira@email.com',
                'cpf_cnpj' => '234.567.890-11',
            ],
            'veiculo' => [
                'placa' => 'FGH-4E56',
                'marca' => 'Honda',
                'modelo' => 'Civic EXL 2.0',
                'ano' => 2020,
                'chassi' => '93HFC2670LZ104582',
            ],
            'cotacao' => [
                'codigo' => 'COT-2026-0002',
                'status' => 'aguardando_cliente',
                'observacoes' => 'Orçamento de revisão básica enviado por WhatsApp.',
                'criado_em' => '2026-12-01 10:40:00',
                'atualizado_em' => '2026-12-01 11:05:00',
            ],
            'itens' => [
                ['codigo_peca' => 'OL-020', 'descricao' => 'Óleo Sintético 0W20 1L', 'quantidade' => 4, 'valor_unitario' => 62.00],
                ['codigo_peca' => 'FO-311', 'descricao' => 'Filtro de Óleo Blindado', 'quantidade' => 1, 'valor_unitario' => 45.00],
                ['codigo_peca' => 'FA-512', 'descricao' => 'Filtro de Ar do Motor', 'quantidade' => 1, 'valor_unitario' => 78.00],
                ['codigo_peca' => 'FC-119', 'descricao' => 'Filtro de Cabine Carvão Ativado', 'quantidade' => 1, 'valor_unitario' => 64.00],
            ],
        ],
        [
            'cliente' => [
                'nome' => 'Carlos Eduardo Souza',
                'telefone' => '(21) 97654-3210',
                'email' => 'carlos.souza@oficinacentral.com.br',
                'cpf_cnpj' => '345.678.901-22',
            ],
            'veiculo' => [
                'placa' => 'JKL-7H89',
                'marca' => 'Fiat',
                'modelo' => 'Argo Drive 1.3',
                'ano' => 2021,
                'chassi' => '9BD358A4NMY219874',
            ],
            'cotacao' => [
                'codigo' => 'COT-2026-0003',
                'status' => 'aprovado',
                'observacoes' => 'Cliente aprovou compra completa. Priorizar separação hoje.',
                'criado_em' => '2026-12-01 13:20:00',
                'atualizado_em' => '2026-12-01 15:10:00',
            ],
            'itens' => [
                ['codigo_peca' => 'KC-890', 'descricao' => 'Kit Correia Dentada + Tensor', 'quantidade' => 1, 'valor_unitario' => 340.00],
                ['codigo_peca' => 'BA-445', 'descricao' => 'Bomba d\'Água com Junta', 'quantidade' => 1, 'valor_unitario' => 215.00],
                ['codigo_peca' => 'AR-102', 'descricao' => 'Aditivo Radiador Concentrado 1L', 'quantidade' => 2, 'valor_unitario' => 32.50],
            ],
        ],
        [
            'cliente' => [
                'nome' => 'Ana Paula Ferreira',
                'telefone' => '(31) 98888-1122',
                'email' => 'anapaula.f@email.com',
                'cpf_cnpj' => '456.789.012-33',
            ],
            'veiculo' => [
                'placa' => 'MNO-2J34',
                'marca' => 'Chevrolet',
                'modelo' => 'Onix LTZ 1.4',
                'ano' => 2019,
                'chassi' => '9BGKS48U0KG334455',
            ],
            'cotacao' => [
                'codigo' => 'COT-2026-0004',
                'status' => 'separado',
                'observacoes' => 'Peças separadas no balcão 2 aguardando retirada do motoboy.',
                'criado_em' => '2026-12-01 14:50:00',
                'atualizado_em' => '2026-12-02 08:45:00',
            ],
            'itens' => [
                ['codigo_peca' => 'AD-771', 'descricao' => 'Amortecedor Dianteiro Pressurizado', 'quantidade' => 2, 'valor_unitario' => 310.00],
                ['codigo_peca' => 'KB-220', 'descricao' => 'Kit Batente e Coifa Dianteira', 'quantidade' => 2, 'valor_unitario' => 85.00],
                ['codigo_peca' => 'BB-095', 'descricao' => 'Bieleta da Barra Estabilizadora', 'quantidade' => 2, 'valor_unitario' => 68.00],
            ],
        ],
        [
            'cliente' => [
                'nome' => 'Roberto Almeida Lima',
                'telefone' => '(41) 99444-5566',
                'email' => 'roberto.lima@automecanica.com',
                'cpf_cnpj' => '12.345.678/0001-90',
            ],
            'veiculo' => [
                'placa' => 'PQR-9K01',
                'marca' => 'Toyota',
                'modelo' => 'Corolla XEi 2.0',
                'ano' => 2022,
                'chassi' => '9BRB33BE5N2056789',
            ],
            'cotacao' => [
                'codigo' => 'COT-2026-0005',
                'status' => 'entregue',
                'observacoes' => 'Entregue diretamente na oficina parceira com NF-e emitida.',
                'criado_em' => '2026-11-30 16:00:00',
                'atualizado_em' => '2026-12-01 17:30:00',
            ],
            'itens' => [
                ['codigo_peca' => 'VL-901', 'descricao' => 'Vela de Ignição Iridium', 'quantidade' => 4, 'valor_unitario' => 95.00],
                ['codigo_peca' => 'BI-610', 'descricao' => 'Bobina de Ignição Individual', 'quantidade' => 1, 'valor_unitario' => 289.90],
            ],
        ],
        [
            'cliente' => [
                'nome' => 'Fernanda Costa Ribeiro',
                'telefone' => '(51) 98222-3344',
                'email' => 'fernanda.ribeiro@email.com',
                'cpf_cnpj' => '567.890.123-44',
            ],
            'veiculo' => [
                'placa' => 'STU-5L67',
                'marca' => 'Hyundai',
                'modelo' => 'HB20 Comfort 1.0',
                'ano' => 2017,
                'chassi' => '9BHBG51CAHP778899',
            ],
            'cotacao' => [
                'codigo' => 'COT-2026-0006',
                'status' => 'cancelado',
                'observacoes' => 'Cliente conseguiu atendimento emergencial no local.',
                'criado_em' => '2026-11-29 11:10:00',
                'atualizado_em' => '2026-11-30 09:00:00',
            ],
            'itens' => [
                ['codigo_peca' => 'BT-060', 'descricao' => 'Bateria Automotiva 60Ah Selada', 'quantidade' => 1, 'valor_unitario' => 480.00],
                ['codigo_peca' => 'TB-012', 'descricao' => 'Terminal de Bateria em Latão', 'quantidade' => 2, 'valor_unitario' => 19.50],
            ],
        ],
        [
            'cliente' => [
                'nome' => 'Lucas Pereira Rocha',
                'telefone' => '(11) 97333-8899',
                'email' => 'lucas.rocha@email.com',
                'cpf_cnpj' => '678.901.234-55',
            ],
            'veiculo' => [
                'placa' => 'VWX-3M45',
                'marca' => 'Ford',
                'modelo' => 'Ka SE 1.0',
                'ano' => 2020,
                'chassi' => '9BFZH55L0L8445566',
            ],
            'cotacao' => [
                'codigo' => 'COT-2026-0007',
                'status' => 'cotando',
                'observacoes' => 'Verificando disponibilidade do atuador hidráulico com fornecedor.',
                'criado_em' => '2026-12-02 09:05:00',
                'atualizado_em' => '2026-12-02 09:20:00',
            ],
            'itens' => [
                ['codigo_peca' => 'KE-540', 'descricao' => 'Kit Embreagem (Platô, Disco e Rolamento)', 'quantidade' => 1, 'valor_unitario' => 690.00],
                ['codigo_peca' => 'OC-759', 'descricao' => 'Óleo Câmbio Manual 75W90 1L', 'quantidade' => 2, 'valor_unitario' => 74.00],
            ],
        ],
        [
            'cliente' => [
                'nome' => 'Juliana Mendes Barbosa',
                'telefone' => '(19) 99666-7788',
                'email' => 'juliana.mendes@email.com',
                'cpf_cnpj' => '789.012.345-66',
            ],
            'veiculo' => [
                'placa' => 'YZA-8N90',
                'marca' => 'Jeep',
                'modelo' => 'Renegade Longitude 1.8',
                'ano' => 2021,
                'chassi' => '988611125MK390112',
            ],
            'cotacao' => [
                'codigo' => 'COT-2026-0008',
                'status' => 'aguardando_cliente',
                'observacoes' => 'Aguardando confirmação sobre troca do coxim do câmbio.',
                'criado_em' => '2026-12-02 14:15:00',
                'atualizado_em' => '2026-12-02 14:40:00',
            ],
            'itens' => [
                ['codigo_peca' => 'BO-332', 'descricao' => 'Braço Oscilante Bandeja Direita', 'quantidade' => 1, 'valor_unitario' => 410.00],
                ['codigo_peca' => 'BO-331', 'descricao' => 'Braço Oscilante Bandeja Esquerda', 'quantidade' => 1, 'valor_unitario' => 410.00],
                ['codigo_peca' => 'TD-144', 'descricao' => 'Terminal de Direção', 'quantidade' => 2, 'valor_unitario' => 115.00],
                ['codigo_peca' => 'CX-408', 'descricao' => 'Coxim Superior do Câmbio', 'quantidade' => 1, 'valor_unitario' => 245.00],
            ],
        ],
    ];

    $pdo->beginTransaction();

    try {
        $stmtCliente = $pdo->prepare(
            'INSERT INTO clientes (nome, telefone, email, cpf_cnpj, criado_em)
             VALUES (:nome, :telefone, :email, :cpf_cnpj, :criado_em)'
        );

        $stmtVeiculo = $pdo->prepare(
            'INSERT INTO veiculos (cliente_id, placa, marca, modelo, ano, chassi, criado_em)
             VALUES (:cliente_id, :placa, :marca, :modelo, :ano, :chassi, :criado_em)'
        );

        $stmtCotacao = $pdo->prepare(
            'INSERT INTO cotacoes (codigo, cliente_id, veiculo_id, status, observacoes, valor_total, criado_em, atualizado_em)
             VALUES (:codigo, :cliente_id, :veiculo_id, :status, :observacoes, :valor_total, :criado_em, :atualizado_em)'
        );

        $stmtItem = $pdo->prepare(
            'INSERT INTO itens_cotacao (cotacao_id, codigo_peca, descricao, quantidade, valor_unitario, subtotal)
             VALUES (:cotacao_id, :codigo_peca, :descricao, :quantidade, :valor_unitario, :subtotal)'
        );

        foreach ($exemplos as $exemplo) {
            $criadoEm = $exemplo['cotacao']['criado_em'];

            $stmtCliente->execute([
                ':nome' => $exemplo['cliente']['nome'],
                ':telefone' => $exemplo['cliente']['telefone'],
                ':email' => $exemplo['cliente']['email'],
                ':cpf_cnpj' => $exemplo['cliente']['cpf_cnpj'],
                ':criado_em' => $criadoEm,
            ]);
            $clienteId = (int) $pdo->lastInsertId();

            $stmtVeiculo->execute([
                ':cliente_id' => $clienteId,
                ':placa' => $exemplo['veiculo']['placa'],
                ':marca' => $exemplo['veiculo']['marca'],
                ':modelo' => $exemplo['veiculo']['modelo'],
                ':ano' => $exemplo['veiculo']['ano'],
                ':chassi' => $exemplo['veiculo']['chassi'],
                ':criado_em' => $criadoEm,
            ]);
            $veiculoId = (int) $pdo->lastInsertId();

            $valorTotal = 0.0;
            foreach ($exemplo['itens'] as $item) {
                $valorTotal += $item['quantidade'] * $item['valor_unitario'];
            }

            $stmtCotacao->execute([
                ':codigo' => $exemplo['cotacao']['codigo'],
                ':cliente_id' => $clienteId,
                ':veiculo_id' => $veiculoId,
                ':status' => $exemplo['cotacao']['status'],
                ':observacoes' => $exemplo['cotacao']['observacoes'],
                ':valor_total' => round($valorTotal, 2),
                ':criado_em' => $criadoEm,
                ':atualizado_em' => $exemplo['cotacao']['atualizado_em'],
            ]);
            $cotacaoId = (int) $pdo->lastInsertId();

            foreach ($exemplo['itens'] as $item) {
                $subtotal = round($item['quantidade'] * $item['valor_unitario'], 2);
                $stmtItem->execute([
                    ':cotacao_id' => $cotacaoId,
                    ':codigo_peca' => $item['codigo_peca'],
                    ':descricao' => $item['descricao'],
                    ':quantidade' => $item['quantidade'],
                    ':valor_unitario' => $item['valor_unitario'],
                    ':subtotal' => $subtotal,
                ]);
            }
        }

        $pdo->commit();
    } catch (Throwable $erro) {
        $pdo->rollBack();
        throw $erro;
    }
}

/**
 * Popula o catálogo de estoque (Sistema 2) sincronizado com os códigos das peças das cotações (Sistema 1).
 */
function popularProdutosExemplo(PDO $pdo): void
{
    $totalProdutos = (int) $pdo->query('SELECT COUNT(*) FROM produtos')->fetchColumn();
    if ($totalProdutos > 0) {
        return;
    }

    $produtos = [
        ['codigo_peca' => 'PF-1042', 'descricao' => 'Jogo Pastilha de Freio Dianteira', 'preco_unitario' => 145.00, 'estoque_atual' => 8,  'estoque_minimo' => 3],
        ['codigo_peca' => 'DF-2088', 'descricao' => 'Disco de Freio Ventilado 256mm',    'preco_unitario' => 165.00, 'estoque_atual' => 4,  'estoque_minimo' => 3],
        ['codigo_peca' => 'FF-004',  'descricao' => 'Fluido de Freio DOT 4 500ml',       'preco_unitario' => 38.50,  'estoque_atual' => 12, 'estoque_minimo' => 4],
        ['codigo_peca' => 'OL-020',  'descricao' => 'Óleo Sintético 0W20 1L',            'preco_unitario' => 62.00,  'estoque_atual' => 6,  'estoque_minimo' => 4],
        ['codigo_peca' => 'FO-311',  'descricao' => 'Filtro de Óleo Blindado',           'preco_unitario' => 45.00,  'estoque_atual' => 15, 'estoque_minimo' => 5],
        ['codigo_peca' => 'FA-512',  'descricao' => 'Filtro de Ar do Motor',             'preco_unitario' => 78.00,  'estoque_atual' => 9,  'estoque_minimo' => 3],
        ['codigo_peca' => 'FC-119',  'descricao' => 'Filtro de Cabine Carvão Ativado',   'preco_unitario' => 64.00,  'estoque_atual' => 7,  'estoque_minimo' => 3],
        ['codigo_peca' => 'KC-890',  'descricao' => 'Kit Correia Dentada + Tensor',      'preco_unitario' => 340.00, 'estoque_atual' => 5,  'estoque_minimo' => 2],
        ['codigo_peca' => 'BA-445',  'descricao' => 'Bomba d\'Água com Junta',           'preco_unitario' => 215.00, 'estoque_atual' => 4,  'estoque_minimo' => 2],
        ['codigo_peca' => 'AR-102',  'descricao' => 'Aditivo Radiador Concentrado 1L',   'preco_unitario' => 32.50,  'estoque_atual' => 18, 'estoque_minimo' => 6],
        ['codigo_peca' => 'AD-771',  'descricao' => 'Amortecedor Dianteiro Pressurizado','preco_unitario' => 310.00, 'estoque_atual' => 6,  'estoque_minimo' => 2],
        ['codigo_peca' => 'KB-220',  'descricao' => 'Kit Batente e Coifa Dianteira',     'preco_unitario' => 85.00,  'estoque_atual' => 10, 'estoque_minimo' => 4],
        ['codigo_peca' => 'BB-095',  'descricao' => 'Bieleta da Barra Estabilizadora',   'preco_unitario' => 68.00,  'estoque_atual' => 12, 'estoque_minimo' => 4],
        ['codigo_peca' => 'VL-901',  'descricao' => 'Vela de Ignição Iridium',           'preco_unitario' => 95.00,  'estoque_atual' => 16, 'estoque_minimo' => 4],
        ['codigo_peca' => 'BI-610',  'descricao' => 'Bobina de Ignição Individual',      'preco_unitario' => 289.90, 'estoque_atual' => 5,  'estoque_minimo' => 2],
        ['codigo_peca' => 'BT-060',  'descricao' => 'Bateria Automotiva 60Ah Selada',    'preco_unitario' => 480.00, 'estoque_atual' => 4,  'estoque_minimo' => 2],
        ['codigo_peca' => 'TB-012',  'descricao' => 'Terminal de Bateria em Latão',      'preco_unitario' => 19.50,  'estoque_atual' => 20, 'estoque_minimo' => 6],
        ['codigo_peca' => 'KE-540',  'descricao' => 'Kit Embreagem (Platô, Disco e Rolamento)', 'preco_unitario' => 690.00, 'estoque_atual' => 2, 'estoque_minimo' => 2],
        ['codigo_peca' => 'OC-759',  'descricao' => 'Óleo Câmbio Manual 75W90 1L',       'preco_unitario' => 74.00,  'estoque_atual' => 8,  'estoque_minimo' => 3],
        ['codigo_peca' => 'BO-332',  'descricao' => 'Braço Oscilante Bandeja Direita',   'preco_unitario' => 410.00, 'estoque_atual' => 4,  'estoque_minimo' => 2],
        ['codigo_peca' => 'BO-331',  'descricao' => 'Braço Oscilante Bandeja Esquerda',  'preco_unitario' => 410.00, 'estoque_atual' => 4,  'estoque_minimo' => 2],
        ['codigo_peca' => 'TD-144',  'descricao' => 'Terminal de Direção',               'preco_unitario' => 115.00, 'estoque_atual' => 3,  'estoque_minimo' => 2],
        ['codigo_peca' => 'CX-408',  'descricao' => 'Coxim Superior do Câmbio',          'preco_unitario' => 245.00, 'estoque_atual' => 5,  'estoque_minimo' => 2],
    ];

    $agora = date('Y-m-d H:i:s');
    $stmt = $pdo->prepare(
        'INSERT INTO produtos (codigo_peca, descricao, preco_unitario, estoque_atual, estoque_minimo, atualizado_em)
         VALUES (:codigo_peca, :descricao, :preco_unitario, :estoque_atual, :estoque_minimo, :atualizado_em)'
    );

    $pdo->beginTransaction();
    try {
        foreach ($produtos as $produto) {
            $stmt->execute([
                ':codigo_peca' => $produto['codigo_peca'],
                ':descricao' => $produto['descricao'],
                ':preco_unitario' => $produto['preco_unitario'],
                ':estoque_atual' => $produto['estoque_atual'],
                ':estoque_minimo' => $produto['estoque_minimo'],
                ':atualizado_em' => $agora,
            ]);
        }
        $pdo->commit();
    } catch (Throwable $erro) {
        $pdo->rollBack();
        throw $erro;
    }
}
