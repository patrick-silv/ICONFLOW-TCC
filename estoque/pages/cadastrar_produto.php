<?php
include("../includes/proteger.php");
include("../includes/conexao.php");
// A identificação da conta vem da sessão, nunca do formulário.
$usuarioId = filter_var($_SESSION["usuario_id"] ?? null, FILTER_VALIDATE_INT);
if (!is_int($usuarioId) || $usuarioId < 1) {
    http_response_code(403);
    exit("Sessão inválida. Inicie sessão novamente.");
}

function e(?string $valor): string {
    return htmlspecialchars($valor ?? "", ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}

function campoTexto(string $campo): string {
    $valor = $_POST[$campo] ?? "";
    return is_string($valor) ? trim($valor) : "";
}

function comprimentoTexto(string $valor): int {
    if (function_exists("mb_strlen")) {
        return mb_strlen($valor, "UTF-8");
    }
    return preg_match_all('/./us', $valor) ?: 0;
}

// Valida os pedidos de criação de produtos.
if (empty($_SESSION["csrf_cadastrar_produto"]) || !is_string($_SESSION["csrf_cadastrar_produto"])) {
    $_SESSION["csrf_cadastrar_produto"] = bin2hex(random_bytes(32));
}

$csrfProduto = $_SESSION["csrf_cadastrar_produto"];

$mensagem = "";
$nome = "";
$sku = "";
$quantidadeCampo = "0";
$estoqueMinimoCampo = "0";
$precoCampo = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $tokenEnviado = $_POST["csrf_token"] ?? null;
    if (!is_string($tokenEnviado) || !hash_equals($csrfProduto, $tokenEnviado)) {
        http_response_code(403);
        $mensagem = "Pedido inválido. Atualize a página e tente novamente.";
    } else {
        $nome = campoTexto("nome");
        $sku = campoTexto("sku");
        $quantidadeCampo = campoTexto("quantidade");
        $estoqueMinimoCampo = campoTexto("estoque_minimo");
        $precoCampo = campoTexto("preco");
        $quantidade = filter_var($quantidadeCampo, FILTER_VALIDATE_INT);
        $estoqueMinimo = filter_var($estoqueMinimoCampo, FILTER_VALIDATE_INT);
        $precoNormalizado = str_replace(",", ".", $precoCampo);
        $preco = filter_var($precoNormalizado, FILTER_VALIDATE_FLOAT);
        if ($nome === "") {
            $mensagem = "Informe o nome do produto.";
        } elseif (preg_match('//u', $nome) !== 1 || comprimentoTexto($nome) > 150) {
            $mensagem = "O nome do produto deve ter até 150 caracteres válidos.";
        } elseif ($sku === "") {
            $mensagem = "Informe o SKU do produto.";
        } elseif (preg_match('//u', $sku) !== 1 || comprimentoTexto($sku) > 50) {
            $mensagem = "O SKU deve ter até 50 caracteres válidos.";
        } elseif ($quantidade === false || $quantidade < 0 || $quantidade > 2147483647) {
            $mensagem = "A quantidade deve ser um número inteiro igual ou maior que zero.";
        } elseif ($estoqueMinimo === false || $estoqueMinimo < 0 || $estoqueMinimo > 2147483647) {
            $mensagem = "O estoque mínimo deve ser um número inteiro igual ou maior que zero.";
        } elseif (
              preg_match('/^\d+(?:\.\d{1,2})?$/D', $precoNormalizado) !== 1 ||
            $preco === false || !is_finite($preco) || $preco < 0 || $preco > 99999999.99
        ) {
            $mensagem = "Informe um preço válido, com até duas casas decimais.";
        } else {
            try {

                // Confirma que o SKU ainda não está cadastrado.
                $stmtSku = $conn->prepare("SELECT id FROM produtos WHERE usuario_id = ? AND sku = ? LIMIT 1");
                $stmtSku->bind_param("is", $usuarioId, $sku);
                if (!$stmtSku->execute()) {
                    throw new RuntimeException("Falha ao consultar o SKU.");
                }
                $skuExiste = $stmtSku->get_result()->num_rows > 0;
                $stmtSku->close();
                if ($skuExiste) {
                    $mensagem = "Já existe um produto cadastrado com esse SKU.";
                } else {
                    $stmt = $conn->prepare("
                        INSERT INTO produtos (usuario_id, nome, sku, quantidade, estoque_minimo, preco, ativo)
                        VALUES (?, ?, ?, ?, ?, ?, 1)
                    ");
                    $stmt->bind_param(
                        "issiid",
                        $usuarioId,
                        $nome,
                        $sku,
                        $quantidade,
                        $estoqueMinimo,
                        $preco
                    );
                    if (!$stmt->execute()) {
                        if ($stmt->errno === 1062) {
                            $mensagem = "Já existe um produto cadastrado com esse SKU.";
                        } else {
                            throw new RuntimeException("Falha ao guardar o produto.");
                        }
                    } else {
                        $stmt->close();
                        $_SESSION["mensagem_produtos"] = [
                            "texto" => "Produto cadastrado com sucesso.",
                            "tipo" => "sucesso"
                        ];
                        header("Location: produtos.php");
                        exit;
                    }
                    $stmt->close();
                }
            } catch (mysqli_sql_exception $erro) {
                if ((int) $erro->getCode() === 1062) {
                    $mensagem = "Já existe um produto cadastrado com esse SKU.";
                } else {
                    error_log("IconFlow - cadastro de produto: " . $erro->getMessage());
                    $mensagem = "Não foi possível cadastrar o produto. Tente novamente.";
                }
            } catch (Throwable $erro) {
                error_log("IconFlow - cadastro de produto: " . $erro->getMessage());
                $mensagem = "Não foi possível cadastrar o produto. Tente novamente.";
            }
        }
    }
}

$nomeUsuario = (string) ($_SESSION["nome"] ?? "Usuário");
$nomeAvatar = trim($nomeUsuario);
preg_match('/^./u', $nomeAvatar, $letrasNome);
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
<title>Cadastrar Produto | IconFlow</title>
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
    --fraco:#94a3b8;
}

