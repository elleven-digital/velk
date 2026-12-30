<?php

declare(strict_types=1);

/**
 * O motor roda do PHP 8.2 ao mais novo. Função obsoleta ainda funciona, mas a
 * cada chamada escreve um aviso no log do servidor (ou na página, com
 * APP_DEBUG ligado). As do PHP 8.5 abaixo não fazem nada desde o 8.0.
 */
test('o motor não chama função obsoleta do PHP', function () {
    $obsolete = [
        'curl_close', 'curl_share_close', 'imagedestroy', 'finfo_close', 'xml_parser_free',
        'utf8_encode', 'utf8_decode', 'strftime', 'gmstrftime', 'mhash', 'lcg_value', 'shmop_close', 'openssl_pkey_free',
    ];
    $root = dirname(__DIR__, 2);
    $files = [$root . '/bin/velk', $root . '/index.php'];
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/core', FilesystemIterator::SKIP_DOTS)) as $file) {
        if ($file->getExtension() === 'php') {
            $files[] = $file->getPathname();
        }
    }
    check(count($files) > 100, 'achou os arquivos do motor');
    $found = [];
    foreach ($files as $path) {
        $tokens = array_values(array_filter(
            token_get_all((string) file_get_contents($path)),
            static fn($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)
        ));
        foreach ($tokens as $i => $token) {
            if (is_array($token) && in_array($token[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true)
                && in_array(strtolower(ltrim($token[1], '\\')), $obsolete, true)
                && ($tokens[$i + 1] ?? null) === '('
                && !in_array(is_array($tokens[$i - 1]) ? $tokens[$i - 1][0] : null, [T_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) {
                $found[] = substr($path, strlen($root) + 1) . ':' . $token[2] . ' ' . $token[1];
            }
        }
    }
    check_same([], $found);
});
