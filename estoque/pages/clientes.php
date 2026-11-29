<?php
declare(strict_types=1);

include("../includes/proteger.php");
include("../includes/conexao.php");

// Identificador do utilizador autenticado, validado em proteger.php.
$usuarioId = (int) $_SESSION["usuario_id"];

function e($valor): string {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}

function definirMensagem(string $texto, string $tipo): void {
    $_SESSION["mensagem_clientes"] = ["texto" => $texto, "tipo" => $tipo];
}

function recuperarMensagem(): array {
    $mensagem = $_SESSION["mensagem_clientes"] ?? ["texto" => "", "tipo" => ""];
    unset($_SESSION["mensagem_clientes"]);
    return $mensagem;
}

function urlClientes(array $filtros, int $pagina = 1): string {
    if ($pagina > 1) {
        $filtros["pagina"] = $pagina;
    }
    return $filtros ? "clientes.php?" . http_build_query($filtros) : "clientes.php";
}

function inicialNome(string $nome): string {
    preg_match('/^./u', trim($nome), $letras);
    $letra = $letras[0] ?? "U";
    return function_exists("mb_strtoupper")
        ? mb_strtoupper($letra, "UTF-8")
        : strtr(strtoupper($letra), [
            "á" => "Á", "à" => "À", "â" => "Â", "ã" => "Ã", "é" => "É",
            "ê" => "Ê", "í" => "Í", "ó" => "Ó", "ô" => "Ô", "õ" => "Õ",
            "ú" => "Ú", "ç" => "Ç"
        ]);
}

function iniciaisCliente(string $nome): string {
    $partes = preg_split('/\s+/u', trim($nome), -1, PREG_SPLIT_NO_EMPTY);
    if (!$partes) {
        return "?";
    }
    $iniciais = inicialNome($partes[0]);
    if (count($partes) > 1) {
        $iniciais .= inicialNome($partes[count($partes) - 1]);
    }
    return $iniciais;
}

// Impede a interpretação de texto como fórmula na exportação.
function textoExcel($valor): string {
    $texto = (string)($valor ?? "");
    if (preg_match('/^[\x00-\x20]*[=+\-@]/u', $texto) === 1) {
        return "'" . $texto;
    }
    return $texto;
}

// Apenas opções conhecidas podem definir a ordenação SQL.
$ordensSql = [
    "nome_asc" => "c.nome ASC, c.id ASC",
    "nome_desc" => "c.nome DESC, c.id ASC",
    "compras_desc" => "compras DESC, c.nome ASC, c.id ASC",
    "gasto_desc" => "total_gasto DESC, c.nome ASC, c.id ASC",
    "recentes" => "c.id DESC"
];

$visualizandoInativos = isset($_GET["inativos"]);
$buscaAtual = is_string($_GET["busca"] ?? null) ? trim($_GET["busca"]) : "";
$ordemAtual = $_GET["ordem"] ?? "nome_asc";
if (!is_string($ordemAtual) || !isset($ordensSql[$ordemAtual])) {
    $ordemAtual = "nome_asc";
}

$paginaInformada = filter_var($_GET["pagina"] ?? 1, FILTER_VALIDATE_INT);
$paginaAtual = ($paginaInformada !== false && $paginaInformada > 0) ? $paginaInformada : 1;
$porPagina = 50;
$ativoFiltro = $visualizandoInativos ? 0 : 1;

$filtrosAtuais = [];
if ($visualizandoInativos) {
    $filtrosAtuais["inativos"] = 1;
}
if ($buscaAtual !== "") {
    $filtrosAtuais["busca"] = $buscaAtual;
}
if ($ordemAtual !== "nome_asc") {
    $filtrosAtuais["ordem"] = $ordemAtual;
}

if (empty($_SESSION["csrf_clientes"]) || !is_string($_SESSION["csrf_clientes"])) {
    $_SESSION["csrf_clientes"] = bin2hex(random_bytes(32));
}
$csrfClientes = $_SESSION["csrf_clientes"];

