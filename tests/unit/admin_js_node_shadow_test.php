<?php

declare(strict_types=1);

/**
 * O admin.js importa `Node` do tiptap.js (para o Figure e os blocos do
 * editor). Esse import SOMBREIA o `Node` global do DOM em todo o módulo:
 * `x instanceof Node` vira sempre falso, sem erro nenhum. Foi o que fez o
 * menu "Ações…" fechar no mesmo clique que o abria (o handler de clique
 * fora achava que todo alvo era "de fora"). Para o DOM, use `Element` ou
 * `window.Node`.
 */

test('admin.js: sem `instanceof Node` enquanto Node vem do tiptap', function () {
    $src = (string) file_get_contents(dirname(__DIR__, 2) . '/core/Admin/assets/js/admin.js');
    $importaNode = preg_match('/import\s*\{[^}]*\bNode\b[^}]*\}\s*from\s*[\'"]\.\/tiptap\.js/', $src) === 1;
    if ($importaNode) {
        check(preg_match('/instanceof\s+Node\b/', $src) !== 1, '`instanceof Node` pega o Node do tiptap, não o do DOM (use Element ou window.Node)');
    }
    check(true);
});
