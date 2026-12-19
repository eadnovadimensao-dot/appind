<?php
// Copie este arquivo para database.php e preencha com as credenciais reais.
// database.php é ignorado pelo git (.gitignore) e nunca deve ser commitado.

// Sessão: precisa iniciar aqui, bem no topo, porque isso é incluído por TUDO
// (login.php, cadastro.php, páginas via auth.php, scripts de API...) e é o
// primeiro lugar que qualquer um deles pode tentar abrir a sessão (ex:
// current_church_id() abaixo faz session_start() sem config nenhuma se for
// chamada primeiro). Se cada arquivo configurasse a sessão do seu jeito,
// cada um abriria/gravaria num lugar diferente pro mesmo PHPSESSID — foi
// exatamente isso que quebrou o login (loop de redirecionamento) quando só
// o includes/auth.php foi atualizado pra usar uma pasta própria de sessão.
if (session_status() === PHP_SESSION_NONE) {
    // Em hospedagem cPanel compartilhada, o painel costuma varrer o path
    // padrão de sessão e apagar sessão parada há só session.gc_maxlifetime
    // (bem menos que o timeout de inatividade que includes/auth.php impõe).
    // Guardando os arquivos numa pasta própria, fora dessa varredura, quem
    // decide quando expira é só o app.
    $sessionDir = __DIR__ . '/../nd_sessions';
    if (!is_dir($sessionDir)) @mkdir($sessionDir, 0700, true);
    if (is_dir($sessionDir) && is_writable($sessionDir)) {
        session_save_path($sessionDir);
    }
    ini_set('session.gc_maxlifetime', '28800'); // 8h de folga sobre o timeout do auth.php

    session_set_cookie_params([
        'lifetime' => 0,
        'path'     => '/',
        'secure'   => isset($_SERVER['HTTPS']),
        'httponly' => true,
        'samesite' => 'Lax',
    ]);
    session_start();
}

define('DB_HOST', 'localhost');
define('DB_NAME', 'nome_do_banco');
define('DB_USER', 'usuario_do_banco');
define('DB_PASS', 'senha_do_banco');

define('APP_NAME', 'Igreja Manager');
define('APP_URL',  'https://app.igrejanovadimensao.com.br');
define('SEDE_ID',  1); // ID fixo da sede — nunca muda

// CHURCH_ID dinâmico: filial selecionada pelo supermaster, ou filial do usuário logado, ou sede
function current_church_id(): int {
    if (session_status() === PHP_SESSION_NONE) session_start();
    if (!empty($_SESSION['user']['viewing_branch_id'])) {
        return (int)$_SESSION['user']['viewing_branch_id'];
    }
    return (int)($_SESSION['user']['church_id'] ?? SEDE_ID);
}

define('CHURCH_ID', 1); // mantido para queries que não dependem de filial

// Veja config/database.php (não versionado) para as funções db(), church_settings(),
// setting() e os helpers de cor — mantenha-as idênticas ao copiar este arquivo.
