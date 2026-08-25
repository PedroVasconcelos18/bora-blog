<?php

/*
Plugin Name:  Bora — acesso e limites do leitor
Description:  O leitor entra pela Bora, nunca pelo WordPress — e nunca alcança o wp-admin.
Version:      1.0.0
License:      Proprietary
*/

/**
 * ─────────────────────────────────────────────────────────────────────────────
 * A diferença entre este arquivo e o §4.17 do playbook.
 *
 * O playbook descreve um blog com CONTAS DE LEITOR DO WORDPRESS: o leitor se
 * cadastra no `wp-login.php`, e por isso aquela tela precisa ser vestida com
 * capricho — é a primeira que ele vê e a única em que digita uma senha.
 *
 * 🔴 Aqui não existe conta de leitor do WordPress. A identidade é a da Bora
 * (ver `bora-identidade.php`), e o usuário do WordPress é um espelho criado
 * automaticamente, com uma senha aleatória que ninguém conhece — nem ele.
 *
 * Isso inverte o problema: em vez de vestir bem o `wp-login.php`, o trabalho é
 * garantir que leitor nenhum CHEGUE lá. Uma tela de login bonita pedindo uma
 * senha que não existe é pior do que uma feia.
 *
 * As quatro portas do §4.17 continuam valendo na íntegra: elas são sobre não
 * mostrar wp-admin a quem não administra, e isso não mudou.
 * ─────────────────────────────────────────────────────────────────────────────
 */

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A linha de corte é a CAPACIDADE, não o papel nem a lista de nomes — é o que o
 * WordPress usa para decidir todo o resto. Assinante não tem `edit_posts`.
 */
function bora_acesso_e_leitor(): bool
{
    return is_user_logged_in() && !current_user_can('edit_posts');
}

// ─────────────────────────────────────────────────────────────────────────────
// Comentário: entrar é na Bora
// ─────────────────────────────────────────────────────────────────────────────

/**
 * "Você precisa estar logado para comentar" — mas logado ONDE.
 *
 * Com `comment_registration` ligado, o core monta essa frase com um link para
 * `wp_login_url()`. Para um leitor da Bora esse link é um beco: leva a um
 * formulário do WordPress que pede uma senha que ele não tem e não pode
 * recuperar (`allow_password_reset` está fechado em `bora-identidade.php`).
 *
 * Trocamos a frase inteira em vez de recortar o link: o texto do core é
 * traduzido e muda entre versões, então `str_replace` quebraria calado numa
 * atualização.
 */
add_filter('comment_form_defaults', function (array $padroes): array {
    $retorno = (string) get_permalink();

    $padroes['must_log_in'] = sprintf(
        '<p class="must-log-in bora-entrar">Entre com sua conta da Bora para comentar. <a class="bora-entrar-link" href="%s">Entrar</a></p>',
        esc_url(bora_identidade_url_login($retorno))
    );

    return $padroes;
});

/**
 * "Conectado como X. Edite seu perfil. Sair?" — as duas pontas estão erradas
 * para quem entrou pela ponte.
 *
 * "Edite seu perfil" leva ao `profile.php`, que a porta 4 abaixo fecha. E
 * "Sair" chamaria `wp_logout()`, que aqui NÃO FAZ NADA de útil: não existe
 * cookie do WordPress para apagar, e o cookie que manda é o da Bora — que o
 * `wp_logout` não alcança. Oferecer um "Sair" que não desloga é pior do que
 * não oferecer nenhum: sair é no app.
 */
add_filter('comment_form_logged_in', function ($padrao, $comentarista, $identidade) {
    if (current_user_can('edit_posts')) {
        return $padrao;
    }

    return sprintf(
        '<p class="logged-in-as bora-como">Comentando como <strong>%s</strong>, pela sua conta da Bora.</p>',
        esc_html($identidade)
    );
}, 10, 3);

// ─────────────────────────────────────────────────────────────────────────────
// O wp-login.php não é para o leitor
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Cadastro pelo WordPress, fechado — e o motivo não é só "não usamos".
 *
 * Se `users_can_register` fosse ligado por engano no painel, existiriam duas
 * origens de identidade no mesmo blog: contas da Bora (espelhadas) e contas
 * nativas. Comentário assinado por uma conta que a Bora não conhece é
 * exatamente o que este desenho existe para evitar.
 */
add_filter('option_users_can_register', '__return_zero');

/**
 * Quem chegar ao `wp-login.php` sem ser da casa vai para o login da Bora.
 *
 * ⚠️ Só o formulário de login (`action` vazia ou `login`). As outras ações do
 * arquivo — `logout`, `postpass`, `rp`/`resetpass` — continuam funcionando: são
 * do administrador, e desviá-las quebraria a recuperação de senha DELE.
 *
 * O `redirect_to` do WordPress é preservado como caminho de volta, o que faz
 * qualquer link antigo continuar levando ao lugar certo depois do login.
 */
