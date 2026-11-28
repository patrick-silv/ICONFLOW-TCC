<?php
declare(strict_types=1);

include("../includes/proteger.php");
include("../includes/conexao.php");

$usuarioId = (int) $_SESSION["usuario_id"];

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
    if (preg_match('/^./us', trim($nome), $letras) !== 1) {
        return "U";
    }

    $inicial = $letras[0];

    if (function_exists("mb_strtoupper")) {
        return mb_strtoupper($inicial, "UTF-8");
    }

    return strtr(strtoupper($inicial), [
        "á" => "Á", "à" => "À", "â" => "Â", "ã" => "Ã",
        "é" => "É", "ê" => "Ê", "í" => "Í", "ó" => "Ó",
        "ô" => "Ô", "õ" => "Õ", "ú" => "Ú", "ç" => "Ç"
    ]);
}

$mensagem = "";
$tipoMensagem = "";
$id = filter_input(INPUT_GET, "id", FILTER_VALIDATE_INT);

if (!is_int($id) || $id <= 0) {
    header("Location: clientes.php");
    exit;
}

// Protege a alteração dos dados do cliente.
if (empty($_SESSION["csrf_editar_cliente"]) || !is_string($_SESSION["csrf_editar_cliente"])) {
    $_SESSION["csrf_editar_cliente"] = bin2hex(random_bytes(32));
}

$csrfCliente = $_SESSION["csrf_editar_cliente"];

try {
    $stmt = $conn->prepare("
        SELECT id, nome, telefone, email, idade, genero, ativo
        FROM clientes
        WHERE id = ? AND usuario_id = ?
        LIMIT 1
    ");

    $stmt->bind_param("ii", $id, $usuarioId);
    $stmt->execute();

    $cliente = $stmt->get_result()->fetch_assoc();
    $stmt->close();

} catch (Throwable $erro) {
    error_log("IconFlow - consulta de cliente: " . $erro->getMessage());

    http_response_code(500);
    exit("Não foi possível carregar o cliente. Tente novamente mais tarde.");
}

if (!$cliente) {
    header("Location: clientes.php");
    exit;
}

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["atualizar"])) {
    $tipoMensagem = "erro";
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

        if ($nome === "") {
            $mensagem = "Informe o nome do cliente.";
        } elseif (preg_match('//u', $nome) !== 1 || comprimentoTexto($nome) > 100) {
            $mensagem = "O nome deve ter até 100 caracteres válidos.";
        } elseif ($telefone === "") {
            $mensagem = "Informe o telefone do cliente.";
        } elseif (preg_match('//u', $telefone) !== 1 || comprimentoTexto($telefone) > 20) {
            $mensagem = "O telefone deve ter até 20 caracteres válidos.";
        } elseif ($email === "") {
            $mensagem = "Informe o e-mail do cliente.";
        } elseif (comprimentoTexto($email) > 100 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $mensagem = "Informe um e-mail válido, com até 100 caracteres.";
        } elseif ($idade === false || $idade < 0 || $idade > 120) {
            $mensagem = "Informe uma idade válida entre 0 e 120 anos.";
        } elseif (!in_array($genero, ["Masculino", "Feminino", "Outro"], true)) {
            $mensagem = "Selecione uma opção de género válida.";
        } else {
            try {
                // Verifica se o e-mail já pertence a outro cliente.
                $stmtEmail = $conn->prepare("
                    SELECT id
                    FROM clientes
                    WHERE usuario_id = ? AND email = ? AND id != ?
                    LIMIT 1
                ");

                $stmtEmail->bind_param("isi", $usuarioId, $email, $id);
                $stmtEmail->execute();

                $emailExiste = $stmtEmail->get_result()->num_rows > 0;
                $stmtEmail->close();

                if ($emailExiste) {
                    $mensagem = "Já existe outro cliente cadastrado com esse e-mail.";
                } else {
                    $stmtAtualiza = $conn->prepare("
                        UPDATE clientes
                        SET nome = ?, telefone = ?, email = ?, idade = ?, genero = ?
                        WHERE id = ? AND usuario_id = ?
                    ");

                    $stmtAtualiza->bind_param(
                        "sssisii",
                        $nome,
                        $telefone,
                        $email,
                        $idade,
                        $genero,
                        $id,
                        $usuarioId
                    );

                    $stmtAtualiza->execute();
                    $stmtAtualiza->close();

                    $_SESSION["mensagem_clientes"] = [
                        "texto" => "Cliente atualizado com sucesso.",
                        "tipo" => "sucesso"
                    ];

                    header("Location: clientes.php");
                    exit;
                }

            } catch (mysqli_sql_exception $erro) {
                if ((int)$erro->getCode() === 1062) {
                    $mensagem = "Já existe outro cliente cadastrado com esse e-mail.";
                } else {
                    error_log("IconFlow - atualização de cliente: " . $erro->getMessage());
                    $mensagem = "Não foi possível atualizar o cliente. Tente novamente.";
                }
            } catch (Throwable $erro) {
                error_log("IconFlow - atualização de cliente: " . $erro->getMessage());
                $mensagem = "Não foi possível atualizar o cliente. Tente novamente.";
            }
        }

        // Mantém os valores preenchidos quando ocorre um erro.
        $cliente["nome"] = $nome;
        $cliente["telefone"] = $telefone;
        $cliente["email"] = $email;
        $cliente["idade"] = $idade === false ? $idadeCampo : $idade;
        $cliente["genero"] = $genero;
    }
}

$nomeUsuario = (string)($_SESSION["nome"] ?? "Usuário");
$inicialUsuario = inicialNome($nomeUsuario);
$inicialCliente = inicialNome((string)$cliente["nome"]);
$clienteAtivo = (int)$cliente["ativo"] === 1;
?>
<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Editar Cliente | IconFlow</title>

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
    font-size:13px;
}

