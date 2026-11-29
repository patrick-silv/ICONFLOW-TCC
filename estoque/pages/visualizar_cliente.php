<?php
declare(strict_types=1);

include("../includes/proteger.php");
include("../includes/conexao.php");

function e($valor): string {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}

function moeda($valor): string {
    return "R$ " . number_format((float)$valor, 2, ",", ".");
}

function dataHora(?string $data): string {
    if (empty($data)) {
        return "Nenhuma";
    }

    $dataFormatada = DateTimeImmutable::createFromFormat("!Y-m-d H:i:s", $data);
    return $dataFormatada ? $dataFormatada->format("d/m/Y H:i") : "Data indisponível";
}

function inicialNome(string $nome): string {
    if (preg_match('/^./us', trim($nome), $letras) !== 1) {
        return "U";
    }

    $letra = $letras[0];
    if (function_exists("mb_strtoupper")) {
        return mb_strtoupper($letra, "UTF-8");
    }

    return strtr(strtoupper($letra), [
        "á" => "Á", "à" => "À", "â" => "Â", "ã" => "Ã",
        "é" => "É", "ê" => "Ê", "í" => "Í", "ó" => "Ó",
        "ô" => "Ô", "õ" => "Õ", "ú" => "Ú", "ç" => "Ç"
    ]);
}

$clienteId = filter_var($_GET["id"] ?? null, FILTER_VALIDATE_INT);
if (!is_int($clienteId) || $clienteId <= 0) {
    header("Location: clientes.php");
    exit;
}

$porPagina = 50;
$paginaInformada = filter_var($_GET["pagina"] ?? 1, FILTER_VALIDATE_INT);
$paginaAtual = is_int($paginaInformada) && $paginaInformada > 0 ? $paginaInformada : 1;
$totalPaginas = 1;
$deslocamento = 0;
$vendas = [];