* {
    margin:0;
    padding:0;
    box-sizing:border-box;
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
button,
input {
    font:inherit;
}

/* Estrutura principal */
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
    padding:3px 10px 28px;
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
    color:#fca5a5;
    border-color:rgba(239,68,68,.25);
    background:rgba(239,68,68,.08);
}

/* Área de conteúdo */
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
    color:white;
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
    max-width:1000px;
    margin:auto;
    padding:36px 30px;
}

/* Cabeçalho */
.cabecalho {
    margin-bottom:26px;
}

.eyebrow {
    margin-bottom:12px;
    color:#76a6d7;
    font-size:11px;
    font-weight:bold;
    letter-spacing:2px;
}

.cabecalho h1 {
    margin-bottom:9px;
    font-size:35px;
}

.cabecalho p {
    color:var(--fraco);
}

/* Mensagens */
.mensagem {
    margin-bottom:20px;
    padding:14px 16px;
    border:1px solid rgba(239,68,68,.3);
    border-radius:10px;
    background:rgba(239,68,68,.1);
    color:#fca5a5;
    font-weight:bold;
}

/* Formulário */
.card {
    overflow:hidden;
    border:1px solid var(--borda);
    border-radius:15px;
    background:var(--superficie);
}

.card-topo {
    padding:20px 24px;
    border-bottom:1px solid var(--borda);
}

.card-topo h2 {
    margin-bottom:5px;
    font-size:18px;
}

.card-topo p {
    color:var(--fraco);
    font-size:12px;
}

.formulario {
    padding:24px;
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
    margin-bottom:8px;
    color:#abc8e3;
    font-size:12px;
    font-weight:bold;
}

.controle {
    width:100%;
    height:52px;
    padding:0 14px;
    border:1px solid #315475;
    border-radius:10px;
    outline:none;
    background:var(--campo);
    color:white;
}

.controle:focus {
    border-color:var(--azul-claro);
    box-shadow:0 0 0 3px rgba(56,189,248,.08);
}

/* Botões */
.acoes {
    display:flex;
    justify-content:flex-end;
    gap:11px;
    margin-top:26px;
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
}

.btn-principal {
    background:linear-gradient(135deg,var(--azul),var(--azul-claro));
}

.btn-principal:hover {
    filter:brightness(1.08);
}

.btn-secundario {
    border-color:#36516f;
    background:#16253b;
}

.btn-secundario:hover {
    border-color:#4b6b8e;
    background:#1c304a;
}

/* Responsividade */
@media(max-width:800px) {
    .sidebar {
        position:static;
        width:100%;
        height:auto;
    }

    .layout {
        display:block;
    }

    .area {
        width:100%;
        margin-left:0;
    }

    .menu {
        display:grid;
        grid-template-columns:repeat(2,1fr);
    }

    .acesso-rapido {
        margin-top:24px;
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

    .barra-superior {
        padding:0 20px;
    }

    .conteudo {
        padding:28px 20px;
    }

    .cabecalho h1 {
        font-size:30px;
    }

    .acoes {
        flex-direction:column-reverse;
    }

    .btn {
        width:100%;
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
            <a href="cadastrar_produto.php" class="ativo" aria-current="page">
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
        <strong>Cadastrar produto</strong>
    </div>
    <div class="avatar">
        <?php echo e($inicialUsuario); ?>
    </div>
</header>

<main class="conteudo">

<section class="cabecalho">
    <div class="eyebrow">CADASTRO DE PRODUTO</div>
    <h1>Cadastrar produto</h1>
    <p>Preencha os dados para adicionar um novo produto ao estoque.</p>
</section>
<?php if ($mensagem !== ""): ?>
    <div class="mensagem">
        <?php echo e($mensagem); ?>
    </div>
<?php endif; ?>

<section class="card">
    <div class="card-topo">
        <h2>Informações do produto</h2>
        <p>Informe os dados cadastrais e de estoque.</p>
    </div>

    <form method="POST" class="formulario" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?php echo e($csrfProduto); ?>">
        <div class="grid">
            <div class="campo largo">
                <label for="nome">Nome do produto</label>
                <input
                    class="controle"
                    type="text"
                    id="nome"
                    name="nome"
                    maxlength="150"
                    value="<?php echo e($nome); ?>"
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
                    value="<?php echo e($sku); ?>"
                    required
                >
            </div>
            <div class="campo">
                <label for="preco">Preço unitário</label>
                <input
                    class="controle"
                    type="number"
                    id="preco"
                    name="preco"
                    min="0"
                    step="0.01"
                    value="<?php echo e($precoCampo); ?>"
                    required
                >
            </div>
            <div class="campo">
                <label for="quantidade">Quantidade inicial</label>
                <input
                    class="controle"
                    type="number"
                    id="quantidade"
                    name="quantidade"
                    min="0"
                    value="<?php echo e($quantidadeCampo); ?>"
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
                    value="<?php echo e($estoqueMinimoCampo); ?>"
                    required
                >
            </div>
        </div>
        <div class="acoes">
            <a href="produtos.php" class="btn btn-secundario">
                Cancelar
            </a>
            <button type="submit" class="btn btn-principal">
                Salvar produto
            </button>
        </div>
    </form>
</section>
</main>
</div>
</div>
</body>
</html>
