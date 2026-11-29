<?php
declare(strict_types=1);

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

include("includes/conexao.php");

function e($valor): string {
    return htmlspecialchars((string)($valor ?? ""), ENT_QUOTES | ENT_SUBSTITUTE, "UTF-8");
}

function campoCadastro(string $campo): string {
    $valor = $_POST[$campo] ?? "";
    return is_string($valor) ? trim($valor) : "";
}

function tamanhoTexto(string $valor): int {
    if (function_exists("mb_strlen")) {
        return mb_strlen($valor, "UTF-8");
    }

    return preg_match_all('/./us', $valor) ?: 0;
}

$mensagem = "";
$erro = "";
$nome = "";
$email = "";

if (!empty($_SESSION["mensagem_cadastro"]) && is_string($_SESSION["mensagem_cadastro"])) {
    $mensagem = $_SESSION["mensagem_cadastro"];
    unset($_SESSION["mensagem_cadastro"]);
}

// O token protege o formulário contra pedidos de outros sites.
if (empty($_SESSION["csrf_cadastro"]) || !is_string($_SESSION["csrf_cadastro"])) {
    $_SESSION["csrf_cadastro"] = bin2hex(random_bytes(32));
}

$csrfCadastro = $_SESSION["csrf_cadastro"];

if ($_SERVER["REQUEST_METHOD"] === "POST" && isset($_POST["cadastrar"])) {
    $tokenEnviado = $_POST["csrf_token"] ?? null;

    if (!is_string($tokenEnviado) || !hash_equals($csrfCadastro, $tokenEnviado)) {
        http_response_code(403);
        $erro = "Pedido inválido. Atualize a página e tente novamente.";
    } else {
        $nome = campoCadastro("nome");
        $email = campoCadastro("email");

        $senha = is_string($_POST["senha"] ?? null)
            ? $_POST["senha"]
            : "";

        $confirmar_senha = is_string($_POST["confirmar_senha"] ?? null)
            ? $_POST["confirmar_senha"]
            : "";

        if ($nome === "" || $email === "" || $senha === "" || $confirmar_senha === "") {
            $erro = "Preencha todos os campos.";
        } elseif (preg_match('//u', $nome) !== 1 || tamanhoTexto($nome) > 100) {
            $erro = "O nome deve ter até 100 caracteres válidos.";
        } elseif (strlen($email) > 150 || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $erro = "Informe um e-mail válido, com até 150 caracteres.";
        } elseif (strlen($senha) < 6) {
            $erro = "A senha deve ter pelo menos 6 caracteres.";
        } elseif (strlen($senha) > 72) {
            $erro = "A senha deve ter no máximo 72 bytes.";
        } elseif ($senha !== $confirmar_senha) {
            $erro = "As senhas não coincidem.";
        } else {
            try {
                // Verifica se o e-mail já está associado a uma conta.
                $verifica = $conn->prepare(
                    "SELECT id FROM usuarios WHERE email = ? LIMIT 1"
                );

                $verifica->bind_param("s", $email);
                $verifica->execute();

                $emailExiste = $verifica->get_result()->num_rows > 0;
                $verifica->close();

                if ($emailExiste) {
                    $erro = "Este e-mail já está cadastrado.";
                } else {
                    $senha_hash = password_hash($senha, PASSWORD_DEFAULT);

                    $stmt = $conn->prepare(
                        "INSERT INTO usuarios (nome, email, senha) VALUES (?, ?, ?)"
                    );

                    $stmt->bind_param("sss", $nome, $email, $senha_hash);

                    if (!$stmt->execute()) {
                        throw new RuntimeException("Falha ao criar o utilizador.");
                    }

                    $stmt->close();

                    // Evita repetir o registo ao atualizar a página.
                    $_SESSION["mensagem_cadastro"] =
                        "Cadastro realizado com sucesso. Agora faça login.";

                    header("Location: cadastro.php");
                    exit;
                }

            } catch (mysqli_sql_exception $excecao) {
                if ((int)$excecao->getCode() === 1062) {
                    $erro = "Este e-mail já está cadastrado.";
                } else {
                    error_log(
                        "IconFlow - cadastro de utilizador: " .
                        $excecao->getMessage()
                    );

                    $erro = "Não foi possível cadastrar o usuário. Tente novamente.";
                }

            } catch (Throwable $excecao) {
                error_log(
                    "IconFlow - cadastro de utilizador: " .
                    $excecao->getMessage()
                );

                $erro = "Não foi possível cadastrar o usuário. Tente novamente.";
            }
        }
    }
}
?>

