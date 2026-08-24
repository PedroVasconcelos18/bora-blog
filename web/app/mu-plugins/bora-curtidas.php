<?php

/*
Plugin Name:  Bora — curtidas
Description:  Curtida por post, presa à conta da Bora, com endpoint REST próprio.
Version:      1.0.0
License:      Proprietary
*/

/**
 * O WordPress não tem curtida. Comentário ele tem — com moderação, spam e
 * lixeira prontos — mas curtida é código nosso.
 *
 * Quem é o usuário vem de `mu-plugins/bora-identidade.php`: o cookie da Bora
 * vira um usuário do WordPress antes de qualquer coisa aqui rodar. Deste
 * arquivo para baixo é WordPress normal.
 *
 * 🔴 Armazenamento: UMA LINHA DE META POR USUÁRIO, não um array serializado.
 *
 * O array serializado é o caminho óbvio e é uma corrida perdida: ler, somar,
 * gravar não é atômico, e duas curtidas no mesmo segundo fazem a segunda
 * apagar a primeira. Com uma linha por usuário, `add`/`delete` são operações
 * independentes e o banco resolve a concorrência. O total vira contagem de
 * linhas, e a unicidade sai de graça.
 */

if (!defined('ABSPATH')) {
    exit;
}

const BORA_CURTIDA_META = '_bora_curtida';

/**
 * Quem curtiu este post.
 *
 * @return int[]
 */
function bora_curtidas_de(int $post): array
{
    return array_map('intval', get_post_meta($post, BORA_CURTIDA_META));
}

function bora_curtidas_total(int $post): int
{
    return count(bora_curtidas_de($post));
}

function bora_usuario_curtiu(int $post, int $usuario): bool
{
    return $usuario > 0 && in_array($usuario, bora_curtidas_de($post), true);
}

/**
 * Endpoint.
 *
 * GET  devolve o estado. POST alterna, e exige sessão — é o ponto inteiro de
 * amarrar curtida a conta: sem isso a contagem é chute e dá para inflar.
 *
 * ⚠️ Aqui o nonce se comporta DIFERENTE do WordPress de sempre, e vale saber
 * por quê antes de mexer.
 *
 * O `rest_cookie_check_errors` do core começa assim:
 *
 *     if ( true !== $wp_rest_auth_cookie && is_user_logged_in() ) {
 *         return $result;
 *     }
 *
 * `$wp_rest_auth_cookie` só vira `true` quando um cookie de autenticação DO
 * WORDPRESS foi validado. Quem entra pela ponte não tem esse cookie — tem o da
 * Bora — então a condição passa e a função retorna ANTES de olhar nonce
 * nenhum. Consequência prática: um leitor da Bora é autenticado no REST sem
 * `X-WP-Nonce`, e `minha` sai correto até num `curl` com o cookie.
 *
 * 🔴 Isso significa que o nonce NÃO é o que protege este endpoint de CSRF.
 * Quem protege é o `SameSite=Lax` do cookie da Bora: navegador nenhum manda
 * esse cookie num POST vindo de outro site. Se um dia o backend afrouxar para
 * `SameSite=None`, esta rota fica exposta e precisa de defesa própria.
 *
 * O `X-WP-Nonce` continua sendo enviado pelo JS abaixo, e não é decoração: um
 * ADMINISTRADOR navegando com cookie do WordPress cai no outro ramo da
 * condição, e para ele o nonce é obrigatório.
 */
add_action('rest_api_init', function (): void {
    $rota = '/curtidas/(?P<post>\d+)';

    register_rest_route('bora/v1', $rota, [
        [
            'methods' => 'GET',
            'permission_callback' => '__return_true',
            'callback' => function (WP_REST_Request $req) {
                $post = (int) $req['post'];

                return bora_curtidas_resposta($post);
            },
        ],
        [
            'methods' => 'POST',
            // A checagem de nonce do REST já roda antes daqui; isto garante a
            // sessão. Deslogado recebe 401 e o botão vira link de login.
            'permission_callback' => fn () => is_user_logged_in(),
            'callback' => function (WP_REST_Request $req) {
                $post = (int) $req['post'];
                $usuario = get_current_user_id();

                if (get_post_status($post) !== 'publish') {
                    return new WP_Error('bora_post_invalido', 'Post não publicado.', ['status' => 404]);
                }

                if (bora_usuario_curtiu($post, $usuario)) {
                    delete_post_meta($post, BORA_CURTIDA_META, $usuario);
                } else {
                    add_post_meta($post, BORA_CURTIDA_META, $usuario);
                }

                return bora_curtidas_resposta($post);
            },
        ],
    ]);
});

