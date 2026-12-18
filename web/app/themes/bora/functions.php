<?php

/**
 * Tema Bora — filho do Twenty Twenty-Five.
 *
 * Três coisas acontecem aqui: as fontes do site são enfileiradas, os tokens das
 * partes do tema viram URL, e o favicon aponta para o do app. O estilo vem todo
 * do `theme.json` — o parent é carregado pelo próprio core.
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Raiz do app da Bora (landing em `/`, SPA em `/home`).
 *
 * 🔴 Nunca monte esse link com caminho relativo puro. Em produção o blog vive
 * em /blog do mesmo domínio, então `/` funcionaria — mas em desenvolvimento o
 * WordPress É a raiz, e todo link para a landing cairia num 404 do próprio
 * WordPress. `BORA_APP_URL` deixa os dois ambientes testáveis com o mesmo
 * markup: vazio em produção, apontando para a landing local em dev.
 */
function bora_url_do_app(): string
{
    $url = defined('BORA_APP_URL') ? (string) BORA_APP_URL : '';

    return rtrim($url, '/');
}

/**
 * Tokens nas partes do tema.
 *
 * As partes são HTML estático (`parts/*.html`), e HTML estático não chama PHP.
 * O token resolve isso sem transformar o tema num tema PHP inteiro: uma
 * substituição no bloco já renderizado, com a URL vindo de uma fonte só.
 *
 * `str_contains` antes do `strtr` porque este filtro roda em TODO bloco de
 * TODA página — e a esmagadora maioria não tem token nenhum.
 */
add_filter('render_block', function ($html) {
    if (!is_string($html) || !str_contains($html, '{{')) {
        return $html;
    }

    return strtr($html, [
        '{{APP_URL}}' => bora_url_do_app(),
        '{{BLOG_URL}}' => home_url('/'),
        '{{ANO}}' => wp_date('Y'),
    ]);
});

/**
 * Fontes — as mesmas do app e da landing, para o blog não parecer outro site.
 *
 * Se o Google Fonts cair, o fallback do `theme.json` (system-ui) assume e a
 * página continua legível.
 */
add_action('wp_enqueue_scripts', function (): void {
    wp_enqueue_style(
        'bora-fontes',
        'https://fonts.googleapis.com/css2'
            . '?family=Baloo+2:wght@600;700;800'
            . '&family=Plus+Jakarta+Sans:wght@400;500;600;700'
            . '&display=swap',
        [],
        null
    );
});

add_filter('wp_resource_hints', function (array $urls, string $relation): array {
    if ($relation === 'preconnect') {
        $urls[] = 'https://fonts.googleapis.com';
        $urls[] = ['href' => 'https://fonts.gstatic.com', 'crossorigin' => ''];
    }

    return $urls;
}, 10, 2);

/**
 * Favicon.
 *
 * O WordPress só emite `<link rel="icon">` quando existe um Site Icon no banco.
 * Sem ele o navegador cai no fallback `/favicon.ico` — que é a RAIZ do domínio,
 * ou seja o app, que serve `favicon.svg` e não `.ico`. Resultado: 404 no console
 * de toda página do blog.
 *
 * Reaproveita o `favicon.svg` do app pela URL declarada, não por caminho
 * relativo: em desenvolvimento a raiz é o próprio WordPress.
 */
add_action('wp_head', function (): void {
    if (has_site_icon()) {
        return;
    }

    printf(
        '<link rel="icon" href="%s/favicon.svg" type="image/svg+xml">' . "\n",
        esc_url(bora_url_do_app())
    );
}, 1);

/**
 * Listagens do blog mostram resumo, não o post inteiro.
 *
 * O loop do Twenty Twenty-Five (home, categoria, busca) usa `core/post-content`,
 * e o /blog virava os artigos todos colados um no outro. Fora do singular, o
 * bloco é trocado por `core/post-excerpt` do mesmo post — as três listagens de
 * uma vez, sem copiar templates do parent.
 *
 * `render_block` e não `render_block_data`: o `post-template` instancia os
 * blocos internos com `new WP_Block`, que não passa pelo `render_block_data`.
 */
add_filter('render_block_core/post-content', function (string $html, array $bloco, WP_Block $instancia): string {
    if (is_singular() || empty($instancia->context['postId'])) {
        return $html;
    }

    $resumo = new WP_Block(
        ['blockName' => 'core/post-excerpt', 'attrs' => ['moreText' => 'Ler artigo →', 'excerptLength' => 35], 'innerBlocks' => []],
        ['postId' => $instancia->context['postId'], 'postType' => $instancia->context['postType'] ?? 'post']
    );

    return $resumo->render();
}, 10, 3);

/**
 * Título da 404 em português.
 *
 * O Rank Math usa o próprio modelo de título da 404 ("Page Not Found"), que
 * não vem traduzido. Mesmo texto da 404 da landing.
 */
add_filter('rank_math/frontend/title', function (string $titulo): string {
    return is_404() ? 'Página não encontrada | Bora' : $titulo;
});
