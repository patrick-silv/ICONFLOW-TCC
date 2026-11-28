<?php
include("../includes/proteger.php");
include("../includes/conexao.php");

$usuarioId = (int)($_SESSION["usuario_id"] ?? 0);
if ($usuarioId <= 0) {
    http_response_code(403);
    exit("Sessão inválida. Inicie sessão novamente.");
}

function e($valor): string {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}

function moeda($valor): string {
    return "R$ " . number_format((float)$valor, 2, ",", ".");
}

function campoFiltro(string $nome): string {
    $valor = $_GET[$nome] ?? "";
    return is_string($valor) ? trim($valor) : "";
}

function dataValida(string $valor): bool {
    if (!preg_match('/^\d{4}-\d{2}-\d{2}$/D', $valor)) {
        return false;
    }

    $data = DateTimeImmutable::createFromFormat("!Y-m-d", $valor);
    return $data !== false && $data->format("Y-m-d") === $valor;
}

function formatarData(?string $valor): string {
    if (!$valor) {
        return "Data indisponível";
    }

    $data = DateTimeImmutable::createFromFormat("!Y-m-d H:i:s", $valor);
    return $data ? $data->format('d/m/Y \\à\\s H:i') : "Data indisponível";
}

function inicialNome(string $nome): string {
    if (preg_match('/^./u', trim($nome), $letras) !== 1) {
        return "U";
    }

    $inicial = $letras[0];
    return function_exists("mb_strtoupper")
        ? mb_strtoupper($inicial, "UTF-8")
        : strtr(strtoupper($inicial), [
            "á" => "Á", "à" => "À", "â" => "Â", "ã" => "Ã",
            "é" => "É", "ê" => "Ê", "í" => "Í", "ó" => "Ó",
            "ô" => "Ô", "õ" => "Õ", "ú" => "Ú", "ç" => "Ç"
        ]);
}

function urlPagina(int $pagina, array $filtros): string {
    $filtros["pagina"] = $pagina;
    return "lista_vendas.php?" . http_build_query($filtros);
}

$busca = campoFiltro("busca");
$dataInicio = campoFiltro("data_inicio");
$dataFim = campoFiltro("data_fim");

$mensagemFiltro = "";
$mensagemErro = "";

if ($dataInicio !== "" && !dataValida($dataInicio)) {
    $mensagemFiltro = "Informe uma data inicial válida.";
} elseif ($dataFim !== "" && !dataValida($dataFim)) {
    $mensagemFiltro = "Informe uma data final válida.";
} elseif ($dataInicio !== "" && $dataFim !== "" && $dataInicio > $dataFim) {
    $mensagemFiltro = "A data inicial não pode ser posterior à data final.";
}

$porPagina = 50;
$paginaInformada = filter_var($_GET["pagina"] ?? 1, FILTER_VALIDATE_INT);
$paginaAtual = is_int($paginaInformada) && $paginaInformada > 0 ? $paginaInformada : 1;
$totalPaginas = 1;
$totalEncontrado = 0;
$deslocamento = 0;

$resumo = [
    "total_vendas" => 0,
    "faturamento" => 0,
    "ticket_medio" => 0,
    "clientes_atendidos" => 0
];
$vendas = [];
$itensPorVenda = [];

$filtrosPagina = [];
if ($busca !== "") {
    $filtrosPagina["busca"] = $busca;
}
if ($dataInicio !== "") {
    $filtrosPagina["data_inicio"] = $dataInicio;
}
if ($dataFim !== "") {
    $filtrosPagina["data_fim"] = $dataFim;
}