<!DOCTYPE html>
<html lang="pt-br">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Cadastro - IconFlow</title>

    <style>
        body {
            margin: 0;
            font-family: Arial, sans-serif;
            background: linear-gradient(135deg, #0f172a, #1e293b);
            display: flex;
            justify-content: center;
            align-items: center;
            min-height: 100vh;
            color: white;
        }

        .box {
            width: 420px;
            background: rgba(15, 23, 42, 0.92);
            border: 1px solid rgba(148, 163, 184, 0.15);
            border-radius: 20px;
            padding: 30px;
            box-shadow: 0 12px 40px rgba(0,0,0,0.35);
        }

        h1 {
            text-align: center;
            margin-bottom: 8px;
        }

        p {
            text-align: center;
            color: #94a3b8;
            margin-bottom: 20px;
        }

        input {
            width: 100%;
            padding: 12px;
            margin-bottom: 14px;
            border: none;
            border-radius: 10px;
            box-sizing: border-box;
        }

        button {
            width: 100%;
            padding: 12px;
            border: none;
            border-radius: 10px;
            background: linear-gradient(135deg, #38bdf8, #2563eb);
            color: white;
            font-weight: bold;
            cursor: pointer;
        }

        .erro {
            background: #7f1d1d;
            color: #fecaca;
            padding: 10px;
            border-radius: 10px;
            margin-bottom: 15px;
            text-align: center;
        }

        .sucesso {
            background: #14532d;
            color: #bbf7d0;
            padding: 10px;
            border-radius: 10px;
            margin-bottom: 15px;
            text-align: center;
        }

        .links {
            margin-top: 15px;
            text-align: center;
        }

        .links a {
            color: #38bdf8;
            text-decoration: none;
        }
    </style>
</head>

<body>

<div class="box">
    <h1>IconFlow</h1>
    <p>Criar nova conta</p>

    <?php if ($erro !== ""): ?>
        <div class="erro" role="alert">
            <?php echo e($erro); ?>
        </div>
    <?php endif; ?>

    <?php if ($mensagem !== ""): ?>
        <div class="sucesso" role="status">
            <?php echo e($mensagem); ?>
        </div>
    <?php endif; ?>

    <form method="POST" action="cadastro.php">
        <input
            type="hidden"
            name="csrf_token"
            value="<?php echo e($csrfCadastro); ?>"
        >

        <input
            type="text"
            name="nome"
            placeholder="Nome completo"
            maxlength="100"
            autocomplete="name"
            value="<?php echo e($nome); ?>"
            required
        >

        <input
            type="email"
            name="email"
            placeholder="Email"
            maxlength="150"
            autocomplete="email"
            value="<?php echo e($email); ?>"
            required
        >

        <input
            type="password"
            name="senha"
            placeholder="Senha"
            minlength="6"
            autocomplete="new-password"
            required
        >

        <input
            type="password"
            name="confirmar_senha"
            placeholder="Confirmar senha"
            autocomplete="new-password"
            required
        >

        <button type="submit" name="cadastrar">
            Cadastrar
        </button>
    </form>

    <div class="links">
        <a href="login.php">Já tenho conta</a>
    </div>
</div>

</body>
</html>
