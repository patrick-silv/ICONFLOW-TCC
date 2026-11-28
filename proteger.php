<?php
// Inicia a sessão para identificar a conta autenticada.
if (session_status() !== PHP_SESSION_ACTIVE) {
    if (!session_start()) {
        http_response_code(500);
        exit("Não foi possível iniciar a sessão.");
    }
}

$usuarioId = filter_var(
    $_SESSION["usuario_id"] ?? null,
    FILTER_VALIDATE_INT,
    ["options" => ["min_range" => 1]]
);

if (($_SESSION["logado"] ?? false) !== true || !is_int($usuarioId)) {
    unset($_SESSION["logado"], $_SESSION["usuario_id"], $_SESSION["usuario"], $_SESSION["nome"], $_SESSION["email"]);

    // Funciona tanto no index.php como nas páginas da pasta pages.
    $caminhoScript = str_replace("\\", "/", (string)($_SERVER["SCRIPT_NAME"] ?? "/index.php"));
    $pastaScript = dirname($caminhoScript);

    if (basename($pastaScript) === "pages") {
        $pastaScript = dirname($pastaScript);
    }

    $caminhoLogin = rtrim($pastaScript, "/") . "/login.php";
    header("Location: " . $caminhoLogin, true, 302);
    exit;
}

// Identificador validado para utilização nas consultas de cada conta.
$usuarioId = (int)$usuarioId;

header("Cache-Control: no-store, private");
