
<?php
$servidor = getenv("ICONFLOW_DB_HOST") ?: "127.0.0.1";
$usuario = getenv("ICONFLOW_DB_USER") ?: "root";
$senha = getenv("ICONFLOW_DB_PASSWORD");
$senha = $senha === false ? "" : $senha;
$banco = getenv("ICONFLOW_DB_NAME") ?: "estoque";

try {
    $conn = new mysqli($servidor, $usuario, $senha, $banco);

    if ($conn->connect_errno) {
        throw new RuntimeException(
            "Não foi possível estabelecer a ligação ao MySQL."
        );
    }

    if (!$conn->set_charset("utf8mb4")) {
        throw new RuntimeException(
            "Não foi possível configurar a codificação utf8mb4."
        );
    }

} catch (Throwable $erro) {
    error_log(
        "IconFlow - ligação à base de dados: " . $erro->getMessage()
    );

    http_response_code(500);

    exit(
        "Não foi possível ligar à base de dados. Tente novamente mais tarde."
    );
}