// Inativação e reativação são operações independentes e usam consultas preparadas.
if ($_SERVER["REQUEST_METHOD"] === "POST" &&
    (isset($_POST["inativar"]) || isset($_POST["reativar"]))) {
    $tokenEnviado = $_POST["csrf_token"] ?? null;
    if (!is_string($tokenEnviado) || !hash_equals($csrfClientes, $tokenEnviado)) {
        http_response_code(403);
        exit("Pedido inválido. Atualize a página e tente novamente.");
    }

    $id = filter_input(INPUT_POST, "id", FILTER_VALIDATE_INT);
    $inativar = isset($_POST["inativar"]);
    if ($id === false || $id === null || $id <= 0) {
        definirMensagem("Cliente inválido.", "erro");
    } else {
        try {
            $novoEstado = $inativar ? 0 : 1;
            $estadoAnterior = $inativar ? 1 : 0;
            $stmt = $conn->prepare("UPDATE clientes SET ativo = ? WHERE id = ? AND usuario_id = ? AND ativo = ?");
            $stmt->bind_param("iiii", $novoEstado, $id, $usuarioId, $estadoAnterior);
            $stmt->execute();
            $alterados = $stmt->affected_rows;
            $stmt->close();

            if ($alterados > 0) {
                definirMensagem($inativar ? "Cliente inativado com sucesso." : "Cliente reativado com sucesso.", "sucesso");
            } else {
                definirMensagem("Cliente não encontrado ou com a situação já atualizada.", "erro");
            }
        } catch (Throwable $erro) {
            error_log("IconFlow - alteração de cliente: " . $erro->getMessage());
            definirMensagem("Não foi possível atualizar a situação do cliente.", "erro");
        }
    }

    // Mantém a navegação anterior: inativar mostra ativos; reativar mostra inativos.
    if ($inativar) {
        unset($filtrosAtuais["inativos"]);
    } else {
        $filtrosAtuais["inativos"] = 1;
    }
    header("Location: " . urlClientes($filtrosAtuais, $paginaAtual));
    exit;
}

$indicadores = ["ativos" => 0, "inativos" => 0, "com_compras" => 0, "compras" => 0, "total_compras" => 0.0];
$clientes = [];
$totalFiltrado = 0;
$totalPaginas = 1;
$deslocamento = 0;
$mensagemErro = "";

$origemSql = " FROM clientes c WHERE c.usuario_id = ? AND c.ativo = ?";
$tipos = "ii";
$valores = [$usuarioId, $ativoFiltro];
if ($buscaAtual !== "") {
    $origemSql .= " AND (c.nome LIKE ? OR c.email LIKE ? OR c.telefone LIKE ?)";
    $termo = "%" . $buscaAtual . "%";
    $tipos .= "sss";
    array_push($valores, $termo, $termo, $termo);
}

$sqlClientes = "SELECT c.id, c.nome, c.telefone, c.email, c.idade, c.genero, c.ativo,
    COUNT(v.id) AS compras, COALESCE(SUM(v.total), 0) AS total_gasto,
    MAX(v.data_venda) AS ultima_compra
    FROM clientes c LEFT JOIN vendas v ON v.cliente_id = c.id AND v.usuario_id = c.usuario_id
    WHERE c.usuario_id = ? AND c.ativo = ?";
if ($buscaAtual !== "") {
    $sqlClientes .= " AND (c.nome LIKE ? OR c.email LIKE ? OR c.telefone LIKE ?)";
}
$sqlClientes .= " GROUP BY c.id, c.nome, c.telefone, c.email, c.idade, c.genero, c.ativo
    ORDER BY " . $ordensSql[$ordemAtual];

