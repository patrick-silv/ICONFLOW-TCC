
<?php
include("../includes/proteger.php");
include("../includes/conexao.php");

$usuarioId = filter_var($_SESSION["usuario_id"] ?? null, FILTER_VALIDATE_INT, [
    "options" => ["min_range" => 1]
]);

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
    if (empty($valor)) {
        return "Nenhuma";
    }

    $data = DateTimeImmutable::createFromFormat("!Y-m-d H:i:s", $valor);

    return $data ? $data->format("d/m/Y H:i") : "Nenhuma";
}

// Resumo e paginação dos clientes.
$resumo = [
    "total" => 0,
    "ativos" => 0,
    "inativos" => 0
];

$mensagemErro = "";
$resultado = null;
$porPagina = 50;

$paginaInformada = $_GET["pagina"] ?? 1;
$paginaValidada = filter_var($paginaInformada, FILTER_VALIDATE_INT);

$paginaAtual = ($paginaValidada !== false && $paginaValidada > 0)
    ? $paginaValidada
    : 1;

$totalPaginas = 1;
$deslocamento = 0;

try {
    $stmtResumo = $conn->prepare("
        SELECT
            COUNT(*) AS total,
            COALESCE(SUM(CASE WHEN ativo = 1 THEN 1 ELSE 0 END), 0) AS ativos,
            COALESCE(SUM(CASE WHEN ativo = 0 THEN 1 ELSE 0 END), 0) AS inativos
        FROM clientes
        WHERE usuario_id = ?
    ");
    $stmtResumo->bind_param("i", $usuarioId);
    $stmtResumo->execute();
    $resumo = $stmtResumo->get_result()->fetch_assoc() ?: $resumo;
    $stmtResumo->close();

    $totalClientes = (int)$resumo["total"];

    $totalPaginas = 1 + intdiv(
        max(0, $totalClientes - 1),
        $porPagina
    );

    $paginaAtual = min($paginaAtual, $totalPaginas);
    $deslocamento = ($paginaAtual - 1) * $porPagina;

    // Consulta os clientes e o respetivo histórico de compras.
    $sql = "
        SELECT
            c.id,
            c.nome,
            c.telefone,
            c.email,
            c.idade,
            c.genero,
            c.ativo,
            COUNT(v.id) AS compras,
            COALESCE(SUM(v.total), 0) AS total_gasto,
            MAX(v.data_venda) AS ultima_compra
        FROM clientes c
        LEFT JOIN vendas v ON v.cliente_id = c.id AND v.usuario_id = c.usuario_id
        WHERE c.usuario_id = ?
        GROUP BY
            c.id,
            c.nome,
            c.telefone,
            c.email,
            c.idade,
            c.genero,
            c.ativo
        ORDER BY c.nome ASC, c.id ASC
        LIMIT ? OFFSET ?
    ";

    $stmt = $conn->prepare($sql);
    $stmt->bind_param("iii", $usuarioId, $porPagina, $deslocamento);
    $stmt->execute();

    $resultado = $stmt->get_result();

} catch (Throwable $erro) {
    error_log("IconFlow - listagem de clientes: " . $erro->getMessage());
    $mensagemErro = "Não foi possível carregar os clientes. Tente novamente.";
}

// Inicial do utilizador, com suporte a caracteres acentuados.
$nomeUsuario = (string)($_SESSION["nome"] ?? "Usuário");
$nomeAvatar = trim($nomeUsuario);

preg_match('/^./u', $nomeAvatar, $letrasNome);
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
<title>Clientes cadastrados | IconFlow</title>

<style>
:root {
    --fundo: #0f172a;
    --menu: #08111f;
    --card: #162033;
    --borda: #334155;
    --azul: #2563eb;
    --azul-claro: #38bdf8;
    --branco: #f8fafc;
    --texto: #cbd5e1;
    --fraco: #94a3b8;
    --verde: #86efac;
    --vermelho: #fca5a5;
}

* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}

html {
    scrollbar-width: none;
}

html::-webkit-scrollbar,
body::-webkit-scrollbar {
    display: none;
}

body {
    min-height: 100vh;
    background: var(--fundo);
    color: var(--branco);
    font-family: Arial, Helvetica, sans-serif;
}

a {
    color: inherit;
    text-decoration: none;
}

/* Estrutura principal */

.layout {
    min-height: 100vh;
    display: flex;
}

.sidebar {
    position: fixed;
    width: 250px;
    height: 100vh;
    padding: 28px 18px;
    background: var(--menu);
    border-right: 1px solid var(--borda);
}

