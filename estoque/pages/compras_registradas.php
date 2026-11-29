<?php
include("../includes/proteger.php");
include("../includes/conexao.php");

$usuarioId = filter_var(
    $_SESSION["usuario_id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

if (!is_int($usuarioId)) {
    http_response_code(403);
    exit("Sessão inválida. Inicie sessão novamente.");
}

function e($valor): string {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}

function moeda($valor): string {
    return "R$ " . number_format((float)$valor, 2, ",", ".");
}

function formatarData(?string $valor): string {
    if (!$valor) {
        return "Data indisponível";
    }

    $data = DateTimeImmutable::createFromFormat("!Y-m-d H:i:s", $valor);
    return $data ? $data->format("d/m/Y H:i") : "Data indisponível";
}

// Mantém os indicadores gerais e limita a listagem a 50 vendas por página.
$resumo = ["compras" => 0, "clientes" => 0, "total" => 0, "ticket" => 0];
$vendas = [];
$mensagemErro = "";
$porPagina = 50;
$paginaInformada = filter_var($_GET["pagina"] ?? 1, FILTER_VALIDATE_INT);
$paginaAtual = (is_int($paginaInformada) && $paginaInformada > 0) ? $paginaInformada : 1;
$totalPaginas = 1;
$deslocamento = 0;

try {
    $stmtResumo = $conn->prepare("
        SELECT
            COUNT(*) AS compras,
            COUNT(DISTINCT v.cliente_id) AS clientes,
            COALESCE(SUM(v.total), 0) AS total,
            COALESCE(AVG(v.total), 0) AS ticket
        FROM vendas v
        INNER JOIN clientes c ON c.id = v.cliente_id AND c.usuario_id = v.usuario_id
        WHERE v.usuario_id = ?
    ");
    $stmtResumo->bind_param("i", $usuarioId);
    $stmtResumo->execute();
    $resultadoResumo = $stmtResumo->get_result();
    $dadosResumo = $resultadoResumo->fetch_assoc();
    $resultadoResumo->free();
    $stmtResumo->close();

    if (!$dadosResumo) {
        throw new RuntimeException("Não foi possível consultar o resumo das compras.");
    }

    $resumo = $dadosResumo;
    $totalCompras = (int)$resumo["compras"];
    $totalPaginas = 1 + intdiv(max(0, $totalCompras - 1), $porPagina);
    $paginaAtual = min($paginaAtual, $totalPaginas);
    $deslocamento = ($paginaAtual - 1) * $porPagina;

    // Consulta os produtos de cada venda sem carregar todo o histórico.
    $sql = "
        SELECT
            v.id,
            v.data_venda,
            v.total,
            c.id AS cliente_id,
            c.nome AS cliente,
            COALESCE(SUM(iv.quantidade), 0) AS unidades,
            GROUP_CONCAT(
                CONCAT(p.nome, ' - ', iv.quantidade, ' un.')
                ORDER BY p.nome
                SEPARATOR ', '
            ) AS produtos
        FROM vendas v
        INNER JOIN clientes c ON c.id = v.cliente_id AND c.usuario_id = v.usuario_id
        LEFT JOIN itens_venda iv ON iv.venda_id = v.id AND iv.usuario_id = v.usuario_id
        LEFT JOIN produtos p ON p.id = iv.produto_id AND p.usuario_id = v.usuario_id
        WHERE v.usuario_id = ?
        GROUP BY v.id, v.data_venda, v.total, c.id, c.nome
        ORDER BY v.data_venda DESC, v.id DESC
        LIMIT ? OFFSET ?
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("iii", $usuarioId, $porPagina, $deslocamento);
    $stmt->execute();

    $resultado = $stmt->get_result();
    $vendas = $resultado->fetch_all(MYSQLI_ASSOC);
    $resultado->free();
    $stmt->close();
} catch (Throwable $erro) {
    error_log("IconFlow - compras registadas: " . $erro->getMessage());
    $mensagemErro = "Não foi possível carregar as compras. Tente novamente.";
}

$nomeUsuario = (string)($_SESSION["nome"] ?? "Usuário");
preg_match('/^./u', trim($nomeUsuario), $letrasNome);
$primeiraLetra = $letrasNome[0] ?? "U";
$inicialUsuario = function_exists("mb_strtoupper")
    ? mb_strtoupper($primeiraLetra, "UTF-8")
    : strtr(strtoupper($primeiraLetra), [
        "á" => "Á", "à" => "À", "â" => "Â", "ã" => "Ã",
        "é" => "É", "ê" => "Ê", "í" => "Í", "ó" => "Ó",
        "ô" => "Ô", "õ" => "Õ", "ú" => "Ú", "ç" => "Ç"
    ]);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Compras registradas | IconFlow</title>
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
    min-width:1000px;
    border-collapse:collapse;
}
th,
td {
    padding:15px 18px;
    border-bottom:1px solid var(--borda);
    text-align:left;
    font-size:13px;
    vertical-align:top;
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
.produtos {
    max-width:430px;
    color:#cbd5e1;
    line-height:1.6;
}
.valor {
    color:white;
    font-weight:bold;
    white-space:nowrap;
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
    align-items:center;
    justify-content:space-between;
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
    min-height:36px;
    display:inline-flex;
    align-items:center;
    justify-content:center;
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
    <span>Clientes / Compras registradas</span>

    <div class="avatar">
        <?= e($inicialUsuario) ?>
    </div>
</header>

<main class="conteudo">

<section class="cabecalho">
    <div>
        <h1>Compras registradas</h1>
        <p>Consulta detalhada das compras realizadas pelos clientes.</p>
    </div>

    <a href="clientes.php" class="btn">Voltar para clientes</a>
</section>

<?php if ($mensagemErro !== ""): ?>
    <div class="mensagem-erro" role="alert"><?= e($mensagemErro) ?></div>
<?php endif; ?>

<section class="cards">
    <div class="card">
        <span>Compras registradas</span>
        <strong><?= $mensagemErro === "" ? (int)$resumo["compras"] : "—" ?></strong>
    </div>
    <div class="card">
        <span>Clientes compradores</span>
        <strong><?= $mensagemErro === "" ? (int)$resumo["clientes"] : "—" ?></strong>
    </div>
    <div class="card">
        <span>Valor total</span>
        <strong><?= $mensagemErro === "" ? moeda($resumo["total"]) : "—" ?></strong>
    </div>
    <div class="card">
        <span>Ticket médio</span>
        <strong><?= $mensagemErro === "" ? moeda($resumo["ticket"]) : "—" ?></strong>
    </div>
</section>

<section class="painel">
    <div class="painel-topo">
        <h3>Dados das compras</h3>
        <p>Esta tela é apenas para consulta das informações registradas.</p>
    </div>

    <div class="tabela-wrap">
        <table>
            <thead>
                <tr>
                    <th>Venda</th>
                    <th>Cliente</th>
                    <th>Data</th>
                    <th>Produtos e quantidades</th>
                    <th>Unidades</th>
                    <th>Valor total</th>
                </tr>
            </thead>
            <tbody>
            <?php if ($mensagemErro !== ""): ?>
                <tr>
                    <td colspan="6" class="vazio">Não foi possível apresentar os dados das compras.</td>
                </tr>
            <?php elseif (!$vendas): ?>
                <tr>
                    <td colspan="6" class="vazio">Nenhuma compra registrada.</td>
                </tr>
            <?php else: ?>
                <?php foreach ($vendas as $venda): ?>
                <tr>
                    <td><strong>Venda <?= (int)$venda["id"] ?></strong></td>
                    <td>
                        <a href="visualizar_cliente.php?id=<?= (int)$venda["cliente_id"] ?>" class="nome">
                            <?= e($venda["cliente"]) ?>
                        </a>
                    </td>
                    <td><?= e(formatarData($venda["data_venda"])) ?></td>
                    <td class="produtos"><?= e($venda["produtos"] ?? "Sem produtos registrados") ?></td>
                    <td><?= (int)$venda["unidades"] ?></td>
                    <td class="valor"><?= moeda($venda["total"]) ?></td>
                </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>

    <?php if ($mensagemErro === "" && (int)$resumo["compras"] > 0): ?>
    <div class="rodape-paginacao">
        <span>
            <?= $deslocamento + 1 ?> a <?= $deslocamento + count($vendas) ?>
            de <?= (int)$resumo["compras"] ?> compras
        </span>

        <?php if ($totalPaginas > 1): ?>
        <nav class="paginacao" aria-label="Paginação das compras">
            <?php if ($paginaAtual > 1): ?>
                <a href="compras_registradas.php?pagina=<?= $paginaAtual - 1 ?>" rel="prev">Anterior</a>
            <?php endif; ?>
            <span>Página <?= $paginaAtual ?> de <?= $totalPaginas ?></span>
            <?php if ($paginaAtual < $totalPaginas): ?>
                <a href="compras_registradas.php?pagina=<?= $paginaAtual + 1 ?>" rel="next">Próxima</a>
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