try {
    // Os indicadores mantêm os totais gerais, independentemente dos filtros.
    $stmtResumo = $conn->prepare("
        SELECT
            COUNT(*) AS total_vendas,
            COALESCE(SUM(total), 0) AS faturamento,
            COALESCE(AVG(total), 0) AS ticket_medio,
            COUNT(DISTINCT cliente_id) AS clientes_atendidos
        FROM vendas
        WHERE usuario_id = ?
    ");
    $stmtResumo->bind_param("i", $usuarioId);
    $stmtResumo->execute();
    $resumo = $stmtResumo->get_result()->fetch_assoc() ?: $resumo;
    $stmtResumo->close();

    if ($mensagemFiltro === "") {
        // Os valores dos filtros nunca são concatenados diretamente no SQL.
        $condicoes = ["vendas.usuario_id = ?"];
        $tipos = "i";
        $parametros = [$usuarioId];

        if ($busca !== "") {
            $condicoes[] = "(clientes.nome LIKE ? OR clientes.email LIKE ? OR clientes.telefone LIKE ?)";
            $termo = "%" . $busca . "%";
            $tipos .= "sss";
            array_push($parametros, $termo, $termo, $termo);
        }
        if ($dataInicio !== "") {
            $condicoes[] = "vendas.data_venda >= ?";
            $tipos .= "s";
            $parametros[] = $dataInicio . " 00:00:00";
        }
        if ($dataFim !== "") {
            $condicoes[] = "vendas.data_venda <= ?";
            $tipos .= "s";
            $parametros[] = $dataFim . " 23:59:59";
        }

        $whereSql = $condicoes ? " WHERE " . implode(" AND ", $condicoes) : "";
        $origemSql = " FROM vendas INNER JOIN clientes ON vendas.cliente_id = clientes.id AND clientes.usuario_id = vendas.usuario_id";

        $stmtContagem = $conn->prepare("SELECT COUNT(*) AS total" . $origemSql . $whereSql);
        if ($tipos !== "") {
            $stmtContagem->bind_param($tipos, ...$parametros);
        }
        $stmtContagem->execute();
        $dadosContagem = $stmtContagem->get_result()->fetch_assoc();
        $totalEncontrado = (int)($dadosContagem["total"] ?? 0);
        $stmtContagem->close();

        $totalPaginas = 1 + intdiv(max(0, $totalEncontrado - 1), $porPagina);
        $paginaAtual = min($paginaAtual, $totalPaginas);
        $deslocamento = ($paginaAtual - 1) * $porPagina;

        $sqlVendas = "
            SELECT
                vendas.id,
                vendas.data_venda,
                vendas.total,
                clientes.nome AS nome_cliente,
                clientes.telefone,
                clientes.email,
                clientes.idade,
                clientes.genero
        " . $origemSql . $whereSql . "
            ORDER BY vendas.data_venda DESC, vendas.id DESC
            LIMIT ? OFFSET ?
        ";

        $stmtVendas = $conn->prepare($sqlVendas);
        $tiposPagina = $tipos . "ii";
        $parametrosPagina = array_merge($parametros, [$porPagina, $deslocamento]);
        $stmtVendas->bind_param($tiposPagina, ...$parametrosPagina);
        $stmtVendas->execute();
        $resultadoVendas = $stmtVendas->get_result();
        $vendas = $resultadoVendas->fetch_all(MYSQLI_ASSOC);
        $resultadoVendas->free();
        $stmtVendas->close();

        if ($vendas) {
            // Consulta os itens de todas as vendas da página numa única operação.
            $idsVendas = array_map('intval', array_column($vendas, "id"));
            $marcadores = implode(",", array_fill(0, count($idsVendas), "?"));
            $sqlItens = "
                SELECT
                    itens_venda.venda_id,
                    itens_venda.quantidade,
                    itens_venda.preco_unitario,
                    itens_venda.subtotal,
                    produtos.nome AS nome_produto,
                    produtos.sku
                FROM itens_venda
                INNER JOIN produtos ON itens_venda.produto_id = produtos.id
                    AND produtos.usuario_id = itens_venda.usuario_id
                INNER JOIN vendas ON vendas.id = itens_venda.venda_id
                    AND vendas.usuario_id = itens_venda.usuario_id
                WHERE itens_venda.usuario_id = ?
                    AND itens_venda.venda_id IN ($marcadores)
                ORDER BY itens_venda.venda_id, itens_venda.id ASC
            ";

            $stmtItens = $conn->prepare($sqlItens);
            $parametrosItens = array_merge([$usuarioId], $idsVendas);
            $stmtItens->bind_param(str_repeat("i", count($parametrosItens)), ...$parametrosItens);
            $stmtItens->execute();
            $resultadoItens = $stmtItens->get_result();

            while ($item = $resultadoItens->fetch_assoc()) {
                $itensPorVenda[(int)$item["venda_id"]][] = $item;
            }

            $resultadoItens->free();
            $stmtItens->close();
        }
    }
} catch (Throwable $erro) {
    error_log("IconFlow - listagem de vendas: " . $erro->getMessage());
    $mensagemErro = "Não foi possível carregar as vendas. Tente novamente.";
    $vendas = [];
    $totalEncontrado = 0;
}

$nomeUsuario = (string)($_SESSION["nome"] ?? "Usuário");
$inicialUsuario = inicialNome($nomeUsuario);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Vendas Realizadas | IconFlow</title>

<style>
:root {
    --fundo:#0f172a;
    --menu:#08111f;
    --superficie:#162033;
    --superficie-2:#111c2f;
    --campo:#0c1c31;
    --borda:#334155;
    --azul:#2563eb;
    --azul-claro:#38bdf8;
    --branco:#f8fafc;
    --texto:#cbd5e1;
    --texto-fraco:#94a3b8;
    --verde:#22c55e;
    --vermelho:#ef4444;
}

* {
    margin:0;
    padding:0;
    box-sizing:border-box;
}

html {
    color-scheme:dark;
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
    font-family:Arial, Helvetica, sans-serif;
    background:var(--fundo);
    color:var(--branco);
}

a {
    color:inherit;
    text-decoration:none;
}

button,
input {
    font:inherit;
}

button {
    cursor:pointer;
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
    inset:0 auto 0 0;
    width:250px;
    height:100vh;
    padding:28px 18px;
    overflow-y:auto;
    scrollbar-width:none;
    background:var(--menu);
    border-right:1px solid var(--borda);
}

.sidebar::-webkit-scrollbar {
    display:none;
}

.marca {
    padding:3px 10px 30px;
}

.logo {
    width:190px;
    max-width:100%;
    height:auto;
    display:block;
}

.negocio {
    margin-bottom:32px;
    padding:17px 14px;
    border:1px solid var(--borda);
    border-radius:12px;
    background:var(--superficie);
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

/* =========================
   MENU LATERAL
========================= */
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
    flex:0 0 auto;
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
    border-color:rgba(239,68,68,.25);
    background:rgba(239,68,68,.08);
    color:#fca5a5;
}

/* =========================
   ÁREA PRINCIPAL
========================= */
.area {
    width:calc(100% - 250px);
    margin-left:250px;
}

.barra-superior {
    height:86px;
    display:flex;
    align-items:center;
    justify-content:space-between;
    padding:0 30px;
    border-bottom:1px solid var(--borda);
    background:rgba(17,28,47,.96);
}

.breadcrumb {
    display:flex;
    align-items:center;
    gap:13px;
    color:#7ea8d0;
    font-size:13px;
}

.breadcrumb strong {
    color:var(--branco);
    font-weight:normal;
}

.avatar {
    width:38px;
    height:38px;
    display:flex;
    align-items:center;
    justify-content:center;
    border:1px solid #345176;
    border-radius:50%;
    background:#20395a;
    font-size:13px;
}

.conteudo {
    width:100%;
    max-width:1480px;
    margin:auto;
    padding:36px 30px;
}

/* =========================
   CABEÇALHO
========================= */
.cabecalho {
    margin-bottom:28px;
}

.eyebrow {
    margin-bottom:12px;
    color:#76a6d7;
    font-size:11px;
    font-weight:bold;
    letter-spacing:2px;
}

.cabecalho-linha {
    display:flex;
    align-items:flex-end;
    justify-content:space-between;
    gap:20px;
}

.cabecalho h1 {
    margin-bottom:9px;
    font-size:35px;
}

.cabecalho p {
    color:var(--texto-fraco);
    line-height:1.6;
}

/* =========================
   BOTÕES
========================= */
.btn {
    min-height:46px;
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:8px;
    padding:0 16px;
    border:1px solid transparent;
    border-radius:9px;
    color:white;
    font-weight:bold;
    cursor:pointer;
    transition:.2s;
}

.btn:hover {
    transform:translateY(-1px);
    filter:brightness(1.06);
}

.btn svg {
    width:17px;
    height:17px;
    fill:none;
    stroke:currentColor;
    stroke-width:2;
}

.btn-principal {
    background:linear-gradient(135deg,var(--azul),var(--azul-claro));
}

.btn-secundario {
    border-color:#36516f;
    background:#16253b;
    color:#d5e7fa;
}

/* =========================
   CARDS DE RESUMO
========================= */
.cards-resumo {
    display:grid;
    grid-template-columns:repeat(4,1fr);
    gap:16px;
    margin-bottom:24px;
}

.resumo {
    position:relative;
    min-height:125px;
    padding:19px;
    overflow:hidden;
    border:1px solid var(--borda);
    border-radius:14px;
    background:var(--superficie);
}

.resumo::before {
    content:"";
    position:absolute;
    inset:0 auto 0 0;
    width:3px;
    background:var(--azul);
}

.resumo:nth-child(2)::before {
    background:var(--azul-claro);
}

.resumo:nth-child(3)::before {
    background:#60a5fa;
}

.resumo:nth-child(4)::before {
    background:var(--verde);
}

.resumo-topo {
    display:flex;
    align-items:center;
    justify-content:space-between;
}

.resumo-label {
    color:var(--texto-fraco);
    font-size:12px;
}

.resumo-icone {
    width:38px;
    height:38px;
    display:flex;
    align-items:center;
    justify-content:center;
    border:1px solid var(--borda);
    border-radius:10px;
    background:rgba(15,23,42,.65);
    color:var(--azul-claro);
}

.resumo-icone svg {
    width:19px;
    height:19px;
    fill:none;
    stroke:currentColor;
    stroke-width:1.8;
    stroke-linecap:round;
    stroke-linejoin:round;
}

.resumo-numero {
    margin-top:14px;
    font-size:27px;
    font-weight:bold;
}

.resumo-numero.valor {
    font-size:24px;
}

/* =========================
   FILTROS
========================= */
.filtros-card {
    margin-bottom:24px;
    padding:20px;
    border:1px solid var(--borda);
    border-radius:14px;
    background:var(--superficie);
}

.filtros-titulo {
    margin-bottom:16px;
}

.filtros-titulo strong {
    display:block;
    margin-bottom:4px;
    font-size:14px;
}

.filtros-titulo span {
    color:var(--texto-fraco);
    font-size:11px;
}

.filtros {
    display:grid;
    grid-template-columns:2fr 1fr 1fr auto;
    align-items:end;
    gap:12px;
}

.campo label {
    display:block;
    margin-bottom:7px;
    color:#abc8e3;
    font-size:11px;
    font-weight:bold;
}

.controle {
    width:100%;
    height:47px;
    padding:0 13px;
    border:1px solid #315475;
    border-radius:9px;
    outline:none;
    background:var(--campo);
    color:var(--branco);
}

.controle::placeholder {
    color:#64748b;
}

.controle:focus {
    border-color:var(--azul-claro);
    box-shadow:0 0 0 3px rgba(56,189,248,.08);
}

.filtro-acoes {
    display:flex;
    gap:8px;
}

/* =========================
   LISTAGEM DE VENDAS
========================= */
.lista-info {
    display:flex;
    align-items:center;
    justify-content:space-between;
    margin-bottom:14px;
}

.lista-info strong {
    font-size:15px;
}

.lista-info span {
    color:var(--texto-fraco);
    font-size:11px;
}

.vendas-lista {
    display:flex;
    flex-direction:column;
    gap:18px;
}

.venda-card {
    overflow:hidden;
    border:1px solid var(--borda);
    border-radius:15px;
    background:var(--superficie);
}

.venda-topo {
    min-height:78px;
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:20px;
    padding:18px 21px;
    border-bottom:1px solid var(--borda);
}

.venda-identificacao {
    display:flex;
    align-items:center;
    gap:13px;
}

.venda-icone {
    width:42px;
    height:42px;
    display:flex;
    align-items:center;
    justify-content:center;
    border:1px solid #365b7d;
    border-radius:10px;
    background:#1e3855;
    color:#8fc5f3;
}

.venda-icone svg {
    width:20px;
    height:20px;
    fill:none;
    stroke:currentColor;
    stroke-width:1.8;
}

.venda-numero {
    margin-bottom:4px;
    font-size:17px;
    font-weight:bold;
}

.venda-data {
    color:var(--texto-fraco);
    font-size:11px;
}

.venda-total {
    text-align:right;
}

.venda-total span {
    display:block;
    margin-bottom:4px;
    color:var(--texto-fraco);
    font-size:10px;
}

.venda-total strong {
    color:#7dd3fc;
    font-size:20px;
}

.venda-conteudo {
    padding:20px 21px 21px;
}

/* =========================
   DADOS DO CLIENTE
========================= */
.cliente-area {
    margin-bottom:20px;
}

.secao-titulo {
    margin-bottom:12px;
    color:#a9c8e3;
    font-size:11px;
    font-weight:bold;
    letter-spacing:1px;
}

.cliente-grid {
    display:grid;
    grid-template-columns:2fr 1.3fr 2fr .7fr 1fr;
    gap:10px;
}

.cliente-item {
    min-width:0;
    padding:12px 13px;
    border:1px solid rgba(51,65,85,.8);
    border-radius:9px;
    background:rgba(12,28,49,.6);
}

.cliente-item span {
    display:block;
    margin-bottom:5px;
    color:var(--texto-fraco);
    font-size:9px;
    text-transform:uppercase;
    letter-spacing:.6px;
}

.cliente-item strong {
    display:block;
    overflow:hidden;
    color:#e2edf8;
    font-size:12px;
    font-weight:normal;
    text-overflow:ellipsis;
    white-space:nowrap;
}

/* =========================
   TABELA DE ITENS
========================= */
.table-wrap {
    overflow-x:auto;
    scrollbar-width:none;
    border:1px solid var(--borda);
    border-radius:10px;
}

.table-wrap::-webkit-scrollbar {
    display:none;
}

table {
    width:100%;
    min-width:760px;
    border-collapse:collapse;
}

thead th {
    padding:12px 14px;
    border-bottom:1px solid var(--borda);
    background:#0a1323;
    color:#9ebbd6;
    font-size:10px;
    text-align:left;
}

tbody td {
    padding:13px 14px;
    border-bottom:1px solid rgba(51,65,85,.7);
    color:#dce8f5;
    font-size:12px;
}

tbody tr:last-child td {
    border-bottom:none;
}

tbody tr:hover td {
    background:rgba(56,189,248,.025);
}

.produto-nome {
    color:var(--branco);
    font-weight:bold;
}

.sku {
    color:#84b7e2;
    font-family:monospace;
    font-size:11px;
}

.valor {
    white-space:nowrap;
}

.subtotal {
    color:#93c5fd;
    font-weight:bold;
}

.vazio {
    padding:55px 20px;
    border:1px solid var(--borda);
    border-radius:14px;
    background:var(--superficie);
    color:var(--texto-fraco);
    text-align:center;
}

.rodape {
    margin-top:24px;
    color:#64748b;
    font-size:11px;
}

/* =========================
   RESPONSIVIDADE
========================= */
@media(max-width:1200px) {
    .cards-resumo {
        grid-template-columns:repeat(2,1fr);
    }

    .cliente-grid {
        grid-template-columns:repeat(2,1fr);
    }

    .filtros {
        grid-template-columns:repeat(2,1fr);
    }

    .filtro-acoes {
        grid-column:1 / -1;
    }
}

@media(max-width:850px) {
    .layout {
        display:block;
    }

    .sidebar {
        position:static;
        width:100%;
        height:auto;
    }

    .area {
        width:100%;
        margin-left:0;
    }

    .menu {
        display:grid;
        grid-template-columns:repeat(2,1fr);
    }
}

@media(max-width:650px) {
    .conteudo {
        padding:25px 16px;
    }

    .cabecalho-linha {
        flex-direction:column;
        align-items:flex-start;
    }

    .cards-resumo,
    .cliente-grid,
    .filtros,
    .menu {
        grid-template-columns:1fr;
    }

    .venda-topo {
        align-items:flex-start;
        flex-direction:column;
    }

    .venda-total {
        text-align:left;
    }

    .filtro-acoes {
        flex-direction:column;
    }

    .filtro-acoes .btn {
        width:100%;
    }

    .logo {
        width:160px;
    }
}

/* Mensagens e paginação */
.mensagem-erro {
    margin-bottom: 20px;
    padding: 14px 16px;
    border: 1px solid rgba(239,68,68,.3);
    border-radius: 10px;
    background: rgba(239,68,68,.1);
    color: #fca5a5;
    font-size: 13px;
}
.paginacao {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    margin-top: 20px;
    color: var(--texto-fraco);
    font-size: 12px;
}
.paginacao-links {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
}
.paginacao-links a {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 38px;
    padding: 0 14px;
    border: 1px solid #36516f;
    border-radius: 8px;
    background: var(--superficie);
    color: var(--branco);
}
.paginacao-links a:hover { border-color: var(--azul-claro); }
.paginacao-links a:focus-visible,
.btn:focus-visible,
.menu a:focus-visible { outline: 2px solid var(--azul-claro); outline-offset: 3px; }
</style>
</head>

<body>
<div class="layout">

<aside class="sidebar">
    <div class="marca">
        <img
            src="../img/logo-iconflow.png"
            alt="IconFlow - Gestão Integrada"
            class="logo"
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

        <a href="clientes.php">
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

        <a href="lista_vendas.php" class="ativo">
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
        <span>Workspace</span>
        <span>/</span>
        <strong>Vendas realizadas</strong>
    </div>

    <div
        class="avatar"
        title="<?php echo e($nomeUsuario); ?>"
    >
        <?php echo e($inicialUsuario); ?>
    </div>
</header>

<main class="conteudo">

<section class="cabecalho">
    <div class="eyebrow">GESTÃO DE VENDAS</div>

    <div class="cabecalho-linha">
        <div>
            <h1>Vendas realizadas</h1>

            <p>
                Consulte o histórico de vendas,
                clientes e produtos comercializados.
            </p>
        </div>

        <a
            href="vendas.php"
            class="btn btn-principal"
        >
            <svg viewBox="0 0 24 24">
                <path d="M12 5v14"/>
                <path d="M5 12h14"/>
            </svg>
            Nova venda
        </a>
    </div>
</section>

<?php if ($mensagemFiltro !== "" || $mensagemErro !== ""): ?>
    <div class="mensagem-erro" role="alert">
        <?php echo e($mensagemFiltro !== "" ? $mensagemFiltro : $mensagemErro); ?>
    </div>
<?php endif; ?>

<section class="cards-resumo">
    <article class="resumo">
        <div class="resumo-topo">
            <span class="resumo-label">Total de vendas</span>

            <div class="resumo-icone">
                <svg viewBox="0 0 24 24">
                    <path d="M6 3h12v18l-3-2-3 2-3-2-3 2Z"/>
                </svg>
            </div>
        </div>

        <div class="resumo-numero">
            <?php echo $mensagemErro === "" ? (int)$resumo["total_vendas"] : "—"; ?>
        </div>
    </article>

    <article class="resumo">
        <div class="resumo-topo">
            <span class="resumo-label">Faturamento total</span>

            <div class="resumo-icone">
                <svg viewBox="0 0 24 24">
                    <circle cx="12" cy="12" r="9"/>
                    <path d="M8 12h8"/>
                </svg>
            </div>
        </div>

        <div class="resumo-numero valor">
            <?php echo $mensagemErro === "" ? moeda($resumo["faturamento"]) : "—"; ?>
        </div>
    </article>

    <article class="resumo">
        <div class="resumo-topo">
            <span class="resumo-label">Ticket médio</span>

            <div class="resumo-icone">
                <svg viewBox="0 0 24 24">
                    <path d="M4 18V9"/>
                    <path d="M10 18V5"/>
                    <path d="M16 18v-6"/>
                    <path d="M22 18H2"/>
                </svg>
            </div>
        </div>

        <div class="resumo-numero valor">
            <?php echo $mensagemErro === "" ? moeda($resumo["ticket_medio"]) : "—"; ?>
        </div>
    </article>

    <article class="resumo">
        <div class="resumo-topo">
            <span class="resumo-label">Clientes atendidos</span>

            <div class="resumo-icone">
                <svg viewBox="0 0 24 24">
                    <circle cx="9" cy="7" r="4"/>
                    <path d="M2 21v-2a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v2"/>
                </svg>
            </div>
        </div>

        <div class="resumo-numero">
            <?php echo $mensagemErro === "" ? (int)$resumo["clientes_atendidos"] : "—"; ?>
        </div>
    </article>
</section>

<section class="filtros-card">
    <div class="filtros-titulo">
        <strong>Filtrar vendas</strong>
        <span>
            Localize vendas por cliente,
            telefone, e-mail ou período.
        </span>
    </div>

    <form
        method="GET"
        class="filtros"
    >
        <div class="campo">
            <label for="busca">
                Buscar cliente
            </label>

            <input
                class="controle"
                type="text"
                id="busca"
                name="busca"
                placeholder="Nome, telefone ou e-mail..."
                value="<?php echo e($busca); ?>"
            >
        </div>

        <div class="campo">
            <label for="data_inicio">
                Data inicial
            </label>

            <input
                class="controle"
                type="date"
                id="data_inicio"
                name="data_inicio"
                value="<?php echo e($dataInicio); ?>"
            >
        </div>

        <div class="campo">
            <label for="data_fim">
                Data final
            </label>

            <input
                class="controle"
                type="date"
                id="data_fim"
                name="data_fim"
                value="<?php echo e($dataFim); ?>"
            >
        </div>

        <div class="filtro-acoes">
            <a
                href="lista_vendas.php"
                class="btn btn-secundario"
            >
                Limpar
            </a>

            <button
                type="submit"
                class="btn btn-principal"
            >
                Filtrar
            </button>
        </div>
    </form>
</section>

<div class="lista-info">
    <strong>Histórico de vendas</strong>

    <span>
        <?php echo $mensagemErro === "" && $mensagemFiltro === "" ? $totalEncontrado : "—"; ?>
        venda(s) encontrada(s)
    </span>
</div>

<?php if (!$vendas): ?>

    <div class="vazio">
        <?php echo $mensagemErro !== "" ? "Não foi possível apresentar as vendas." : ($mensagemFiltro !== "" ? "Corrija os filtros para consultar as vendas." : "Nenhuma venda encontrada."); ?>
    </div>

<?php else: ?>

<section class="vendas-lista">

<?php foreach ($vendas as $venda): ?>

    <article class="venda-card">

        <div class="venda-topo">
            <div class="venda-identificacao">
                <div class="venda-icone">
                    <svg viewBox="0 0 24 24">
                        <path d="M6 3h12v18l-3-2-3 2-3-2-3 2Z"/>
                        <path d="M9 8h6M9 12h6"/>
                    </svg>
                </div>

                <div>
                    <div class="venda-numero">
                        Venda realizada
                    </div>

                    <div class="venda-data">
                        <?php echo e(formatarData($venda["data_venda"])); ?>
                    </div>
                </div>
            </div>

            <div class="venda-total">
                <span>TOTAL DA VENDA</span>

                <strong>
                    <?php echo moeda($venda["total"]); ?>
                </strong>
            </div>
        </div>

        <div class="venda-conteudo">

            <div class="cliente-area">
                <div class="secao-titulo">
                    DADOS DO CLIENTE
                </div>

                <div class="cliente-grid">
                    <div class="cliente-item">
                        <span>Cliente</span>
                        <strong>
                            <?php echo e($venda["nome_cliente"]); ?>
                        </strong>
                    </div>

                    <div class="cliente-item">
                        <span>Telefone</span>
                        <strong>
                            <?php echo e($venda["telefone"]); ?>
                        </strong>
                    </div>

                    <div class="cliente-item">
                        <span>E-mail</span>
                        <strong
                            title="<?php echo e($venda["email"]); ?>"
                        >
                            <?php echo e($venda["email"]); ?>
                        </strong>
                    </div>

                    <div class="cliente-item">
                        <span>Idade</span>
                        <strong>
                            <?php echo (int)$venda["idade"]; ?>
                        </strong>
                    </div>

                    <div class="cliente-item">
                        <span>Gênero</span>
                        <strong>
                            <?php echo e($venda["genero"]); ?>
                        </strong>
                    </div>
                </div>
            </div>

            <div class="secao-titulo">
                ITENS DA VENDA
            </div>

            <div class="table-wrap">
                <table>
                    <thead>
                        <tr>
                            <th>Produto</th>
                            <th>SKU</th>
                            <th>Quantidade</th>
                            <th>Preço unitário</th>
                            <th>Subtotal</th>
                        </tr>
                    </thead>

                    <tbody>

                    <?php $itens = $itensPorVenda[(int)$venda["id"]] ?? []; ?>
                    <?php if (!$itens): ?>
                        <tr><td colspan="5">Nenhum item encontrado para esta venda.</td></tr>
                    <?php else: ?>
                    <?php foreach ($itens as $item): ?>

                    <tr>
                            <td>
                                <span class="produto-nome">
                                    <?php echo e($item["nome_produto"]); ?>
                                </span>
                            </td>

                            <td>
                                <span class="sku">
                                    <?php echo e($item["sku"]); ?>
                                </span>
                            </td>

                            <td>
                                <?php echo (int)$item["quantidade"]; ?>
                            </td>

                            <td class="valor">
                                <?php echo moeda($item["preco_unitario"]); ?>
                            </td>

                            <td class="valor subtotal">
                                <?php echo moeda($item["subtotal"]); ?>
                            </td>
                        </tr>

                    <?php endforeach; ?>
                    <?php endif; ?>

                    </tbody>
                </table>
            </div>

        </div>

    </article>

<?php endforeach; ?>

</section>

<?php endif; ?>


<?php if ($mensagemFiltro === "" && $mensagemErro === "" && $totalEncontrado > 0): ?>
    <nav class="paginacao" aria-label="Paginação das vendas">
        <span>
            <?php echo $deslocamento + 1; ?> a
            <?php echo $deslocamento + count($vendas); ?> de
            <?php echo $totalEncontrado; ?> vendas
        </span>

        <?php if ($totalPaginas > 1): ?>
            <div class="paginacao-links">
                <?php if ($paginaAtual > 1): ?>
                    <a href="<?php echo e(urlPagina($paginaAtual - 1, $filtrosPagina)); ?>" rel="prev">Anterior</a>
                <?php endif; ?>

                <span>Página <?php echo $paginaAtual; ?> de <?php echo $totalPaginas; ?></span>

                <?php if ($paginaAtual < $totalPaginas): ?>
                    <a href="<?php echo e(urlPagina($paginaAtual + 1, $filtrosPagina)); ?>" rel="next">Próxima</a>
                <?php endif; ?>
            </div>
        <?php endif; ?>
    </nav>
<?php endif; ?>

<footer class="rodape">
    IconFlow · Histórico de vendas realizadas
</footer>

</main>
</div>
</div>

</body>
</html>
