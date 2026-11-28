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

function textoExcel($valor): string {
    $texto = (string)($valor ?? "");

    // Evita a interpretação de dados externos como fórmulas do Excel.
    if (preg_match('/^[\s\x{FEFF}\x{200B}\x{200C}\x{200D}]*[=+\-@]/u', $texto)) {
        $texto = "'" . $texto;
    }

    return e($texto);
}

function formatarData(?string $data): string {
    if (empty($data)) {
        return "";
    }

    $timestamp = strtotime($data);
    return $timestamp !== false ? date("d/m/Y H:i", $timestamp) : "Data inválida";
}

function formatarDataFiltro(string $data): string {
    if ($data === "") {
        return "Não informado";
    }

    $dataObj = DateTimeImmutable::createFromFormat("!Y-m-d", $data);
    return $dataObj && $dataObj->format("Y-m-d") === $data
        ? $dataObj->format("d/m/Y")
        : "Data inválida";
}

function dataValida(string $data): bool {
    if ($data === "") {
        return true;
    }

    $dataObj = DateTimeImmutable::createFromFormat("!Y-m-d", $data);
    return $dataObj !== false && $dataObj->format("Y-m-d") === $data;
}

function campoFiltro(string $campo): string {
    $valor = $_GET[$campo] ?? "";
    return is_string($valor) ? trim($valor) : "";
}

function consultar(mysqli $conn, string $sql, string $tipos = "", array $parametros = []): mysqli_stmt {
    $stmt = $conn->prepare($sql);

    if ($tipos !== "") {
        $stmt->bind_param($tipos, ...$parametros);
    }

    $stmt->execute();
    return $stmt;
}

// Validação dos filtros antes da consulta.
$busca = campoFiltro("busca");
$tipoFiltro = strtoupper(campoFiltro("tipo"));
$dataInicio = campoFiltro("data_inicio");
$dataFim = campoFiltro("data_fim");

$tiposPermitidos = ["", "ENTRADA", "SAIDA", "VENDA"];
if (!in_array($tipoFiltro, $tiposPermitidos, true)) {
    $tipoFiltro = "";
}

$mensagemErro = "";
if (strlen($busca) > 150) {
    $mensagemErro = "A pesquisa deve ter até 150 caracteres.";
} elseif (!dataValida($dataInicio) || !dataValida($dataFim)) {
    $mensagemErro = "Informe datas válidas para o período.";
} elseif ($dataInicio !== "" && $dataFim !== "" && $dataInicio > $dataFim) {
    $mensagemErro = "A data inicial não pode ser posterior à data final.";
}

$where = ["m.usuario_id = ?"];
$tipos = "i";
$parametros = [$usuarioId];

if ($busca !== "") {
    $termo = str_replace(["!", "%", "_"], ["!!", "!%", "!_"], $busca);
    $termo = "%" . $termo . "%";
    $where[] = "(p.nome LIKE ? ESCAPE '!' OR p.sku LIKE ? ESCAPE '!' OR m.observacao LIKE ? ESCAPE '!')";
    $tipos .= "sss";
    array_push($parametros, $termo, $termo, $termo);
}

if ($tipoFiltro !== "") {
    $where[] = "m.tipo = ?";
    $tipos .= "s";
    $parametros[] = $tipoFiltro;
}

if ($dataInicio !== "") {
    $where[] = "m.data_movimentacao >= ?";
    $tipos .= "s";
    $parametros[] = $dataInicio . " 00:00:00";
}

if ($dataFim !== "") {
    $where[] = "m.data_movimentacao < DATE_ADD(?, INTERVAL 1 DAY)";
    $tipos .= "s";
    $parametros[] = $dataFim;
}

$whereSql = $where ? "WHERE " . implode(" AND ", $where) : "";
$origemSql = "FROM movimentacoes m INNER JOIN produtos p ON p.id = m.produto_id AND p.usuario_id = m.usuario_id";

$resumoEntrada = ["total" => 0];
$resumoSaida = ["total" => 0];
$resumoVenda = ["total" => 0];
$totalMov = ["total" => 0];
$resumoFiltrado = ["registos" => 0, "entradas" => 0, "saidas" => 0, "vendas" => 0];
$resultado = null;