try {
    $stmtCliente = $conn->prepare("
        SELECT id, nome, telefone, email, idade, genero, ativo
        FROM clientes
        WHERE id = ? AND usuario_id = ?
        LIMIT 1
    ");
    $stmtCliente->bind_param("ii", $clienteId, $usuarioId);
    $stmtCliente->execute();
    $cliente = $stmtCliente->get_result()->fetch_assoc();
    $stmtCliente->close();

    if (!$cliente) {
        header("Location: clientes.php");
        exit;
    }

    // Considera apenas as compras do cliente nesta conta.
    $stmtResumo = $conn->prepare("
        SELECT COUNT(*) AS compras,
               COALESCE(SUM(total), 0) AS total_gasto,
               MAX(data_venda) AS ultima_compra
        FROM vendas
        WHERE cliente_id = ? AND usuario_id = ?
    ");
    $stmtResumo->bind_param("ii", $clienteId, $usuarioId);
    $stmtResumo->execute();
    $resumo = $stmtResumo->get_result()->fetch_assoc();
    $stmtResumo->close();

    $totalCompras = (int)($resumo["compras"] ?? 0);
    $totalGasto = (float)($resumo["total_gasto"] ?? 0);
    $ultimaCompra = $resumo["ultima_compra"] ?? null;
    $ticketMedio = $totalCompras > 0 ? $totalGasto / $totalCompras : 0.0;

    $totalPaginas = 1 + intdiv(max(0, $totalCompras - 1), $porPagina);
    $paginaAtual = min($paginaAtual, $totalPaginas);
    $deslocamento = ($paginaAtual - 1) * $porPagina;

    // A tabela apresenta até 50 vendas sem alterar os indicadores gerais.
    $stmtVendas = $conn->prepare("
        SELECT v.id, v.data_venda, v.total,
               COUNT(DISTINCT iv.produto_id) AS tipos_itens,
               COALESCE(SUM(iv.quantidade), 0) AS unidades
        FROM vendas v
        LEFT JOIN itens_venda iv ON iv.venda_id = v.id AND iv.usuario_id = v.usuario_id
        WHERE v.cliente_id = ? AND v.usuario_id = ?
        GROUP BY v.id, v.data_venda, v.total
        ORDER BY v.data_venda DESC, v.id DESC
        LIMIT ? OFFSET ?
    ");
    $stmtVendas->bind_param("iiii", $clienteId, $usuarioId, $porPagina, $deslocamento);
    $stmtVendas->execute();
    $resultadoVendas = $stmtVendas->get_result();
    $vendas = $resultadoVendas->fetch_all(MYSQLI_ASSOC);
    $resultadoVendas->free();
    $stmtVendas->close();

} catch (Throwable $erro) {
    error_log("IconFlow - visualizar cliente: " . $erro->getMessage());
    http_response_code(500);
    exit("Não foi possível carregar os dados do cliente. Tente novamente mais tarde.");
}

$nomeCliente = trim((string)$cliente["nome"]);
$partesNome = preg_split('/\s+/u', $nomeCliente, -1, PREG_SPLIT_NO_EMPTY) ?: [];
$iniciais = inicialNome($partesNome[0] ?? "");
if (count($partesNome) > 1) {
    $iniciais .= inicialNome($partesNome[count($partesNome) - 1]);
}

$clienteAtivo = (int)$cliente["ativo"] === 1;
$nomeUsuario = (string)($_SESSION["nome"] ?? "Usuário");
$inicialUsuario = inicialNome($nomeUsuario);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Visualizar Cliente | IconFlow</title>
<style>
:root {
    --fundo: #0f172a;
    --menu: #08111f;
    --superficie: #162033;
    --campo: #0c1c31;
    --borda: #334155;
    --azul: #2563eb;
    --azul-claro: #38bdf8;
    --branco: #f8fafc;
    --texto: #cbd5e1;
    --fraco: #94a3b8;
    --verde: #22c55e;
    --verde-claro: #86efac;
    --vermelho: #ef4444;
}
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}
html {
    color-scheme: dark;
    scrollbar-width: none;
    -ms-overflow-style: none;
}
html::-webkit-scrollbar,
body::-webkit-scrollbar {
    width: 0;
    height: 0;
    display: none;
}
body {
    min-height: 100vh;
    overflow-y: auto;
    background: var(--fundo);
    color: var(--branco);
    font-family: Arial, Helvetica, sans-serif;
}
a {
    color: inherit;
    text-decoration: none;
}
svg {
    display: block;
}
.layout {
    min-height: 100vh;
    display: flex;
}
/* =========================
   MENU LATERAL
========================= */
.sidebar {
    position: fixed;
    inset: 0 auto 0 0;
    width: 250px;
    height: 100vh;
    padding: 30px 18px;
    overflow-y: auto;
    background: var(--menu);
    border-right: 1px solid var(--borda);
    scrollbar-width: none;
}
.sidebar::-webkit-scrollbar {
    display: none;
}
.marca {
    padding: 5px 14px 32px;
}
.logo-iconflow {
    width: 190px;
    max-width: 100%;
    height: auto;
    display: block;
}
.negocio {
    margin-bottom: 34px;
    padding: 17px 14px;
    border: 1px solid var(--borda);
    border-radius: 12px;
    background: var(--superficie);
}
.negocio strong {
    display: block;
    margin-bottom: 6px;
    font-size: 15px;
}
.negocio span {
    color: var(--fraco);
    font-size: 11px;
}
.menu-titulo {
    margin: 0 14px 12px;
    color: var(--fraco);
    font-size: 11px;
    font-weight: bold;
    letter-spacing: 1.8px;
}
.menu {
    display: flex;
    flex-direction: column;
    gap: 6px;
}
.menu a {
    min-height: 52px;
    display: flex;
    align-items: center;
    gap: 13px;
    padding: 0 14px;
    border: 1px solid transparent;
    border-radius: 11px;
    color: #a9c8e3;
    font-size: 15px;
    transition: .2s;
}
.menu a:hover,
.menu a.ativo {
    border-color: rgba(56, 189, 248, .25);
    background: rgba(56, 189, 248, .08);
    color: var(--azul-claro);
}
.menu a.ativo {
    border-left: 3px solid var(--azul-claro);
}
.menu svg {
    width: 20px;
    height: 20px;
    flex: 0 0 auto;
    fill: none;
    stroke: currentColor;
    stroke-width: 1.8;
    stroke-linecap: round;
    stroke-linejoin: round;
}
.acesso-rapido {
    margin-top: 32px;
}
.sair {
    margin-top: 30px;
}
.sair a:hover {
    border-color: rgba(239, 68, 68, .25);
    background: rgba(239, 68, 68, .08);
    color: #fca5a5;
}
/* =========================
   ÁREA PRINCIPAL
========================= */
.area {
    width: calc(100% - 250px);
    margin-left: 250px;
}
.barra-superior {
    height: 86px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 30px;
    border-bottom: 1px solid var(--borda);
    background: rgba(17, 28, 47, .95);
}
.breadcrumb {
    display: flex;
    align-items: center;
    gap: 12px;
    color: #7ea8d0;
    font-size: 13px;
}
.breadcrumb a:hover {
    color: var(--azul-claro);
}
.breadcrumb strong {
    color: var(--branco);
    font-weight: normal;
}
.avatar-usuario {
    width: 38px;
    height: 38px;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 1px solid #345176;
    border-radius: 50%;
    background: #20395a;
    font-size: 13px;
}
.conteudo {
    width: 100%;
    max-width: 1450px;
    margin: auto;
    padding: 34px 30px 40px;
}
/* =========================
   CABEÇALHO
========================= */
.cabecalho {
    display: flex;
    align-items: flex-end;
    justify-content: space-between;
    gap: 20px;
    margin-bottom: 28px;
}
.eyebrow {
    margin-bottom: 12px;
    color: #76a6d7;
    font-size: 11px;
    font-weight: bold;
    letter-spacing: 2px;
}
.cabecalho h1 {
    margin-bottom: 9px;
    font-size: 35px;
}
.cabecalho p {
    color: var(--fraco);
}
.acoes-topo {
    display: flex;
    gap: 10px;
}
.btn {
    min-height: 46px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 8px;
    padding: 0 16px;
    border: 1px solid transparent;
    border-radius: 9px;
    color: white;
    font-weight: bold;
    transition: .2s;
}
.btn:hover {
    transform: translateY(-1px);
    filter: brightness(1.07);
}
.btn svg {
    width: 17px;
    height: 17px;
    fill: none;
    stroke: currentColor;
    stroke-width: 1.9;
    stroke-linecap: round;
    stroke-linejoin: round;
}
.btn-principal {
    background: linear-gradient(135deg, var(--azul), var(--azul-claro));
}
.btn-secundario {
    border-color: #36516f;
    background: #16253b;
    color: #d5e7fa;
}
/* =========================
   PERFIL DO CLIENTE
========================= */
.perfil {
    display: flex;
    align-items: center;
    gap: 20px;
    margin-bottom: 24px;
    padding: 24px;
    border: 1px solid var(--borda);
    border-radius: 15px;
    background: var(--superficie);
}
.avatar-cliente {
    width: 72px;
    height: 72px;
    flex: 0 0 auto;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 1px solid #3c6388;
    border-radius: 50%;
    background: #203d61;
    color: #cbe8ff;
    font-size: 21px;
    font-weight: bold;
}
.perfil-dados {
    flex: 1;
}
.perfil-dados h2 {
    margin-bottom: 7px;
    font-size: 23px;
}
.perfil-dados p {
    color: var(--fraco);
    font-size: 13px;
}
.status {
    display: inline-flex;
    align-items: center;
    gap: 7px;
    padding: 7px 11px;
    border-radius: 999px;
    font-size: 11px;
    font-weight: bold;
}
.status::before {
    content: "";
    width: 7px;
    height: 7px;
    border-radius: 50%;
}
.status-ativo {
    border: 1px solid rgba(34, 197, 94, .25);
    background: rgba(34, 197, 94, .1);
    color: var(--verde-claro);
}
.status-ativo::before {
    background: var(--verde);
}
.status-inativo {
    border: 1px solid rgba(239, 68, 68, .25);
    background: rgba(239, 68, 68, .1);
    color: #fca5a5;
}
.status-inativo::before {
    background: var(--vermelho);
}
/* =========================
   DADOS CADASTRAIS
========================= */
.grid-principal {
    display: grid;
    grid-template-columns: minmax(0, 1.25fr) minmax(0, .75fr);
    gap: 20px;
    margin-bottom: 24px;
}
.card {
    overflow: hidden;
    border: 1px solid var(--borda);
    border-radius: 15px;
    background: var(--superficie);
}
.card-topo {
    padding: 19px 22px;
    border-bottom: 1px solid var(--borda);
}
.card-topo h3 {
    margin-bottom: 4px;
    font-size: 16px;
}
.card-topo p {
    color: var(--fraco);
    font-size: 11px;
}
.dados-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
}
.dado {
    min-height: 100px;
    padding: 20px 22px;
    border-right: 1px solid var(--borda);
    border-bottom: 1px solid var(--borda);
}
.dado:nth-child(2n) {
    border-right: none;
}
.dado:nth-last-child(-n+2) {
    border-bottom: none;
}
.dado-label {
    display: block;
    margin-bottom: 9px;
    color: #7fa9d0;
    font-size: 11px;
    font-weight: bold;
}
.dado-valor {
    color: var(--branco);
    font-size: 15px;
    word-break: break-word;
}
/* =========================
   RESUMO DE COMPRAS
========================= */
.resumo-lista {
    padding: 8px 22px;
}
.resumo-item {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    padding: 17px 0;
    border-bottom: 1px solid var(--borda);
}
.resumo-item:last-child {
    border-bottom: none;
}
.resumo-item span {
    color: var(--fraco);
    font-size: 12px;
}
.resumo-item strong {
    color: var(--branco);
    font-size: 15px;
}
/* =========================
   INDICADORES
========================= */
.indicadores {
    display: grid;
    grid-template-columns: repeat(4, 1fr);
    gap: 14px;
    margin-bottom: 24px;
}
.indicador {
    min-height: 130px;
    padding: 19px;
    border: 1px solid var(--borda);
    border-radius: 14px;
    background: var(--superficie);
}
.indicador span {
    display: block;
    margin-bottom: 18px;
    color: #8eb8df;
    font-size: 12px;
}
.indicador strong {
    display: block;
    color: var(--branco);
    font-size: 25px;
}
.indicador small {
    display: block;
    margin-top: 7px;
    color: #6f9bc7;
    font-size: 10px;
}
/* =========================
   HISTÓRICO DE COMPRAS
========================= */
.tabela-topo {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    padding: 19px 22px;
    border-bottom: 1px solid var(--borda);
}
.tabela-topo h3 {
    font-size: 16px;
}
.tabela-topo span {
    color: #6f9bc7;
    font-size: 11px;
}
.tabela-wrap {
    width: 100%;
    overflow-x: auto;
}
table {
    width: 100%;
    min-width: 720px;
    border-collapse: collapse;
}
th {
    padding: 14px 18px;
    border-bottom: 1px solid var(--borda);
    background: #0a1323;
    color: #8eb9e4;
    font-size: 11px;
    font-weight: normal;
    text-align: left;
}
td {
    padding: 16px 18px;
    border-bottom: 1px solid rgba(51, 65, 85, .75);
    color: #c5dff7;
    font-size: 13px;
}
tbody tr:last-child td {
    border-bottom: none;
}
tbody tr:hover td {
    background: rgba(56, 189, 248, .025);
}
.venda {
    color: var(--branco);
    font-weight: bold;
}
.valor-venda {
    color: var(--branco);
    font-weight: bold;
    white-space: nowrap;
}
.vazio {
    padding: 45px 20px;
    color: var(--fraco);
    text-align: center;
}
.rodape {
    padding: 24px 8px 0;
    color: #64748b;
    font-size: 11px;
}
/* =========================
   RESPONSIVIDADE
========================= */
@media (max-width: 1100px) {
    .grid-principal {
        grid-template-columns: 1fr;
    }
    .indicadores {
        grid-template-columns: repeat(2, 1fr);
    }
}
@media (max-width: 850px) {
    .layout {
        display: block;
    }
    .sidebar {
        position: static;
        width: 100%;
        height: auto;
    }
    .area {
        width: 100%;
        margin-left: 0;
    }
    .menu {
        display: grid;
        grid-template-columns: repeat(2, 1fr);
    }
    .acesso-rapido {
        display: none;
    }
    .cabecalho {
        align-items: flex-start;
        flex-direction: column;
    }
}
@media (max-width: 600px) {
    .conteudo {
        padding: 25px 16px;
    }
    .barra-superior {
        padding: 0 18px;
    }
    .menu,
    .indicadores,
    .dados-grid {
        grid-template-columns: 1fr;
    }
    .dado {
        border-right: none;
        border-bottom: 1px solid var(--borda);
    }
    .dado:last-child {
        border-bottom: none;
    }
    .perfil {
        align-items: flex-start;
        flex-direction: column;
    }
    .acoes-topo {
        width: 100%;
        flex-direction: column;
    }
    .acoes-topo .btn {
        width: 100%;
    }
    .logo-iconflow {
        width: 160px;
    }
}
.paginacao-historico {
    display:flex;
    align-items:center;
    justify-content:space-between;
    flex-wrap:wrap;
    gap:12px;
    padding:18px 22px;
    border-top:1px solid var(--borda);
    color:var(--fraco);
    font-size:12px;
}
.paginacao-historico .botoes-pagina {
    display:flex;
    align-items:center;
    gap:10px;
}
.paginacao-historico .btn {
    min-height:36px;
}
</style>
</head>
<body>
<div class="layout">
<aside class="sidebar">
    <div class="marca">
        <img
            src="../img/logo-iconflow.png"
            alt="IconFlow - Gestão Integrada"
            class="logo-iconflow"
        >
    </div>
    <div class="negocio">
        <strong>Meu negócio</strong>
        <span>Estoque · Clientes · Vendas</span>
    </div>
    <div class="menu-titulo">PRINCIPAL</div>
    <nav class="menu">
        <a href="../index.php">
            <svg viewBox="0 0 24 24">
                <rect x="3" y="3" width="7" height="7" rx="1"/>
                <rect x="14" y="3" width="7" height="7" rx="1"/>
                <rect x="3" y="14" width="7" height="7" rx="1"/>
                <rect x="14" y="14" width="7" height="7" rx="1"/>
            </svg>
            Visão geral
        </a>
        <a href="produtos.php">
            <svg viewBox="0 0 24 24">
                <path d="M21 8 12 3 3 8l9 5 9-5Z"/>
                <path d="M3 8v8l9 5 9-5V8"/>
                <path d="M12 13v8"/>
            </svg>
            Produtos
        </a>
        <a href="clientes.php" class="ativo">
            <svg viewBox="0 0 24 24">
                <circle cx="9" cy="7" r="4"/>
                <path d="M2 21v-2a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v2"/>
                <path d="M17 11a4 4 0 0 1 5 4v6"/>
            </svg>
            Clientes
        </a>
        <a href="vendas.php">
            <svg viewBox="0 0 24 24">
                <circle cx="9" cy="20" r="1"/>
                <circle cx="19" cy="20" r="1"/>
                <path d="M3 4h2l2.5 11h11l2-7H7"/>
            </svg>
            Nova venda
        </a>
        <a href="lista_vendas.php">
            <svg viewBox="0 0 24 24">
                <path d="M6 3h12v18l-3-2-3 2-3-2-3 2Z"/>
                <path d="M9 8h6M9 12h6"/>
            </svg>
            Vendas realizadas
        </a>
        <a href="movimentacoes.php">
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
            <a href="cadastrar_produto.php">
                <svg viewBox="0 0 24 24">
                    <path d="M12 5v14M5 12h14"/>
                </svg>
                Novo produto
            </a>
            <a href="cadastrar_cliente.php">
                <svg viewBox="0 0 24 24">
                    <path d="M12 5v14M5 12h14"/>
                </svg>
                Novo cliente
            </a>
        </nav>
    </div>
    <div class="sair">
        <nav class="menu">
            <a href="../logout.php">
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
<div class="area">
<header class="barra-superior">
    <div class="breadcrumb">
        <a href="clientes.php">Clientes</a>
        <span>/</span>
        <strong>Visualizar cliente</strong>
    </div>
    <div
        class="avatar-usuario"
        title="<?php echo e($nomeUsuario); ?>"
    >
        <?php echo e($inicialUsuario); ?>
    </div>
</header>
<main class="conteudo">
<section class="cabecalho">
    <div>
        <div class="eyebrow">DADOS DO CLIENTE</div>
        <h1>Visualizar cliente</h1>
        <p>Consulte os dados cadastrais e o relacionamento do cliente com o negócio.</p>
    </div>
    <div class="acoes-topo">
        <a href="clientes.php" class="btn btn-secundario">
            <svg viewBox="0 0 24 24">
                <path d="m15 18-6-6 6-6"/>
            </svg>
            Voltar
        </a>
        <a
            href="historico_cliente.php?id=<?php echo $clienteId; ?>"
            class="btn btn-secundario"
        >
            Histórico
        </a>
        <?php if ($clienteAtivo): ?>
            <a
                href="editar_cliente.php?id=<?php echo $clienteId; ?>"
                class="btn btn-principal"
            >
                Editar cliente
            </a>
        <?php endif; ?>
    </div>
</section>
<section class="perfil">
    <div class="avatar-cliente">
        <?php echo e($iniciais); ?>
    </div>
    <div class="perfil-dados">
        <h2><?php echo e($cliente["nome"]); ?></h2>
        <p>
            <?php echo e($cliente["email"]); ?>
            ·
            <?php echo e($cliente["telefone"]); ?>
        </p>
    </div>
    <span class="status <?php echo $clienteAtivo ? "status-ativo" : "status-inativo"; ?>">
        <?php echo $clienteAtivo ? "Ativo" : "Inativo"; ?>
    </span>
</section>
<section class="indicadores">
    <article class="indicador">
        <span>Compras realizadas</span>
        <strong><?php echo $totalCompras; ?></strong>
        <small>Total de vendas vinculadas ao cliente</small>
    </article>
    <article class="indicador">
        <span>Total gasto</span>
        <strong><?php echo moeda($totalGasto); ?></strong>
        <small>Soma de todas as compras</small>
    </article>
    <article class="indicador">
        <span>Ticket médio</span>
        <strong><?php echo moeda($ticketMedio); ?></strong>
        <small>Valor médio por compra</small>
    </article>
    <article class="indicador">
        <span>Última compra</span>
        <strong style="font-size:18px;">
            <?php echo dataHora($ultimaCompra); ?>
        </strong>
        <small>Compra mais recente registrada</small>
    </article>
</section>
<div class="grid-principal">
    <section class="card">
        <div class="card-topo">
            <h3>Informações cadastrais</h3>
            <p>Dados registrados no cadastro do cliente.</p>
        </div>
        <div class="dados-grid">
            <div class="dado">
                <span class="dado-label">Nome completo</span>
                <div class="dado-valor">
                    <?php echo e($cliente["nome"]); ?>
                </div>
            </div>
            <div class="dado">
                <span class="dado-label">Telefone</span>
                <div class="dado-valor">
                    <?php echo e($cliente["telefone"]); ?>
                </div>
            </div>
            <div class="dado">
                <span class="dado-label">E-mail</span>
                <div class="dado-valor">
                    <?php echo e($cliente["email"]); ?>
                </div>
            </div>
            <div class="dado">
                <span class="dado-label">Idade</span>
                <div class="dado-valor">
                    <?php echo (int)$cliente["idade"]; ?> anos
                </div>
            </div>
            <div class="dado">
                <span class="dado-label">Gênero</span>
                <div class="dado-valor">
                    <?php echo e($cliente["genero"]); ?>
                </div>
            </div>
            <div class="dado">
                <span class="dado-label">Situação</span>
                <div class="dado-valor">
                    <?php echo $clienteAtivo ? "Ativo" : "Inativo"; ?>
                </div>
            </div>
        </div>
    </section>
    <section class="card">
        <div class="card-topo">
            <h3>Resumo comercial</h3>
            <p>Resumo do relacionamento do cliente com o negócio.</p>
        </div>
        <div class="resumo-lista">
            <div class="resumo-item">
                <span>Compras</span>
                <strong><?php echo $totalCompras; ?></strong>
            </div>
            <div class="resumo-item">
                <span>Total gasto</span>
                <strong><?php echo moeda($totalGasto); ?></strong>
            </div>
            <div class="resumo-item">
                <span>Ticket médio</span>
                <strong><?php echo moeda($ticketMedio); ?></strong>
            </div>
            <div class="resumo-item">
                <span>Última compra</span>
                <strong><?php echo dataHora($ultimaCompra); ?></strong>
            </div>
        </div>
    </section>
</div>
<section class="card">
    <div class="tabela-topo">
        <h3>Compras do cliente</h3>
        <span>
            <?php echo $totalCompras; ?> compra(s) registrada(s)
        </span>
    </div>
    <div class="tabela-wrap">
        <table>
            <thead>
                <tr>
                    <th>Venda</th>
                    <th>Data</th>
                    <th>Produtos diferentes</th>
                    <th>Unidades</th>
                    <th>Total</th>
                </tr>
            </thead>
            <tbody>
            <?php if (count($vendas) === 0): ?>
                <tr>
                    <td colspan="5">
                        <div class="vazio">
                            Este cliente ainda não possui compras registradas.
                        </div>
                    </td>
                </tr>
            <?php else: ?>
                <?php foreach ($vendas as $venda): ?>
                    <tr>
                        <td>
                            <span class="venda">
                                Venda <?php echo (int)$venda["id"]; ?>
                            </span>
                        </td>
                        <td>
                            <?php echo dataHora($venda["data_venda"]); ?>
                        </td>
                        <td>
                            <?php echo (int)$venda["tipos_itens"]; ?>
                        </td>
                        <td>
                            <?php echo (int)$venda["unidades"]; ?>
                        </td>
                        <td class="valor-venda">
                            <?php echo moeda((float)$venda["total"]); ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <?php if ($totalPaginas > 1): ?>
    <nav class="paginacao-historico" aria-label="Paginação das compras do cliente">
        <span>
            Página <?php echo $paginaAtual; ?> de <?php echo $totalPaginas; ?>
        </span>
        <div class="botoes-pagina">
            <?php if ($paginaAtual > 1): ?>
            <a class="btn btn-secundario" rel="prev"
               href="visualizar_cliente.php?id=<?php echo $clienteId; ?>&amp;pagina=<?php echo $paginaAtual - 1; ?>">
                Anterior
            </a>
            <?php endif; ?>
            <?php if ($paginaAtual < $totalPaginas): ?>
            <a class="btn btn-secundario" rel="next"
               href="visualizar_cliente.php?id=<?php echo $clienteId; ?>&amp;pagina=<?php echo $paginaAtual + 1; ?>">
                Próxima
            </a>
            <?php endif; ?>
        </div>
    </nav>
    <?php endif; ?>
</section>
<footer class="rodape">
    IconFlow · Visualização de cliente
</footer>
</main>
</div>
</div>
</body>
</html>