.conteudo {
    width:100%;
    max-width:1000px;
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
    line-height:1.6;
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

/* Card do cliente */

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

.cliente {
    display:flex;
    align-items:center;
    gap:14px;
}

.cliente-avatar {
    width:46px;
    height:46px;
    flex:0 0 auto;
    display:flex;
    align-items:center;
    justify-content:center;
    border:1px solid #365b7d;
    border-radius:50%;
    background:#203d61;
    color:#b9dcfa;
    font-weight:bold;
}

.cliente strong {
    display:block;
}

.cliente small {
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
    margin-bottom:22px;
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

.controle:focus {
    border-color:var(--azul-claro);
    box-shadow:0 0 0 3px rgba(56,189,248,.08);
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
    background:linear-gradient(
        135deg,
        var(--azul),
        var(--azul-claro)
    );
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

        <a href="clientes.php" class="ativo">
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
        <a href="clientes.php">Clientes</a>
        <span>/</span>
        <strong>Editar cliente</strong>
    </div>

    <div class="avatar" title="<?php echo e($nomeUsuario); ?>">
        <?php echo e($inicialUsuario); ?>
    </div>
</header>

<main class="conteudo">

<section class="cabecalho">
    <div class="eyebrow">GESTÃO DE CLIENTES</div>
    <h1>Editar cliente</h1>
    <p>Atualize as informações cadastrais do cliente.</p>
</section>

<?php if ($mensagem !== ""): ?>
    <div class="mensagem <?php echo e($tipoMensagem); ?>">
        <?php echo e($mensagem); ?>
    </div>
<?php endif; ?>

<section class="card">
    <div class="card-topo">
        <div class="cliente">
            <div class="cliente-avatar">
                <?php echo e($inicialCliente); ?>
            </div>

            <div>
                <strong><?php echo e($cliente["nome"]); ?></strong>
                <small><?php echo e($cliente["email"]); ?></small>
            </div>
        </div>

        <?php if ($clienteAtivo): ?>
            <span class="status">Cliente ativo</span>
        <?php else: ?>
            <span class="status status-inativo">Cliente inativo</span>
        <?php endif; ?>
    </div>

    <form method="POST" class="formulario">
        <input type="hidden" name="csrf_token" value="<?php echo e($csrfCliente); ?>">

        <div class="secao">
            <h3>Dados do cliente</h3>
            <p>Altere as informações necessárias e salve as alterações.</p>
        </div>

        <div class="grid">
            <div class="campo largo">
                <label for="nome">Nome</label>
                <input
                    class="controle"
                    type="text"
                    id="nome"
                    name="nome"
                    maxlength="100"
                    value="<?php echo e($cliente["nome"]); ?>"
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
                    value="<?php echo e($cliente["telefone"]); ?>"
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
                    value="<?php echo e($cliente["email"]); ?>"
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
                    value="<?php echo e($cliente["idade"]); ?>"
                    required
                >
            </div>

            <div class="campo">
                <label for="genero">Gênero</label>
                <select class="controle" id="genero" name="genero" required>
                    <option value="Masculino" <?php echo $cliente["genero"] === "Masculino" ? "selected" : ""; ?>>
                        Masculino
                    </option>
                    <option value="Feminino" <?php echo $cliente["genero"] === "Feminino" ? "selected" : ""; ?>>
                        Feminino
                    </option>
                    <option value="Outro" <?php echo $cliente["genero"] === "Outro" ? "selected" : ""; ?>>
                        Outro
                    </option>
                </select>
            </div>
        </div>

        <div class="acoes">
            <a href="clientes.php" class="btn btn-secundario">Cancelar</a>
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
