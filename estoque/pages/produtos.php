<?php
declare(strict_types=1);
include("../includes/proteger.php");
include("../includes/conexao.php");
mysqli_set_charset($conn, "utf8mb4");

// Todas as consultas desta página pertencem à conta autenticada.
$usuarioId = filter_var(
    $_SESSION["usuario_id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);
if (!is_int($usuarioId)) {
    http_response_code(403);
    exit("Sessão inválida. Inicie sessão novamente.");
}

// Valida as operações que alteram produtos e quantidades.
if (empty($_SESSION["csrf_produtos"]) || !is_string($_SESSION["csrf_produtos"])) {
    $_SESSION["csrf_produtos"] = bin2hex(random_bytes(32));
}
$csrfProdutos = $_SESSION["csrf_produtos"];

if ($_SERVER["REQUEST_METHOD"] === "POST" &&
    (isset($_POST["movimentar"]) || isset($_POST["inativar"]) || isset($_POST["reativar"]))) {
    $tokenEnviado = $_POST["csrf_token"] ?? null;
    if (!is_string($tokenEnviado) || !hash_equals($csrfProdutos, $tokenEnviado)) {
        http_response_code(403);
        exit("Pedido inválido. Atualize a página e tente novamente.");
    }
}

function e(?string $valor): string {
    return htmlspecialchars($valor ?? "", ENT_QUOTES, "UTF-8");
}

// Evita que textos do Excel sejam interpretados como fórmulas.
function protegerTextoExcel(string $valor): string {
    if (preg_match('/^(?:[\s\x00]*[=+\-@]|[\t\r\n])/u', $valor) === 1) {
        return "'" . $valor;
    }
    return $valor;
}

function definirMensagem(string $texto, string $tipo): void {
    $_SESSION["mensagem_produtos"] = [
        "texto" => $texto,
        "tipo" => $tipo
    ];
}

function recuperarMensagem(): array {
    $mensagem = $_SESSION["mensagem_produtos"] ?? [
        "texto" => "",
        "tipo" => ""
    ];
    unset($_SESSION["mensagem_produtos"]);
    return $mensagem;
}

function urlProdutos(array $filtros, int $pagina = 1): string {
    if ($pagina > 1) {
        $filtros["pagina"] = $pagina;
    }
    return $filtros ? "produtos.php?" . http_build_query($filtros, "", "&") : "produtos.php";
}

function redirecionarProdutos(array $filtros, int $pagina): void {
    header("Location: " . urlProdutos($filtros, $pagina));
    exit;
}

function consultarProdutos(mysqli $conn, string $sql, string $tipos, array $valores): mysqli_stmt {
    $stmt = $conn->prepare($sql);
    $stmt->bind_param($tipos, ...$valores);
    $stmt->execute();
    return $stmt;
}

$ordens = [
    "nome_asc" => "nome ASC, id ASC",
    "nome_desc" => "nome DESC, id ASC",
    "estoque_asc" => "quantidade ASC, nome ASC, id ASC",
    "estoque_desc" => "quantidade DESC, nome ASC, id ASC",
    "preco_asc" => "preco ASC, nome ASC, id ASC",
    "preco_desc" => "preco DESC, nome ASC, id ASC",
    "recentes" => "id DESC"
];
$disponibilidades = [
    "todos" => "",
    "disponivel" => " AND quantidade > estoque_minimo",
    "baixo" => " AND quantidade <= estoque_minimo AND quantidade > 0",
    "zerado" => " AND quantidade = 0"
];

$visualizandoInativos = isset($_GET["inativos"]);
$buscaAtual = is_string($_GET["busca"] ?? null) ? trim($_GET["busca"]) : "";
$disponibilidadeAtual = $_GET["disponibilidade"] ?? "todos";
$ordemAtual = $_GET["ordem"] ?? "nome_asc";
if (!is_string($disponibilidadeAtual) || !isset($disponibilidades[$disponibilidadeAtual])) {
    $disponibilidadeAtual = "todos";
}
if (!is_string($ordemAtual) || !isset($ordens[$ordemAtual])) {
    $ordemAtual = "nome_asc";
}
$paginaAtual = max(1, (int) filter_var($_GET["pagina"] ?? 1, FILTER_VALIDATE_INT));

$filtrosAtuais = [];
if ($visualizandoInativos) {
    $filtrosAtuais["inativos"] = 1;
}
if ($buscaAtual !== "") {
    $filtrosAtuais["busca"] = $buscaAtual;
}
if ($disponibilidadeAtual !== "todos") {
    $filtrosAtuais["disponibilidade"] = $disponibilidadeAtual;
}
if ($ordemAtual !== "nome_asc") {
    $filtrosAtuais["ordem"] = $ordemAtual;
}

// Movimentação de estoque
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["movimentar"])) {
    $id = filter_input(INPUT_POST, "id", FILTER_VALIDATE_INT);
    $tipo = strtoupper(trim((string)($_POST["tipo"] ?? "")));
    $quantidade = filter_input(INPUT_POST, "quantidade_movimentacao", FILTER_VALIDATE_INT);
    $observacao = trim((string)($_POST["observacao"] ?? ""));
    if ($id === false || $id === null || $id <= 0) {
        definirMensagem("Produto inválido.", "erro");
    } elseif (!in_array($tipo, ["ENTRADA", "SAIDA"], true)) {
        definirMensagem("Selecione um tipo de movimentação válido.", "erro");
    } elseif ($quantidade === false || $quantidade === null || $quantidade <= 0) {
        definirMensagem("A quantidade deve ser maior que zero.", "erro");
    } else {
        $conn->begin_transaction();
        try {
            $stmtProduto = $conn->prepare("
                SELECT quantidade
                FROM produtos
                WHERE id = ?
                AND usuario_id = ?
                AND ativo = 1
                FOR UPDATE
            ");
            $stmtProduto->bind_param("ii", $id, $usuarioId);
            $stmtProduto->execute();
            $produtoAtual = $stmtProduto->get_result()->fetch_assoc();
            $stmtProduto->close();
            if (!$produtoAtual) {
                throw new RuntimeException("Produto não encontrado ou inativo.");
            }
            if ($tipo === "SAIDA" && (int)$produtoAtual["quantidade"] < $quantidade) {
                throw new RuntimeException("Estoque insuficiente para realizar a saída.");
            }
            if ($tipo === "ENTRADA") {
                $stmtAtualiza = $conn->prepare("
                    UPDATE produtos
                    SET quantidade = quantidade + ?
                    WHERE id = ? AND usuario_id = ?
                ");
            } else {
                $stmtAtualiza = $conn->prepare("
                    UPDATE produtos
                    SET quantidade = quantidade - ?
                    WHERE id = ? AND usuario_id = ?
                ");
            }
            $stmtAtualiza->bind_param("iii", $quantidade, $id, $usuarioId);
            $stmtAtualiza->execute();
            if ($stmtAtualiza->affected_rows !== 1) {
                throw new RuntimeException("Não foi possível atualizar o estoque do produto.");
            }
            $stmtAtualiza->close();
            if ($observacao === "") {
                $observacao = $tipo === "ENTRADA" ? "Entrada manual" : "Saída manual";
            }
            $stmtMov = $conn->prepare("
                INSERT INTO movimentacoes
                (produto_id, usuario_id, tipo, quantidade, observacao)
                VALUES (?, ?, ?, ?, ?)
            ");
            $stmtMov->bind_param("iisis", $id, $usuarioId, $tipo, $quantidade, $observacao);
            $stmtMov->execute();
            $stmtMov->close();
            $conn->commit();
            definirMensagem("Movimentação registrada com sucesso.", "sucesso");
        } catch (Throwable $erro) {
            $conn->rollback();
            definirMensagem($erro->getMessage(), "erro");
        }
    }
    redirecionarProdutos($filtrosAtuais, $paginaAtual);
}

// Inativar produto
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["inativar"])) {
    $id = filter_input(INPUT_POST, "id", FILTER_VALIDATE_INT);
    if ($id === false || $id === null || $id <= 0) {
        definirMensagem("Produto inválido.", "erro");
    } else {
        $stmt = $conn->prepare("
            UPDATE produtos
            SET ativo = 0
            WHERE id = ? AND usuario_id = ? AND ativo = 1
        ");
        $stmt->bind_param("ii", $id, $usuarioId);
        $sucesso = $stmt->execute() && $stmt->affected_rows === 1;
        definirMensagem(
            $sucesso ? "Produto inativado com sucesso." : "Não foi possível inativar o produto.",
            $sucesso ? "sucesso" : "erro"
        );
        $stmt->close();
    }
    redirecionarProdutos($filtrosAtuais, $paginaAtual);
}

// Reativar produto
if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["reativar"])) {
    $id = filter_input(INPUT_POST, "id", FILTER_VALIDATE_INT);
    if ($id === false || $id === null || $id <= 0) {
        definirMensagem("Produto inválido.", "erro");
    } else {
        $stmt = $conn->prepare("
            UPDATE produtos
            SET ativo = 1
            WHERE id = ? AND usuario_id = ? AND ativo = 0
        ");
        $stmt->bind_param("ii", $id, $usuarioId);
        $sucesso = $stmt->execute() && $stmt->affected_rows === 1;
        definirMensagem(
            $sucesso ? "Produto reativado com sucesso." : "Não foi possível reativar o produto.",
            $sucesso ? "sucesso" : "erro"
        );
        $stmt->close();
    }
    redirecionarProdutos($filtrosAtuais, $paginaAtual);
}

$origemSql = " FROM produtos WHERE usuario_id = ? AND ativo = ?" . $disponibilidades[$disponibilidadeAtual];
$tipos = "ii";
$valores = [$usuarioId, $visualizandoInativos ? 0 : 1];
if ($buscaAtual !== "") {
    $origemSql .= " AND (nome LIKE ? OR sku LIKE ?)";
    $termo = "%" . $buscaAtual . "%";
    $tipos .= "ss";
    $valores[] = $termo;
    $valores[] = $termo;
}

$sqlProdutos = "SELECT id, nome, sku, quantidade, estoque_minimo, preco, ativo"
    . $origemSql . " ORDER BY " . $ordens[$ordemAtual];

if (($_GET["exportar"] ?? "") === "excel") {
    // O relatório segue o mesmo formato Excel utilizado na página de clientes.
    try {
        $sqlResumoExcel = "SELECT COUNT(*) AS produtos, "
            . "COALESCE(SUM(quantidade), 0) AS unidades, "
            . "COALESCE(SUM(CASE WHEN ativo = 1 AND quantidade <= estoque_minimo THEN 1 ELSE 0 END), 0) AS reposicao, "
            . "COALESCE(SUM(quantidade * preco), 0) AS valor_estoque" . $origemSql;

        $stmtResumoExcel = consultarProdutos($conn, $sqlResumoExcel, $tipos, $valores);
        $resumoExcel = $stmtResumoExcel->get_result()->fetch_assoc();
        $stmtResumoExcel->close();

        $consultaExcel = consultarProdutos($conn, $sqlProdutos, $tipos, $valores);
        $consultaExcel->bind_result($idExcel, $nomeExcel, $skuExcel, $quantidadeExcel,
            $estoqueMinimoExcel, $precoExcel, $ativoExcel);
    } catch (Throwable $erro) {
        error_log("IconFlow - exportação de produtos: " . $erro->getMessage());
        http_response_code(500);
        exit("Não foi possível gerar o relatório. Tente novamente.");
    }

    $nomesDisponibilidade = [
        "todos" => "Todos", "disponivel" => "Disponíveis",
        "baixo" => "Estoque baixo", "zerado" => "Sem estoque"
    ];
    $nomesOrdenacao = [
        "nome_asc" => "Nome (A-Z)", "nome_desc" => "Nome (Z-A)",
        "estoque_asc" => "Menor estoque", "estoque_desc" => "Maior estoque",
        "preco_asc" => "Menor preço", "preco_desc" => "Maior preço",
        "recentes" => "Mais recentes"
    ];

    $nomeArquivo = "relatorio_produtos_iconflow_" . date("Y-m-d_H-i-s") . ".xls";
    session_write_close();
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header('Content-Disposition: attachment; filename="' . $nomeArquivo . '"');
    header("Cache-Control: no-store, private");
    echo "\xEF\xBB\xBF";
    ?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<style>
body { font-family: Arial, Helvetica, sans-serif; color: #0f172a; }
table { width: 100%; border-collapse: collapse; }
th, td { padding: 8px; border: 1px solid #94a3b8; }
.titulo { background: #0f172a; color: #fff; font-size: 18px; font-weight: bold; text-align: center; }
.subtitulo { background: #162033; color: #fff; text-align: center; }
.secao { background: #1e293b; color: #fff; font-weight: bold; }
.rotulo { background: #e2e8f0; font-weight: bold; }
.cabecalho { background: #2563eb; color: #fff; font-weight: bold; text-align: center; }
.numero { text-align: center; }
.valor { text-align: right; }
.texto { mso-number-format: "\@"; }
</style>
</head>
<body>
<table>
<tr><td colspan="8" class="titulo">ICONFLOW - RELATÓRIO DE PRODUTOS</td></tr>
<tr><td colspan="8" class="subtitulo">Gestão de estoque, clientes e vendas</td></tr>
<tr>
    <td class="rotulo">Gerado em</td><td><?= date("d/m/Y H:i") ?></td>
    <td class="rotulo">Visualização</td><td><?= $visualizandoInativos ? "Produtos inativos" : "Produtos ativos" ?></td>
    <td class="rotulo">Busca</td><td class="texto"><?= e(protegerTextoExcel($buscaAtual !== "" ? $buscaAtual : "Todos")) ?></td>
    <td class="rotulo">Ordenação</td><td><?= e($nomesOrdenacao[$ordemAtual]) ?></td>
</tr>
<tr>
    <td class="rotulo">Disponibilidade</td><td><?= e($nomesDisponibilidade[$disponibilidadeAtual]) ?></td>
    <td colspan="6"></td>
</tr>
<tr><td colspan="8"></td></tr>
<tr><td colspan="8" class="secao">RESUMO</td></tr>
<tr>
    <td class="rotulo">Produtos no relatório</td><td class="numero"><?= (int)$resumoExcel["produtos"] ?></td>
    <td class="rotulo">Unidades em estoque</td><td class="numero"><?= (int)$resumoExcel["unidades"] ?></td>
    <td class="rotulo">Precisam de reposição</td><td class="numero"><?= (int)$resumoExcel["reposicao"] ?></td>
    <td class="rotulo">Valor potencial</td><td class="valor">R$ <?= number_format((float)$resumoExcel["valor_estoque"], 2, ",", ".") ?></td>
</tr>
<tr><td colspan="8"></td></tr>
<tr>
    <th class="cabecalho">ID</th>
    <th class="cabecalho">Produto</th>
    <th class="cabecalho">SKU</th>
    <th class="cabecalho">Quantidade</th>
    <th class="cabecalho">Estoque mínimo</th>
    <th class="cabecalho">Preço unitário</th>
    <th class="cabecalho">Valor em estoque</th>
    <th class="cabecalho">Situação</th>
</tr>
<?php while ($consultaExcel->fetch()): ?>
<?php
    $quantidadeExcel = (int)$quantidadeExcel;
    $estoqueMinimoExcel = (int)$estoqueMinimoExcel;
    $precoExcel = (float)$precoExcel;
    $situacaoExcel = (int)$ativoExcel === 0 ? "Inativo"
        : ($quantidadeExcel === 0 ? "Sem estoque"
        : ($quantidadeExcel <= $estoqueMinimoExcel ? "Estoque baixo" : "Disponível"));
?>
<tr>
    <td class="numero"><?= (int)$idExcel ?></td>
    <td class="texto"><?= e(protegerTextoExcel((string)($nomeExcel ?? ""))) ?></td>
    <td class="texto"><?= e(protegerTextoExcel((string)($skuExcel ?? ""))) ?></td>
    <td class="numero"><?= $quantidadeExcel ?></td>
    <td class="numero"><?= $estoqueMinimoExcel ?></td>
    <td class="valor">R$ <?= number_format($precoExcel, 2, ",", ".") ?></td>
    <td class="valor">R$ <?= number_format($quantidadeExcel * $precoExcel, 2, ",", ".") ?></td>
    <td><?= e($situacaoExcel) ?></td>
</tr>
<?php endwhile; ?>
<?php if ((int)$resumoExcel["produtos"] === 0): ?>
<tr><td colspan="8">Nenhum produto encontrado.</td></tr>
<?php endif; ?>
</table>
</body>
</html>
<?php
    $consultaExcel->close();
    exit;
}

$porPagina = 50;

// A contagem, a página e os indicadores usam a mesma leitura do stock.
$conn->query("SET TRANSACTION ISOLATION LEVEL REPEATABLE READ");
$conn->begin_transaction();
try {
    $contagem = consultarProdutos($conn, "SELECT COUNT(*)" . $origemSql, $tipos, $valores);
    $contagem->bind_result($totalFiltrado);
    $contagem->fetch();
    $contagem->close();

    $totalFiltrado = (int) $totalFiltrado;
    $totalPaginas = 1 + intdiv(max(0, $totalFiltrado - 1), $porPagina);
    $paginaAtual = min($paginaAtual, $totalPaginas);
    $deslocamento = ($paginaAtual - 1) * $porPagina;
    $consulta = consultarProdutos(
        $conn, $sqlProdutos . " LIMIT ? OFFSET ?", $tipos . "ii",
        array_merge($valores, [$porPagina, $deslocamento])
    );
    $produtos = $consulta->get_result()->fetch_all(MYSQLI_ASSOC);
    $consulta->close();

    $resultadoIndicadores = consultarProdutos($conn, "
        SELECT
            COUNT(CASE WHEN ativo = 1 THEN 1 END) AS ativos,
            COUNT(CASE WHEN ativo = 0 THEN 1 END) AS inativos,
            COALESCE(SUM(CASE WHEN ativo = 1 THEN quantidade ELSE 0 END), 0) AS unidades,
            COUNT(CASE WHEN ativo = 1 AND quantidade <= estoque_minimo THEN 1 END) AS estoque_baixo,
            COALESCE(SUM(CASE WHEN ativo = 1 THEN quantidade * preco ELSE 0 END), 0) AS valor_estoque
        FROM produtos
        WHERE usuario_id = ?
    ", "i", [$usuarioId]);
    $dados = $resultadoIndicadores->get_result()->fetch_assoc();
    $resultadoIndicadores->close();
    $conn->commit();
} catch (Throwable $erro) {
    $conn->rollback();
    throw $erro;
}

$indicadores = [
    "ativos" => (int) $dados["ativos"],
    "inativos" => (int) $dados["inativos"],
    "unidades" => (int) $dados["unidades"],
    "estoque_baixo" => (int) $dados["estoque_baixo"],
    "valor_estoque" => (float) $dados["valor_estoque"]
];
$totalExibidos = count($produtos);
$totalCadastrados = $indicadores["ativos"] + $indicadores["inativos"];
$urlAtual = urlProdutos($filtrosAtuais, $paginaAtual);
$urlExportar = urlProdutos($filtrosAtuais + ["exportar" => "excel"]);

$mensagemSessao = recuperarMensagem();
$mensagem = (string) $mensagemSessao["texto"];
$tipoMensagem = (string) $mensagemSessao["tipo"];
$nomeUsuario = (string) ($_SESSION["nome"] ?? "Usuário");
$nomeAvatar = trim($nomeUsuario);
preg_match('/^./u', $nomeAvatar, $letrasNome);
$primeiraLetra = $letrasNome[0] ?? "U";
$inicialUsuario = function_exists("mb_strtoupper")
    ? mb_strtoupper($primeiraLetra, "UTF-8")
    : strtoupper($primeiraLetra);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<meta name="description" content="Gestão de produtos e estoque do sistema IconFlow.">
<title>Produtos e estoque | IconFlow</title>
<style>
:root {
    --fundo: #0f172a;
    --menu: #08111f;
    --superficie: #162033;
    --superficie-2: #111c2f;
    --borda: #334155;
    --azul: #2563eb;
    --azul-claro: #38bdf8;
    --branco: #f8fafc;
    --texto: #cbd5e1;
    --fraco: #94a3b8;
    --verde: #22c55e;
    --verde-claro: #86efac;
    --laranja: #f59e0b;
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
button,
input,
select,
textarea {
    font: inherit;
}
button {
    cursor: pointer;
}
svg {
    display: block;
}
/* Estrutura e menu */
.layout {
    min-height: 100vh;
    display: flex;
}
.sidebar {
    position: fixed;
    inset: 0 auto 0 0;
    width: 250px;
    height: 100vh;
    padding: 28px 18px;
    overflow-y: auto;
    background: var(--menu);
    border-right: 1px solid var(--borda);
    scrollbar-width: none;
}
.sidebar::-webkit-scrollbar {
    display: none;
}
.marca {
    padding: 3px 10px 28px;
}
.logo {
    width: 190px;
    max-width: 100%;
    height: auto;
    display: block;
}
.negocio {
    margin-bottom: 32px;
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
.menu-badge {
    margin-left: auto;
    min-width: 23px;
    padding: 3px 6px;
    border: 1px solid rgba(245, 158, 11, .25);
    border-radius: 6px;
    background: rgba(245, 158, 11, .08);
    color: #fbbf24;
    font-size: 10px;
    text-align: center;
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
/* Área principal */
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
    background: var(--superficie-2);
}
.breadcrumb {
    display: flex;
    align-items: center;
    gap: 13px;
    color: #7ea8d0;
    font-size: 13px;
}
.breadcrumb strong {
    color: var(--branco);
    font-weight: normal;
}
.breadcrumb svg {
    width: 18px;
    height: 18px;
    fill: none;
    stroke: #6e98c1;
    stroke-width: 1.8;
}
.usuario-topo {
    display: flex;
    align-items: center;
    gap: 14px;
}
.usuario-topo a {
    color: #80a9ce;
}
.usuario-topo svg {
    width: 19px;
    height: 19px;
    fill: none;
    stroke: currentColor;
    stroke-width: 1.8;
    stroke-linecap: round;
    stroke-linejoin: round;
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
    font-size: 13px;
}
.conteudo {
    padding: 34px 30px 40px;
}
.cabecalho {
    display: flex;
    align-items: flex-start;
    justify-content: space-between;
    gap: 20px;
    margin-bottom: 30px;
}
.eyebrow {
    margin-bottom: 14px;
    color: #76a6d7;
    font-size: 11px;
    font-weight: bold;
    letter-spacing: 2px;
}
.cabecalho h2 {
    margin-bottom: 12px;
    font-size: 36px;
    letter-spacing: -1px;
}
.cabecalho p {
    color: #8eb5dc;
    line-height: 1.5;
}
.cabecalho-acoes {
    display: flex;
    gap: 12px;
}
/* Botões e mensagens */
.btn {
    min-height: 50px;
    display: inline-flex;
    align-items: center;
    justify-content: center;
    gap: 9px;
    padding: 0 18px;
    border: 1px solid transparent;
    border-radius: 10px;
    color: white;
    font-weight: bold;
    transition: .2s;
}
.btn:hover {
    transform: translateY(-1px);
    filter: brightness(1.06);
}
.btn svg {
    width: 18px;
    height: 18px;
    fill: none;
    stroke: currentColor;
    stroke-width: 2;
    stroke-linecap: round;
    stroke-linejoin: round;
}
.btn-principal {
    background: linear-gradient(
        135deg,
        var(--azul),
        var(--azul-claro)
    );
}
.btn-secundario {
    border-color: #36516f;
    background: #16253b;
    color: #d5e7fa;
}
.btn-pequeno {
    min-height: 36px;
    padding: 0 11px;
    border-radius: 8px;
    font-size: 12px;
}
.btn-movimentar,
.btn-editar {
    background: #263d5c;
    color: #a8d0f5;
}
.btn-inativar {
    padding: 0 5px;
    background: transparent;
    color: var(--azul-claro);
}
.btn-reativar {
    border-color: rgba(34, 197, 94, .25);
    background: rgba(34, 197, 94, .1);
    color: var(--verde-claro);
}
.mensagem {
    margin-bottom: 22px;
    padding: 14px 16px;
    border: 1px solid;
    border-radius: 11px;
    font-size: 13px;
    font-weight: bold;
}
.mensagem-sucesso {
    border-color: rgba(34, 197, 94, .3);
    background: rgba(34, 197, 94, .1);
    color: var(--verde-claro);
}
.mensagem-erro {
    border-color: rgba(239, 68, 68, .3);
    background: rgba(239, 68, 68, .1);
    color: #fca5a5;
}
/* Indicadores */
.indicadores {
    display: grid;
    grid-template-columns: repeat(4, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 28px;
}
.indicador {
    min-height: 165px;
    padding: 20px;
    border: 1px solid var(--borda);
    border-radius: 14px;
    background: var(--superficie);
}
.indicador-topo {
    display: flex;
    justify-content: space-between;
    gap: 15px;
    margin-bottom: 19px;
}
.indicador-label {
    color: #9cc6ff;
    font-size: 13px;
    font-weight: bold;
}
.indicador-icone {
    width: 36px;
    height: 36px;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 1px solid rgba(56, 189, 248, .18);
    border-radius: 9px;
    background: rgba(56, 189, 248, .07);
    color: #7fb9ec;
}
.indicador-icone.alerta {
    border-color: rgba(245, 158, 11, .2);
    background: rgba(245, 158, 11, .07);
    color: #fbbf24;
}
.indicador-icone svg {
    width: 19px;
    height: 19px;
    fill: none;
    stroke: currentColor;
    stroke-width: 1.8;
    stroke-linecap: round;
    stroke-linejoin: round;
}
.indicador-valor {
    margin-bottom: 14px;
    font-size: 31px;
    font-weight: bold;
}
.indicador-info {
    color: #72a0cd;
    font-size: 12px;
}
/* Painel */
.painel {
    overflow: hidden;
    border: 1px solid var(--borda);
    border-radius: 14px;
    background: var(--superficie);
}
.painel-topo {
    min-height: 92px;
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
    padding: 20px 28px;
    border-bottom: 1px solid var(--borda);
}
.tabs {
    display: inline-flex;
    padding: 3px;
    border: 1px solid #34506e;
    border-radius: 10px;
    background: #0e1a2c;
}
.tab {
    min-height: 40px;
    display: inline-flex;
    align-items: center;
    gap: 12px;
    padding: 0 17px;
    border-radius: 7px;
    color: #8bb7e3;
    font-size: 13px;
    font-weight: bold;
}
.tab.ativo {
    background: #294b73;
    color: white;
}
.tab span {
    color: #75a7d7;
    font-size: 11px;
}
.resultados {
    color: #6f9bc7;
    font-size: 11px;
}
/* Filtros */
.filtros {
    display: grid;
    grid-template-columns: minmax(280px, 1fr) 195px 175px auto;
    gap: 15px;
    align-items: end;
    padding: 26px 28px 22px;
    border-bottom: 1px solid var(--borda);
}
.campo label {
    display: block;
    margin-bottom: 8px;
    color: #9cc6ef;
    font-size: 11px;
    font-weight: bold;
}
.input-wrap {
    position: relative;
}
.input-wrap svg {
    position: absolute;
    top: 50%;
    left: 15px;
    width: 18px;
    height: 18px;
    transform: translateY(-50%);
    fill: none;
    stroke: #709bc5;
    stroke-width: 1.8;
}
.controle {
    width: 100%;
    min-height: 50px;
    padding: 0 14px;
    border: 1px solid #315475;
    border-radius: 10px;
    outline: none;
    background: #0c1c31;
    color: var(--branco);
}
.input-wrap .controle {
    padding-left: 45px;
}
.controle:focus {
    border-color: var(--azul-claro);
    box-shadow: 0 0 0 3px rgba(56, 189, 248, .08);
}
.filtros-acoes {
    display: flex;
    gap: 8px;
}
/* Tabela */
.tabela-container {
    width: 100%;
    overflow-x: auto;
}
table {
    width: 100%;
    min-width: 960px;
    border-collapse: collapse;
}
th {
    padding: 16px 18px;
    border-bottom: 1px solid var(--borda);
    color: #8eb9e4;
    font-size: 11px;
    font-weight: normal;
    text-align: left;
}
td {
    padding: 17px 18px;
    border-bottom: 1px solid rgba(51, 65, 85, .75);
    color: #c5dff7;
    font-size: 13px;
    vertical-align: middle;
}
tbody tr:last-child td {
    border-bottom: none;
}
tbody tr:hover {
    background: rgba(56, 189, 248, .025);
}
.produto {
    min-width: 250px;
    display: flex;
    align-items: center;
    gap: 14px;
}
.produto-icone {
    width: 46px;
    height: 46px;
    flex: 0 0 auto;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 1px solid #365b7d;
    border-radius: 10px;
    background: #1e3855;
    color: #8fc5f3;
}
.produto-icone svg {
    width: 22px;
    height: 22px;
    fill: none;
    stroke: currentColor;
    stroke-width: 1.7;
    stroke-linecap: round;
    stroke-linejoin: round;
}
.produto strong {
    display: block;
    margin-bottom: 5px;
    color: var(--branco);
    font-size: 13px;
}
.produto small {
    color: #6ea3d3;
    font-size: 11px;
}
.estoque-numero {
    margin-bottom: 8px;
    color: var(--branco);
    font-weight: bold;
}
.estoque-numero span {
    color: #7ea9d1;
    font-size: 10px;
    font-weight: normal;
}
.barra-estoque {
    width: 100px;
    height: 4px;
    overflow: hidden;
    border-radius: 10px;
    background: #28415e;
}
.barra-estoque span {
    display: block;
    height: 100%;
    border-radius: inherit;
    background: linear-gradient(
        90deg,
        var(--azul),
        var(--azul-claro)
    );
}
.barra-estoque.baixo span {
    background: #f0b65b;
}
.preco {
    color: var(--branco);
    font-weight: bold;
    white-space: nowrap;
}
.status {
    min-height: 29px;
    display: inline-flex;
    align-items: center;
    padding: 0 9px;
    border: 1px solid;
    border-radius: 7px;
    font-size: 10px;
    font-weight: bold;
    white-space: nowrap;
}
.status-ok {
    border-color: rgba(34, 197, 94, .23);
    background: rgba(34, 197, 94, .08);
    color: #6ee7b7;
}
.status-baixo {
    border-color: rgba(245, 158, 11, .24);
    background: rgba(245, 158, 11, .08);
    color: #fbbf24;
}
.status-inativo {
    border-color: rgba(148, 163, 184, .22);
    background: rgba(148, 163, 184, .07);
    color: #cbd5e1;
}
.acoes {
    min-width: 275px;
}
.acoes-wrap {
    display: flex;
    align-items: center;
    gap: 8px;
}
.acoes form {
    display: inline-flex;
}
.rodape-tabela {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: 12px;
    padding: 18px 28px;
    border-top: 1px solid var(--borda);
    color: #6f9bc7;
    font-size: 11px;
}
.paginacao {
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    gap: 12px;
}
.vazio {
    padding: 45px 20px;
    color: var(--fraco);
    text-align: center;
}
.rodape {
    padding: 25px 8px 0;
    color: #64748b;
    font-size: 11px;
}
/* Modal de movimentação */
.modal-fundo {
    position: fixed;
    inset: 0;
    z-index: 100;
    display: none;
    align-items: center;
    justify-content: center;
    padding: 20px;
    background: rgba(2, 6, 23, .82);
    backdrop-filter: blur(5px);
}
.modal-fundo.aberto {
    display: flex;
}
.modal {
    width: min(720px, 100%);
    max-height: calc(100vh - 40px);
    overflow-y: auto;
    border: 1px solid #365f86;
    border-radius: 16px;
    background: #172c47;
    box-shadow: 0 30px 80px rgba(0, 0, 0, .45);
}
.modal-cabecalho {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 15px;
    padding: 25px 30px;
    border-bottom: 1px solid #36556f;
}
.modal-cabecalho h3 {
    font-size: 20px;
}
.fechar-modal {
    border: none;
    background: transparent;
    color: #9ec0df;
    font-size: 27px;
    line-height: 1;
}
.modal-conteudo {
    padding: 28px 30px;
}
.modal-grid {
    display: grid;
    grid-template-columns: repeat(2, 1fr);
    gap: 18px;
}
.modal-grid .campo-largo {
    grid-column: 1 / -1;
}
.modal .controle {
    background: #0d2138;
}
textarea.controle {
    min-height: 90px;
    padding: 13px;
    resize: vertical;
}
.produto-selecionado {
    margin-bottom: 21px;
    padding: 14px 16px;
    border: 1px solid #315475;
    border-radius: 10px;
    background: #0d2138;
    color: #d6e8fa;
    font-size: 13px;
    font-weight: bold;
}
.modal-rodape {
    display: flex;
    justify-content: flex-end;
    gap: 12px;
    margin-top: 27px;
    padding-top: 20px;
    border-top: 1px solid #36556f;
}
/* Responsividade */
@media(max-width: 1150px) {
    .indicadores {
        grid-template-columns: repeat(2, 1fr);
    }
    .filtros {
        grid-template-columns: 1fr 1fr;
    }
}
@media(max-width: 800px) {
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
    .cabecalho {
        flex-direction: column;
    }
    .cabecalho-acoes {
        width: 100%;
    }
    .cabecalho-acoes .btn {
        flex: 1;
    }
}
@media(max-width: 600px) {
    .barra-superior {
        padding: 0 18px;
    }
    .conteudo {
        padding: 25px 16px;
    }
    .indicadores,
    .filtros,
    .menu,
    .modal-grid {
        grid-template-columns: 1fr;
    }
    .filtros-acoes {
        width: 100%;
    }
    .filtros-acoes .btn {
        flex: 1;
    }
    .cabecalho-acoes {
        flex-direction: column;
    }
    .modal-conteudo,
    .modal-cabecalho {
        padding-left: 20px;
        padding-right: 20px;
    }
}
</style>
</head>
<body>
<div class="layout">
<aside class="sidebar">
    <div class="marca">
        <img src="../img/logo-iconflow.png" alt="IconFlow - Gestão Integrada" class="logo">
    </div>
    <div class="negocio">
        <strong>Meu negócio</strong>
        <span>Estoque · Clientes · Vendas</span>
    </div>
    <div class="menu-titulo">PRINCIPAL</div>
    <nav class="menu">
        <a href="../index.php">
            <svg viewBox="0 0 24 24">
                <rect x="3" y="3" width="7" height="7" rx="1" />
                <rect x="14" y="3" width="7" height="7" rx="1" />
                <rect x="3" y="14" width="7" height="7" rx="1" />
                <rect x="14" y="14" width="7" height="7" rx="1" />
            </svg>
            Visão geral
        </a>
        <a href="produtos.php" class="ativo">
            <svg viewBox="0 0 24 24">
                <path d="M21 8 12 3 3 8l9 5 9-5Z" />
                <path d="M3 8v8l9 5 9-5V8" />
                <path d="M12 13v8" />
            </svg>
            Produtos
            <?php if ($indicadores["estoque_baixo"] > 0): ?>
                <span class="menu-badge"><?= $indicadores["estoque_baixo"] ?></span>
            <?php endif; ?>
        </a>
        <a href="clientes.php">
            <svg viewBox="0 0 24 24">
                <circle cx="9" cy="7" r="4" />
                <path d="M2 21v-2a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v2" />
                <path d="M17 11a4 4 0 0 1 5 4v6" />
            </svg>
            Clientes
        </a>
        <a href="vendas.php">
            <svg viewBox="0 0 24 24">
                <circle cx="9" cy="20" r="1" />
                <circle cx="19" cy="20" r="1" />
                <path d="M3 4h2l2.5 11h11l2-7H7" />
            </svg>
            Nova venda
        </a>
        <a href="lista_vendas.php">
            <svg viewBox="0 0 24 24">
                <path d="M6 3h12v18l-3-2-3 2-3-2-3 2Z" />
                <path d="M9 8h6M9 12h6" />
            </svg>
            Vendas realizadas
        </a>
        <a href="movimentacoes.php">
            <svg viewBox="0 0 24 24">
                <path d="M20 7H5" />
                <path d="m16 3 4 4-4 4" />
                <path d="M4 17h15" />
                <path d="m8 13-4 4 4 4" />
            </svg>
            Movimentações
        </a>
    </nav>
    <div class="acesso-rapido">
        <div class="menu-titulo">ACESSO RÁPIDO</div>
        <nav class="menu">
            <a href="cadastrar_produto.php">
                <svg viewBox="0 0 24 24">
                    <path d="M12 5v14M5 12h14" />
                </svg>
                Novo produto
            </a>
            <a href="cadastrar_cliente.php">
                <svg viewBox="0 0 24 24">
                    <path d="M12 5v14M5 12h14" />
                </svg>
                Novo cliente
            </a>
        </nav>
    </div>
    <div class="sair">
        <nav class="menu">
            <a href="../logout.php">
                <svg viewBox="0 0 24 24">
                    <path d="M10 17l5-5-5-5" />
                    <path d="M15 12H3" />
                    <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4" />
                </svg>
                Sair
            </a>
        </nav>
    </div>
</aside>
<div class="area">
<header class="barra-superior">
    <div class="breadcrumb">
        <svg viewBox="0 0 24 24">
            <path d="M21 8 12 3 3 8l9 5 9-5Z" />
            <path d="M3 8v8l9 5 9-5V8" />
        </svg>
        <span>Workspace</span>
        <span>/</span>
        <strong>Produtos</strong>
    </div>
    <div class="usuario-topo">
        <a href="<?= e($urlAtual) ?>" title="Atualizar">
            <svg viewBox="0 0 24 24">
                <path d="M20 11a8 8 0 1 0 2 5" />
                <path d="M20 4v7h-7" />
            </svg>
        </a>
        <a href="produtos.php?disponibilidade=baixo" title="Produtos com estoque baixo">
            <svg viewBox="0 0 24 24">
                <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9" />
                <path d="M10 21h4" />
            </svg>
        </a>
        <div class="avatar" title="<?= e($nomeUsuario) ?>">
            <?= e($inicialUsuario) ?>
        </div>
    </div>
</header>
<main class="conteudo">
<section class="cabecalho">
    <div>
        <div class="eyebrow">OPERAÇÃO INTEGRADA</div>
        <h2>Produtos e estoque</h2>
        <p>Catálogo, disponibilidade e movimentações em um só lugar.</p>
    </div>
    <div class="cabecalho-acoes">
        <a href="<?= e($urlExportar) ?>" class="btn btn-secundario">
            <svg viewBox="0 0 24 24">
                <path d="M12 3v12" />
                <path d="m7 10 5 5 5-5" />
                <path d="M5 21h14" />
            </svg>
            Exportar Excel
        </a>
        <?php if (!$visualizandoInativos): ?>
        <a href="cadastrar_produto.php" class="btn btn-principal">
            <svg viewBox="0 0 24 24">
                <path d="M12 5v14M5 12h14" />
            </svg>
            Novo produto
        </a>
        <?php endif; ?>
    </div>
</section>
<?php if ($mensagem !== ""): ?>
<div class="mensagem <?= $tipoMensagem === "sucesso" ? "mensagem-sucesso" : "mensagem-erro" ?>">
    <?= e($mensagem) ?>
</div>
<?php endif; ?>
<section class="indicadores">
    <article class="indicador">
        <div class="indicador-topo">
            <span class="indicador-label">Produtos cadastrados</span>
            <div class="indicador-icone">
                <svg viewBox="0 0 24 24">
                    <path d="M21 8 12 3 3 8l9 5 9-5Z" />
                    <path d="M3 8v8l9 5 9-5V8" />
                    <path d="M12 13v8" />
                </svg>
            </div>
        </div>
        <div class="indicador-valor"><?= $totalCadastrados ?></div>
        <div class="indicador-info">
            <?= $indicadores["ativos"] ?>
            ativos ·
            <?= $indicadores["inativos"] ?>
            inativos
        </div>
    </article>
    <article class="indicador">
        <div class="indicador-topo">
            <span class="indicador-label">Unidades disponíveis</span>
            <div class="indicador-icone">
                <svg viewBox="0 0 24 24">
                    <path d="M20 7H5" />
                    <path d="m16 3 4 4-4 4" />
                    <path d="M4 17h15" />
                    <path d="m8 13-4 4 4 4" />
                </svg>
            </div>
        </div>
        <div class="indicador-valor"><?= $indicadores["unidades"] ?></div>
        <div class="indicador-info">Quantidade total dos produtos ativos</div>
    </article>
    <article class="indicador">
        <div class="indicador-topo">
            <span class="indicador-label">Valor potencial de venda</span>
            <div class="indicador-icone">
                <svg viewBox="0 0 24 24">
                    <rect x="3" y="6" width="18" height="12" rx="2" />
                    <circle cx="12" cy="12" r="3" />
                </svg>
            </div>
        </div>
        <div class="indicador-valor">
            R$ <?= number_format($indicadores["valor_estoque"], 2, ",", ".") ?>
        </div>
        <div class="indicador-info">Estoque ativo × preço de venda</div>
    </article>
    <article class="indicador">
        <div class="indicador-topo">
            <span class="indicador-label">Precisam de reposição</span>
            <div class="indicador-icone alerta">
                <svg viewBox="0 0 24 24">
                    <path d="M18 8a6 6 0 0 0-12 0c0 7-3 7-3 9h18c0-2-3-2-3-9" />
                    <path d="M10 21h4" />
                </svg>
            </div>
        </div>
        <div class="indicador-valor"><?= $indicadores["estoque_baixo"] ?></div>
        <div class="indicador-info">Produtos no estoque mínimo ou abaixo dele</div>
    </article>
</section>
<section class="painel">
    <div class="painel-topo">
        <nav class="tabs">
            <a href="produtos.php" class="tab <?= !$visualizandoInativos ? "ativo" : "" ?>">
                Ativos
                <span><?= $indicadores["ativos"] ?></span>
            </a>
            <a href="produtos.php?inativos=1" class="tab <?= $visualizandoInativos ? "ativo" : "" ?>">
                Inativos
                <span><?= $indicadores["inativos"] ?></span>
            </a>
        </nav>
        <span class="resultados"><?= $totalFiltrado ?> <?= $totalFiltrado === 1 ? "resultado" : "resultados" ?></span>
    </div>
    <form method="GET" action="produtos.php" class="filtros">
        <?php if ($visualizandoInativos): ?>
        <input type="hidden" name="inativos" value="1">
        <?php endif; ?>
        <div class="campo">
            <label for="busca">Buscar produto</label>
            <div class="input-wrap">
                <svg viewBox="0 0 24 24">
                    <circle cx="11" cy="11" r="8" />
                    <path d="m21 21-4.3-4.3" />
                </svg>
                <input class="controle" type="search" id="busca" name="busca" placeholder="Buscar por nome ou SKU" value="<?= e($buscaAtual) ?>">
            </div>
        </div>
        <div class="campo">
            <label for="disponibilidade">Disponibilidade</label>
            <select class="controle" id="disponibilidade" name="disponibilidade">
                <option value="todos" <?= $disponibilidadeAtual === "todos" ? "selected" : "" ?>>Todos os produtos</option>
                <option value="disponivel" <?= $disponibilidadeAtual === "disponivel" ? "selected" : "" ?>>Disponíveis</option>
                <option value="baixo" <?= $disponibilidadeAtual === "baixo" ? "selected" : "" ?>>Estoque baixo</option>
                <option value="zerado" <?= $disponibilidadeAtual === "zerado" ? "selected" : "" ?>>Sem estoque</option>
            </select>
        </div>
        <div class="campo">
            <label for="ordem">Ordenar por</label>
            <select class="controle" id="ordem" name="ordem">
                <option value="nome_asc" <?= $ordemAtual === "nome_asc" ? "selected" : "" ?>>Nome (A–Z)</option>
                <option value="nome_desc" <?= $ordemAtual === "nome_desc" ? "selected" : "" ?>>Nome (Z–A)</option>
                <option value="estoque_desc" <?= $ordemAtual === "estoque_desc" ? "selected" : "" ?>>Maior estoque</option>
                <option value="estoque_asc" <?= $ordemAtual === "estoque_asc" ? "selected" : "" ?>>Menor estoque</option>
                <option value="preco_desc" <?= $ordemAtual === "preco_desc" ? "selected" : "" ?>>Maior preço</option>
                <option value="preco_asc" <?= $ordemAtual === "preco_asc" ? "selected" : "" ?>>Menor preço</option>
                <option value="recentes" <?= $ordemAtual === "recentes" ? "selected" : "" ?>>Mais recentes</option>
            </select>
        </div>
        <div class="filtros-acoes">
            <button type="submit" class="btn btn-principal">Filtrar</button>
            <?php if (
                $buscaAtual !== "" ||
                $disponibilidadeAtual !== "todos" ||
                $ordemAtual !== "nome_asc"
            ): ?>
            <a class="btn btn-secundario" href="<?= $visualizandoInativos ? "produtos.php?inativos=1" : "produtos.php" ?>">
                Limpar
            </a>
            <?php endif; ?>
        </div>
    </form>
    <div class="tabela-container">
        <table>
            <thead>
                <tr>
                    <th>Produto / SKU</th>
                    <th>Estoque atual</th>
                    <th>Mínimo</th>
                    <th>Preço unitário</th>
                    <th>Situação</th>
                    <th>Ações</th>
                </tr>
            </thead>
            <tbody>
            <?php if ($totalExibidos > 0): ?>
            <?php foreach ($produtos as $produto): ?>
            <?php
            $quantidade = (int) $produto["quantidade"];
            $estoqueMinimo = (int) $produto["estoque_minimo"];
            $ativo = (int) $produto["ativo"] === 1;
            $estoqueBaixo = $quantidade <= $estoqueMinimo;
            if ($estoqueMinimo <= 0) {
                $percentual = $quantidade > 0 ? 100 : 0;
            } else {
                $percentual = min(100, ($quantidade / max($estoqueMinimo * 2, 1)) * 100);
            }
            if ($quantidade > 0 && $percentual < 7) {
                $percentual = 7;
            }
            ?>
            <tr>
                <td>
                    <div class="produto">
                        <div class="produto-icone">
                            <svg viewBox="0 0 24 24">
                                <path d="M21 8 12 3 3 8l9 5 9-5Z" />
                                <path d="M3 8v8l9 5 9-5V8" />
                                <path d="M12 13v8" />
                            </svg>
                        </div>
                        <div>
                            <strong><?= e($produto["nome"]) ?></strong>
                            <small><?= e($produto["sku"]) ?></small>
                        </div>
                    </div>
                </td>
                <td>
                    <div class="estoque-numero">
                        <?= $quantidade ?>
                        <span>un.</span>
                    </div>
                    <div class="barra-estoque <?= $estoqueBaixo ? "baixo" : "" ?>">
                        <span style="width: <?= number_format($percentual, 1, ".", "") ?>%"></span>
                    </div>
                </td>
                <td><?= $estoqueMinimo ?></td>
                <td class="preco">
                    R$ <?= number_format((float)$produto["preco"], 2, ",", ".") ?>
                </td>
                <td>
                    <?php if (!$ativo): ?>
                    <span class="status status-inativo">Inativo</span>
                    <?php elseif ($estoqueBaixo): ?>
                    <span class="status status-baixo">Estoque baixo</span>
                    <?php else: ?>
                    <span class="status status-ok">Disponível</span>
                    <?php endif; ?>
                </td>
                <td class="acoes">
                    <div class="acoes-wrap">
                        <?php if ($ativo): ?>
                        <button type="button" class="btn btn-pequeno btn-movimentar abrir-movimentacao" data-id="<?= (int)$produto["id"] ?>" data-nome="<?= e($produto["nome"]) ?>" data-sku="<?= e($produto["sku"]) ?>" data-quantidade="<?= $quantidade ?>">
                            Movimentar
                        </button>
                        <a class="btn btn-pequeno btn-editar" href="editar_produto.php?id=<?= (int)$produto["id"] ?>">
                            Editar
                        </a>
                        <form method="POST" action="<?= e($urlAtual) ?>" onsubmit="return confirm('Deseja realmente inativar este produto?');">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfProdutos) ?>">
                            <input type="hidden" name="id" value="<?= (int)$produto["id"] ?>">
                            <button type="submit" name="inativar" class="btn btn-pequeno btn-inativar">Inativar</button>
                        </form>
                        <?php else: ?>
                        <form method="POST" action="<?= e($urlAtual) ?>" onsubmit="return confirm('Deseja reativar este produto?');">
                            <input type="hidden" name="csrf_token" value="<?= e($csrfProdutos) ?>">
                            <input type="hidden" name="id" value="<?= (int)$produto["id"] ?>">
                            <button type="submit" name="reativar" class="btn btn-pequeno btn-reativar">Reativar</button>
                        </form>
                        <?php endif; ?>
                    </div>
                </td>
            </tr>
            <?php endforeach; ?>
            <?php else: ?>
            <tr>
                <td colspan="6" class="vazio">Nenhum produto encontrado com os filtros selecionados.</td>
            </tr>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="rodape-tabela">
        <?php if ($totalPaginas > 1): ?>
            <span><?= $deslocamento + 1 ?> a <?= $deslocamento + $totalExibidos ?> de <?= $totalFiltrado ?> produtos</span>
            <nav class="paginacao" aria-label="Paginação de produtos">
                <?php if ($paginaAtual > 1): ?>
                    <a class="btn btn-secundario btn-pequeno" rel="prev"
                       href="<?= e(urlProdutos($filtrosAtuais, $paginaAtual - 1)) ?>">Anterior</a>
                <?php endif; ?>
                <span>Página <?= $paginaAtual ?> de <?= $totalPaginas ?></span>
                <?php if ($paginaAtual < $totalPaginas): ?>
                    <a class="btn btn-secundario btn-pequeno" rel="next"
                       href="<?= e(urlProdutos($filtrosAtuais, $paginaAtual + 1)) ?>">Próxima</a>
                <?php endif; ?>
            </nav>
        <?php else: ?>
            <span><?= $totalFiltrado ?> <?= $totalFiltrado === 1 ? "produto" : "produtos" ?></span>
        <?php endif; ?>
    </div>
</section>
<footer class="rodape">IconFlow · Gestão de estoque, clientes e vendas</footer>
</main>
</div>
</div>
<div class="modal-fundo" id="modalMovimentacao">
    <div class="modal">
        <div class="modal-cabecalho">
            <h3>Movimentar estoque</h3>
            <button type="button" class="fechar-modal" data-fechar="modalMovimentacao" aria-label="Fechar">×</button>
        </div>
        <form method="POST" action="<?= e($urlAtual) ?>">
            <input type="hidden" name="csrf_token" value="<?= e($csrfProdutos) ?>">
            <div class="modal-conteudo">
                <input type="hidden" name="id" id="movimentacaoProdutoId">
                <div class="produto-selecionado" id="movimentacaoProdutoTexto">Produto selecionado</div>
                <div class="modal-grid">
                    <div class="campo">
                        <label for="tipo">Tipo</label>
                        <select class="controle" name="tipo" id="tipo" required >
                            <option value="ENTRADA">Entrada</option>
                            <option value="SAIDA">Saída</option>
                        </select>
                    </div>
                    <div class="campo">
                        <label for="quantidade_movimentacao">Quantidade</label>
                        <input class="controle" type="number" id="quantidade_movimentacao" name="quantidade_movimentacao" min="1" value="1" required >
                    </div>
                    <div class="campo campo-largo">
                        <label for="observacao">Observação (opcional)</label>
                        <textarea class="controle" id="observacao" name="observacao" maxlength="255" placeholder="Informe uma observação sobre a movimentação"></textarea>
                    </div>
                </div>
                <div class="modal-rodape">
                    <button type="button" class="btn btn-secundario" data-fechar="modalMovimentacao">Cancelar</button>
                    <button type="submit" class="btn btn-principal" name="movimentar">Registrar movimentação</button>
                </div>
            </div>
        </form>
    </div>
</div>
<script>
const modalMovimentacao = document.getElementById("modalMovimentacao");

function abrirModal(modal) {
    if (!modal) return;
    modal.classList.add("aberto");
    document.body.style.overflow = "hidden";
}

function fecharModal(modal) {
    if (!modal) return;
    modal.classList.remove("aberto");
    document.body.style.overflow = "";
}

document.querySelectorAll("[data-fechar]").forEach(function (botao) {
    botao.addEventListener("click", function () {
        fecharModal(document.getElementById(this.dataset.fechar));
    });
});

document.querySelectorAll(".abrir-movimentacao").forEach(function (botao) {
    botao.addEventListener("click", function () {
        const { id, nome, sku, quantidade } = this.dataset;
        document.getElementById("movimentacaoProdutoId").value = id;
        document.getElementById("movimentacaoProdutoTexto").textContent = nome + " · " + sku + " (" + quantidade + " un.)";
        document.getElementById("tipo").value = "ENTRADA";
        document.getElementById("quantidade_movimentacao").value = "1";
        document.getElementById("observacao").value = "";
        abrirModal(modalMovimentacao);
    });
});

document.querySelectorAll(".modal-fundo").forEach(function (modal) {
    modal.addEventListener("click", function (evento) {
        if (evento.target === modal) fecharModal(modal);
    });
});

document.addEventListener("keydown", function (evento) {
    if (evento.key === "Escape") fecharModal(modalMovimentacao);
});
</script>
</body>
</html>
