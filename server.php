<?php



$uri = urldecode(
    parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH) ?? ''
);




// Логи и служебные файлы из public не отдаём (php_errors.log пишется туда)
if (preg_match('#(\.log$|/\.)#i', $uri)) {
    http_response_code(404);
    return true;
}

if ($uri !== '/' && file_exists(__DIR__.'/public'.$uri)) {
    return false;
}

require_once __DIR__.'/public/index.php';
