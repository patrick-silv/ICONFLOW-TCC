<?php
include("../includes/proteger.php");
include("../includes/conexao.php");

function e($valor): string {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}

function moeda($valor): string {
    return "R$ " . number_format((float)$valor, 2, ",", ".");
}

function formatarData(?string $valor): string {
    if (empty($valor)) {
        return "Nenhuma";
    }

    $data = DateTimeImmutable::createFromFormat("!Y-m-d H:i:s", $valor);
    return $data ? $data->format("d/m/Y H:i") : "Data indisponível";
}

// Todas as consultas usam o identificador da conta autenticada.
$usuarioId = filter_var($_SESSION["usuario_id"] ?? null, FILTER_VALIDATE_INT);
if (!is_int($usuarioId) || $usuarioId <= 0) {
    http_response_code(403);
    exit("Sessão inválida. Inicie sessão novamente.");
}

// Resumo geral e paginação dos clientes compradores.
$resumo = ["clientes" => 0, "compras" => 0, "total" => 0, "ticket" => 0];
$clientes = [];
$mensagemErro = "";
$porPagina = 50;
$paginaInformada = filter_var($_GET["pagina"] ?? 1, FILTER_VALIDATE_INT);
$paginaAtual = ($paginaInformada !== false && $paginaInformada > 0) ? $paginaInformada : 1;
$totalPaginas = 1;
$deslocamento = 0;