add_action('login_init', function (): void {
    $acao = $_REQUEST['action'] ?? 'login';

    if (!in_array($acao, ['login', ''], true)) {
        return;
    }

    /**
     * 🔴 NUNCA intercepte o POST. Foi assim que a porta da equipe quebrou.
     *
     * O formulário do `wp-login.php` faz POST para `wp-login.php` SEM query
     * string — o `?wp=1` da URL que mostrou o formulário não vai junto. A
     * primeira versão disto olhava só o `?wp`, então o GET exibia o formulário
     * e o POST era desviado antes de o WordPress olhar a senha.
     *
     * O sintoma medido no navegador: nenhum cookie de autenticação era criado
     * (só `wordpress_test_cookie`), e o admin voltava para o login da Bora em
     * laço. Não parecia um desvio nosso, parecia senha errada.
     *
     * ⚠️ E um `curl` postando direto em `wp-login.php?wp=1` FUNCIONAVA, porque
     * carregava o parâmetro que o formulário de verdade não carrega. O teste
     * passava enquanto a tela não deixava ninguém entrar.
     *
     * POST aqui é sempre envio de credencial. Quem julga é o WordPress.
     */
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
        return;
    }

    // ⚠️ A condição é CAPACIDADE, não `is_user_logged_in()`.
    //
    // Um leitor que chega aqui está logado — pela ponte — e um teste de
    // "já está logado, deixa passar" o mandaria justamente para o formulário
    // que ele não tem como preencher. Quem passa é quem publica.
    if (current_user_can('edit_posts')) {
        return;
    }

    /**
     * 🔴 Quando o PRÓPRIO WordPress manda alguém para cá, deixa passar.
     *
     * `auth_redirect()` monta `wp-login.php?redirect_to=<wp-admin>&reauth=1`
     * quando a sessão do painel expira. Isso é um GET, e não carrega `?wp=1`
     * — desviá-lo trancaria o administrador para fora na primeira expiração,
     * com o mesmo laço de antes.
     *
     * Não abre brecha para leitor: quem entra pela ponte já foi devolvido ao
     * blog no `init` (porta 2), antes de o `auth_redirect()` existir. Quem
     * sobra aqui é quem digitou /wp-admin sem sessão nenhuma — e mostrar o
     * formulário a quem pediu o painel é o certo.
     */
    $volta = (string) ($_REQUEST['redirect_to'] ?? '');

    if (isset($_GET['reauth']) || ($volta !== '' && str_contains($volta, '/wp-admin'))) {
        return;
    }

    /**
     * Escotilha, deliberadamente não documentada no README.
     *
     * A porta da equipe é `/blog/wp/wp-admin/` — você digita o DESTINO, e o
     * WordPress cuida de pedir a senha. Isto aqui existe só para o dia em que a
     * passagem acima regredir: sem uma segunda entrada, um laço entre wp-admin
     * e wp-login tranca todo mundo para fora e a única saída é o banco. Foi
     * exatamente o que aconteceu quando o POST era interceptado.
     */
    if (isset($_GET['wp'])) {
        return;
    }

    /**
     * Daqui para baixo é leitor, e o destino depende de ele já ter sessão.
     *
     * 🔴 Mandar um leitor JÁ LOGADO para a tela de login da Bora é um beco: ele
     * digita a senha de novo para voltar ao lugar de onde saiu. Quem entra pela
     * ponte não tem nada a fazer no `wp-login.php`, então o lugar dele é o
     * blog.
     *
     * Sem sessão, aí sim o login da Bora — é o que permite curtir e comentar
     * depois, e o `redirect` traz de volta.
     */
    if (bora_identidade_e_ponte()) {
        wp_safe_redirect(home_url('/'));
        exit;
    }

    $retorno = $volta !== '' ? $volta : home_url('/');

    wp_safe_redirect(bora_identidade_url_login($retorno));
    exit;
});

/**
 * A tela que sobrou (a do administrador), com a cara da Bora.
 *
 * É deliberadamente enxuta, e a razão é a de sempre neste projeto: leitor
 * nenhum vê esta página. Investir aqui o que o §4.17 investe seria copiar a
 * solução de um problema que este desenho não tem.
 */