try {
    $consultaIndicadores = $conn->prepare("SELECT
        (SELECT COUNT(*) FROM clientes WHERE usuario_id = ? AND ativo = 1) AS ativos,
        (SELECT COUNT(*) FROM clientes WHERE usuario_id = ? AND ativo = 0) AS inativos,
        (SELECT COUNT(DISTINCT cliente_id) FROM vendas WHERE usuario_id = ?) AS com_compras,
        (SELECT COUNT(*) FROM vendas WHERE usuario_id = ?) AS compras,
        (SELECT COALESCE(SUM(total), 0) FROM vendas WHERE usuario_id = ?) AS total_compras");
    $consultaIndicadores->bind_param("iiiii", $usuarioId, $usuarioId, $usuarioId, $usuarioId, $usuarioId);
    $consultaIndicadores->execute();
    $dados = $consultaIndicadores->get_result()->fetch_assoc();
    $consultaIndicadores->close();
    if ($dados) {
        $indicadores = [
            "ativos" => (int)$dados["ativos"],
            "inativos" => (int)$dados["inativos"],
            "com_compras" => (int)$dados["com_compras"],
            "compras" => (int)$dados["compras"],
            "total_compras" => (float)$dados["total_compras"]
        ];
    }

    $sqlContagem = "SELECT COUNT(*)" . $origemSql;
    $stmtContagem = $conn->prepare($sqlContagem);
    $stmtContagem->bind_param($tipos, ...$valores);
    $stmtContagem->execute();
    $stmtContagem->bind_result($totalFiltrado);
    $stmtContagem->fetch();
    $stmtContagem->close();

    $totalFiltrado = (int)$totalFiltrado;
    $totalPaginas = 1 + intdiv(max(0, $totalFiltrado - 1), $porPagina);
    $paginaAtual = min($paginaAtual, $totalPaginas);
    $deslocamento = ($paginaAtual - 1) * $porPagina;

    if (($_GET["exportar"] ?? "") !== "excel") {
        $stmtLista = $conn->prepare($sqlClientes . " LIMIT ? OFFSET ?");
        $valoresLista = array_merge($valores, [$porPagina, $deslocamento]);
        $stmtLista->bind_param($tipos . "ii", ...$valoresLista);
        $stmtLista->execute();
        $resultado = $stmtLista->get_result();
        $clientes = $resultado->fetch_all(MYSQLI_ASSOC);
        $resultado->free();
        $stmtLista->close();
    }
} catch (Throwable $erro) {
    error_log("IconFlow - consulta de clientes: " . $erro->getMessage());
    $mensagemErro = "Não foi possível consultar os clientes. Tente novamente.";
}

$totalCadastrados = $indicadores["ativos"] + $indicadores["inativos"];
$urlAtual = urlClientes($filtrosAtuais, $paginaAtual);
$urlExportar = urlClientes($filtrosAtuais + ["exportar" => "excel"]);
$urlLimpar = $visualizandoInativos ? "clientes.php?inativos=1" : "clientes.php";

if (($_GET["exportar"] ?? "") === "excel") {
    if ($mensagemErro !== "") {
        http_response_code(500);
        exit("Não foi possível gerar o relatório. Tente novamente.");
    }

    $nomeArquivo = "relatorio_clientes_iconflow_" . date("Y-m-d_H-i-s") . ".xls";
    $situacao = $visualizandoInativos ? "Clientes inativos" : "Clientes ativos";
    $buscaRelatorio = $buscaAtual !== "" ? $buscaAtual : "Todos";
    $nomesOrdenacao = [
        "nome_asc" => "Nome (A-Z)", "nome_desc" => "Nome (Z-A)",
        "compras_desc" => "Mais compras", "gasto_desc" => "Maior valor gasto",
        "recentes" => "Mais recentes"
    ];

    try {
        // bind_result permite percorrer o resultado sem carregar todos os clientes em memória.
        $stmtExcel = $conn->prepare($sqlClientes);
        $stmtExcel->bind_param($tipos, ...$valores);
        $stmtExcel->execute();
        $stmtExcel->bind_result($idExcel, $nomeExcel, $telefoneExcel, $emailExcel,
            $idadeExcel, $generoExcel, $ativoExcel, $comprasExcel, $gastoExcel, $ultimaCompraExcel);
    } catch (Throwable $erro) {
        error_log("IconFlow - exportação de clientes: " . $erro->getMessage());
        http_response_code(500);
        exit("Não foi possível gerar o relatório. Tente novamente.");
    }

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
td, th { padding: 8px; border: 1px solid #94a3b8; }
.titulo { background: #0f172a; color: #fff; font-size: 18px; font-weight: bold; text-align: center; }
.subtitulo { background: #162033; color: #fff; text-align: center; }
.secao { background: #1e293b; color: #fff; font-weight: bold; }
.rotulo { background: #e2e8f0; font-weight: bold; }
.cabecalho { background: #2563eb; color: #fff; font-weight: bold; text-align: center; }
.numero { text-align: center; }
.valor { text-align: right; }
.texto { mso-number-format: "\\@"; }
</style>
</head>
<body>
<table>
<tr><td colspan="8" class="titulo">ICONFLOW - RELATÓRIO DE CLIENTES</td></tr>
<tr><td colspan="8" class="subtitulo">Gestão de estoque, clientes e vendas</td></tr>
<tr>
    <td class="rotulo">Gerado em</td><td><?= date("d/m/Y H:i") ?></td>
    <td class="rotulo">Visualização</td><td><?= e($situacao) ?></td>
    <td class="rotulo">Busca</td><td class="texto"><?= e(textoExcel($buscaRelatorio)) ?></td>
    <td class="rotulo">Ordenação</td><td><?= e($nomesOrdenacao[$ordemAtual]) ?></td>
</tr>
<tr><td colspan="8"></td></tr>
<tr><td colspan="8" class="secao">RESUMO</td></tr>
<tr>
    <td class="rotulo">Clientes cadastrados</td><td class="numero"><?= $totalCadastrados ?></td>
    <td class="rotulo">Clientes ativos</td><td class="numero"><?= $indicadores["ativos"] ?></td>
    <td class="rotulo">Clientes inativos</td><td class="numero"><?= $indicadores["inativos"] ?></td>
    <td class="rotulo">Clientes com compras</td><td class="numero"><?= $indicadores["com_compras"] ?></td>
</tr>
<tr>
    <td class="rotulo">Compras registradas</td><td class="numero"><?= $indicadores["compras"] ?></td>
    <td class="rotulo">Total em compras</td><td class="valor">R$ <?= number_format($indicadores["total_compras"], 2, ",", ".") ?></td>
    <td class="rotulo">Registos exportados</td><td class="numero"><?= $totalFiltrado ?></td>
    <td colspan="2"></td>
</tr>
<tr><td colspan="8"></td></tr>
<tr>
    <th class="cabecalho">Cliente</th><th class="cabecalho">Telefone</th>
    <th class="cabecalho">E-mail</th><th class="cabecalho">Idade</th>
    <th class="cabecalho">Género</th><th class="cabecalho">Compras</th>
    <th class="cabecalho">Total gasto</th><th class="cabecalho">Situação</th>
</tr>
<?php
    while ($stmtExcel->fetch()):
?>
<tr>
    <td class="texto"><?= e(textoExcel($nomeExcel)) ?></td>
    <td class="texto"><?= e(textoExcel($telefoneExcel)) ?></td>
    <td class="texto"><?= e(textoExcel($emailExcel)) ?></td>
    <td class="numero"><?= (int)$idadeExcel ?></td>
    <td class="texto"><?= e(textoExcel($generoExcel)) ?></td>
    <td class="numero"><?= (int)$comprasExcel ?></td>
    <td class="valor">R$ <?= number_format((float)$gastoExcel, 2, ",", ".") ?></td>
    <td><?= (int)$ativoExcel === 1 ? "Ativo" : "Inativo" ?></td>
</tr>
<?php endwhile; ?>
<?php if ($totalFiltrado === 0): ?>
<tr><td colspan="8">Nenhum cliente encontrado.</td></tr>
<?php endif; ?>
</table>
</body>
</html>
<?php
    $stmtExcel->close();
    exit;
}

$mensagemSessao = recuperarMensagem();
$mensagem = $mensagemErro !== "" ? $mensagemErro : (string)($mensagemSessao["texto"] ?? "");
$tipoMensagem = $mensagemErro !== "" ? "erro" : (string)($mensagemSessao["tipo"] ?? "");
$nomeUsuario = (string)($_SESSION["nome"] ?? "Usuário");
$inicialUsuario = inicialNome($nomeUsuario);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Clientes | IconFlow</title>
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
select {
    font: inherit;
}
button {
    cursor: pointer;
}
svg {
    display: block;
}
.layout {
    min-height: 100vh;
    display: flex;
}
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
    background: #111c2f;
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
}
.cabecalho p {
    color: #8eb5dc;
}
.cabecalho-acoes {
    display: flex;
    gap: 12px;
}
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
.btn-historico,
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
.indicadores {
    display: grid;
    grid-template-columns:
        repeat(4, minmax(0, 1fr));
    gap: 14px;
    margin-bottom: 28px;
}
.indicador {
    position: relative;
    min-height: 165px;
    display: block;
    padding: 20px;
    border: 1px solid var(--borda);
    border-radius: 14px;
    background: var(--superficie);
    color: inherit;
    transition: .2s;
}
.indicador:hover {
    transform: translateY(-3px);
    border-color: var(--azul-claro);
    background: #18253a;
    box-shadow:
        0 10px 25px
        rgba(0, 0, 0, .18);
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
.filtros {
    display: grid;
    grid-template-columns:
        minmax(300px, 1fr)
        175px
        auto;
    gap: 22px;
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
    background: var(--campo);
    color: var(--branco);
}
.input-wrap .controle {
    padding-left: 45px;
}
.controle:focus {
    border-color: var(--azul-claro);
}
.filtros-acoes {
    display: flex;
    gap: 8px;
}
.tabela-container {
    width: 100%;
    overflow-x: auto;
}
table {
    width: 100%;
    min-width: 900px;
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
    border-bottom:
        1px solid
        rgba(51, 65, 85, .75);
    color: #c5dff7;
    font-size: 13px;
    vertical-align: middle;
}
tbody tr:last-child td {
    border-bottom: none;
}
tbody tr:hover {
    background:
        rgba(56, 189, 248, .025);
}
.cliente-link {
    min-width: 235px;
    display: flex;
    align-items: center;
    gap: 14px;
    color: inherit;
}
.cliente-avatar {
    width: 45px;
    height: 45px;
    flex: 0 0 auto;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 1px solid #365b7d;
    border-radius: 50%;
    background: #203d61;
    color: #b9dcfa;
    font-size: 13px;
    font-weight: bold;
}
.cliente-link strong {
    display: block;
    margin-bottom: 5px;
    color: var(--branco);
}
.cliente-link:hover strong {
    color: var(--azul-claro);
}
.cliente-link small,
.contato small,
.compras small {
    display: block;
    margin-top: 5px;
    color: #6ea3d3;
    font-size: 11px;
}
.contato {
    min-width: 190px;
}
.total-gasto {
    color: var(--branco);
    font-weight: bold;
    white-space: nowrap;
}
.acoes {
    min-width: 250px;
}
.acoes-wrap {
    display: flex;
    align-items: center;
    gap: 7px;
}
.acoes form {
    display: inline-flex;
}
.rodape-tabela {
    display: flex;
    align-items: center;
    justify-content: space-between;
    gap: 20px;
    padding: 18px 28px;
    border-top: 1px solid var(--borda);
    color: #6f9bc7;
    font-size: 11px;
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
@media (max-width: 1150px) {
    .indicadores {
        grid-template-columns:
            repeat(2, 1fr);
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
        grid-template-columns:
            repeat(2, 1fr);
    }
    .acesso-rapido {
        display: none;
    }
    .cabecalho {
        flex-direction: column;
    }
    .filtros {
        grid-template-columns: 1fr;
    }
}
@media (max-width: 600px) {
    .conteudo {
        padding: 25px 16px;
    }
    .indicadores,
    .menu {
        grid-template-columns: 1fr;
    }
    .cabecalho-acoes,
    .filtros-acoes {
        width: 100%;
        flex-direction: column;
    }
    .cabecalho-acoes .btn,
    .filtros-acoes .btn {
        width: 100%;
    }
    .logo-iconflow {
        width: 160px;
    }
}
/* Paginação e acessibilidade */
.paginacao { display: flex; align-items: center; flex-wrap: wrap; gap: 12px; }
.paginacao a { padding: 8px 12px; border: 1px solid #36516f; border-radius: 8px; color: #d5e7fa; }
.paginacao a:hover { border-color: var(--azul-claro); color: var(--azul-claro); }
.menu a:focus-visible, .btn:focus-visible, .tab:focus-visible,
.cliente-link:focus-visible, .paginacao a:focus-visible {
    outline: 2px solid var(--azul-claro);
    outline-offset: 3px;
}
@media (max-width: 600px) {
    .rodape-tabela { align-items: flex-start; flex-direction: column; }
}
</style>
</head>
<body>
<div class="layout">
<aside class="sidebar">
    <div class="marca"><img src="../img/logo-iconflow.png" alt="IconFlow - Gestão Integrada" class="logo-iconflow"></div>
    <div class="negocio"><strong>Meu negócio</strong><span>Estoque · Clientes · Vendas</span></div>
    <div class="menu-titulo">PRINCIPAL</div>
    <nav class="menu">
        <a href="../index.php">
            <svg viewBox="0 0 24 24"><rect x="3" y="3" width="7" height="7" rx="1"/><rect x="14" y="3" width="7" height="7" rx="1"/><rect x="3" y="14" width="7" height="7" rx="1"/><rect x="14" y="14" width="7" height="7" rx="1"/></svg>
            Visão geral
        </a>
        <a href="produtos.php">
            <svg viewBox="0 0 24 24"><path d="M21 8 12 3 3 8l9 5 9-5Z"/><path d="M3 8v8l9 5 9-5V8"/><path d="M12 13v8"/></svg>
            Produtos
        </a>
        <a href="clientes.php" class="ativo" aria-current="page">
            <svg viewBox="0 0 24 24"><circle cx="9" cy="7" r="4"/><path d="M2 21v-2a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v2"/><path d="M17 11a4 4 0 0 1 5 4v6"/></svg>
            Clientes
        </a>
        <a href="vendas.php">
            <svg viewBox="0 0 24 24"><circle cx="9" cy="20" r="1"/><circle cx="19" cy="20" r="1"/><path d="M3 4h2l2.5 11h11l2-7H7"/></svg>
            Nova venda
        </a>
        <a href="lista_vendas.php">
            <svg viewBox="0 0 24 24"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2Z"/><path d="M9 8h6M9 12h6"/></svg>
            Vendas realizadas
        </a>
        <a href="movimentacoes.php">
            <svg viewBox="0 0 24 24"><path d="M20 7H5"/><path d="m16 3 4 4-4 4"/><path d="M4 17h15"/><path d="m8 13-4 4 4 4"/></svg>
            Movimentações
        </a>
    </nav>
    <div class="acesso-rapido">
        <div class="menu-titulo">ACESSO RÁPIDO</div>
        <nav class="menu">
            <a href="cadastrar_produto.php"><svg viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>Novo produto</a>
            <a href="cadastrar_cliente.php"><svg viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>Novo cliente</a>
        </nav>
    </div>
    <div class="sair">
        <nav class="menu"><a href="../logout.php"><svg viewBox="0 0 24 24"><path d="M10 17l5-5-5-5"/><path d="M15 12H3"/><path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2h-4"/></svg>Sair</a></nav>
    </div>
</aside>
<div class="area">
<header class="barra-superior">
    <div class="breadcrumb">
        <svg viewBox="0 0 24 24"><circle cx="9" cy="7" r="4"/><path d="M2 21v-2a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v2"/></svg>
        <span>Workspace</span><span>/</span><strong>Clientes</strong>
    </div>
    <div class="usuario-topo">
        <a href="<?= e($urlAtual) ?>" title="Atualizar" aria-label="Atualizar listagem">
            <svg viewBox="0 0 24 24"><path d="M20 11a8 8 0 1 0 2 5"/><path d="M20 4v7h-7"/></svg>
        </a>
        <div class="avatar" title="<?= e($nomeUsuario) ?>"><?= e($inicialUsuario) ?></div>
    </div>
</header>
<main class="conteudo">
<section class="cabecalho">
    <div>
        <div class="eyebrow">OPERAÇÃO INTEGRADA</div>
        <h2>Clientes</h2>
        <p>Conheça cada cliente e acompanhe seu relacionamento com o negócio.</p>
    </div>
    <div class="cabecalho-acoes">
        <a href="<?= e($urlExportar) ?>" class="btn btn-secundario">
            <svg viewBox="0 0 24 24"><path d="M12 3v12"/><path d="m7 10 5 5 5-5"/><path d="M5 21h14"/></svg>
            Exportar Excel
        </a>
        <?php if (!$visualizandoInativos): ?>
        <a href="cadastrar_cliente.php" class="btn btn-principal">
            <svg viewBox="0 0 24 24"><path d="M12 5v14M5 12h14"/></svg>
            Novo cliente
        </a>
        <?php endif; ?>
    </div>
</section>

<?php if ($mensagem !== ""): ?>
<div class="mensagem <?= $tipoMensagem === "sucesso" ? "mensagem-sucesso" : "mensagem-erro" ?>" role="status">
    <?= e($mensagem) ?>
</div>
<?php endif; ?>

<section class="indicadores">
    <a href="clientes_cadastrados.php" class="indicador" title="Consultar clientes cadastrados">
        <div class="indicador-topo"><span class="indicador-label">Clientes cadastrados</span><div class="indicador-icone"><svg viewBox="0 0 24 24"><circle cx="9" cy="7" r="4"/><path d="M2 21v-2a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v2"/></svg></div></div>
        <div class="indicador-valor"><?= $totalCadastrados ?></div>
        <div class="indicador-info"><?= $indicadores["ativos"] ?> ativos · <?= $indicadores["inativos"] ?> inativos</div>
    </a>
    <a href="clientes_com_compras.php" class="indicador" title="Consultar clientes com compras">
        <div class="indicador-topo"><span class="indicador-label">Clientes com compras</span><div class="indicador-icone"><svg viewBox="0 0 24 24"><circle cx="9" cy="20" r="1"/><circle cx="19" cy="20" r="1"/><path d="M3 4h2l2.5 11h11l2-7H7"/></svg></div></div>
        <div class="indicador-valor"><?= $indicadores["com_compras"] ?></div>
        <div class="indicador-info">Desde o início da operação</div>
    </a>
    <a href="compras_registradas.php" class="indicador" title="Consultar compras registradas">
        <div class="indicador-topo"><span class="indicador-label">Compras registradas</span><div class="indicador-icone"><svg viewBox="0 0 24 24"><path d="M6 3h12v18l-3-2-3 2-3-2-3 2Z"/><path d="M9 8h6M9 12h6"/></svg></div></div>
        <div class="indicador-valor"><?= $indicadores["compras"] ?></div>
        <div class="indicador-info">Histórico completo preservado</div>
    </a>
    <a href="total_compras.php" class="indicador" title="Consultar total em compras">
        <div class="indicador-topo"><span class="indicador-label">Total em compras</span><div class="indicador-icone"><svg viewBox="0 0 24 24"><rect x="3" y="6" width="18" height="12" rx="2"/><circle cx="12" cy="12" r="3"/></svg></div></div>
        <div class="indicador-valor">R$ <?= number_format($indicadores["total_compras"], 2, ",", ".") ?></div>
        <div class="indicador-info">Soma de todas as vendas</div>
    </a>
</section>

<section class="painel">
    <div class="painel-topo">
        <nav class="tabs" aria-label="Situação dos clientes">
            <a href="clientes.php" class="tab <?= !$visualizandoInativos ? "ativo" : "" ?>">Ativos <span><?= $indicadores["ativos"] ?></span></a>
            <a href="clientes.php?inativos=1" class="tab <?= $visualizandoInativos ? "ativo" : "" ?>">Inativos <span><?= $indicadores["inativos"] ?></span></a>
        </nav>
        <span class="resultados"><?= $totalFiltrado ?> <?= $totalFiltrado === 1 ? "resultado" : "resultados" ?></span>
    </div>
    <form method="GET" action="clientes.php" class="filtros">
        <?php if ($visualizandoInativos): ?><input type="hidden" name="inativos" value="1"><?php endif; ?>
        <div class="campo">
            <label for="busca">Buscar cliente</label>
            <div class="input-wrap">
                <svg viewBox="0 0 24 24"><circle cx="11" cy="11" r="8"/><path d="m21 21-4.3-4.3"/></svg>
                <input class="controle" type="search" id="busca" name="busca" placeholder="Buscar nome, e-mail ou telefone" value="<?= e($buscaAtual) ?>">
            </div>
        </div>
        <div class="campo">
            <label for="ordem">Ordenar por</label>
            <select class="controle" id="ordem" name="ordem">
                <option value="nome_asc" <?= $ordemAtual === "nome_asc" ? "selected" : "" ?>>Nome (A-Z)</option>
                <option value="nome_desc" <?= $ordemAtual === "nome_desc" ? "selected" : "" ?>>Nome (Z-A)</option>
                <option value="compras_desc" <?= $ordemAtual === "compras_desc" ? "selected" : "" ?>>Mais compras</option>
                <option value="gasto_desc" <?= $ordemAtual === "gasto_desc" ? "selected" : "" ?>>Maior valor gasto</option>
                <option value="recentes" <?= $ordemAtual === "recentes" ? "selected" : "" ?>>Mais recentes</option>
            </select>
        </div>
        <div class="filtros-acoes">
            <button type="submit" class="btn btn-principal">Filtrar</button>
            <?php if ($buscaAtual !== "" || $ordemAtual !== "nome_asc"): ?>
            <a href="<?= e($urlLimpar) ?>" class="btn btn-secundario">Limpar</a>
            <?php endif; ?>
        </div>
    </form>

    <div class="tabela-container">
        <table>
            <thead>
                <tr><th>Cliente</th><th>Contato</th><th>Compras</th><th>Total gasto</th><th>Ações</th></tr>
            </thead>
            <tbody>
            <?php if ($mensagemErro !== ""): ?>
                <tr><td colspan="5" class="vazio">Não foi possível apresentar os dados.</td></tr>
            <?php elseif (count($clientes) === 0): ?>
                <tr><td colspan="5" class="vazio">Nenhum cliente encontrado com os filtros selecionados.</td></tr>
            <?php else: ?>
                <?php foreach ($clientes as $cliente): ?>
                    <?php $clienteAtivo = (int)$cliente["ativo"] === 1; ?>
                    <tr>
                        <td>
                            <a href="visualizar_cliente.php?id=<?= (int)$cliente["id"] ?>" class="cliente-link" title="Visualizar dados de <?= e($cliente["nome"]) ?>">
                                <div class="cliente-avatar"><?= e(iniciaisCliente((string)$cliente["nome"])) ?></div>
                                <div><strong><?= e($cliente["nome"]) ?></strong><small><?= e($cliente["genero"]) ?> · <?= (int)$cliente["idade"] ?> anos</small></div>
                            </a>
                        </td>
                        <td class="contato"><?= e($cliente["email"]) ?><small><?= e($cliente["telefone"]) ?></small></td>
                        <td class="compras">
                            <strong><?= (int)$cliente["compras"] ?></strong>
                            <small>
                                <?php if (!empty($cliente["ultima_compra"])): ?>
                                    Última: <?= e(date("d/m/Y, H:i", strtotime($cliente["ultima_compra"]))) ?>
                                <?php else: ?>
                                    Nenhuma compra
                                <?php endif; ?>
                            </small>
                        </td>
                        <td class="total-gasto">R$ <?= number_format((float)$cliente["total_gasto"], 2, ",", ".") ?></td>
                        <td class="acoes">
                            <div class="acoes-wrap">
                                <a href="historico_cliente.php?id=<?= (int)$cliente["id"] ?>" class="btn btn-pequeno btn-historico">Histórico</a>
                                <?php if ($clienteAtivo): ?>
                                    <a href="editar_cliente.php?id=<?= (int)$cliente["id"] ?>" class="btn btn-pequeno btn-editar">Editar</a>
                                    <form method="POST" action="<?= e($urlAtual) ?>" onsubmit="return confirm('Deseja realmente inativar este cliente?');">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrfClientes) ?>">
                                        <input type="hidden" name="id" value="<?= (int)$cliente["id"] ?>">
                                        <button type="submit" name="inativar" class="btn btn-pequeno btn-inativar">Inativar</button>
                                    </form>
                                <?php else: ?>
                                    <form method="POST" action="<?= e($urlAtual) ?>" onsubmit="return confirm('Deseja reativar este cliente?');">
                                        <input type="hidden" name="csrf_token" value="<?= e($csrfClientes) ?>">
                                        <input type="hidden" name="id" value="<?= (int)$cliente["id"] ?>">
                                        <button type="submit" name="reativar" class="btn btn-pequeno btn-reativar">Reativar</button>
                                    </form>
                                <?php endif; ?>
                            </div>
                        </td>
                    </tr>
                <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
        </table>
    </div>
    <div class="rodape-tabela">
        <span>
            <?php if ($totalFiltrado > 0): ?>
                <?= $deslocamento + 1 ?> a <?= $deslocamento + count($clientes) ?> de <?= $totalFiltrado ?> registos
            <?php else: ?>
                <?= $totalFiltrado ?> registos
            <?php endif; ?>
        </span>
        <?php if ($totalPaginas > 1 && $mensagemErro === ""): ?>
            <nav class="paginacao" aria-label="Paginação de clientes">
                <?php if ($paginaAtual > 1): ?>
                    <a href="<?= e(urlClientes($filtrosAtuais, $paginaAtual - 1)) ?>" rel="prev">Anterior</a>
                <?php endif; ?>
                <span>Página <?= $paginaAtual ?> de <?= $totalPaginas ?></span>
                <?php if ($paginaAtual < $totalPaginas): ?>
                    <a href="<?= e(urlClientes($filtrosAtuais, $paginaAtual + 1)) ?>" rel="next">Próxima</a>
                <?php endif; ?>
            </nav>
        <?php else: ?>
            <span><?= $visualizandoInativos ? "Clientes inativos" : "Clientes ativos" ?></span>
        <?php endif; ?>
    </div>
</section>
<footer class="rodape">IconFlow · Gestão de estoque, clientes e vendas</footer>
</main>
</div>
</div>
</body>
</html>
