<?php
include("../includes/proteger.php");
include("../includes/conexao.php");

$usuarioId = (int) $_SESSION["usuario_id"];

function e(?string $valor): string {
    return htmlspecialchars($valor ?? "", ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}

function campoTexto(string $campo): string {
    $valor = $_POST[$campo] ?? "";
    return is_string($valor) ? trim($valor) : "";
}

function comprimentoTexto(string $valor): int {
    return function_exists("mb_strlen")
        ? mb_strlen($valor, "UTF-8")
        : (int) preg_match_all('/./us', $valor);
}

// Protege o formulário contra pedidos não autorizados.
if (empty($_SESSION["csrf_cadastrar_cliente"]) || !is_string($_SESSION["csrf_cadastrar_cliente"])) {
    $_SESSION["csrf_cadastrar_cliente"] = bin2hex(random_bytes(32));
}
$csrfCliente = $_SESSION["csrf_cadastrar_cliente"];

$mensagem = "";
$nome = "";
$telefone = "";
$email = "";
$idadeCampo = "";
$genero = "";

if ($_SERVER["REQUEST_METHOD"] === "POST") {
    $tokenEnviado = $_POST["csrf_token"] ?? null;

    if (!is_string($tokenEnviado) || !hash_equals($csrfCliente, $tokenEnviado)) {
        http_response_code(403);
        $mensagem = "Pedido inválido. Atualize a página e tente novamente.";
    } else {
        $nome = campoTexto("nome");
        $telefone = campoTexto("telefone");
        $email = campoTexto("email");
        $idadeCampo = campoTexto("idade");
        $genero = campoTexto("genero");
        $idade = filter_var($idadeCampo, FILTER_VALIDATE_INT);

        if ($nome === "" || $telefone === "" || $email === "" || $idadeCampo === "" || $genero === "") {
            $mensagem = "Preencha todos os campos obrigatórios.";
        } elseif (comprimentoTexto($nome) > 100 || comprimentoTexto($telefone) > 20 || comprimentoTexto($email) > 100) {
            $mensagem = "Um ou mais campos ultrapassam o tamanho permitido.";
        } elseif (!filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $mensagem = "Informe um e-mail válido.";
        } elseif ($idade === false || $idade < 0 || $idade > 120) {
            $mensagem = "Informe uma idade válida.";
        } elseif (!in_array($genero, ["Masculino", "Feminino", "Outro"], true)) {
            $mensagem = "Selecione uma opção de género válida.";
        } else {
            try {
                // Verifica se o e-mail já está registado nesta conta.
                $stmtEmail = $conn->prepare("SELECT id FROM clientes WHERE usuario_id = ? AND email = ? LIMIT 1");
                $stmtEmail->bind_param("is", $usuarioId, $email);

                if (!$stmtEmail->execute()) {
                    throw new RuntimeException("Falha ao consultar o e-mail.");
                }

                $emailExiste = $stmtEmail->get_result()->num_rows > 0;
                $stmtEmail->close();

                if ($emailExiste) {
                    $mensagem = "Já existe um cliente cadastrado com esse e-mail.";
                } else {
                    $stmt = $conn->prepare("
                        INSERT INTO clientes (usuario_id, nome, telefone, email, idade, genero, ativo)
                        VALUES (?, ?, ?, ?, ?, ?, 1)
                    ");

                    $stmt->bind_param("isssis", $usuarioId, $nome, $telefone, $email, $idade, $genero);

                    if (!$stmt->execute()) {
                        throw new RuntimeException("Falha ao guardar o cliente.");
                    }

                    $stmt->close();

                    $_SESSION["mensagem_clientes"] = [
                        "texto" => "Cliente cadastrado com sucesso.",
                        "tipo" => "sucesso"
                    ];

                    header("Location: clientes.php");
                    exit;
                }
            } catch (Throwable $erro) {
                error_log("IconFlow - cadastro de cliente: " . $erro->getMessage());
                $mensagem = "Não foi possível cadastrar o cliente. Tente novamente.";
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
    : strtoupper($primeiraLetra);
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Cadastrar Cliente | IconFlow</title>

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
input,
select {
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

select.controle option {
    background:var(--campo);
    color:white;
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

            <a href="cadastrar_cliente.php" class="ativo" aria-current="page">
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
        <a href="clientes.php">Clientes</a>
        <span>/</span>
        <strong>Cadastrar cliente</strong>
    </div>

    <div class="avatar">
        <?php echo e($inicialUsuario); ?>
    </div>
</header>

<main class="conteudo">

<section class="cabecalho">
    <div class="eyebrow">CADASTRO DE CLIENTE</div>
    <h1>Cadastrar cliente</h1>
    <p>Preencha os dados para adicionar um novo cliente.</p>
</section>

<?php if ($mensagem !== ""): ?>
    <div class="mensagem">
        <?php echo e($mensagem); ?>
    </div>
<?php endif; ?>

<section class="card">
    <div class="card-topo">
        <h2>Informações do cliente</h2>
        <p>Informe os dados pessoais e de contato.</p>
    </div>

    <form method="POST" class="formulario" autocomplete="off">
        <input type="hidden" name="csrf_token" value="<?php echo e($csrfCliente); ?>">

        <div class="grid">

            <div class="campo largo">
                <label for="nome">Nome completo</label>
                <input
                    class="controle"
                    type="text"
                    id="nome"
                    name="nome"
                    maxlength="100"
                    value="<?php echo e($nome); ?>"
                    required
                >
            </div>

            <div class="campo">
                <label for="telefone">Telefone</label>
                <input
                    class="controle"
                    type="text"
                    id="telefone"
                    name="telefone"
                    maxlength="20"
                    value="<?php echo e($telefone); ?>"
                    required
                >
            </div>

            <div class="campo">
                <label for="email">E-mail</label>
                <input
                    class="controle"
                    type="email"
                    id="email"
                    name="email"
                    maxlength="100"
                    value="<?php echo e($email); ?>"
                    required
                >
            </div>

            <div class="campo">
                <label for="idade">Idade</label>
                <input
                    class="controle"
                    type="number"
                    id="idade"
                    name="idade"
                    min="0"
                    max="120"
                    value="<?php echo e($idadeCampo); ?>"
                    required
                >
            </div>

            <div class="campo">
                <label for="genero">Gênero</label>
                <select
                    class="controle"
                    id="genero"
                    name="genero"
                    required
                >
                    <option value="">Selecione</option>

                    <option
                        value="Masculino"
                        <?php echo $genero === "Masculino" ? "selected" : ""; ?>
                    >
                        Masculino
                    </option>

                    <option
                        value="Feminino"
                        <?php echo $genero === "Feminino" ? "selected" : ""; ?>
                    >
                        Feminino
                    </option>

                    <option
                        value="Outro"
                        <?php echo $genero === "Outro" ? "selected" : ""; ?>
                    >
                        Outro
                    </option>
                </select>
            </div>

        </div>

        <div class="acoes">
            <a href="clientes.php" class="btn btn-secundario">
                Cancelar
            </a>

            <button type="submit" class="btn btn-principal">
                Salvar cliente
            </button>
        </div>
    </form>
</section>

</main>
</div>
</div>
</body>
</html>
