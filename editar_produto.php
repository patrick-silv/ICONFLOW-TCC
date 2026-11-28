<?php
include("../includes/proteger.php");
include("../includes/conexao.php");
// A identificação da conta vem da sessão, nunca do formulário.
$usuarioId = filter_var($_SESSION["usuario_id"] ?? null, FILTER_VALIDATE_INT);
if (!is_int($usuarioId) || $usuarioId < 1) {
    http_response_code(403);
    exit("Sessão inválida. Inicie sessão novamente.");
}

function e($valor): string {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}

function campoTexto(string $campo): string {
    $valor = $_POST[$campo] ?? "";
    return is_string($valor) ? trim($valor) : "";
}

function comprimentoTexto(string $valor): int {
    return function_exists("mb_strlen")
        ? mb_strlen($valor, "UTF-8")
        : (preg_match_all('/./us', $valor) ?: 0);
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

$mensagem = "";
$tipoMensagem = "";

$id = filter_var($_GET["id"] ?? null, FILTER_VALIDATE_INT);
if (!is_int($id) || $id <= 0) {
    header("Location: produtos.php");
    exit;
}

// O token identifica pedidos legítimos desta sessão.
if (empty($_SESSION["csrf_editar_produto"]) || !is_string($_SESSION["csrf_editar_produto"])) {
    $_SESSION["csrf_editar_produto"] = bin2hex(random_bytes(32));
}

$csrfProduto = $_SESSION["csrf_editar_produto"];

try {
    $stmt = $conn->prepare("
        SELECT id, nome, sku, quantidade, estoque_minimo, preco, ativo
        FROM produtos
        WHERE id = ? AND usuario_id = ?
        LIMIT 1
    ");
    $stmt->bind_param("ii", $id, $usuarioId);
    $stmt->execute();
    $produto = $stmt->get_result()->fetch_assoc();
    $stmt->close();
} catch (Throwable $erro) {
    error_log("IconFlow - consulta de produto: " . $erro->getMessage());
    http_response_code(500);
    exit("Não foi possível carregar o produto. Tente novamente mais tarde.");
}

if (!$produto) {
    header("Location: produtos.php");
    exit;
}

if ($_SERVER["REQUEST_METHOD"] !== "POST" && ($_GET["sucesso"] ?? null) === "1") {
    $mensagem = "Produto atualizado com sucesso.";
    $tipoMensagem = "sucesso";
}
$tipoAjuste = "";
$quantidadeAjusteCampo = "";
$observacao = "";

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["atualizar"])) {
    $tipoMensagem = "erro";
    $tokenEnviado = $_POST["csrf_token"] ?? null;
    if (!is_string($tokenEnviado) || !hash_equals($csrfProduto, $tokenEnviado)) {
        http_response_code(403);
        $mensagem = "Pedido inválido. Atualize a página e tente novamente.";
    } else {
        $nome = campoTexto("nome");
        $sku = campoTexto("sku");
        $estoqueMinimoCampo = campoTexto("estoque_minimo");
        $precoCampo = campoTexto("preco");
        $tipoAjuste = strtoupper(campoTexto("tipo_ajuste"));
        $quantidadeAjusteCampo = campoTexto("quantidade_ajuste");
        $observacao = campoTexto("observacao");
        $estoqueMinimo = filter_var($estoqueMinimoCampo, FILTER_VALIDATE_INT);
        $precoNormalizado = str_replace(",", ".", $precoCampo);
        $preco = filter_var($precoNormalizado, FILTER_VALIDATE_FLOAT);
        $quantidadeAjuste = filter_var($quantidadeAjusteCampo, FILTER_VALIDATE_INT);
        if ($nome === "") {
            $mensagem = "O nome do produto é obrigatório.";
        } elseif (preg_match('//u', $nome) !== 1 || comprimentoTexto($nome) > 150) {
            $mensagem = "O nome deve ter até 150 caracteres válidos.";
        } elseif ($sku === "") {
            $mensagem = "O SKU é obrigatório.";
        } elseif (preg_match('//u', $sku) !== 1 || comprimentoTexto($sku) > 50) {
            $mensagem = "O SKU deve ter até 50 caracteres válidos.";
        } elseif ($estoqueMinimo === false || $estoqueMinimo < 0 || $estoqueMinimo > 2147483647) {
            $mensagem = "Informe um estoque mínimo válido, igual ou superior a zero.";
        } elseif (
              preg_match('/^\d+(?:\.\d{1,2})?$/D', $precoNormalizado) !== 1 ||
            $preco === false || !is_finite($preco) || $preco < 0 || $preco > 99999999.99
        ) {
            $mensagem = "Informe um preço válido, com até duas casas decimais.";
        } elseif (!in_array($tipoAjuste, ["", "ENTRADA", "SAIDA"], true)) {
            $mensagem = "Selecione uma operação válida.";
        } elseif (
            $tipoAjuste !== "" &&
            ($quantidadeAjuste === false || $quantidadeAjuste <= 0 || $quantidadeAjuste > 2147483647)
        ) {
            $mensagem = "Informe uma quantidade inteira maior que zero.";
        } elseif (
            $tipoAjuste !== "" &&
            (preg_match('//u', $observacao) !== 1 || comprimentoTexto($observacao) > 255)
        ) {
            $mensagem = "A observação deve ter até 255 caracteres válidos.";
        } else {
            $transacaoIniciada = false;
            try {

                // A chave única do SKU mantém a proteção mesmo com pedidos simultâneos.
                $stmtSku = $conn->prepare("
                    SELECT id FROM produtos WHERE sku = ? AND id != ? AND usuario_id = ? LIMIT 1
                ");
                $stmtSku->bind_param("sii", $sku, $id, $usuarioId);
                $stmtSku->execute();
                $skuExiste = $stmtSku->get_result()->num_rows > 0;
                $stmtSku->close();
                if ($skuExiste) {
                    throw new DomainException("Já existe outro produto com esse SKU.");
                }
                $conn->begin_transaction();
                $transacaoIniciada = true;

                // Bloqueia o produto até concluir a edição e o registo da movimentação.
                $stmtEstoque = $conn->prepare("
                    SELECT quantidade FROM produtos WHERE id = ? AND usuario_id = ? FOR UPDATE
                ");
                $stmtEstoque->bind_param("ii", $id, $usuarioId);
                $stmtEstoque->execute();
                $dadosEstoque = $stmtEstoque->get_result()->fetch_assoc();
                $stmtEstoque->close();
                if (!$dadosEstoque) {
                    throw new DomainException("O produto já não está disponível.");
                }
                $estoqueAtual = (int)$dadosEstoque["quantidade"];
                $novoEstoque = $estoqueAtual;
                if ($tipoAjuste === "ENTRADA") {
                    if ($quantidadeAjuste > 2147483647 - $estoqueAtual) {
                        throw new DomainException("A quantidade excede o limite permitido para o estoque.");
                    }
                    $novoEstoque += $quantidadeAjuste;
                } elseif ($tipoAjuste === "SAIDA") {
                    if ($quantidadeAjuste > $estoqueAtual) {
                        throw new DomainException(
                            "Não é possível retirar mais unidades do que existem no estoque."
                        );
                    }
                    $novoEstoque -= $quantidadeAjuste;
                }
                $stmtAtualiza = $conn->prepare("
                    UPDATE produtos
                    SET nome = ?, sku = ?, quantidade = ?, estoque_minimo = ?, preco = ?
                    WHERE id = ? AND usuario_id = ?
                ");
                $stmtAtualiza->bind_param(
                    "ssiidii", $nome, $sku, $novoEstoque, $estoqueMinimo, $preco, $id, $usuarioId
                );
                if (!$stmtAtualiza->execute()) {
                    throw new RuntimeException("Falha ao atualizar o produto.");
                }
                $stmtAtualiza->close();
                if ($tipoAjuste === "ENTRADA" || $tipoAjuste === "SAIDA") {
                    $observacaoMov = $observacao !== ""
                        ? $observacao
                        : "Ajuste realizado na edição do produto";
                    $stmtMov = $conn->prepare("
                        INSERT INTO movimentacoes (usuario_id, produto_id, tipo, quantidade, observacao)
                        VALUES (?, ?, ?, ?, ?)
                    ");
                    $stmtMov->bind_param("iisis", $usuarioId, $id, $tipoAjuste, $quantidadeAjuste, $observacaoMov);
                    if (!$stmtMov->execute()) {
                        throw new RuntimeException("Falha ao registar a movimentação.");
                    }
                    $stmtMov->close();
                }
                $conn->commit();
                $transacaoIniciada = false;
                header("Location: editar_produto.php?id=" . $id . "&sucesso=1");
                exit;
            } catch (Throwable $erro) {
                if ($transacaoIniciada) {
                    try {
                        $conn->rollback();
                    } catch (Throwable $erroRollback) {
                        error_log("IconFlow - falha ao reverter transação: " . $erroRollback->getMessage());
                    }
                }
                if ($erro instanceof DomainException) {
                    $mensagem = $erro->getMessage();
                } elseif ($erro instanceof mysqli_sql_exception && (int)$erro->getCode() === 1062) {
                    $mensagem = "Já existe outro produto com esse SKU.";
                } else {
                    error_log("IconFlow - edição de produto: " . $erro->getMessage());
                    $mensagem = "Não foi possível atualizar o produto. Tente novamente.";
                }
            }
        }

        // Retém os dados preenchidos se o pedido não for concluído.
        if ($mensagem !== "") {
            $produto["nome"] = $nome;
            $produto["sku"] = $sku;
            $produto["estoque_minimo"] = $estoqueMinimoCampo;
            $produto["preco"] = $precoNormalizado;
        }
    }
}

$nomeUsuario = (string)($_SESSION["nome"] ?? "Usuário");
$inicialUsuario = inicialNome($nomeUsuario);
$produtoAtivo = (int)$produto["ativo"] === 1;
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Editar Produto | IconFlow</title>
<style>
:root {
    --fundo:#0f172a;
    --menu:#08111f;
    --card:#162033;
    --campo:#0c1c31;
    --borda:#334155;
    --azul:#2563eb;
    --azul-claro:#38bdf8;
    --branco:#f8fafc;
    --texto:#cbd5e1;
    --fraco:#94a3b8;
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
input,
select,
textarea {
    font:inherit;
}

button {
    cursor:pointer;
}

svg {
    display:block;
}

/* Estrutura principal */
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
    background:var(--card);
}

.negocio strong {
    display:block;
    margin-bottom:6px;
    font-size:15px;
}

.negocio span {
    color:var(--fraco);
    font-size:11px;
}

/* Menu lateral */
.menu-titulo {
    margin:0 14px 12px;
    color:var(--fraco);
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

/* Área principal */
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
    background:#111c2f;
}

.breadcrumb {
    display:flex;
    align-items:center;
    gap:12px;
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
}

.conteudo {
    max-width:1100px;
    margin:auto;
    padding:36px 30px;
}

/* Cabeçalho */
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

.cabecalho h1 {
    margin-bottom:10px;
    font-size:35px;
}

.cabecalho p {
    color:var(--fraco);
}

/* Mensagens */
.mensagem {
    margin-bottom:22px;
    padding:14px 16px;
    border:1px solid;
    border-radius:10px;
    font-size:13px;
    font-weight:bold;
}

.sucesso {
    border-color:rgba(34,197,94,.3);
    background:rgba(34,197,94,.1);
    color:#86efac;
}

.erro {
    border-color:rgba(239,68,68,.3);
    background:rgba(239,68,68,.1);
    color:#fca5a5;
}

/* Dados do produto */
.card {
    overflow:hidden;
    border:1px solid var(--borda);
    border-radius:15px;
    background:var(--card);
}

.card-topo {
    display:flex;
    align-items:center;
    justify-content:space-between;
    gap:20px;
    padding:22px 25px;
    border-bottom:1px solid var(--borda);
}

.produto {
    display:flex;
    align-items:center;
    gap:14px;
}

.produto-icone {
    width:46px;
    height:46px;
    flex:0 0 auto;
    display:flex;
    align-items:center;
    justify-content:center;
    border:1px solid #365b7d;
    border-radius:11px;
    background:#1e3855;
    color:#8fc5f3;
}

.produto-icone svg {
    width:22px;
    height:22px;
    fill:none;
    stroke:currentColor;
    stroke-width:1.8;
    stroke-linecap:round;
    stroke-linejoin:round;
}

.produto small {
    display:block;
    margin-top:5px;
    color:#6ea3d3;
}

.status {
    padding:7px 10px;
    border:1px solid rgba(34,197,94,.25);
    border-radius:7px;
    background:rgba(34,197,94,.08);
    color:#6ee7b7;
    font-size:11px;
    font-weight:bold;
}

.status-inativo {
    border-color:rgba(148,163,184,.25);
    background:rgba(148,163,184,.08);
    color:#cbd5e1;
}

/* Formulário */
.formulario {
    padding:27px 25px;
}

.secao {
    margin-bottom:19px;
}

.secao h3 {
    margin-bottom:6px;
    font-size:17px;
}

.secao p {
    color:var(--fraco);
    font-size:12px;
}

.grid {
    display:grid;
    grid-template-columns:repeat(2,1fr);
    gap:20px;
}

.largo {
    grid-column:1 / -1;
}

.campo label {
    display:block;
    margin-bottom:9px;
    color:#abc8e3;
    font-size:12px;
    font-weight:bold;
}

.controle {
    width:100%;
    min-height:54px;
    padding:0 14px;
    border:1px solid #315475;
    border-radius:10px;
    outline:none;
    background:var(--campo);
    color:var(--branco);
}

textarea.controle {
    min-height:90px;
    padding:13px;
    resize:vertical;
}

.controle:focus {
    border-color:var(--azul-claro);
    box-shadow:0 0 0 3px rgba(56,189,248,.08);
}

.divisor {
    margin:28px 0;
    border:0;
    border-top:1px solid var(--borda);
}

/* Estoque */
.estoque-atual {
    margin-bottom:18px;
    padding:17px;
    border:1px solid rgba(56,189,248,.14);
    border-radius:11px;
    background:rgba(56,189,248,.04);
}

.estoque-atual span {
    display:block;
    margin-bottom:5px;
    color:#8eb5dc;
    font-size:11px;
}

.estoque-atual strong {
    font-size:27px;
}

.estoque-atual small {
    color:#8eb5dc;
}

.info {
    margin-top:16px;
    color:var(--fraco);
    font-size:11px;
    line-height:1.6;
}

/* Botões */
.acoes {
    display:flex;
    justify-content:flex-end;
    gap:11px;
    margin-top:28px;
    padding-top:22px;
    border-top:1px solid var(--borda);
}

.btn {
    min-height:48px;
    display:inline-flex;
    align-items:center;
    justify-content:center;
    padding:0 18px;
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

.btn-principal {
    background:linear-gradient(135deg,var(--azul),var(--azul-claro));
}

.btn-secundario {
    border-color:#36516f;
    background:#16253b;
    color:#d5e7fa;
}

.rodape {
    margin-top:24px;
    color:#64748b;
    font-size:11px;
}

/* Responsividade */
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

@media(max-width:600px) {
    .grid,
    .menu {
        grid-template-columns:1fr;
    }

    .largo {
        grid-column:auto;
    }

    .conteudo {
        padding:25px 16px;
    }

    .card-topo {
        align-items:flex-start;
        flex-direction:column;
    }

    .acoes {
        flex-direction:column-reverse;
    }

    .btn {
        width:100%;
    }

    .logo {
        width:160px;
    }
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
        <a href="produtos.php" class="ativo">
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
                    <path d="M15 3h4a2 2 0 0 1 2 2v14a2 2 0 0 1 2 2h-4"/>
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
        <a href="produtos.php">Produtos</a>
        <span>/</span>
        <strong>Editar produto</strong>
    </div>
    <div class="avatar" title="<?php echo e($nomeUsuario); ?>">
        <?php echo e($inicialUsuario); ?>
    </div>
</header>

<main class="conteudo">

<section class="cabecalho">
    <div class="eyebrow">GESTÃO DE PRODUTOS</div>
    <h1>Editar produto</h1>
    <p>
        Atualize os dados do produto e faça ajustes de entrada ou saída no estoque.
    </p>
</section>
<?php if ($mensagem !== ""): ?>
    <div class="mensagem <?php echo e($tipoMensagem); ?>">
        <?php echo e($mensagem); ?>
    </div>
<?php endif; ?>

<section class="card">
    <div class="card-topo">
        <div class="produto">
            <div class="produto-icone">
                <svg viewBox="0 0 24 24">
                    <path d="M21 8 12 3 3 8l9 5 9-5Z"/>
                    <path d="M3 8v8l9 5 9-5V8"/>
                    <path d="M12 13v8"/>
                </svg>
            </div>
            <div>
                <strong><?php echo e($produto["nome"]); ?></strong>
                <small>SKU: <?php echo e($produto["sku"]); ?></small>
            </div>
        </div>
        <?php if ($produtoAtivo): ?>
            <span class="status">Produto ativo</span>
        <?php else: ?>
            <span class="status status-inativo">Produto inativo</span>
        <?php endif; ?>
    </div>

    <form method="POST" class="formulario">
        <input type="hidden" name="csrf_token" value="<?php echo e($csrfProduto); ?>">
        <div class="secao">
            <h3>Dados do produto</h3>
            <p>Altere as informações cadastrais e comerciais.</p>
        </div>
        <div class="grid">
            <div class="campo largo">
                <label for="nome">Nome do produto</label>
                <input
                    class="controle"
                    type="text"
                    id="nome"
                    name="nome"
                    maxlength="150"
                    value="<?php echo e($produto["nome"]); ?>"
                    required
                >
            </div>
            <div class="campo">
                <label for="sku">SKU</label>
                <input
                    class="controle"
                    type="text"
                    id="sku"
                    name="sku"
                    maxlength="50"
                    value="<?php echo e($produto["sku"]); ?>"
                    required
                >
            </div>
            <div class="campo">
                <label for="estoque_minimo">Estoque mínimo</label>
                <input
                    class="controle"
                    type="number"
                    id="estoque_minimo"
                    name="estoque_minimo"
                    min="0"
                    value="<?php echo e($produto["estoque_minimo"]); ?>"
                    required
                >
            </div>
            <div class="campo largo">
                <label for="preco">Preço de venda (R$)</label>
                <input
                    class="controle"
                    type="number"
                    id="preco"
                    name="preco"
                    min="0"
                    step="0.01"
                    value="<?php echo e($produto["preco"]); ?>"
                    required
                >
            </div>
        </div>
        <hr class="divisor">
        <div class="secao">
            <h3>Ajuste de estoque</h3>
            <p>Adicione ou retire unidades durante a edição do produto.</p>
        </div>
        <div class="estoque-atual">
            <span>Estoque atual</span>
            <strong><?php echo (int)$produto["quantidade"]; ?></strong>
            <small>unidades</small>
        </div>
        <div class="grid">
            <div class="campo">
                <label for="tipo_ajuste">Operação</label>
                <select
                    class="controle"
                    id="tipo_ajuste"
                    name="tipo_ajuste"
                >
                    <option value="" <?php echo $tipoAjuste === "" ? "selected" : ""; ?>>
                        Não alterar estoque
                    </option>
                    <option value="ENTRADA" <?php echo $tipoAjuste === "ENTRADA" ? "selected" : ""; ?>>
                        Entrada no estoque
                    </option>
                    <option value="SAIDA" <?php echo $tipoAjuste === "SAIDA" ? "selected" : ""; ?>>
                        Saída do estoque
                    </option>
                </select>
            </div>
            <div class="campo">
                <label for="quantidade_ajuste">Quantidade</label>
                <input
                    class="controle"
                    type="number"
                    id="quantidade_ajuste"
                    name="quantidade_ajuste"
                    min="1"
                    placeholder="Ex.: 5"
                    value="<?php echo e($quantidadeAjusteCampo); ?>"
                >
            </div>
            <div class="campo largo">
                <label for="observacao">Motivo / observação</label>
                <textarea
                    class="controle"
                    id="observacao"
                    name="observacao"
                    maxlength="255"
                    placeholder="Ex.: Recebimento de mercadoria, correção de estoque..."
                ><?php echo e($observacao); ?></textarea>
            </div>
        </div>
        <div class="info">
            Entrada adiciona unidades ao estoque. Saída retira unidades.
            Quando houver alteração, o sistema registra automaticamente
            a operação na tela de Movimentações.
        </div>
        <div class="acoes">
            <a href="produtos.php" class="btn btn-secundario">Cancelar</a>
            <button type="submit" name="atualizar" class="btn btn-principal">
                Salvar alterações
            </button>
        </div>
    </form>
</section>

<footer class="rodape">
    IconFlow · Gestão de estoque, clientes e vendas
</footer>
</main>
</div>
</div>
</body>
</html>
