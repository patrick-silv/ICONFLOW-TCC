<?php
declare(strict_types=1);

include("includes/proteger.php");
include("includes/conexao.php");

/* Funções auxiliares */
function escapar(?string $valor): string {
    return htmlspecialchars($valor ?? '', ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function moeda(float $valor): string {
    return 'R$ ' . number_format($valor, 2, ',', '.');
}

function dataVenda(?string $valor): string {
    if (!$valor) {
        return '—';
    }

    $data = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $valor);
    return $data ? $data->format('d/m/Y, H:i') : 'Data indisponível';
}

// Regista a falha internamente e evita apresentar dados inexistentes como zero.
function consultarDashboard(mysqli $conn, string $sql, string $secao, array &$falhas, array $parametros = []): ?mysqli_result {
    try {
        $stmt = $conn->prepare($sql);
        if ($parametros) {
            $stmt->bind_param(str_repeat('i', count($parametros)), ...$parametros);
        }
        $stmt->execute();
        $resultado = $stmt->get_result();
        $stmt->close();

        if (!$resultado instanceof mysqli_result) {
            throw new RuntimeException('Falha na consulta.');
        }

        return $resultado;
    } catch (Throwable $erro) {
        $falhas[$secao] = true;
        error_log('IconFlow - dashboard (' . $secao . '): ' . $erro->getMessage());
        return null;
    }
}

$usuarioId = (int)($_SESSION['usuario_id'] ?? 0);
if ($usuarioId <= 0) {
    http_response_code(403);
    exit('Sessão inválida. Inicie sessão novamente.');
}

$nomeUsuario = (string)($_SESSION['nome'] ?? 'Usuário');
$falhas = [];

/* Dados gerais do painel */
$consulta = consultarDashboard($conn, "
    SELECT
        (SELECT COUNT(*) FROM produtos WHERE usuario_id = ? AND ativo = 1) AS produtos,
        (SELECT COALESCE(SUM(quantidade), 0) FROM produtos WHERE usuario_id = ? AND ativo = 1) AS unidades,
        (SELECT COUNT(*) FROM clientes WHERE usuario_id = ? AND ativo = 1) AS clientes,
        (SELECT COUNT(*) FROM vendas WHERE usuario_id = ?) AS vendas,
        (SELECT COALESCE(SUM(total), 0) FROM vendas WHERE usuario_id = ?) AS faturamento,
        (SELECT COUNT(*) FROM movimentacoes WHERE usuario_id = ?) AS movimentacoes
", 'geral', $falhas, array_fill(0, 6, $usuarioId));

$dados = $consulta ? ($consulta->fetch_assoc() ?: []) : [];
if ($consulta) {
    $consulta->free();
}

$totalProdutos = (int)($dados['produtos'] ?? 0);
$totalUnidades = (int)($dados['unidades'] ?? 0);
$totalClientes = (int)($dados['clientes'] ?? 0);
$totalVendas = (int)($dados['vendas'] ?? 0);
$totalFaturado = (float)($dados['faturamento'] ?? 0);
$totalMovimentacoes = (int)($dados['movimentacoes'] ?? 0);
$ticketMedio = $totalVendas > 0 ? $totalFaturado / $totalVendas : 0;

/* Clientes com compras, incluindo os que foram inativados depois */
$clientesComComprasQuery = consultarDashboard($conn, "
    SELECT COUNT(DISTINCT cliente_id) AS total
    FROM vendas
    WHERE usuario_id = ?
", 'clientes_com_compras', $falhas, [$usuarioId]);

$clientesComComprasData = $clientesComComprasQuery
    ? $clientesComComprasQuery->fetch_assoc()
    : null;
$clientesComCompras = (int)($clientesComComprasData['total'] ?? 0);
if ($clientesComComprasQuery) {
    $clientesComComprasQuery->free();
}

/* Produtos com necessidade de reposição */
$estoqueBaixoQuery = consultarDashboard($conn, "
    SELECT COUNT(*) AS total
    FROM produtos
    WHERE usuario_id = ? AND ativo = 1
      AND quantidade <= estoque_minimo
", 'estoque_total', $falhas, [$usuarioId]);

$estoqueBaixoData = $estoqueBaixoQuery ? $estoqueBaixoQuery->fetch_assoc() : null;
$totalEstoqueBaixo = (int)($estoqueBaixoData['total'] ?? 0);
if ($estoqueBaixoQuery) {
    $estoqueBaixoQuery->free();
}

$produtosBaixo = consultarDashboard($conn, "
    SELECT nome, sku, quantidade, estoque_minimo
    FROM produtos
    WHERE usuario_id = ? AND ativo = 1
      AND quantidade <= estoque_minimo
    ORDER BY quantidade ASC, nome ASC
    LIMIT 5
", 'estoque_lista', $falhas, [$usuarioId]);

/* Cliente com maior número de compras */
$clienteTopQuery = consultarDashboard($conn, "
    SELECT
        c.nome,
        COUNT(v.id) AS compras,
        COALESCE(SUM(v.total), 0) AS total_gasto
    FROM vendas v
    INNER JOIN clientes c ON c.id = v.cliente_id AND c.usuario_id = v.usuario_id
    WHERE v.usuario_id = ?
    GROUP BY c.id, c.nome
    ORDER BY compras DESC, total_gasto DESC
    LIMIT 1
", 'cliente_top', $falhas, [$usuarioId]);

$clienteTop = $clienteTopQuery ? $clienteTopQuery->fetch_assoc() : null;
if ($clienteTopQuery) {
    $clienteTopQuery->free();
}

/* Produtos mais vendidos: o preço apresentado é o atual do cadastro */
$produtosMaisVendidos = consultarDashboard($conn, "
    SELECT
        p.nome,
        p.sku,
        p.preco,
        COALESCE(SUM(iv.quantidade), 0) AS quantidade_vendida
    FROM itens_venda iv
    INNER JOIN produtos p ON p.id = iv.produto_id AND p.usuario_id = iv.usuario_id
    INNER JOIN vendas v ON v.id = iv.venda_id AND v.usuario_id = iv.usuario_id
    WHERE iv.usuario_id = ?
    GROUP BY p.id, p.nome, p.sku, p.preco
    ORDER BY quantidade_vendida DESC, p.nome ASC
    LIMIT 5
", 'ranking', $falhas, [$usuarioId]);

/* Últimas cinco vendas */
$ultimasVendas = consultarDashboard($conn, "
    SELECT
        v.id,
        v.total,
        v.data_venda,
        c.nome AS cliente,
        COALESCE(SUM(iv.quantidade), 0) AS itens
    FROM vendas v
    INNER JOIN clientes c ON c.id = v.cliente_id AND c.usuario_id = v.usuario_id
    LEFT JOIN itens_venda iv ON iv.venda_id = v.id AND iv.usuario_id = v.usuario_id
    WHERE v.usuario_id = ?
    GROUP BY v.id, v.total, v.data_venda, c.nome
    ORDER BY v.data_venda DESC, v.id DESC
    LIMIT 5
", 'ultimas_vendas', $falhas, [$usuarioId]);

/* Faturamento dos últimos 30 dias, com datas alinhadas ao MySQL */
$dataBancoQuery = consultarDashboard($conn, "
    SELECT CURDATE() AS hoje
", 'data_grafico', $falhas);

$dataBanco = $dataBancoQuery ? $dataBancoQuery->fetch_assoc() : null;
if ($dataBancoQuery) {
    $dataBancoQuery->free();
}

$hojeGrafico = DateTimeImmutable::createFromFormat(
    '!Y-m-d',
    (string)($dataBanco['hoje'] ?? '')
);

if (!$hojeGrafico) {
    $hojeGrafico = new DateTimeImmutable('today');
    $falhas['data_grafico'] = true;
}

$faturamentoDiarioQuery = consultarDashboard($conn, "
    SELECT DATE(data_venda) AS dia, COALESCE(SUM(total), 0) AS total
    FROM vendas
    WHERE usuario_id = ?
      AND data_venda >= DATE_SUB(CURDATE(), INTERVAL 29 DAY)
      AND data_venda < DATE_ADD(CURDATE(), INTERVAL 1 DAY)
    GROUP BY DATE(data_venda)
    ORDER BY dia ASC
", 'grafico', $falhas, [$usuarioId]);

$faturamentoPorDia = [];
if ($faturamentoDiarioQuery) {
    while ($linha = $faturamentoDiarioQuery->fetch_assoc()) {
        $faturamentoPorDia[$linha['dia']] = (float)$linha['total'];
    }
    $faturamentoDiarioQuery->free();
}

$graficoValores = [];
$graficoDatas = [];

for ($i = 29; $i >= 0; $i--) {
    $data = $hojeGrafico->modify("-{$i} days")->format('Y-m-d');
    $graficoDatas[] = $data;
    $graficoValores[] = $faturamentoPorDia[$data] ?? 0.0;
}

$totalUltimos30Dias = array_sum($graficoValores);
$graficoDisponivel = !isset($falhas['grafico']) && !isset($falhas['data_grafico']);

$maiorValorGrafico = max($graficoValores);
if ($maiorValorGrafico <= 0) {
    $maiorValorGrafico = 1;
}

$pontosGrafico = [];
$quantidadePontos = count($graficoValores);

foreach ($graficoValores as $indice => $valor) {
    $x = $quantidadePontos > 1
        ? ($indice / ($quantidadePontos - 1)) * 100
        : 0;

    $y = 100 - (($valor / $maiorValorGrafico) * 88);

    $pontosGrafico[] =
        number_format($x, 2, '.', '') . ',' .
        number_format($y, 2, '.', '');
}

$pontosSvg = implode(' ', $pontosGrafico);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Visão geral | IconFlow</title>

<style>
:root {
    --fundo:#0f172a;
    --fundo-menu:#08111f;
    --fundo-card:#162033;
    --fundo-card-secundario:#111c2f;
    --borda:#334155;
    --azul:#2563eb;
    --azul-claro:#38bdf8;
    --branco:#f8fafc;
    --texto:#cbd5e1;
    --texto-fraco:#94a3b8;
    --laranja:#f59e0b;
    --vermelho:#ef4444;
}

* {
    box-sizing:border-box;
    margin:0;
    padding:0;
}

html {
    scrollbar-width:none;
    -ms-overflow-style:none;
}

html::-webkit-scrollbar,
body::-webkit-scrollbar {
    width:0;
    height:0;
    display:none;
}

body {
    min-height:100vh;
    overflow-y:auto;
    background:var(--fundo);
    color:var(--branco);
    font-family:Arial, Helvetica, sans-serif;
}

a {
    color:inherit;
    text-decoration:none;
}

svg {
    display:block;
}

/* =========================
   ESTRUTURA PRINCIPAL
========================= */
.layout {
    min-height:100vh;
    display:flex;
}

.sidebar {
    position:fixed;
    top:0;
    left:0;
    width:250px;
    height:100vh;
    padding:30px 18px;
    overflow-y:auto;
    background:var(--fundo-menu);
    border-right:1px solid var(--borda);
    scrollbar-width:none;
}

.sidebar::-webkit-scrollbar {
    display:none;
}

.marca {
    display:flex;
    align-items:center;
    padding:3px 10px 28px;
}

.logo-iconflow {
    width:190px;
    max-width:100%;
    height:auto;
    display:block;
    object-fit:contain;
    object-position:left center;
}

.negocio {
    margin-bottom:34px;
    padding:17px 14px;
    border:1px solid var(--borda);
    border-radius:12px;
    background:var(--fundo-card);
}

.negocio strong {
    display:block;
    margin-bottom:6px;
    font-size:15px;
}

.negocio span {
    color:var(--texto-fraco);
    font-size:11px;
}

.menu-titulo {
    margin:0 14px 12px;
    color:var(--texto-fraco);
    font-size:11px;
    font-weight:bold;
    letter-spacing:1.8px;
}

.menu {
    display:flex;
    flex-direction:column;
    gap:6px;
}

.menu a {
    min-height:52px;
    display:flex;
    align-items:center;
    gap:13px;
    padding:0 14px;
    border:1px solid transparent;
    border-radius:11px;
    color:#a9c8e3;
    font-size:15px;
    transition:.2s;
}

.menu a:hover,
.menu a.ativo {
    border-color:rgba(56,189,248,.25);
    background:rgba(56,189,248,.08);
    color:var(--azul-claro);
}

.menu a.ativo {
    border-left:3px solid var(--azul-claro);
}

.menu svg {
    width:20px;
    height:20px;
    fill:none;
    stroke:currentColor;
    stroke-width:1.8;
    stroke-linecap:round;
    stroke-linejoin:round;
}

.acesso-rapido {
    margin-top:32px;
}

.sair {
    margin-top:30px;
}

.sair a:hover {
    color:#fca5a5;
    border-color:rgba(239,68,68,.25);
    background:rgba(239,68,68,.08);
}

.conteudo {
    width:calc(100% - 250px);
    margin-left:250px;
    padding:32px;
}

/* =========================
   CABEÇALHO
========================= */
.topo {
    margin-bottom:30px;
}

.eyebrow {
    margin-bottom:12px;
    color:var(--azul-claro);
    font-size:11px;
    font-weight:bold;
    letter-spacing:2px;
    text-transform:uppercase;
}

.topo h2 {
    margin-bottom:10px;
    font-size:36px;
}

.topo p {
    color:var(--texto-fraco);
    line-height:1.5;
}

/* =========================
   INDICADORES
========================= */
.indicadores {
    display:grid;
    grid-template-columns:repeat(4,minmax(0,1fr));
    gap:14px;
    margin-bottom:26px;
}

.card {
    border:1px solid var(--borda);
    border-radius:14px;
    background:var(--fundo-card);
}

.indicador {
    min-height:165px;
    padding:20px;
}

.indicador.destaque {
    border-color:rgba(56,189,248,.4);
    background:
        linear-gradient(135deg,rgba(37,99,235,.14),rgba(56,189,248,.06)),
        var(--fundo-card);
}

.indicador-topo {
    display:flex;
    justify-content:space-between;
    gap:15px;
    margin-bottom:19px;
}

.indicador-titulo {
    color:#9cc6ff;
    font-size:13px;
    font-weight:bold;
}

.icone {
    width:36px;
    height:36px;
    display:flex;
    align-items:center;
    justify-content:center;
    border:1px solid rgba(56,189,248,.2);
    border-radius:10px;
    background:rgba(56,189,248,.07);
    color:var(--azul-claro);
}

.icone svg {
    width:19px;
    height:19px;
    fill:none;
    stroke:currentColor;
    stroke-width:1.8;
    stroke-linecap:round;
    stroke-linejoin:round;
}

.indicador-valor {
    margin-bottom:14px;
    font-size:31px;
    font-weight:bold;
}

.indicador.destaque .indicador-valor {
    color:var(--azul-claro);
}

.indicador-info {
    color:#7da9d5;
    font-size:12px;
    line-height:1.5;
}

/* =========================
   PAINEL PRINCIPAL
========================= */
.painel-principal {
    display:grid;
    grid-template-columns:minmax(0,2fr) minmax(280px,.9fr);
    gap:18px;
    margin-bottom:18px;
}

.grafico-card,
.mais-vendidos {
    min-height:410px;
    padding:22px;
}

.card-cabecalho {
    display:flex;
    align-items:flex-start;
    justify-content:space-between;
    gap:15px;
    margin-bottom:25px;
}

.card-cabecalho h3 {
    margin-top:5px;
    font-size:18px;
}

.card-subtitulo {
    margin-top:8px;
    color:var(--texto-fraco);
    font-size:13px;
}

.valor-grafico {
    margin-bottom:25px;
    font-size:30px;
    font-weight:bold;
}

/* =========================
   GRÁFICO
========================= */
.grafico {
    position:relative;
    height:210px;
    margin-top:10px;
    padding:5px 0 25px;
}

.grafico-linhas {
    position:absolute;
    inset:0 0 25px;
    display:flex;
    flex-direction:column;
    justify-content:space-between;
}

.grafico-linhas span {
    display:block;
    width:100%;
    border-top:1px dashed rgba(148,163,184,.16);
}

.grafico svg {
    position:absolute;
    inset:0 0 25px;
    width:100%;
    height:calc(100% - 25px);
    overflow:visible;
}

.grafico polyline {
    fill:none;
    stroke:var(--azul-claro);
    stroke-width:2;
    vector-effect:non-scaling-stroke;
}

.datas-grafico {
    position:absolute;
    left:0;
    right:0;
    bottom:0;
    display:flex;
    justify-content:space-between;
    color:#6f9bc7;
    font-size:10px;
}

.legenda {
    display:flex;
    align-items:center;
    gap:8px;
    margin-top:15px;
    color:#8fb9e1;
    font-size:12px;
}

.legenda span {
    width:8px;
    height:8px;
    border-radius:50%;
    background:var(--azul-claro);
}

/* =========================
   PRODUTOS MAIS VENDIDOS
========================= */
.produto-ranking {
    padding:15px 0;
    border-bottom:1px solid rgba(51,65,85,.75);
}

.produto-ranking:last-child {
    border-bottom:none;
}

.ranking-topo {
    display:flex;
    justify-content:space-between;
    gap:15px;
}

.ranking-nome {
    min-width:0;
    display:flex;
    gap:10px;
}

.ranking-numero {
    color:#5f8fbd;
    font-size:13px;
}

.ranking-nome strong {
    display:block;
    font-size:13px;
    line-height:1.4;
}

.ranking-nome small {
    display:block;
    margin-top:4px;
    color:#6f9bc7;
    font-size:10px;
}

.ranking-qtd {
    color:var(--branco);
    font-size:15px;
    font-weight:bold;
    text-align:right;
}

.ranking-qtd small {
    display:block;
    margin-top:3px;
    color:#6f9bc7;
    font-size:9px;
    font-weight:normal;
}

.barra {
    height:4px;
    margin:10px 0 0 27px;
    overflow:hidden;
    border-radius:20px;
    background:#253650;
}

.barra span {
    display:block;
    height:100%;
    border-radius:inherit;
    background:linear-gradient(90deg,var(--azul),var(--azul-claro));
}

/* =========================
   RESUMO
========================= */
.resumo {
    display:grid;
    grid-template-columns:repeat(3,1fr);
    margin-bottom:18px;
    overflow:hidden;
}

.resumo-item {
    min-height:110px;
    display:flex;
    align-items:center;
    gap:15px;
    padding:20px;
    border-right:1px solid var(--borda);
}

.resumo-item:last-child {
    border-right:none;
}

.resumo-item svg {
    width:24px;
    height:24px;
    fill:none;
    stroke:#6997c2;
    stroke-width:1.7;
    stroke-linecap:round;
    stroke-linejoin:round;
}

.resumo-item span {
    display:block;
    margin-bottom:5px;
    color:#8eb5dc;
    font-size:12px;
}

.resumo-item strong {
    font-size:18px;
}

.resumo-item small {
    display:block;
    margin-top:5px;
    color:#6f9bc7;
    font-size:10px;
}

/* =========================
   PAINEL INFERIOR
========================= */
.painel-inferior {
    display:grid;
    grid-template-columns:minmax(0,2fr) minmax(280px,.9fr);
    gap:18px;
}

.ultimas-vendas,
.estoque-baixo {
    overflow:hidden;
}

.bloco-titulo {
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:15px;
    padding:22px;
    border-bottom:1px solid var(--borda);
}

.bloco-titulo h3 {
    font-size:17px;
}

.bloco-titulo p {
    margin-top:8px;
    color:var(--texto-fraco);
    font-size:13px;
}

.ver-todas {
    color:var(--azul-claro);
    font-size:12px;
    font-weight:bold;
}

/* =========================
   TABELA DE VENDAS
========================= */
.tabela-wrap {
    overflow-x:auto;
}

table {
    width:100%;
    min-width:650px;
    border-collapse:collapse;
}

th,
td {
    padding:15px 18px;
    border-bottom:1px solid rgba(51,65,85,.75);
    text-align:left;
}

th {
    color:#8eb5dc;
    font-size:12px;
    font-weight:normal;
}

td {
    color:#b9d7f2;
    font-size:13px;
}

tbody tr:last-child td {
    border-bottom:none;
}

.venda-id {
    color:var(--branco);
    font-weight:bold;
}

.venda-data {
    display:block;
    margin-top:5px;
    color:#6f9bc7;
    font-size:10px;
}

.venda-total {
    color:var(--branco);
    font-weight:bold;
}

/* =========================
   ESTOQUE BAIXO
========================= */
.alerta-contador {
    padding:6px 9px;
    border:1px solid rgba(245,158,11,.25);
    border-radius:7px;
    background:rgba(245,158,11,.07);
    color:#fbbf24;
    font-size:11px;
    font-weight:bold;
}

.produto-baixo {
    display:flex;
    align-items:center;
    gap:12px;
    padding:17px 22px;
    border-bottom:1px solid rgba(51,65,85,.75);
}

.produto-baixo:last-child {
    border-bottom:none;
}

.produto-baixo .icone {
    flex:0 0 auto;
}

.produto-baixo-info {
    min-width:0;
    flex:1;
}

.produto-baixo-info strong {
    display:block;
    overflow:hidden;
    font-size:13px;
    text-overflow:ellipsis;
    white-space:nowrap;
}

.produto-baixo-info small {
    display:block;
    margin-top:5px;
    color:#6f9bc7;
    font-size:10px;
}

.produto-baixo-qtd {
    color:#fbbf24;
    font-size:16px;
    font-weight:bold;
    text-align:right;
}

.produto-baixo-qtd small {
    display:block;
    margin-top:4px;
    font-size:9px;
    font-weight:normal;
}

.vazio {
    padding:30px 22px;
    color:var(--texto-fraco);
    font-size:13px;
    text-align:center;
}

.rodape {
    margin-top:25px;
    color:#64748b;
    font-size:11px;
}

/* =========================
   RESPONSIVIDADE
========================= */
@media(max-width:1150px) {
    .indicadores {
        grid-template-columns:repeat(2,1fr);
    }

    .painel-principal,
    .painel-inferior {
        grid-template-columns:1fr;
    }
}

@media(max-width:800px) {
    .sidebar {
        position:static;
        width:100%;
        height:auto;
    }

    .layout {
        display:block;
    }

    .conteudo {
        width:100%;
        margin-left:0;
        padding:22px;
    }

    .menu {
        display:grid;
        grid-template-columns:repeat(2,1fr);
    }

    .acesso-rapido {
        display:none;
    }

    .resumo {
        grid-template-columns:1fr;
    }

    .resumo-item {
        border-right:none;
        border-bottom:1px solid var(--borda);
    }

    .resumo-item:last-child {
        border-bottom:none;
    }
}

@media(max-width:520px) {
    .indicadores,
    .menu {
        grid-template-columns:1fr;
    }

    .conteudo {
        padding:16px;
    }

    .topo h2 {
        font-size:30px;
    }

    .logo-iconflow {
        width:165px;
    }
}
/* Aviso apresentado apenas quando uma consulta ao MySQL falha. */
.aviso-dashboard {
    margin-bottom:24px;
    padding:14px 18px;
    border:1px solid rgba(245,158,11,.35);
    border-radius:10px;
    background:rgba(245,158,11,.08);
    color:#fcd34d;
    font-size:13px;
    line-height:1.5;
}
</style>
</head>

<body>
<div class="layout">

<aside class="sidebar">
    <div class="marca">
        <img src="img/logo-iconflow.png" alt="IconFlow - Gestão Integrada" class="logo-iconflow">
    </div>

    <div class="negocio">
        <strong>Meu negócio</strong>
        <span>Estoque · Clientes · Vendas</span>
    </div>

    <div class="menu-titulo">PRINCIPAL</div>

    <nav class="menu">
        <a href="index.php" class="ativo">
            <svg viewBox="0 0 24 24">
                <rect x="3" y="3" width="7" height="7" rx="1"/>
                <rect x="14" y="3" width="7" height="7" rx="1"/>
                <rect x="3" y="14" width="7" height="7" rx="1"/>
                <rect x="14" y="14" width="7" height="7" rx="1"/>
            </svg>
            Visão geral
        </a>

        <a href="pages/produtos.php">
            <svg viewBox="0 0 24 24">
                <path d="M21 8 12 3 3 8l9 5 9-5Z"/>
                <path d="M3 8v8l9 5 9-5V8"/>
                <path d="M12 13v8"/>
            </svg>
            Produtos
        </a>

        <a href="pages/clientes.php">
            <svg viewBox="0 0 24 24">
                <circle cx="9" cy="7" r="4"/>
                <path d="M2 21v-2a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v2"/>
                <path d="M17 11a4 4 0 0 1 5 4v6"/>
            </svg>
            Clientes
        </a>

        <a href="pages/vendas.php">
            <svg viewBox="0 0 24 24">
                <circle cx="9" cy="20" r="1"/>
                <circle cx="19" cy="20" r="1"/>
                <path d="M3 4h2l2.5 11h11l2-7H7"/>
            </svg>
            Nova venda
        </a>

        <a href="pages/lista_vendas.php">
            <svg viewBox="0 0 24 24">
                <path d="M6 3h12v18l-3-2-3 2-3-2-3 2Z"/>
                <path d="M9 8h6M9 12h6"/>
            </svg>
            Vendas realizadas
        </a>

        <a href="pages/movimentacoes.php">
            <svg viewBox="0 0 24 24">
                <path d="M20 7H5"/>
                <path d="m16 3 4 4-4 4"/>
                <path d="M4 17h15"/>
                <path d="m8 13-4 4 4 4"/>
            </svg>
            Movimentações
        </a>
    </nav>

    <div class="acesso-rapido">
        <div class="menu-titulo">ACESSO RÁPIDO</div>

        <nav class="menu">
            <a href="pages/cadastrar_produto.php">
                <svg viewBox="0 0 24 24">
                    <path d="M12 5v14M5 12h14"/>
                </svg>
                Novo produto
            </a>

            <a href="pages/cadastrar_cliente.php">
                <svg viewBox="0 0 24 24">
                    <path d="M12 5v14M5 12h14"/>
                </svg>
                Novo cliente
            </a>
        </nav>
    </div>

    <div class="sair">
        <nav class="menu">
            <a href="logout.php">
                <svg viewBox="0 0 24 24">
                    <path d="M10 17l5-5-5-5"/>
                    <path d="M15 12H3"/>
                    <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/>
                </svg>
                Sair
            </a>
        </nav>
    </div>
</aside>

<main class="conteudo">

<header class="topo">
    <div>
        <div class="eyebrow">SEU NEGÓCIO EM PERSPECTIVA</div>
        <h2>Visão geral</h2>
        <p>
            Olá, <?php echo escapar($nomeUsuario); ?>.
            Acompanhe os principais resultados e mantenha sua operação sob controle.
        </p>
    </div>
</header>

<?php if ($falhas): ?>
<div class="aviso-dashboard" role="alert">
    Não foi possível carregar alguns dados do painel. Atualize a página ou tente novamente mais tarde.
</div>
<?php endif; ?>

<section class="indicadores">
    <article class="card indicador destaque">
        <div class="indicador-topo">
            <span class="indicador-titulo">Faturamento total</span>
            <div class="icone">
                <svg viewBox="0 0 24 24">
                    <rect x="3" y="6" width="18" height="12" rx="2"/>
                    <circle cx="12" cy="12" r="3"/>
                </svg>
            </div>
        </div>

        <div class="indicador-valor">
            <?php echo isset($falhas['geral']) ? '—' : moeda($totalFaturado); ?>
        </div>

        <div class="indicador-info">
            <?php echo isset($falhas['geral']) ? '—' : $totalVendas; ?> venda(s) registrada(s)
        </div>
    </article>

    <article class="card indicador">
        <div class="indicador-topo">
            <span class="indicador-titulo">Produtos ativos</span>
            <div class="icone">
                <svg viewBox="0 0 24 24">
                    <path d="M21 8 12 3 3 8l9 5 9-5Z"/>
                    <path d="M3 8v8l9 5 9-5V8"/>
                    <path d="M12 13v8"/>
                </svg>
            </div>
        </div>

        <div class="indicador-valor">
            <?php echo isset($falhas['geral']) ? '—' : $totalProdutos; ?>
        </div>

        <div class="indicador-info">
            <?php echo isset($falhas['geral']) ? '—' : $totalUnidades; ?> unidade(s) em estoque
        </div>
    </article>

    <article class="card indicador">
        <div class="indicador-topo">
            <span class="indicador-titulo">Clientes ativos</span>
            <div class="icone">
                <svg viewBox="0 0 24 24">
                    <circle cx="9" cy="7" r="4"/>
                    <path d="M2 21v-2a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v2"/>
                    <path d="M17 11a4 4 0 0 1 5 4v6"/>
                </svg>
            </div>
        </div>

        <div class="indicador-valor">
            <?php echo isset($falhas['geral']) ? '—' : $totalClientes; ?>
        </div>

        <div class="indicador-info">
            <?php echo isset($falhas['clientes_com_compras']) ? '—' : $clientesComCompras; ?> cliente(s) com compras (inclui inativos)
        </div>
    </article>

    <article class="card indicador">
        <div class="indicador-topo">
            <span class="indicador-titulo">Ticket médio</span>
            <div class="icone">
                <svg viewBox="0 0 24 24">
                    <path d="M5 17 10 12l4 4 5-7"/>
                    <path d="M14 9h5v5"/>
                </svg>
            </div>
        </div>

        <div class="indicador-valor">
            <?php echo isset($falhas['geral']) ? '—' : moeda($ticketMedio); ?>
        </div>

        <div class="indicador-info">
            Valor médio por venda realizada
        </div>
    </article>
</section>

<section class="painel-principal">

    <article class="card grafico-card">
        <div class="card-cabecalho">
            <div>
                <div class="eyebrow">DESEMPENHO COMERCIAL</div>
                <h3>Evolução do faturamento</h3>
                <p class="card-subtitulo">
                    Faturamento registrado nos últimos 30 dias.
                </p>
            </div>
        </div>

        <div class="valor-grafico">
            <?php echo $graficoDisponivel ? moeda($totalUltimos30Dias) : '—'; ?>
        </div>

        <div class="grafico">
            <div class="grafico-linhas">
                <span></span>
                <span></span>
                <span></span>
                <span></span>
                <span></span>
            </div>

            <svg viewBox="0 0 100 100" preserveAspectRatio="none" aria-label="Gráfico de faturamento">
                <?php if ($graficoDisponivel): ?>
                <polyline points="<?php echo escapar($pontosSvg); ?>"></polyline>
                <?php endif; ?>
            </svg>

            <div class="datas-grafico">
                <span><?php echo date('d/m', strtotime($graficoDatas[0])); ?></span>
                <span><?php echo date('d/m', strtotime($graficoDatas[14])); ?></span>
                <span><?php echo date('d/m', strtotime($graficoDatas[29])); ?></span>
            </div>
        </div>

        <div class="legenda">
            <span></span>
            <?php echo $graficoDisponivel ? 'Faturamento diário (R$)' : 'Dados indisponíveis'; ?>
        </div>
    </article>

    <aside class="card mais-vendidos">
        <div class="card-cabecalho">
            <div>
                <div class="eyebrow">PRODUTOS EM DESTAQUE</div>
                <h3>Mais vendidos</h3>
                <p class="card-subtitulo">Ranking por unidades vendidas.</p>
            </div>
        </div>

        <?php
        $ranking = 1;
        $maiorQuantidade = 0;
        $produtosRanking = [];

        if ($produtosMaisVendidos) {
            while ($produto = $produtosMaisVendidos->fetch_assoc()) {
                $produtosRanking[] = $produto;
                $qtd = (int)$produto['quantidade_vendida'];

                if ($qtd > $maiorQuantidade) {
                    $maiorQuantidade = $qtd;
                }
            }
        }
        ?>

        <?php if (isset($falhas['ranking'])): ?>

            <div class="vazio">Dados dos produtos indisponíveis.</div>

        <?php elseif (count($produtosRanking) > 0): ?>

            <?php foreach ($produtosRanking as $produto): ?>

                <?php
                $quantidade = (int)$produto['quantidade_vendida'];
                $largura = $maiorQuantidade > 0
                    ? ($quantidade / $maiorQuantidade) * 100
                    : 0;
                ?>

                <div class="produto-ranking">
                    <div class="ranking-topo">
                        <div class="ranking-nome">
                            <span class="ranking-numero">
                                <?php echo str_pad((string)$ranking, 2, '0', STR_PAD_LEFT); ?>
                            </span>

                            <div>
                                <strong>
                                    <?php echo escapar($produto['nome']); ?>
                                </strong>

                                <small>
                                    <?php echo escapar($produto['sku']); ?>
                                    · Preço atual:
                                    <?php echo moeda((float)$produto['preco']); ?>
                                </small>
                            </div>
                        </div>

                        <div class="ranking-qtd">
                            <?php echo $quantidade; ?>
                            <small>un.</small>
                        </div>
                    </div>

                    <div class="barra">
                        <span style="width:<?php echo number_format($largura, 2, '.', ''); ?>%"></span>
                    </div>
                </div>

                <?php $ranking++; ?>

            <?php endforeach; ?>

        <?php else: ?>

            <div class="vazio">
                Nenhum produto vendido ainda.
            </div>

        <?php endif; ?>
    </aside>

</section>

<section class="card resumo">

    <div class="resumo-item">
        <svg viewBox="0 0 24 24">
            <path d="M6 3h12v18l-3-2-3 2-3-2-3 2Z"/>
            <path d="M9 8h6M9 12h6"/>
        </svg>

        <div>
            <span>Vendas realizadas</span>
            <strong><?php echo isset($falhas['geral']) ? '—' : $totalVendas; ?></strong>
        </div>
    </div>

    <div class="resumo-item">
        <svg viewBox="0 0 24 24">
            <path d="M20 7H5"/>
            <path d="m16 3 4 4-4 4"/>
            <path d="M4 17h15"/>
            <path d="m8 13-4 4 4 4"/>
        </svg>

        <div>
            <span>Movimentações registradas</span>
            <strong><?php echo isset($falhas['geral']) ? '—' : $totalMovimentacoes; ?></strong>
        </div>
    </div>

    <div class="resumo-item">
        <svg viewBox="0 0 24 24">
            <circle cx="9" cy="7" r="4"/>
            <path d="M2 21v-2a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v2"/>
        </svg>

        <div>
            <span>Cliente que mais comprou</span>

            <?php if (isset($falhas['cliente_top'])): ?>

                <strong>Dados indisponíveis</strong>

            <?php elseif ($clienteTop): ?>

                <strong>
                    <?php echo escapar($clienteTop['nome']); ?>
                </strong>

                <small>
                    <?php echo (int)$clienteTop['compras']; ?> compra(s)
                    ·
                    <?php echo moeda((float)$clienteTop['total_gasto']); ?>
                </small>

            <?php else: ?>

                <strong>Sem vendas</strong>

            <?php endif; ?>
        </div>
    </div>

</section>

<section class="painel-inferior">

    <article class="card ultimas-vendas">

        <div class="bloco-titulo">
            <div>
                <h3>Últimas vendas</h3>
                <p>Transações mais recentes do seu negócio.</p>
            </div>

            <a href="pages/lista_vendas.php" class="ver-todas">
                Ver todas →
            </a>
        </div>

        <div class="tabela-wrap">
            <table>
                <thead>
                    <tr>
                        <th>Venda / data</th>
                        <th>Cliente</th>
                        <th>Itens</th>
                        <th>Total</th>
                    </tr>
                </thead>

                <tbody>

                <?php if (isset($falhas['ultimas_vendas'])): ?>

                    <tr><td colspan="4" class="vazio">Dados das vendas indisponíveis.</td></tr>

                <?php elseif ($ultimasVendas && $ultimasVendas->num_rows > 0): ?>

                    <?php while ($venda = $ultimasVendas->fetch_assoc()): ?>

                        <tr>
                            <td>
                                <span class="venda-id">
                                    Venda <?php echo (int)$venda['id']; ?>
                                </span>

                                <span class="venda-data">
                                    <?php echo escapar(dataVenda($venda['data_venda'])); ?>
                                </span>
                            </td>

                            <td>
                                <?php echo escapar($venda['cliente']); ?>
                            </td>

                            <td>
                                <?php echo (int)$venda['itens']; ?> un.
                            </td>

                            <td class="venda-total">
                                <?php echo moeda((float)$venda['total']); ?>
                            </td>
                        </tr>

                    <?php endwhile; ?>

                <?php else: ?>

                    <tr>
                        <td colspan="4" class="vazio">
                            Nenhuma venda registrada.
                        </td>
                    </tr>

                <?php endif; ?>

                </tbody>
            </table>
        </div>

    </article>

    <aside class="card estoque-baixo">

        <div class="bloco-titulo">
            <div>
                <div class="eyebrow">ATENÇÃO À REPOSIÇÃO</div>
                <h3>Estoque baixo</h3>
            </div>

            <span class="alerta-contador">
                <?php echo isset($falhas['estoque_total']) ? '—' : $totalEstoqueBaixo; ?> produto(s)
            </span>
        </div>

        <?php if (isset($falhas['estoque_lista'])): ?>

            <div class="vazio">Dados de estoque indisponíveis.</div>

        <?php elseif ($produtosBaixo && $produtosBaixo->num_rows > 0): ?>

            <?php while ($produto = $produtosBaixo->fetch_assoc()): ?>

                <div class="produto-baixo">
                    <div class="icone">
                        <svg viewBox="0 0 24 24">
                            <path d="M21 8 12 3 3 8l9 5 9-5Z"/>
                            <path d="M3 8v8l9 5 9-5V8"/>
                            <path d="M12 13v8"/>
                        </svg>
                    </div>

                    <div class="produto-baixo-info">
                        <strong>
                            <?php echo escapar($produto['nome']); ?>
                        </strong>

                        <small>
                            <?php echo escapar($produto['sku']); ?>
                            · mínimo
                            <?php echo (int)$produto['estoque_minimo']; ?>
                        </small>
                    </div>

                    <div class="produto-baixo-qtd">
                        <?php echo (int)$produto['quantidade']; ?>
                        <small>unidades</small>
                    </div>
                </div>

            <?php endwhile; ?>

        <?php else: ?>

            <div class="vazio">
                Nenhum produto precisa de reposição no momento.
            </div>

        <?php endif; ?>

    </aside>

</section>

<footer class="rodape">
    IconFlow · Gestão de estoque, clientes e vendas
</footer>

</main>
</div>
</body>
</html>