add_action('login_enqueue_scripts', function (): void {
    wp_enqueue_style(
        'bora-acesso-fontes',
        'https://fonts.googleapis.com/css2?family=Baloo+2:wght@600;700&family=Plus+Jakarta+Sans:wght@400;500;600&display=swap',
        [],
        null
    );

    // Os valores são os mesmos de `bora-frontend/src/styles/tokens.css`,
    // copiados e não aproximados. Aqui não dá para usar as variáveis do
    // theme.json: elas vêm com as global styles, que não carregam nesta página.
    wp_add_inline_style('bora-acesso-fontes', <<<'CSS'
body.login {
    background: #EFE8DA;
    font-family: "Plus Jakarta Sans", system-ui, sans-serif;
    color: #16241C;
}
#login { width: 340px; padding: 7% 0 4%; }
#login h1 a { display: none; }
.bora-acesso-marca {
    text-align: center;
    font-family: "Baloo 2", system-ui, sans-serif;
    font-weight: 700;
    font-size: 30px;
    letter-spacing: -0.01em;
    color: #0B3B22;
    margin-bottom: 2px;
}
.bora-acesso-linha {
    text-align: center;
    font-size: 14px;
    color: #5C6B61;
    margin: 0 0 22px;
}
.login form {
    background: #FFFFFF;
    border: 1px solid #E7E2D6;
    border-radius: 16px;
    box-shadow: 0 18px 40px -22px rgba(11,59,34,.42);
    padding: 26px 24px;
    margin-top: 0;
}
.login label { color: #5C6B61; }
.login input[type=text], .login input[type=password] {
    background: #FAF7F0;
    border: 1px solid #E7E2D6;
    border-radius: 10px;
    color: #16241C;
    padding: 10px 12px;
}
.login input[type=text]:focus, .login input[type=password]:focus {
    border-color: #12B85C;
    box-shadow: 0 0 0 3px #DFF6E8;
    outline: none;
}
.wp-core-ui .button-primary {
    background: #2BD86B;
    border: none;
    border-radius: 999px;
    color: #0B3B22;
    font-weight: 600;
    text-shadow: none;
    box-shadow: 0 10px 26px -16px rgba(11,59,34,.45);
}
.wp-core-ui .button-primary:hover { background: #12B85C; color: #FFFFFF; }
.login #backtoblog a, .login #nav a { color: #5C6B61; }
.login #backtoblog a:hover, .login #nav a:hover { color: #0B3B22; }
CSS);
});

add_filter('login_headerurl', fn () => home_url('/'));
add_filter('login_headertext', fn () => 'Bora');
add_filter('login_title', fn ($titulo) => 'Acesso — Bora');

add_filter('login_message', function ($mensagem) {
    return '<div class="bora-acesso-marca">Bora</div>'
        . '<p class="bora-acesso-linha">Acesso da equipe. Leitor entra pelo app.</p>'
        . $mensagem;
});

/**
 * ─────────────────────────────────────────────────────────────────────────────
 * As quatro portas do §4.17 — o leitor nunca vê o wp-admin.
 *
 * O padrão do WordPress joga QUALQUER usuário autenticado no painel. Fechar só
 * a primeira porta é decoração: basta digitar /wp-admin.
 * ─────────────────────────────────────────────────────────────────────────────
 */

/** 1. Depois de um login, o leitor vai para o blog — nunca para o painel. */
add_filter('login_redirect', function ($destino, $pedido, $usuario) {
    if (!$usuario instanceof WP_User || user_can($usuario, 'edit_posts')) {
        return $destino;
    }

    if (is_string($pedido) && $pedido !== '' && !str_contains($pedido, '/wp-admin')) {
        return $pedido;
    }

    return home_url('/');
}, 10, 3);

/**
 * 2. A URL digitada à mão.
 *
 * 🔴 O gancho é `init`, e NÃO `admin_init` como no §4.17 — a diferença é
 * este desenho, e custou um teste para aparecer.
 *
 * O playbook pendura em `admin_init` porque lá o leitor tem cookie de
 * autenticação DO WORDPRESS: o `auth_redirect()` que o `wp-admin/admin.php`
 * chama logo no começo valida esse cookie, deixa passar, e `admin_init`
 * dispara em seguida.
 *
 * Aqui o leitor não tem cookie do WordPress — tem o da Bora. O
 * `auth_redirect()` não encontra cookie nenhum e redireciona para
 * `wp-login.php?reauth=1` ANTES de `admin_init` existir. Resultado medido: o
 * leitor caía num formulário de login do WordPress pedindo uma senha que ele
 * não tem. A porta estava fechada com um cadeado do lado de fora.
 *
 * `init` roda no `wp-settings.php`, ou seja, antes de o `admin.php` chegar no
 * `auth_redirect()`. É o primeiro ponto em que o usuário já está resolvido e
 * ainda dá para desviar.
 *
 * ⚠️ `admin-ajax.php` fica de fora: mora dentro de wp-admin mas é endpoint de
 * frontend. Barrá-lo quebraria funcionalidade de leitor sem nada indicar o
 * motivo.
 */
add_action('init', function (): void {
    if (!is_admin() || wp_doing_ajax() || !bora_acesso_e_leitor()) {
        return;
    }

    wp_safe_redirect(home_url('/'));
    exit;
});

/** 3. A barra preta no topo do site — só entrega que o site é WordPress. */
add_filter('show_admin_bar', function ($mostrar) {
    return bora_acesso_e_leitor() ? false : $mostrar;
});

/** 4. O perfil, destino mais provável de um link antigo. */
add_filter('edit_profile_url', function ($url) {
    return bora_acesso_e_leitor() ? home_url('/') : $url;
});
