<?php
declare(strict_types=1);
if (session_status() !== PHP_SESSION_ACTIVE) {
    if (!session_start()) {
        http_response_code(500);
        exit("Não foi possível iniciar a sessão.");
    }

}
require_once __DIR__ . "/includes/conexao.php";
function escaparLogin($valor): string {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}
$usuarioSessao = filter_var(
    $_SESSION["usuario_id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);
if (($_SESSION["logado"] ?? false) === true && is_int($usuarioSessao)) {
    header("Location: index.php", true, 302);
    exit;
}
// Uma sessão antiga sem identificador válido não dá acesso à conta.
unset($_SESSION["logado"], $_SESSION["usuario_id"], $_SESSION["usuario"], $_SESSION["nome"], $_SESSION["email"]);
$erro = "";
$email = "";
if (($_SERVER["REQUEST_METHOD"] ?? "GET") === "POST") {
    $email = is_string($_POST["email"] ?? null)
        ? trim($_POST["email"])
        : "";
    $senha = is_string($_POST["senha"] ?? null)
        ? $_POST["senha"]
        : "";
    if ($email === "" || $senha === "") {
        $erro = "Preencha o e-mail e a senha.";
    } elseif (strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $erro = "Informe um e-mail válido.";
    } else {
        $stmt = null;
        try {
            $stmt = $conn->prepare("
                SELECT id, nome, email, senha
                FROM usuarios
                WHERE email = ?
                LIMIT 1
            ");
            $stmt->bind_param("s", $email);
            $stmt->execute();
            $resultado = $stmt->get_result();
            $usuario = $resultado->fetch_assoc();
            $resultado->free();
            if ($usuario && password_verify($senha, $usuario["senha"])) {
                $idAutenticado = (int)$usuario["id"];
                if ($idAutenticado <= 0 || !session_regenerate_id(true)) {
                    throw new RuntimeException("Não foi possível iniciar uma sessão válida.");
                }
                $_SESSION["logado"] = true;
                $_SESSION["usuario_id"] = $idAutenticado;
                $_SESSION["usuario"] = $usuario["nome"];
                $_SESSION["nome"] = $usuario["nome"];
                $_SESSION["email"] = $usuario["email"];
                header("Location: index.php", true, 302);
                exit;
            }
            // Não revela se o endereço existe na base de dados.
            $erro = "E-mail ou senha incorretos.";
        } catch (Throwable $excecao) {
            error_log("IconFlow - login: " . $excecao->getMessage());
            $erro = "Não foi possível iniciar sessão. Tente novamente.";
        } finally {
            if ($stmt instanceof mysqli_stmt) {
                $stmt->close();
            }

        }

    }

}
?>

<!DOCTYPE html>
<html lang="pt-BR">
<head>
<meta charset="UTF-8">
<meta name="viewport" content="width=device-width, initial-scale=1.0">
<title>Login - IconFlow</title>
<style>
:root {
    --fundo: #0f172a;
    --fundo-escuro: #08111f;
    --fundo-secundario: #111c2f;
    --card: #162033;
    --borda: #334155;
    --azul: #2563eb;
    --azul-claro: #38bdf8;
    --branco: #f8fafc;
    --texto: #cbd5e1;
    --texto-fraco: #94a3b8;
}
* {
    margin: 0;
    padding: 0;
    box-sizing: border-box;
}
body {
    min-height: 100vh;
    font-family: Arial, Helvetica, sans-serif;
    background: var(--fundo);
    color: var(--branco);
}

.pagina-login {
    min-height: 100vh;
    display: grid;
    grid-template-columns: 48% 52%;
}

.apresentacao {
    position: relative;
    min-height: 100vh;
    padding: 45px 60px 35px;
    display: flex;
    flex-direction: column;
    overflow: hidden;
    background:
        radial-gradient(
            circle at top left,
            rgba(56, 189, 248, 0.12),
            transparent 32%
        ),
        radial-gradient(
            circle at bottom right,
            rgba(37, 99, 235, 0.08),
            transparent 30%
        ),
        linear-gradient(
            135deg,
            #08111f,
            #0f172a
        );
    border-right: 1px solid rgba(148, 163, 184, 0.15);
}

.apresentacao::after {
    content: "";
    position: absolute;
    width: 420px;
    height: 420px;
    left: -250px;
    bottom: -180px;
    border: 1px solid rgba(56, 189, 248, 0.08);
    border-radius: 50%;
    box-shadow:
        80px -60px 0 rgba(37, 99, 235, 0.025),
        150px -110px 0 rgba(56, 189, 248, 0.02);
    pointer-events: none;
}

.marca {
    position: relative;
    z-index: 2;
    margin-bottom: 42px;
}

.logo-iconflow {
    width: 285px;
    max-width: 100%;
    height: auto;
    display: block;
    object-fit: contain;
    object-position: left center;
    filter: drop-shadow(
        0 8px 18px
        rgba(37, 99, 235, 0.16)
    );
    transition:
        transform 0.25s ease,
        filter 0.25s ease;
}

.logo-iconflow:hover {
    transform: translateY(-2px);
    filter: drop-shadow(
        0 10px 25px
        rgba(56, 189, 248, 0.26)
    );
}

.categoria {
    position: relative;
    z-index: 2;
    margin-bottom: 18px;
    color: var(--azul-claro);
    font-size: 12px;
    font-weight: bold;
    letter-spacing: 2px;
}

.apresentacao h1 {
    position: relative;
    z-index: 2;
    max-width: 520px;
    margin-bottom: 20px;
    font-size: clamp(45px, 4vw, 60px);
    line-height: 1.03;
    font-weight: 400;
    letter-spacing: -1.5px;
}

.apresentacao h1 strong {
    font-weight: 700;
}

.descricao {
    position: relative;
    z-index: 2;
    max-width: 620px;
    margin-bottom: 27px;
    color: var(--texto-fraco);
    font-size: 15px;
    line-height: 1.65;
}

.recursos {
    position: relative;
    z-index: 2;
    display: grid;
    grid-template-columns: repeat(2, minmax(0, 1fr));
    gap: 12px;
}

.recurso {
    min-height: 112px;
    padding: 16px;
    border: 1px solid rgba(56, 189, 248, 0.11);
    border-radius: 13px;
    background:
        linear-gradient(
            145deg,
            rgba(22, 32, 51, 0.82),
            rgba(15, 23, 42, 0.72)
        );
    transition:
        transform 0.2s ease,
        border-color 0.2s ease,
        background 0.2s ease;
}

.recurso:hover {
    transform: translateY(-2px);
    border-color: rgba(56, 189, 248, 0.28);
    background:
        linear-gradient(
            145deg,
            rgba(25, 42, 66, 0.92),
            rgba(15, 23, 42, 0.82)
        );
}

.recurso-topo {
    display: flex;
    align-items: center;
    gap: 10px;
    margin-bottom: 10px;
}

.recurso-numero {
    color: var(--azul-claro);
    font-size: 11px;
    font-weight: bold;
}

.recurso-icone {
    width: 29px;
    height: 29px;
    display: flex;
    align-items: center;
    justify-content: center;
    border: 1px solid rgba(56, 189, 248, 0.15);
    border-radius: 8px;
    background: rgba(56, 189, 248, 0.06);
    color: var(--azul-claro);
}

.recurso-icone svg {
    width: 16px;
    height: 16px;
    fill: none;
    stroke: currentColor;
    stroke-width: 1.8;
    stroke-linecap: round;
    stroke-linejoin: round;
}

.recurso h3 {
    margin-bottom: 6px;
    color: var(--branco);
    font-size: 14px;
}

.recurso p {
    color: var(--texto-fraco);
    font-size: 12px;
    line-height: 1.45;
}

.rodape-esquerdo {
    position: relative;
    z-index: 2;
    margin-top: auto;
    padding-top: 25px;
    color: #64748b;
    font-size: 11px;
}

.area-login {
    min-height: 100vh;
    padding: 60px;
    display: flex;
    align-items: center;
    justify-content: center;
    background:
        radial-gradient(
            circle at top right,
            rgba(37, 99, 235, 0.10),
            transparent 30%
        ),
        #111c2f;
}

.login-box {
    width: 100%;
    max-width: 500px;
}

.boas-vindas {
    margin-bottom: 23px;
    color: var(--azul-claro);
    font-size: 12px;
    font-weight: bold;
    letter-spacing: 2px;
}

.login-box h2 {
    margin-bottom: 12px;
    font-size: 40px;
}

.subtitulo {
    margin-bottom: 22px;
    color: var(--texto-fraco);
    font-size: 16px;
    line-height: 1.55;
}

.seguranca {
    width: fit-content;
    margin-bottom: 25px;
    padding: 8px 11px;
    display: flex;
    align-items: center;
    gap: 7px;
    border: 1px solid rgba(56, 189, 248, 0.13);
    border-radius: 8px;
    background: rgba(56, 189, 248, 0.045);
    color: #8ebce6;
    font-size: 11px;
}

.seguranca svg {
    width: 14px;
    height: 14px;
    fill: none;
    stroke: var(--azul-claro);
    stroke-width: 1.8;
    stroke-linecap: round;
    stroke-linejoin: round;
}

.erro {
    margin-bottom: 19px;
    padding: 12px 14px;
    border: 1px solid rgba(239, 68, 68, 0.35);
    border-radius: 9px;
    background: rgba(127, 29, 29, 0.35);
    color: #fecaca;
    font-size: 13px;
}

.campo {
    margin-bottom: 19px;
}

.campo label {
    display: block;
    margin-bottom: 9px;
    color: var(--texto);
    font-size: 13px;
    font-weight: bold;
}

.campo input {
    width: 100%;
    height: 57px;
    padding: 0 15px;
    border: 1px solid var(--borda);
    border-radius: 10px;
    outline: none;
    background: #0f172a;
    color: var(--branco);
    font-size: 15px;
    transition:
        border-color 0.2s ease,
        box-shadow 0.2s ease;
}

.campo input::placeholder {
    color: #53657b;
}

.campo input:focus {
    border-color: var(--azul-claro);
    box-shadow:
        0 0 0 3px
        rgba(56, 189, 248, 0.08);
}

.entrar {
    width: 100%;
    height: 58px;
    margin-top: 4px;
    border: none;
    border-radius: 10px;
    background:
        linear-gradient(
            135deg,
            var(--azul),
            var(--azul-claro)
        );
    color: white;
    font-size: 15px;
    font-weight: bold;
    cursor: pointer;
    box-shadow:
        0 10px 25px
        rgba(37, 99, 235, 0.18);
    transition:
        transform 0.2s ease,
        filter 0.2s ease,
        box-shadow 0.2s ease;
}

.entrar:hover {
    transform: translateY(-2px);
    filter: brightness(1.06);
    box-shadow:
        0 14px 30px
        rgba(37, 99, 235, 0.26);
}

.cadastro {
    margin-top: 22px;
    color: var(--texto-fraco);
    font-size: 13px;
}

.cadastro a {
    color: var(--azul-claro);
    font-weight: bold;
    text-decoration: none;
}

.cadastro a:hover {
    text-decoration: underline;
}

.rodape-login {
    margin-top: 30px;
    padding-top: 19px;
    border-top: 1px solid rgba(148, 163, 184, 0.08);
    color: #53657b;
    font-size: 10px;
}

@media (max-width: 1100px) {
    .pagina-login {
        grid-template-columns: 1fr;
    }

    .apresentacao {
        min-height: auto;
        border-right: none;
        border-bottom: 1px solid rgba(148, 163, 184, 0.15);
    }

    .logo-iconflow {
        width: 250px;
    }

    .area-login {
        min-height: auto;
    }

}

@media (max-width: 650px) {
    .apresentacao,
    .area-login {
        padding: 30px 22px;
    }

    .recursos {
        grid-template-columns: 1fr;
    }

    .apresentacao h1 {
        font-size: 42px;
    }

    .login-box h2 {
        font-size: 32px;
    }

    .logo-iconflow {
        width: 220px;
    }

}

</style>
</head>
<body>
<main class="pagina-login">
<section class="apresentacao">
    <div class="marca">
        <img
            src="img/logo-iconflow.png"
            alt="IconFlow - Gestão Integrada"
            class="logo-iconflow"
        >
    </div>
    <div class="categoria">
        GESTÃO DE ESTOQUE, CLIENTES E VENDAS
    </div>
    <h1>
        Seu negócio.<br>
        <strong>Sob controle.</strong>
    </h1>
    <p class="descricao">
        O IconFlow reúne estoque, clientes e vendas em um único ambiente,
        permitindo acompanhar movimentações, controlar níveis de estoque
        e visualizar informações importantes do negócio.
    </p>
    <div class="recursos">
        <article class="recurso">
            <div class="recurso-topo">
                <span class="recurso-numero">
                    01
                </span>
                <span class="recurso-icone">
                    <svg viewBox="0 0 24 24">
                        <path d="M21 8 12 3 3 8l9 5 9-5Z"/>
                        <path d="M3 8v8l9 5 9-5V8"/>
                        <path d="M12 13v8"/>
                    </svg>
                </span>
            </div>
            <h3>Estoque inteligente</h3>
            <p>
                Entradas, saídas, quantidades disponíveis
                e controle de estoque mínimo.
            </p>
        </article>
        <article class="recurso">
            <div class="recurso-topo">
                <span class="recurso-numero">
                    02
                </span>
                <span class="recurso-icone">
                    <svg viewBox="0 0 24 24">
                        <circle cx="9" cy="7" r="4"/>
                        <path d="M2 21v-2a6 6 0 0 1 6-6h2a6 6 0 0 1 6 6v2"/>
                        <path d="M17 11a4 4 0 0 1 5 4v6"/>
                    </svg>
                </span>
            </div>
            <h3>Gestão de clientes</h3>
            <p>
                Cadastro dos clientes e acompanhamento
                do histórico de compras.
            </p>
        </article>
        <article class="recurso">
            <div class="recurso-topo">
                <span class="recurso-numero">
                    03
                </span>
                <span class="recurso-icone">
                    <svg viewBox="0 0 24 24">
                        <circle cx="9" cy="20" r="1"/>
                        <circle cx="19" cy="20" r="1"/>
                        <path d="M3 4h2l2.5 11h11l2-7H7"/>
                    </svg>
                </span>
            </div>
            <h3>Controle de vendas</h3>
            <p>
                Registro das vendas com atualização
                automática das quantidades em estoque.
            </p>
        </article>
        <article class="recurso">
            <div class="recurso-topo">
                <span class="recurso-numero">
                    04
                </span>
                <span class="recurso-icone">
                    <svg viewBox="0 0 24 24">
                        <path d="M4 19V9"/>
                        <path d="M10 19V5"/>
                        <path d="M16 19v-7"/>
                        <path d="M22 19H2"/>
                    </svg>
                </span>
            </div>
            <h3>Visão do negócio</h3>
            <p>
                Indicadores, faturamento, últimas vendas
                e alertas para reposição.
            </p>
        </article>
    </div>
    <div class="rodape-esquerdo">
        IconFlow · Gestão integrada para pequenos negócios
    </div>
</section>

<section class="area-login">
    <div class="login-box">
        <div class="boas-vindas">
            BEM-VINDO AO ICONFLOW
        </div>
        <h2>Acesse sua conta.</h2>
        <p class="subtitulo">
            Entre para acompanhar e gerenciar as operações do seu negócio.
        </p>
        <div class="seguranca">
            <svg viewBox="0 0 24 24">
                <rect x="5" y="10" width="14" height="11" rx="2"/>
                <path d="M8 10V7a4 4 0 0 1 8 0v3"/>
            </svg>
            Acesso protegido por autenticação
        </div>
        <?php if ($erro !== "") { ?>
            <div class="erro">
                <?php echo escaparLogin($erro); ?>
            </div>
        <?php } ?>
        <form method="POST">
            <div class="campo">
                <label for="email">
                    E-mail
                </label>
                <input
                    type="email"
                    id="email"
                    name="email"
                    placeholder="Digite seu e-mail"
                    value="<?php echo escaparLogin($email); ?>"
                    autocomplete="email"
                    required
                >
            </div>
            <div class="campo">
                <label for="senha">
                    Senha
                </label>
                <input
                    type="password"
                    id="senha"
                    name="senha"
                    placeholder="Digite sua senha"
                    autocomplete="current-password"
                    required
                >
            </div>
            <button
                type="submit"
                class="entrar"
            >
                Entrar no sistema →
            </button>
        </form>
        <div class="cadastro">
            Ainda não possui uma conta?
            <a href="cadastro.php">
                Cadastre-se
            </a>
        </div>
        <div class="rodape-login">
            IconFlow · Sistema web de gestão de estoque, clientes e vendas
        </div>
    </div>
</section>

</main>
</body>
</html>