.logo {
    width: 190px;
    margin: 0 10px 30px;
}

.menu-titulo {
    margin: 25px 14px 12px;
    color: var(--fraco);
    font-size: 11px;
    font-weight: bold;
    letter-spacing: 1.5px;
}

.menu {
    display: flex;
    flex-direction: column;
    gap: 6px;
}

.menu a {
    padding: 15px 14px;
    border-radius: 10px;
    color: #a9c8e3;
}

.menu a:hover,
.menu a.ativo {
    background: rgba(56, 189, 248, .08);
    color: var(--azul-claro);
}

/* Área de conteúdo */

.area {
    width: calc(100% - 250px);
    margin-left: 250px;
}

.topo {
    height: 86px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    padding: 0 30px;
    border-bottom: 1px solid var(--borda);
    background: #111c2f;
}

.breadcrumb {
    color: #7ea8d0;
    font-size: 13px;
}

.avatar {
    width: 38px;
    height: 38px;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 1px solid #345176;
    border-radius: 50%;
    background: #20395a;
}

.conteudo {
    padding: 34px 30px;
}

.cabecalho {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
    margin-bottom: 25px;
}

.cabecalho h1 {
    margin-bottom: 8px;
    font-size: 34px;
}

.cabecalho p {
    color: var(--fraco);
}

/* Botões e indicadores */

.btn {
    min-height: 44px;
    display: inline-flex;
    align-items: center;
    padding: 0 16px;
    border: 1px solid #36516f;
    border-radius: 9px;
    background: #16253b;
    color: white;
    font-weight: bold;
}

.btn:hover {
    border-color: var(--azul-claro);
}

.cards {
    display: grid;
    grid-template-columns: repeat(3, 1fr);
    gap: 15px;
    margin-bottom: 24px;
}

.card {
    padding: 20px;
    border: 1px solid var(--borda);
    border-radius: 14px;
    background: var(--card);
}

.card span {
    color: #8eb8df;
    font-size: 12px;
}

.card strong {
    display: block;
    margin-top: 15px;
    font-size: 28px;
}

/* Listagem de clientes */

.painel {
    overflow: hidden;
    border: 1px solid var(--borda);
    border-radius: 14px;
    background: var(--card);
}

.painel-topo {
    padding: 20px;
    border-bottom: 1px solid var(--borda);
}

.painel-topo h3 {
    margin-bottom: 5px;
}

.painel-topo p {
    color: var(--fraco);
    font-size: 12px;
}

.tabela-wrap {
    overflow-x: auto;
}

table {
    width: 100%;
    min-width: 1050px;
    border-collapse: collapse;
}

th,
td {
    padding: 15px 18px;
    border-bottom: 1px solid var(--borda);
    text-align: left;
    font-size: 13px;
}

th {
    background: #0a1323;
    color: #8eb9e4;
    font-size: 11px;
}

tbody tr:last-child td {
    border-bottom: none;
}

.nome {
    color: white;
    font-weight: bold;
}

.nome:hover {
    color: var(--azul-claro);
}

.status {
    display: inline-flex;
    padding: 5px 9px;
    border-radius: 20px;
    font-size: 11px;
    font-weight: bold;
}

.ativo {
    background: rgba(34, 197, 94, .12);
    color: var(--verde);
}

.inativo {
    background: rgba(239, 68, 68, .12);
    color: var(--vermelho);
}

.vazio {
    padding: 35px;
    color: var(--fraco);
    text-align: center;
}

.mensagem-erro {
    margin-bottom: 20px;
    padding: 14px 16px;
    border: 1px solid rgba(239, 68, 68, .3);
    border-radius: 10px;
    background: rgba(239, 68, 68, .1);
    color: var(--vermelho);
}

/* Paginação */

.rodape-paginacao {
    display: flex;
    align-items: center;
    justify-content: space-between;
    flex-wrap: wrap;
    gap: 12px;
    padding: 18px 20px;
    border-top: 1px solid var(--borda);
    color: var(--fraco);
    font-size: 12px;
}

.paginacao {
    display: flex;
    align-items: center;
    flex-wrap: wrap;
    gap: 10px;
}

.paginacao a {
    display: inline-flex;
    align-items: center;
    justify-content: center;
    min-height: 36px;
    padding: 0 12px;
    border: 1px solid #36516f;
    border-radius: 8px;
    background: #16253b;
    color: var(--branco);
    text-decoration: none;
}

.paginacao a:hover {
    border-color: var(--azul-claro);
    color: var(--azul-claro);
}