try {
    $stmtResumo = $conn->prepare("
        SELECT
            COUNT(DISTINCT c.id) AS clientes,
            COUNT(*) AS compras,
            COALESCE(SUM(v.total), 0) AS total,
            COALESCE(AVG(v.total), 0) AS ticket
        FROM vendas v
        INNER JOIN clientes c ON c.id = v.cliente_id AND c.usuario_id = ?
        WHERE v.usuario_id = ?
    ");

    $stmtResumo->bind_param("ii", $usuarioId, $usuarioId);
    $stmtResumo->execute();
    $dadosResumo = $stmtResumo->get_result()->fetch_assoc();
    $stmtResumo->close();

    if ($dadosResumo === null) {
        throw new RuntimeException("Não foi possível consultar o resumo das compras.");
    }

    $resumo = $dadosResumo;

    $totalClientes = (int)$resumo["clientes"];
    $totalPaginas = 1 + intdiv(max(0, $totalClientes - 1), $porPagina);
    $paginaAtual = min($paginaAtual, $totalPaginas);
    $deslocamento = ($paginaAtual - 1) * $porPagina;

    // Mantém os valores agregados por cliente e limita o resultado apresentado.
    $sql = "
        SELECT
            c.id,
            c.nome,
            c.telefone,
            c.email,
            c.idade,
            c.genero,
            COUNT(v.id) AS compras,
            COALESCE(SUM(v.total), 0) AS total_gasto,
            COALESCE(AVG(v.total), 0) AS ticket_medio,
            MAX(v.data_venda) AS ultima_compra
        FROM clientes c
        INNER JOIN vendas v ON v.cliente_id = c.id AND v.usuario_id = ?
        WHERE c.usuario_id = ?
        GROUP BY
            c.id,
            c.nome,
            c.telefone,
            c.email,
            c.idade,
            c.genero
        ORDER BY total_gasto DESC, compras DESC, c.id ASC
        LIMIT ? OFFSET ?
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("iiii", $usuarioId, $usuarioId, $porPagina, $deslocamento);
    $stmt->execute();

    $resultado = $stmt->get_result();
    $clientes = $resultado->fetch_all(MYSQLI_ASSOC);

    $resultado->free();
    $stmt->close();

} catch (Throwable $erro) {
    error_log("IconFlow - clientes com compras: " . $erro->getMessage());
    $mensagemErro = "Não foi possível carregar os dados das compras. Tente novamente.";
}

// Obtém a inicial do utilizador sem cortar caracteres acentuados.
$nomeUsuario = (string)($_SESSION["nome"] ?? "Usuário");
preg_match('/^./u', trim($nomeUsuario), $letrasNome);
$primeiraLetra = $letrasNome[0] ?? "U";

$inicialUsuario = function_exists("mb_strtoupper")
    ? mb_strtoupper($primeiraLetra, "UTF-8")
    : strtr(strtoupper($primeiraLetra), [
        "á" => "Á", "à" => "À", "â" => "Â", "ã" => "Ã",
        "é" => "É", "ê" => "Ê", "í" => "Í",
        "ó" => "Ó", "ô" => "Ô", "õ" => "Õ",
        "ú" => "Ú", "ç" => "Ç"
    ]);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Clientes com compras | IconFlow</title>

<style>
:root {
    --fundo:#0f172a;
    --menu:#08111f;
    --card:#162033;
    --borda:#334155;
    --azul-claro:#38bdf8;
    --branco:#f8fafc;
    --fraco:#94a3b8;
}

* {
    margin:0;
    padding:0;
    box-sizing:border-box;
}

html {
    scrollbar-width:none;
}

html::-webkit-scrollbar,
body::-webkit-scrollbar {
    display:none;
}

body {
    min-height:100vh;
    background:var(--fundo);
    color:var(--branco);
    font-family:Arial, Helvetica, sans-serif;
}

a {
    color:inherit;
    text-decoration:none;
}

/* Estrutura principal */

.layout {
    display:flex;
    min-height:100vh;
}

.sidebar {
    position:fixed;
    width:250px;
    height:100vh;
    padding:28px 18px;
    background:var(--menu);
    border-right:1px solid var(--borda);
}

.logo {
    width:190px;
    margin:0 10px 30px;
}

.menu-titulo {
    margin:25px 14px 12px;
    color:var(--fraco);
    font-size:11px;
    font-weight:bold;
    letter-spacing:1.5px;
}

.menu {
    display:flex;
    flex-direction:column;
    gap:6px;
}

.menu a {
    padding:15px 14px;
    border-radius:10px;
    color:#a9c8e3;
}

.menu a:hover,
.menu a.ativo {
    background:rgba(56,189,248,.08);
    color:var(--azul-claro);
}

/* Área de conteúdo */

.area {
    width:calc(100% - 250px);
    margin-left:250px;
}

.topo {
    height:86px;
    display:flex;
    align-items:center;
    justify-content:space-between;
    padding:0 30px;
    border-bottom:1px solid var(--borda);
    background:#111c2f;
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
}

.conteudo {
    padding:34px 30px;
}

.cabecalho {
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:20px;
    margin-bottom:25px;
}

.cabecalho h1 {
    margin-bottom:8px;
    font-size:34px;
}

.cabecalho p {
    color:var(--fraco);
}

.btn {
    min-height:44px;
    display:inline-flex;
    align-items:center;
    padding:0 16px;
    border:1px solid #36516f;
    border-radius:9px;
    background:#16253b;
    font-weight:bold;
}

/* Indicadores */

.cards {
    display:grid;
    grid-template-columns:repeat(4,1fr);
    gap:15px;
    margin-bottom:24px;
}

.card {
    padding:20px;
    border:1px solid var(--borda);
    border-radius:14px;
    background:var(--card);
}

.card span {
    color:#8eb8df;
    font-size:12px;
}

.card strong {
    display:block;
    margin-top:15px;
    font-size:27px;
}

/* Listagem */

.painel {
    overflow:hidden;
    border:1px solid var(--borda);
    border-radius:14px;
    background:var(--card);
}

.painel-topo {
    padding:20px;
    border-bottom:1px solid var(--borda);
}

.painel-topo h3 {
    margin-bottom:5px;
}

.painel-topo p {
    color:var(--fraco);
    font-size:12px;
}

.tabela-wrap {
    overflow-x:auto;
}

table {
    width:100%;
    min-width:1050px;
    border-collapse:collapse;
}

th,
td {
    padding:15px 18px;
    border-bottom:1px solid var(--borda);
    text-align:left;
    font-size:13px;
}

th {
    background:#0a1323;
    color:#8eb9e4;
    font-size:11px;
}

.nome {
    color:white;
    font-weight:bold;
}

.nome:hover {
    color:var(--azul-claro);
}

.valor {
    color:white;
    font-weight:bold;
}

.vazio {
    padding:35px;
    color:var(--fraco);
    text-align:center;
}

.mensagem-erro {
    margin-bottom:20px;
    padding:14px 16px;
    border:1px solid rgba(239,68,68,.3);
    border-radius:10px;
    background:rgba(239,68,68,.1);
    color:#fca5a5;
}

/* Paginação */

.rodape-paginacao {
    display:flex;
    justify-content:space-between;
    align-items:center;
    flex-wrap:wrap;
    gap:12px;
    padding:18px 20px;
    border-top:1px solid var(--borda);
    color:var(--fraco);
    font-size:12px;
}

.paginacao {
    display:flex;
    align-items:center;
    flex-wrap:wrap;
    gap:10px;
}

.paginacao a {
    display:inline-flex;
    align-items:center;
    justify-content:center;
    min-height:36px;
    padding:0 12px;
    border:1px solid #36516f;
    border-radius:8px;
    background:#16253b;
    color:var(--branco);
}

.paginacao a:hover {
    border-color:var(--azul-claro);
    color:var(--azul-claro);
}

.paginacao a:focus-visible,
.btn:focus-visible,
.menu a:focus-visible,
.nome:focus-visible {
    outline:2px solid var(--azul-claro);
    outline-offset:3px;
}

/* Responsividade */

@media(max-width:1050px) {
    .cards {
        grid-template-columns:repeat(2,1fr);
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

    .cards {
        grid-template-columns:1fr;
    }

    .cabecalho {
        align-items:flex-start;
        flex-direction:column;
    }
}
</style>
</head>

<body>
<div class="layout">

<aside class="sidebar">
    <img src="../img/logo-iconflow.png" alt="IconFlow" class="logo">

    <div class="menu-titulo">PRINCIPAL</div>

    <nav class="menu">
        <a href="../index.php">Visão geral</a>
        <a href="produtos.php">Produtos</a>
        <a href="clientes.php" class="ativo">Clientes</a>
        <a href="vendas.php">Nova venda</a>
        <a href="lista_vendas.php">Vendas realizadas</a>
        <a href="movimentacoes.php">Movimentações</a>
    </nav>

    <div class="menu-titulo">CONTA</div>

    <nav class="menu">
        <a href="../logout.php">Sair</a>
    </nav>
</aside>

<div class="area">

<header class="topo">
    <span>Clientes / Clientes com compras</span>

    <div class="avatar">
        <?= e($inicialUsuario) ?>
    </div>
</header>

<main class="conteudo">

<section class="cabecalho">
    <div>
        <h1>Clientes com compras</h1>
        <p>Consulta dos clientes que já realizaram compras.</p>
    </div>

    <a href="clientes.php" class="btn">
        Voltar para clientes
    </a>
</section>

<?php if ($mensagemErro !== ""): ?>
    <div class="mensagem-erro" role="alert">
        <?= e($mensagemErro) ?>
    </div>
<?php endif; ?>

<section class="cards">
    <div class="card">
        <span>Clientes compradores</span>
        <strong><?= $mensagemErro === "" ? (int)$resumo["clientes"] : "—" ?></strong>
    </div>

    <div class="card">
        <span>Compras realizadas</span>
        <strong><?= $mensagemErro === "" ? (int)$resumo["compras"] : "—" ?></strong>
    </div>

    <div class="card">
        <span>Total movimentado</span>
        <strong><?= $mensagemErro === "" ? moeda($resumo["total"]) : "—" ?></strong>
    </div>

    <div class="card">
        <span>Ticket médio geral</span>
        <strong><?= $mensagemErro === "" ? moeda($resumo["ticket"]) : "—" ?></strong>
    </div>
</section>

<section class="painel">

<div class="painel-topo">
    <h3>Dados dos clientes compradores</h3>
    <p>Clique no nome para consultar os dados completos do cliente.</p>
</div>

<div class="tabela-wrap">

<table>
<thead>
<tr>
    <th>Cliente</th>
    <th>Contato</th>
    <th>Compras</th>
    <th>Total gasto</th>
    <th>Ticket médio</th>
    <th>Última compra</th>
</tr>
</thead>

<tbody>

<?php if ($mensagemErro !== ""): ?>

<tr>
    <td colspan="6" class="vazio">
        Não foi possível apresentar os dados das compras.
    </td>
</tr>

<?php elseif (!$clientes): ?>

<tr>
    <td colspan="6" class="vazio">
        Nenhum cliente realizou compras ainda.
    </td>
</tr>

<?php else: ?>

<?php foreach ($clientes as $cliente): ?>

<tr>
    <td>
        <a
            href="visualizar_cliente.php?id=<?= (int)$cliente["id"] ?>"
            class="nome"
        >
            <?= e($cliente["nome"]) ?>
        </a>
    </td>

    <td>
        <?= e($cliente["email"]) ?><br>
        <?= e($cliente["telefone"]) ?>
    </td>

    <td><?= (int)$cliente["compras"] ?></td>

    <td class="valor"><?= moeda($cliente["total_gasto"]) ?></td>

    <td><?= moeda($cliente["ticket_medio"]) ?></td>

    <td><?= e(formatarData($cliente["ultima_compra"])) ?></td>
</tr>

<?php endforeach; ?>

<?php endif; ?>

</tbody>
</table>

</div>

<?php if ($mensagemErro === "" && (int)$resumo["clientes"] > 0): ?>
<div class="rodape-paginacao">
    <span>
        <?= $deslocamento + 1 ?>
        a
        <?= $deslocamento + count($clientes) ?>
        de <?= (int)$resumo["clientes"] ?> clientes
    </span>

    <?php if ($totalPaginas > 1): ?>
    <nav class="paginacao" aria-label="Paginação dos clientes compradores">

        <?php if ($paginaAtual > 1): ?>
            <a href="clientes_com_compras.php?pagina=<?= $paginaAtual - 1 ?>" rel="prev">
                Anterior
            </a>
        <?php endif; ?>

        <span>Página <?= $paginaAtual ?> de <?= $totalPaginas ?></span>

        <?php if ($paginaAtual < $totalPaginas): ?>
            <a href="clientes_com_compras.php?pagina=<?= $paginaAtual + 1 ?>" rel="next">
                Próxima
            </a>
        <?php endif; ?>

    </nav>
    <?php endif; ?>
</div>
<?php endif; ?>

</section>

</main>
</div>
</div>
</body>
</html>
