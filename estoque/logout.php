<?php
if (session_status() !== PHP_SESSION_ACTIVE) {
    if (!session_start()) {
        http_response_code(500);
        exit("Não foi possível terminar a sessão.");
    }
}

$_SESSION = [];

// Elimina também o cookie de sessão do navegador.
if (ini_get("session.use_cookies")) {
    $parametros = session_get_cookie_params();
    setcookie(session_name(), "", [
        "expires" => time() - 42000,
        "path" => $parametros["path"],
        "domain" => $parametros["domain"],
        "secure" => $parametros["secure"],
        "httponly" => $parametros["httponly"],
        "samesite" => $parametros["samesite"] ?? "Lax"
    ]);
}

session_destroy();
header("Cache-Control: no-store, private");
header("Location: login.php", true, 302);
exit;