.paginacao a:focus-visible,
.btn:focus-visible,
.menu a:focus-visible,
.nome:focus-visible {
    outline: 2px solid var(--azul-claro);
    outline-offset: 3px;
}

/* Responsividade */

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

    .cards {
        grid-template-columns: 1fr;
    }

    .cabecalho {
        align-items: flex-start;
        flex-direction: column;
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
    <div class="breadcrumb">
        Clientes / Clientes cadastrados
    </div>

    <div class="avatar">
        <?= e($inicialUsuario) ?>
    </div>
</header>

<main class="conteudo">

<section class="cabecalho">
    <div>
        <h1>Clientes cadastrados</h1>
        <p>Consulta dos clientes registrados no sistema.</p>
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
        <span>Total de clientes</span>
        <strong>
            <?= $mensagemErro === "" ? (int)$resumo["total"] : "—" ?>
        </strong>
    </div>

    <div class="card">
        <span>Clientes ativos</span>
        <strong>
            <?= $mensagemErro === "" ? (int)$resumo["ativos"] : "—" ?>
        </strong>
    </div>

    <div class="card">
        <span>Clientes inativos</span>
        <strong>
            <?= $mensagemErro === "" ? (int)$resumo["inativos"] : "—" ?>
        </strong>
    </div>
</section>

<section class="painel">

<div class="painel-topo">
    <h3>Dados dos clientes</h3>
    <p>Clique no nome para visualizar os dados completos do cliente.</p>
</div>

<div class="tabela-wrap">

<table>
<thead>
<tr>
    <th>Cliente</th>
    <th>Telefone</th>
    <th>E-mail</th>
    <th>Idade</th>
    <th>Gênero</th>
    <th>Compras</th>
    <th>Total gasto</th>
    <th>Última compra</th>
    <th>Situação</th>
</tr>
</thead>

<tbody>

<?php if ($mensagemErro !== ""): ?>

<tr>
    <td colspan="9" class="vazio">
        Não foi possível apresentar os dados dos clientes.
    </td>
</tr>

<?php elseif ($resultado === null || $resultado->num_rows === 0): ?>

<tr>
    <td colspan="9" class="vazio">
        Nenhum cliente cadastrado.
    </td>
</tr>

<?php else: ?>

<?php while ($cliente = $resultado->fetch_assoc()): ?>

<tr>
    <td>
        <a
            href="visualizar_cliente.php?id=<?= (int)$cliente["id"] ?>"
            class="nome"
        >
            <?= e($cliente["nome"]) ?>
        </a>
    </td>

    <td><?= e($cliente["telefone"]) ?></td>

    <td><?= e($cliente["email"]) ?></td>

    <td><?= (int)$cliente["idade"] ?> anos</td>

    <td><?= e($cliente["genero"]) ?></td>

    <td><?= (int)$cliente["compras"] ?></td>

    <td><?= moeda($cliente["total_gasto"]) ?></td>

    <td>
        <?= e(formatarData($cliente["ultima_compra"])) ?>
    </td>

    <td>
        <span class="status <?= (int)$cliente["ativo"] === 1 ? "ativo" : "inativo" ?>">
            <?= (int)$cliente["ativo"] === 1 ? "Ativo" : "Inativo" ?>
        </span>
    </td>
</tr>

<?php endwhile; ?>

<?php endif; ?>

</tbody>
</table>

</div>

<?php if ($mensagemErro === "" && (int)$resumo["total"] > 0): ?>
<div class="rodape-paginacao">
    <span>
        <?= $deslocamento + 1 ?>
        a
        <?= min($deslocamento + $porPagina, (int)$resumo["total"]) ?>
        de
        <?= (int)$resumo["total"] ?>
        clientes
    </span>

    <?php if ($totalPaginas > 1): ?>
    <nav class="paginacao" aria-label="Paginação dos clientes">

        <?php if ($paginaAtual > 1): ?>
            <a href="clientes_cadastrados.php?pagina=<?= $paginaAtual - 1 ?>" rel="prev">
                Anterior
            </a>
        <?php endif; ?>

        <span>
            Página <?= $paginaAtual ?> de <?= $totalPaginas ?>
        </span>

        <?php if ($paginaAtual < $totalPaginas): ?>
            <a href="clientes_cadastrados.php?pagina=<?= $paginaAtual + 1 ?>" rel="next">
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

<?php
if ($resultado instanceof mysqli_result) {
    $resultado->free();
}

if (isset($stmt) && $stmt instanceof mysqli_stmt) {
    $stmt->close();
}
?>

</body>
</html>