function bora_curtidas_resposta(int $post): array
{
    return [
        'post' => $post,
        'total' => bora_curtidas_total($post),
        'minha' => bora_usuario_curtiu($post, get_current_user_id()),
    ];
}

/**
 * O botão, no fim do post.
 *
 * Filtro em `the_content` porque o tema é de blocos e não tem build: registrar
 * um bloco só para isto obrigaria a compilar JS, que é justamente o que o tema
 * evita. Só no post individual, só na consulta principal — sem isso o botão
 * aparece dentro de cada item da listagem e no feed RSS.
 */
add_filter('the_content', function (string $conteudo): string {
    if (!is_singular('post') || !in_the_loop() || !is_main_query() || is_feed()) {
        return $conteudo;
    }

    $post = get_the_ID();
    $total = bora_curtidas_total($post);
    $minha = bora_usuario_curtiu($post, get_current_user_id());

    if (!is_user_logged_in()) {
        // 🔴 O login NÃO é o do WordPress.
        //
        // Ninguém cria conta neste blog: a identidade é a da Bora, e o
        // `wp-login.php` é uma tela que o leitor não teria como preencher —
        // não existe senha do WordPress para ele. `wp_login_url()` aqui seria
        // um beco.
        //
        // O destino é a tela de login da SPA, com o caminho de volta para
        // ESTE post. Ver `bora_identidade_url_login()` e o `redirect` que
        // `login.tsx` consome do lado do app.
        $login = bora_identidade_url_login((string) get_permalink($post));

        return $conteudo . sprintf(
            '<p class="bora-curtidas"><a class="bora-curtir bora-curtir-deslogado" href="%s">%s Curtir<span class="bora-curtir-total">%d</span></a></p>',
            esc_url($login),
            bora_curtidas_icone(),
            $total
        );
    }

    return $conteudo . sprintf(
        '<p class="bora-curtidas"><button class="bora-curtir%s" type="button" data-post="%d" aria-pressed="%s">%s<span class="bora-curtir-rotulo">%s</span><span class="bora-curtir-total">%d</span></button></p>',
        $minha ? ' bora-curtir-ativo' : '',
        $post,
        $minha ? 'true' : 'false',
        bora_curtidas_icone(),
        $minha ? 'Curtido' : 'Curtir',
        $total
    );
});

function bora_curtidas_icone(): string
{
    return '<svg class="bora-curtir-icone" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.6" aria-hidden="true">'
        . '<path d="M12 20s-7-4.5-7-9.5A4 4 0 0 1 12 7a4 4 0 0 1 7 3.5C19 15.5 12 20 12 20z" stroke-linejoin="round"/></svg>';
}

/**
 * O script.
 *
 * Handle registrado sem arquivo e `wp_add_inline_script`: o tema não tem build,
 * então um .js solto seria o único asset do projeto — e um a mais para versionar
 * e invalidar. São vinte linhas.
 */
add_action('wp_enqueue_scripts', function (): void {
    if (!is_singular('post') || !is_user_logged_in()) {
        return;
    }

    wp_register_script('bora-curtidas', '', [], null, true);
    wp_enqueue_script('bora-curtidas');

    wp_add_inline_script('bora-curtidas', sprintf(
        'window.boraCurtidas=%s;',
        wp_json_encode([
            'base' => esc_url_raw(rest_url('bora/v1/curtidas/')),
            'nonce' => wp_create_nonce('wp_rest'),
        ])
    ), 'before');

    wp_add_inline_script('bora-curtidas', <<<'JS'
document.addEventListener('click', function (evento) {
    var botao = evento.target.closest('.bora-curtir[data-post]');
    if (!botao || botao.dataset.ocupado === '1') { return; }

    botao.dataset.ocupado = '1';

    fetch(window.boraCurtidas.base + botao.dataset.post, {
        method: 'POST',
        credentials: 'same-origin',
        headers: { 'X-WP-Nonce': window.boraCurtidas.nonce }
    })
        .then(function (r) { if (!r.ok) { throw new Error(r.status); } return r.json(); })
        .then(function (dados) {
            botao.classList.toggle('bora-curtir-ativo', dados.minha);
            botao.setAttribute('aria-pressed', dados.minha ? 'true' : 'false');
            botao.querySelector('.bora-curtir-rotulo').textContent = dados.minha ? 'Curtido' : 'Curtir';
            botao.querySelector('.bora-curtir-total').textContent = dados.total;
        })
        .catch(function () {
            // O servidor é a fonte da verdade: não mexemos no número quando a
            // chamada falha. Piscar o botão avisa sem inventar contagem.
            botao.classList.add('bora-curtir-erro');
            setTimeout(function () { botao.classList.remove('bora-curtir-erro'); }, 600);
        })
        .finally(function () { botao.dataset.ocupado = ''; });
});
JS);
});