$porPagina = 50;
$paginaInformada = filter_var($_GET["pagina"] ?? 1, FILTER_VALIDATE_INT);
$paginaAtual = (is_int($paginaInformada) && $paginaInformada > 0) ? $paginaInformada : 1;
$totalPaginas = 1;
$deslocamento = 0;

$parametrosFiltro = array_filter([
    "busca" => $busca,
    "tipo" => $tipoFiltro,
    "data_inicio" => $dataInicio,
    "data_fim" => $dataFim
], static fn($valor) => $valor !== "");

$linkExportar = "movimentacoes.php?" . http_build_query($parametrosFiltro + ["exportar" => "excel"]);

try {
    // Indicadores gerais: não são afetados pelos filtros ou pela paginação.
    $stmtGeral = consultar($conn, "
        SELECT
            COALESCE(SUM(CASE WHEN tipo = 'ENTRADA' THEN quantidade ELSE 0 END), 0) AS entradas,
            COALESCE(SUM(CASE WHEN tipo = 'SAIDA' THEN quantidade ELSE 0 END), 0) AS saidas,
            COALESCE(SUM(CASE WHEN tipo = 'VENDA' THEN quantidade ELSE 0 END), 0) AS vendas,
            COUNT(*) AS registos
        FROM movimentacoes
        WHERE usuario_id = ?
    ", "i", [$usuarioId]);
    $resumoGeral = $stmtGeral->get_result()->fetch_assoc();
    $stmtGeral->close();

    $resumoEntrada["total"] = $resumoGeral["entradas"];
    $resumoSaida["total"] = $resumoGeral["saidas"];
    $resumoVenda["total"] = $resumoGeral["vendas"];
    $totalMov["total"] = $resumoGeral["registos"];

    if ($mensagemErro === "") {
        // O resumo filtrado serve para a paginação e o relatório completo.
        $sqlResumo = "
            SELECT
                COUNT(*) AS registos,
                COALESCE(SUM(CASE WHEN m.tipo = 'ENTRADA' THEN m.quantidade ELSE 0 END), 0) AS entradas,
                COALESCE(SUM(CASE WHEN m.tipo = 'SAIDA' THEN m.quantidade ELSE 0 END), 0) AS saidas,
                COALESCE(SUM(CASE WHEN m.tipo = 'VENDA' THEN m.quantidade ELSE 0 END), 0) AS vendas
            $origemSql
            $whereSql
        ";
        $stmtResumo = consultar($conn, $sqlResumo, $tipos, $parametros);
        $resumoFiltrado = $stmtResumo->get_result()->fetch_assoc();
        $stmtResumo->close();

        $totalFiltrado = (int)$resumoFiltrado["registos"];
        $totalPaginas = 1 + intdiv(max(0, $totalFiltrado - 1), $porPagina);
        $paginaAtual = min($paginaAtual, $totalPaginas);
        $deslocamento = ($paginaAtual - 1) * $porPagina;

        $sql = "
            SELECT m.id, m.tipo, m.quantidade, m.observacao,
                   m.data_movimentacao, p.nome AS nome_produto, p.sku
            $origemSql
            $whereSql
            ORDER BY m.data_movimentacao DESC, m.id DESC
        ";

        if (($_GET["exportar"] ?? null) === "excel") {
            $stmtExportacao = consultar($conn, $sql, $tipos, $parametros);
            $stmtExportacao->bind_result(
                $idMov, $tipoMov, $quantidadeMov, $observacaoMov,
                $dataMov, $nomeProdutoMov, $skuMov
            );
        } else {
            $sql .= " LIMIT ? OFFSET ?";
            $parametrosPagina = array_merge($parametros, [$porPagina, $deslocamento]);
            $stmtLista = consultar($conn, $sql, $tipos . "ii", $parametrosPagina);
            $resultado = $stmtLista->get_result();
        }
    }
} catch (Throwable $erro) {
    error_log("IconFlow - histórico de movimentações: " . $erro->getMessage());
    $mensagemErro = "Não foi possível carregar as movimentações. Tente novamente.";
}

// A exportação usa os mesmos filtros, sem aplicar o limite da página.
if (($_GET["exportar"] ?? null) === "excel" && $mensagemErro !== "") {
    http_response_code(400);
    exit(e($mensagemErro));
}

if (($_GET["exportar"] ?? null) === "excel" && $mensagemErro === "") {
    $nomeArquivo = "relatorio_movimentacoes_iconflow_" . date("Y-m-d_H-i-s") . ".xls";
    header("Content-Type: application/vnd.ms-excel; charset=UTF-8");
    header('Content-Disposition: attachment; filename="' . $nomeArquivo . '"');
    header("Cache-Control: no-store, no-cache, must-revalidate");
    echo "\xEF\xBB\xBF";
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<style>
body {
    font-family:Arial, Helvetica, sans-serif;
    color:#0f172a;
}

table {
    width:100%;
    border-collapse:collapse;
}

td,
th {
    padding:8px;
    border:1px solid #94a3b8;
}

.titulo {
    background:#0f172a;
    color:#ffffff;
    font-size:18px;
    font-weight:bold;
    text-align:center;
}

.subtitulo {
    background:#162033;
    color:#cbd5e1;
    text-align:center;
}

.secao {
    background:#1e293b;
    color:#ffffff;
    font-weight:bold;
}

.rotulo {
    background:#e2e8f0;
    font-weight:bold;
}

.cabecalho {
    background:#2563eb;
    color:#ffffff;
    font-weight:bold;
    text-align:center;
}

.numero {
    text-align:center;
}
</style>
</head>
<body>

<table>
    <tr>
        <td colspan="6" class="titulo">
            ICONFLOW - RELATÓRIO DE MOVIMENTAÇÕES DE ESTOQUE
        </td>
    </tr>

    <tr>
        <td colspan="6" class="subtitulo">
            Gestão de estoque, clientes e vendas
        </td>
    </tr>

    <tr>
        <td class="rotulo">Gerado em</td>
        <td><?php echo date("d/m/Y H:i"); ?></td>

        <td class="rotulo">Tipo</td>
        <td>
            <?php
            if ($tipoFiltro === "") {
                echo "Todos";
            } elseif ($tipoFiltro === "SAIDA") {
                echo "Saída";
            } else {
                echo e(ucfirst(strtolower($tipoFiltro)));
            }
            ?>
        </td>

        <td class="rotulo">Busca</td>
        <td><?php echo $busca !== "" ? textoExcel($busca) : "Todos"; ?></td>
    </tr>

    <tr>
        <td class="rotulo">Data inicial</td>
        <td><?php echo formatarDataFiltro($dataInicio); ?></td>

        <td class="rotulo">Data final</td>
        <td><?php echo formatarDataFiltro($dataFim); ?></td>

        <td class="rotulo">Registros</td>
        <td><?php echo (int)$resumoFiltrado["registos"]; ?></td>
    </tr>

    <tr>
        <td colspan="6"></td>
    </tr>

    <tr>
        <td colspan="6" class="secao">RESUMO</td>
    </tr>

    <tr>
        <td class="rotulo">Unidades de entrada</td>
        <td class="numero"><?php echo (int)$resumoFiltrado["entradas"]; ?></td>

        <td class="rotulo">Unidades de saída</td>
        <td class="numero"><?php echo (int)$resumoFiltrado["saidas"]; ?></td>

        <td class="rotulo">Unidades vendidas</td>
        <td class="numero"><?php echo (int)$resumoFiltrado["vendas"]; ?></td>
    </tr>

    <tr>
        <td colspan="6"></td>
    </tr>

    <tr>
        <th class="cabecalho">Data</th>
        <th class="cabecalho">Produto</th>
        <th class="cabecalho">SKU</th>
        <th class="cabecalho">Tipo</th>
        <th class="cabecalho">Quantidade</th>
        <th class="cabecalho">Observação</th>
    </tr>

    <?php if ((int)$resumoFiltrado["registos"] === 0): ?>
        <tr>
            <td colspan="6">Nenhuma movimentação encontrada.</td>
        </tr>
    <?php else: ?>

        <?php while ($stmtExportacao->fetch()): ?>
        <?php $mov = [
            "data_movimentacao" => $dataMov,
            "nome_produto" => $nomeProdutoMov,
            "sku" => $skuMov,
            "tipo" => $tipoMov,
            "quantidade" => $quantidadeMov,
            "observacao" => $observacaoMov
        ]; ?>
            <tr>
                <td><?php echo formatarData($mov["data_movimentacao"]); ?></td>
                <td><?php echo textoExcel($mov["nome_produto"]); ?></td>
                <td><?php echo textoExcel($mov["sku"]); ?></td>
                <td>
                    <?php
                    echo $mov["tipo"] === "SAIDA"
                        ? "SAÍDA"
                        : e($mov["tipo"]);
                    ?>
                </td>
                <td class="numero"><?php echo (int)$mov["quantidade"]; ?></td>
                <td>
                    <?php
                    echo trim((string)$mov["observacao"]) !== ""
                        ? textoExcel($mov["observacao"])
                        : "Sem observação";
                    ?>
                </td>
            </tr>
        <?php endwhile; ?>

    <?php endif; ?>
</table>

</body>
</html>
<?php
    $stmtExportacao->close();
    exit;
}


$nomeUsuario = (string)($_SESSION["nome"] ?? "Usuário");
preg_match('/^./u', trim($nomeUsuario), $iniciaisNome);
$primeiraLetra = $iniciaisNome[0] ?? "U";
$inicialUsuario = function_exists("mb_strtoupper")
    ? mb_strtoupper($primeiraLetra, "UTF-8")
    : strtr(strtoupper($primeiraLetra), [
        "á" => "Á", "à" => "À", "â" => "Â", "ã" => "Ã",
        "é" => "É", "ê" => "Ê", "í" => "Í", "ó" => "Ó",
        "ô" => "Ô", "õ" => "Õ", "ú" => "Ú", "ç" => "Ç"
    ]);

function linkPagina(int $pagina, array $filtros): string {
    return "movimentacoes.php?" . http_build_query($filtros + ["pagina" => $pagina]);
}
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Movimentações | IconFlow</title>

<style>
:root {
    --fundo:#0f172a;
    --menu:#08111f;
    --superficie:#162033;
    --campo:#0c1c31;
    --borda:#334155;
    --azul:#2563eb;
    --azul-claro:#38bdf8;
    --branco:#f8fafc;
    --texto:#cbd5e1;
    --texto-fraco:#94a3b8;
    --verde:#22c55e;
    --verde-claro:#86efac;
    --vermelho:#ef4444;
    --vermelho-claro:#fca5a5;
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
    background:var(--fundo);
    color:var(--branco);
    font-family:Arial, Helvetica, sans-serif;
}

a {
    color:inherit;
    text-decoration:none;
}

button,
input,
select {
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
    background:var(--menu);
    border-right:1px solid var(--borda);
    scrollbar-width:none;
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
    color:var(--vermelho-claro);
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
    min-height:45px;
    display:inline-flex;
    align-items:center;
    justify-content:center;
    gap:8px;
    padding:0 15px;
    border:1px solid transparent;
    border-radius:9px;
    color:white;
    font-weight:bold;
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
    stroke-width:1.9;
    stroke-linecap:round;
    stroke-linejoin:round;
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
    grid-template-columns:repeat(4,minmax(0,1fr));
    gap:16px;
    margin-bottom:24px;
}

.resumo {
    position:relative;
    min-height:128px;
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
}

.resumo-entrada::before {
    background:var(--verde);
}

.resumo-saida::before {
    background:var(--vermelho);
}

.resumo-venda::before {
    background:var(--azul);
}

.resumo-total::before {
    background:var(--azul-claro);
}

.resumo-topo {
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:15px;
}

.resumo-icone {
    width:39px;
    height:39px;
    display:flex;
    align-items:center;
    justify-content:center;
    border:1px solid var(--borda);
    border-radius:10px;
    background:rgba(15,23,42,.7);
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

.resumo-entrada .resumo-icone {
    color:var(--verde-claro);
}

.resumo-saida .resumo-icone {
    color:var(--vermelho-claro);
}

.resumo-venda .resumo-icone {
    color:#93c5fd;
}

.resumo-total .resumo-icone {
    color:var(--azul-claro);
}

.resumo-label {
    color:var(--texto-fraco);
    font-size:12px;
}

.resumo-numero {
    margin-top:13px;
    font-size:29px;
    font-weight:bold;
}

.resumo-unidade {
    margin-left:5px;
    color:#64748b;
    font-size:11px;
    font-weight:normal;
}

/* =========================
   FILTROS E TABELA
========================= */
.card {
    border:1px solid var(--borda);
    border-radius:15px;
    background:var(--superficie);
}

.filtros-area {
    padding:21px;
    border-bottom:1px solid var(--borda);
}

.filtros-topo {
    margin-bottom:17px;
}

.filtros-topo strong {
    display:block;
    margin-bottom:4px;
    font-size:14px;
}

.filtros-topo span {
    color:var(--texto-fraco);
    font-size:11px;
}

.filtros {
    display:grid;
    grid-template-columns:minmax(260px,2fr) 1fr 1fr 1fr auto;
    gap:12px;
    align-items:end;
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

.tabela-area {
    padding:0 21px 21px;
}

.tabela-info {
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:15px;
    padding:18px 0 12px;
}

.tabela-info strong {
    font-size:14px;
}

.tabela-info span {
    color:var(--texto-fraco);
    font-size:11px;
}

.table-wrap {
    overflow-x:auto;
    border:1px solid var(--borda);
    border-radius:11px;
    scrollbar-width:none;
}

.table-wrap::-webkit-scrollbar {
    display:none;
}

table {
    width:100%;
    min-width:920px;
    border-collapse:collapse;
}

thead th {
    padding:13px 15px;
    border-bottom:1px solid var(--borda);
    background:#0a1323;
    color:#9ebbd6;
    font-size:11px;
    text-align:left;
}

tbody td {
    padding:14px 15px;
    border-bottom:1px solid rgba(51,65,85,.75);
    color:#dce8f5;
    font-size:13px;
}

tbody tr:last-child td {
    border-bottom:none;
}

.col-data {
    width:145px;
    white-space:nowrap;
}

.col-tipo {
    width:110px;
}

.col-quantidade {
    width:105px;
    text-align:center;
}

.col-observacao {
    min-width:220px;
}

.produto-nome {
    color:var(--branco);
    font-weight:bold;
}

.sku {
    color:#84b7e2;
    font-family:monospace;
}

.badge {
    min-width:76px;
    display:inline-flex;
    justify-content:center;
    padding:6px 9px;
    border-radius:999px;
    font-size:10px;
    font-weight:bold;
}

.badge-entrada {
    border:1px solid rgba(34,197,94,.18);
    background:rgba(34,197,94,.12);
    color:#6ee7b7;
}

.badge-saida {
    border:1px solid rgba(239,68,68,.18);
    background:rgba(239,68,68,.12);
    color:#fca5a5;
}

.badge-venda {
    border:1px solid rgba(59,130,246,.22);
    background:rgba(37,99,235,.15);
    color:#93c5fd;
}

.quantidade {
    font-weight:bold;
}

.quantidade.entrada {
    color:#86efac;
}

.quantidade.saida {
    color:#fca5a5;
}

.quantidade.venda {
    color:#93c5fd;
}

.observacao {
    color:#cbd5e1;
}

.sem-observacao {
    color:#64748b;
    font-style:italic;
}

.vazio {
    padding:55px 20px;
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
@media(max-width:1180px) {
    .cards-resumo {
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
    .filtros,
    .menu {
        grid-template-columns:1fr;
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
    margin-bottom:20px;
    padding:14px 16px;
    border:1px solid rgba(239,68,68,.3);
    border-radius:10px;
    background:rgba(239,68,68,.1);
    color:#fca5a5;
}
.rodape-paginacao {
    display:flex;
    align-items:center;
    justify-content:space-between;
    flex-wrap:wrap;
    gap:12px;
    padding:18px 0 0;
    color:var(--texto-fraco);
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
.menu a:focus-visible {
    outline:2px solid var(--azul-claro);
    outline-offset:3px;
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

        <a href="lista_vendas.php">
            <svg viewBox="0 0 24 24">
                <path d="M6 3h12v18l-3-2-3 2-3-2-3 2Z"/>
                <path d="M9 8h6M9 12h6"/>
            </svg>
            Vendas realizadas
        </a>

        <a href="movimentacoes.php" class="ativo">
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
        <strong>Movimentações</strong>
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
    <div class="eyebrow">CONTROLE DE ESTOQUE</div>

    <div class="cabecalho-linha">
        <div>
            <h1>Movimentações de estoque</h1>

            <p>
                Acompanhe entradas, saídas e movimentações geradas pelas vendas.
            </p>
        </div>

        <a
            href="<?php echo e($linkExportar); ?>"
            class="btn btn-secundario"
        >
            <svg viewBox="0 0 24 24">
                <path d="M12 3v12"/>
                <path d="m7 10 5 5 5-5"/>
                <path d="M5 21h14"/>
            </svg>
            Exportar Excel
        </a>
    </div>
</section>

<?php if ($mensagemErro !== ""): ?>
    <div class="mensagem-erro" role="alert"><?php echo e($mensagemErro); ?></div>
<?php endif; ?>

<section class="cards-resumo">

    <article class="resumo resumo-entrada">
        <div class="resumo-topo">
            <span class="resumo-label">
                Unidades de entrada
            </span>

            <div class="resumo-icone">
                <svg viewBox="0 0 24 24">
                    <path d="M12 20V4"/>
                    <path d="m6 10 6-6 6 6"/>
                </svg>
            </div>
        </div>

        <div class="resumo-numero">
            <?php echo $mensagemErro === "" ? (int)$resumoEntrada["total"] : "—"; ?>
            <span class="resumo-unidade">un.</span>
        </div>
    </article>

    <article class="resumo resumo-saida">
        <div class="resumo-topo">
            <span class="resumo-label">
                Unidades de saída
            </span>

            <div class="resumo-icone">
                <svg viewBox="0 0 24 24">
                    <path d="M12 4v16"/>
                    <path d="m18 14-6 6-6-6"/>
                </svg>
            </div>
        </div>

        <div class="resumo-numero">
            <?php echo $mensagemErro === "" ? (int)$resumoSaida["total"] : "—"; ?>
            <span class="resumo-unidade">un.</span>
        </div>
    </article>

    <article class="resumo resumo-venda">
        <div class="resumo-topo">
            <span class="resumo-label">
                Unidades vendidas
            </span>

            <div class="resumo-icone">
                <svg viewBox="0 0 24 24">
                    <circle cx="9" cy="20" r="1"/>
                    <circle cx="19" cy="20" r="1"/>
                    <path d="M3 4h2l2.5 11h11l2-7H7"/>
                </svg>
            </div>
        </div>

        <div class="resumo-numero">
            <?php echo $mensagemErro === "" ? (int)$resumoVenda["total"] : "—"; ?>
            <span class="resumo-unidade">un.</span>
        </div>
    </article>

    <article class="resumo resumo-total">
        <div class="resumo-topo">
            <span class="resumo-label">
                Registros no histórico
            </span>

            <div class="resumo-icone">
                <svg viewBox="0 0 24 24">
                    <path d="M4 6h16"/>
                    <path d="M4 12h16"/>
                    <path d="M4 18h16"/>
                </svg>
            </div>
        </div>

        <div class="resumo-numero">
            <?php echo $mensagemErro === "" ? (int)$totalMov["total"] : "—"; ?>
            <span class="resumo-unidade">registros</span>
        </div>
    </article>

</section>

<section class="card">

<div class="filtros-area">
    <div class="filtros-topo">
        <strong>Filtrar movimentações</strong>

        <span>
            Localize registros por produto, SKU,
            observação, tipo ou período.
        </span>
    </div>

    <form
        method="GET"
        class="filtros"
    >

        <div class="campo">
            <label for="busca">Buscar</label>

            <input
                class="controle"
                type="text"
                id="busca"
                name="busca"
                placeholder="Produto, SKU ou observação..."
                value="<?php echo e($busca); ?>"
            >
        </div>

        <div class="campo">
            <label for="tipo">Tipo</label>

            <select
                class="controle"
                id="tipo"
                name="tipo"
            >
                <option value="">
                    Todos
                </option>

                <option
                    value="ENTRADA"
                    <?php echo $tipoFiltro === "ENTRADA" ? "selected" : ""; ?>
                >
                    Entrada
                </option>

                <option
                    value="SAIDA"
                    <?php echo $tipoFiltro === "SAIDA" ? "selected" : ""; ?>
                >
                    Saída
                </option>

                <option
                    value="VENDA"
                    <?php echo $tipoFiltro === "VENDA" ? "selected" : ""; ?>
                >
                    Venda
                </option>
            </select>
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
                href="movimentacoes.php"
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
</div>

<div class="tabela-area">

    <div class="tabela-info">
        <strong>Histórico</strong>

        <span>
            <?php echo $mensagemErro === "" ? (int)$resumoFiltrado["registos"] : "—"; ?>
            registro(s) encontrado(s)
        </span>
    </div>

    <div class="table-wrap">
        <table>

            <thead>
                <tr>
                    <th class="col-data">Data</th>
                    <th>Produto</th>
                    <th>SKU</th>
                    <th class="col-tipo">Tipo</th>
                    <th class="col-quantidade">Quantidade</th>
                    <th class="col-observacao">Observação</th>
                </tr>
            </thead>

            <tbody>

            <?php if ($mensagemErro !== "" || $resultado === null || $resultado->num_rows === 0): ?>

                <tr>
                    <td colspan="6">
                        <div class="vazio">
                            Nenhuma movimentação encontrada.
                        </div>
                    </td>
                </tr>

            <?php else: ?>

                <?php while ($mov = $resultado->fetch_assoc()): ?>

                    <?php
                    $tipo = strtoupper($mov["tipo"]);

                    if ($tipo === "ENTRADA") {
                        $badge = "badge-entrada";
                        $classeQuantidade = "entrada";
                        $textoTipo = "ENTRADA";
                        $sinal = "+";
                    } elseif ($tipo === "SAIDA") {
                        $badge = "badge-saida";
                        $classeQuantidade = "saida";
                        $textoTipo = "SAÍDA";
                        $sinal = "-";
                    } else {
                        $badge = "badge-venda";
                        $classeQuantidade = "venda";
                        $textoTipo = "VENDA";
                        $sinal = "-";
                    }
                    ?>

                    <tr>
                        <td class="col-data">
                            <?php echo e(formatarData($mov["data_movimentacao"])); ?>
                        </td>

                        <td>
                            <span class="produto-nome">
                                <?php echo e($mov["nome_produto"]); ?>
                            </span>
                        </td>

                        <td>
                            <span class="sku">
                                <?php echo e($mov["sku"]); ?>
                            </span>
                        </td>

                        <td>
                            <span class="badge <?php echo $badge; ?>">
                                <?php echo $textoTipo; ?>
                            </span>
                        </td>

                        <td class="col-quantidade">
                            <span class="quantidade <?php echo $classeQuantidade; ?>">
                                <?php echo $sinal . (int)$mov["quantidade"]; ?>
                            </span>
                        </td>

                        <td class="col-observacao">

                            <?php if (trim((string)$mov["observacao"]) !== ""): ?>

                                <span class="observacao">
                                    <?php echo e($mov["observacao"]); ?>
                                </span>

                            <?php else: ?>

                                <span class="sem-observacao">
                                    Sem observação
                                </span>

                            <?php endif; ?>

                        </td>
                    </tr>

                <?php endwhile; ?>

            <?php endif; ?>

            </tbody>

        </table>
    </div>

    <?php if ($mensagemErro === "" && (int)$resumoFiltrado["registos"] > 0): ?>
    <div class="rodape-paginacao">
        <span>
            <?php echo $deslocamento + 1; ?> a
            <?php echo $deslocamento + $resultado->num_rows; ?> de
            <?php echo (int)$resumoFiltrado["registos"]; ?> registos
        </span>

        <?php if ($totalPaginas > 1): ?>
        <nav class="paginacao" aria-label="Paginação das movimentações">
            <?php if ($paginaAtual > 1): ?>
                <a href="<?php echo e(linkPagina($paginaAtual - 1, $parametrosFiltro)); ?>" rel="prev">Anterior</a>
            <?php endif; ?>
            <span>Página <?php echo $paginaAtual; ?> de <?php echo $totalPaginas; ?></span>
            <?php if ($paginaAtual < $totalPaginas): ?>
                <a href="<?php echo e(linkPagina($paginaAtual + 1, $parametrosFiltro)); ?>" rel="next">Próxima</a>
            <?php endif; ?>
        </nav>
        <?php endif; ?>
    </div>
    <?php endif; ?>

</div>

</section>

<footer class="rodape">
    IconFlow · Histórico de entradas, saídas e vendas
</footer>

</main>
</div>
</div>

<?php
if ($resultado instanceof mysqli_result) {
    $resultado->free();
}
if (isset($stmtLista) && $stmtLista instanceof mysqli_stmt) {
    $stmtLista->close();
}
?>
</body>
</html>