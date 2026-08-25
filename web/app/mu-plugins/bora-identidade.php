<?php

/*
Plugin Name:  Bora — identidade do app
Description:  Traduz a sessão do Bora (cookie access_token) em usuário do WordPress.
Version:      1.0.0
License:      Proprietary
*/

/**
 * ─────────────────────────────────────────────────────────────────────────────
 * Por que este arquivo existe.
 *
 * O playbook (§5) parte de um caso em que o WordPress NUNCA vê a credencial: lá
 * o cookie de sessão tem `Path=/api`, então ele simplesmente não é enviado para
 * o servidor do blog, e toda chamada autenticada acontece no navegador.
 *
 * 🔴 Na Bora não é assim, e a diferença muda o desenho inteiro. Medido:
 *
 *   - o cookie `access_token` é `httpOnly`, `domain=.borajuntos.app`, `path=/`;
 *   - o blog é servido em `www.borajuntos.app/blog`, MESMO domínio;
 *   - logo, o navegador manda o cookie, a Vercel repassa, e o PHP daqui recebe.
 *
 * Isso permite identidade no SERVIDOR, e identidade no servidor é o que faz o
 * comentário nativo do WordPress funcionar — com moderação, spam, lixeira e
 * e-mail que já vêm prontos. A alternativa (identidade só no navegador) jogaria
 * tudo isso fora e obrigaria a reconstruir moderação do zero.
 *
 * ─────────────────────────────────────────────────────────────────────────────
 * A regra que sustenta a segurança daqui: ESTE SERVIÇO NÃO GUARDA SEGREDO.
 *
 * Dava para validar o JWT localmente com o `JWT_ACCESS_SECRET` do backend, e
 * seria mais rápido. Não é o que fazemos, de propósito: WordPress é a maior
 * superfície de ataque desta infraestrutura, e uma cópia do segredo aqui
 * significaria que invadir o blog é poder forjar token de QUALQUER usuário da
 * Bora — inclusive nos endpoints de pagamento.
 *
 * Em vez disso perguntamos ao backend (`GET /auth/me`) e guardamos a resposta
 * num transient curto. O blog só consegue agir em nome de quem já está falando
 * com ele, e uma conta removida no backend deixa de valer aqui em minutos.
 * ─────────────────────────────────────────────────────────────────────────────
 */

if (!defined('ABSPATH')) {
    exit;
}

/** O cookie de acesso do Bora. Ver `setAuthCookies` em auth.controller.ts. */
const BORA_COOKIE_SESSAO = 'access_token';

/** Meta que amarra o usuário do WordPress ao usuário do Bora. É a chave da relação. */
const BORA_META_ID = 'bora_user_id';

/**
 * TTL do cache de sessão.
 *
 * O `access_token` da Bora vive 15 minutos. Cinco minutos aqui significam que,
 * no pior caso, uma conta apagada no backend continua valendo no blog por cinco
 * minutos — e que um leitor navegando gera no máximo uma chamada a `/auth/me`
 * a cada cinco minutos, em vez de uma por página.
 */
const BORA_CACHE_TTL = 300;

/** Token expirado/inválido também entra em cache, curto, para não virar laço quente. */
const BORA_CACHE_TTL_NEGATIVO = 60;

// ─────────────────────────────────────────────────────────────────────────────
// Sessão do Bora
// ─────────────────────────────────────────────────────────────────────────────

function bora_identidade_token(): ?string
{
    $token = $_COOKIE[BORA_COOKIE_SESSAO] ?? '';

    if (!is_string($token) || $token === '') {
        return null;
    }

    // JWT é base64url em três partes. Qualquer outra coisa não vale uma
    // chamada de rede — e impede que lixo entre na chave do transient.
    return preg_match('#^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$#', $token) === 1
        ? $token
        : null;
}

function bora_identidade_url_api(): string
{
    return rtrim(defined('BORA_API_URL') ? (string) BORA_API_URL : '', '/');
}

/**
 * Pergunta ao backend quem é o dono deste token.
 *
 * ⚠️ A chave do cache é o HASH do token, nunca o token. Transient vive no banco,
 * e o banco vai para o backup — guardar a credencial em claro ali seria trocar
 * um segredo que não temos por um segredo que teríamos.
 *
 * @return array{id:string,email:string,name:string}|null
 */
function bora_identidade_consultar(string $token): ?array
{
    $api = bora_identidade_url_api();

    if ($api === '') {
        return null;
    }

    $chave = 'bora_sessao_' . substr(hash('sha256', $token), 0, 40);
    $cache = get_transient($chave);

    if ($cache === 'invalido') {
        return null;
    }

    if (is_array($cache)) {
        return $cache;
    }

    $resposta = wp_remote_get($api . '/auth/me', [
        // Curto de propósito: o backend fora do ar não pode pendurar o blog.
        // Ver §4.14 — o modo de falha caro é travar, não falhar.
        'timeout' => 5,
        'redirection' => 0,
        'headers' => [
            'Cookie' => BORA_COOKIE_SESSAO . '=' . $token,
            'Accept' => 'application/json',
        ],
    ]);

    if (is_wp_error($resposta)) {
        // Backend inacessível não é "token inválido". Não cacheia nada: o
        // leitor aparece deslogado nesta página e volta ao normal na próxima.
        error_log('bora-identidade: /auth/me falhou — ' . $resposta->get_error_message());

        return null;
    }

    $status = wp_remote_retrieve_response_code($resposta);

    if ($status === 401 || $status === 403) {
        set_transient($chave, 'invalido', BORA_CACHE_TTL_NEGATIVO);

        return null;
    }

    if ($status < 200 || $status >= 300) {
        error_log(sprintf('bora-identidade: /auth/me devolveu %d', $status));

        return null;
    }

    $corpo = json_decode(wp_remote_retrieve_body($resposta), true);
    $usuario = is_array($corpo) ? ($corpo['user'] ?? null) : null;

    if (!is_array($usuario) || empty($usuario['id']) || empty($usuario['email'])) {
        error_log('bora-identidade: /auth/me respondeu 2xx com corpo inesperado');

        return null;
    }

    $perfil = [
        'id' => (string) $usuario['id'],
        'email' => (string) $usuario['email'],
        'name' => (string) ($usuario['name'] ?? ''),
    ];

    set_transient($chave, $perfil, BORA_CACHE_TTL);

    return $perfil;
}

// ─────────────────────────────────────────────────────────────────────────────
// Usuário do WordPress correspondente
// ─────────────────────────────────────────────────────────────────────────────

/**
 * Um login livre e estável para o leitor.
 *
 * O login não aparece em lugar nenhum do site (assinante não tem página de
 * autor); quem aparece é o `display_name`. Ele existe porque o WordPress exige,
 * e precisa ser único — daí o sufixo numérico quando colide.
 */
function bora_identidade_login_livre(array $perfil): string
{
    $base = sanitize_user((string) strstr($perfil['email'] . '@', '@', true), true);

    if (strlen($base) < 3) {
        $base = 'bora-' . substr(str_replace('-', '', $perfil['id']), 0, 8);
    }

    $base = substr($base, 0, 50);
    $tentativa = $base;

    for ($n = 2; username_exists($tentativa) && $n < 100; $n++) {
        $tentativa = $base . '-' . $n;
    }

    return $tentativa;
}

/**
 * Encontra — ou cria — o usuário do WordPress deste leitor.
 *
 * Procurar e criar vivem em funções próprias (`bora_identidade_procurar` e
 * `bora_identidade_criar`) porque esta precisa chamá-las MAIS DE UMA VEZ: a
 * corrida documentada abaixo se resolve relendo, e reler é literalmente repetir
 * a busca.
 *
 * @return int|null ID do usuário do WordPress, ou null quando não dá para casar.
 */
function bora_identidade_usuario_wp(array $perfil): ?int
{
    $achado = bora_identidade_procurar($perfil);

    if ($achado !== null) {
        return $achado;
    }

    $id = bora_identidade_criar($perfil);

    if ($id !== null) {
        return $id;
    }

    /**
     * 🔴 A corrida de PRIMEIRA VEZ.
     *
     * Duas requisições simultâneas do MESMO leitor novo passam juntas pela
     * busca acima — nenhuma acha nada — e as duas tentam inserir. Uma ganha; a
     * outra recebe `existing_user_login` ou `existing_user_email`.
     *
     * Medido: com 4 requisições paralelas de um leitor nunca visto, 3
     * falhavam. E o sintoma não parece uma corrida: quem acabou de entrar vê a
     * página de DESLOGADO, e um F5 conserta. Ou seja, parece "o login não
     * funcionou" — que é a leitura errada, e a que faz a pessoa tentar entrar
     * de novo.
     *
     * Não é hipotético: a navegação que vem logo depois do login carrega a
     * página e os pedidos do próprio WordPress ao mesmo tempo, e o Rank Math
     * resolve o usuário já no `after_setup_theme`.
     *
     * A perdedora não precisa criar nada — a vencedora já criou. Basta reler.
     * `WP_User::get_data_by()` só cacheia resultado POSITIVO (o `wp_cache_get`
     * devolve false no miss e cai num SELECT), então a releitura enxerga a
     * linha recém-criada por outro processo.
     */
    $achado = bora_identidade_procurar($perfil);

    if ($achado !== null) {
        return $achado;
    }

    /**
     * Não achou relendo: então o login colidiu com o de OUTRA pessoa, não com
     * uma cópia nossa. (`joao@a.com` e `joao@b.com` derivam o mesmo `joao`.)
     *
     * ⚠️ Aqui NÃO se adota o usuário que ganhou a corrida — ele é de outro
     * leitor. Deriva-se um login livre de novo e tenta-se mais uma vez.
     */
    $id = bora_identidade_criar($perfil);

    if ($id === null) {
        error_log(sprintf(
            'bora-identidade: não consegui criar nem reencontrar o espelho de %s.',
            $perfil['email']
        ));
    }

    return $id;
}

/**
 * Procura o espelho já existente. Nesta ordem, e a ordem é a segurança:
 *
 *   1. pela meta `bora_user_id` — a relação de verdade, e a única que vale
 *      depois do primeiro casamento;
 *   2. pelo e-mail, SÓ para quem não publica. Cobre o caso real de alguém que
 *      já comentava antes de a ponte existir.
 *
 * 🔴 O passo 2 recusa explicitamente quem tem `edit_posts`. Sem essa recusa,
 * bastaria existir uma conta na Bora com o e-mail de um editor para que essa
 * conta virasse editor do blog. Casar uma conta privilegiada é decisão manual:
 *
 *     wp user meta update <login> bora_user_id <uuid-da-bora>
 */
function bora_identidade_procurar(array $perfil): ?int
{
    $achados = get_users([
        'meta_key' => BORA_META_ID,
        'meta_value' => $perfil['id'],
        'number' => 1,
        'fields' => 'ID',
    ]);

    if ($achados) {
        $id = (int) $achados[0];
        bora_identidade_sincronizar($id, $perfil);

        return $id;
    }

    $por_email = get_user_by('email', $perfil['email']);

    if ($por_email instanceof WP_User) {
        if (user_can($por_email, 'edit_posts')) {
            error_log(sprintf(
                'bora-identidade: recusando casar %s automaticamente — o usuário do WordPress publica. Case na mão com `wp user meta update`.',
                $perfil['email']
            ));

            return null;
        }

        update_user_meta($por_email->ID, BORA_META_ID, $perfil['id']);
        bora_identidade_sincronizar($por_email->ID, $perfil);

        return $por_email->ID;
    }

    return null;
}

/** Cria o assinante espelho. Devolve null quando o insert falha. */
function bora_identidade_criar(array $perfil): ?int
{
    $id = wp_insert_user([
        'user_login' => bora_identidade_login_livre($perfil),
        'user_email' => $perfil['email'],
        'display_name' => $perfil['name'] !== '' ? $perfil['name'] : 'Leitor',
        'first_name' => $perfil['name'],
        // Senha longa e aleatória que ninguém nunca usa: a autenticação é a da
        // Bora. `allow_password_reset` fecha o caminho de recuperá-la.
        'user_pass' => wp_generate_password(64, true, true),
        'role' => 'subscriber',
    ]);

    if (is_wp_error($id)) {
        return null;
    }

    update_user_meta($id, BORA_META_ID, $perfil['id']);

    return (int) $id;
}

/**
 * Nome e e-mail seguem a Bora, que é a fonte da verdade da identidade.
 *
 * Só escreve quando mudou de verdade: isto roda em toda requisição de leitor
 * logado, e um UPDATE por página seria escrita à toa no SQLite — que aceita um
 * escritor só.
 */
function bora_identidade_sincronizar(int $id, array $perfil): void
{
    $wp = get_userdata($id);

    if (!$wp instanceof WP_User) {
        return;
    }

    $mudancas = [];

    if ($perfil['name'] !== '' && $wp->display_name !== $perfil['name']) {
        $mudancas['display_name'] = $perfil['name'];
    }

    if ($wp->user_email !== $perfil['email'] && !email_exists($perfil['email'])) {
        $mudancas['user_email'] = $perfil['email'];
    }

    if ($mudancas !== []) {
        $mudancas['ID'] = $id;
        wp_update_user($mudancas);
    }
}

// ─────────────────────────────────────────────────────────────────────────────
// A ponte
// ─────────────────────────────────────────────────────────────────────────────

/**
 * `determine_current_user` é o gancho que o próprio core usa para autenticação
 * alternativa (é por ele que passam as application passwords). Devolver um ID
 * aqui faz `wp_get_current_user()` valer no site inteiro — comentário, curtida,
 * REST e nonce, tudo pelo caminho normal do WordPress.
 *
 * 🔴 REENTRÂNCIA. `wp_insert_user` dispara `user_register`, e qualquer plugin
 * pendurado ali pode chamar `wp_get_current_user()`. Como `$current_user` ainda
 * está vazio nesse instante, o core chamaria este filtro de novo, que chamaria
 * `wp_insert_user` de novo. A trava estática abaixo não é zelo: sem ela, o
 * primeiro acesso de cada leitor novo é um laço infinito.
 */
add_filter('determine_current_user', function ($usuario) {
    static $rodando = false;
    static $resolvido = null;

    // Um cookie de sessão do próprio WordPress ganha sempre. É como o admin
    // entra, e é o que mantém o wp-admin funcionando do jeito de sempre.
    if ($usuario) {
        return $usuario;
    }

    if ($rodando) {
        return $usuario;
    }

    if ($resolvido !== null) {
        return $resolvido ?: $usuario;
    }

    $token = bora_identidade_token();

    if ($token === null) {
        $resolvido = 0;

        return $usuario;
    }

    $rodando = true;

    try {
        $perfil = bora_identidade_consultar($token);
        $resolvido = $perfil ? (bora_identidade_usuario_wp($perfil) ?? 0) : 0;
    } finally {
        $rodando = false;
    }

    return $resolvido ?: $usuario;
}, 20);

/** O leitor veio pela ponte (e não por um login do WordPress)? */
function bora_identidade_e_ponte(): bool
{
    $id = get_current_user_id();

    return $id > 0 && get_user_meta($id, BORA_META_ID, true) !== '';
}

/**
 * Recuperação de senha, fechada para quem entra pela ponte.
 *
 * Sem isto o `wp-login.php?action=lostpassword` seria um caminho lateral para
 * virar sessão do WordPress sem passar pela Bora — a senha existe (o
 * `wp_insert_user` exige uma), só ninguém a conhece. Fechando aqui, a única
 * porta de entrada de leitor é a autenticação da Bora.
 */
add_filter('allow_password_reset', function ($permitir, $id) {
    if (get_user_meta($id, BORA_META_ID, true) === '') {
        return $permitir;
    }

    return user_can($id, 'edit_posts') ? $permitir : false;
}, 10, 2);

/**
 * Cache.
 *
 * A mesma URL responde coisas diferentes para leitores diferentes: o botão sai
 * "Curtir" ou "Curtido", e o formulário de comentário sai com o nome de quem
 * está logado. Se algum intermediário guardar isso, um leitor recebe a página
 * renderizada para outro.
 *
 * `Vary: Cookie` vale para todo mundo, inclusive anônimo — é o que diz ao
 * intermediário que a resposta depende do cookie. O `no-store` entra só quando
 * há sessão, para não estragar o cache das páginas públicas, que são a maioria
 * e são as que interessam ao SEO.
 */
add_action('send_headers', function (): void {
    if (is_admin()) {
        return;
    }

    header('Vary: Cookie', false);

    if (is_user_logged_in()) {
        header('Cache-Control: private, no-store, max-age=0');
    }
});

// ─────────────────────────────────────────────────────────────────────────────
// Voltar do login da Bora
// ─────────────────────────────────────────────────────────────────────────────

/**
 * URL de login do app, já com o caminho de volta.
 *
 * Em produção `BORA_APP_URL` é vazio, e o resultado é `/login?redirect=/blog/...`
 * — caminho absoluto no mesmo domínio, que é exatamente o que a SPA espera. Em
 * desenvolvimento aponta para a SPA rodando local.
 */
function bora_identidade_url_login(string $retorno = ''): string
{
    $app = defined('BORA_APP_URL') ? rtrim((string) BORA_APP_URL, '/') : '';
    $destino = $app . '/login';

    if ($retorno === '') {
        return $destino;
    }

    // Só o caminho: mandar URL absoluta viraria redirect aberto do lado da SPA.
    $caminho = (string) wp_parse_url($retorno, PHP_URL_PATH);
    $query = (string) wp_parse_url($retorno, PHP_URL_QUERY);

    if ($caminho === '') {
        return $destino;
    }

    return add_query_arg(
        'redirect',
        rawurlencode($caminho . ($query !== '' ? '?' . $query : '')),
        $destino
    );
}

/**
 * ─────────────────────────────────────────────────────────────────────────────
 * O token de acesso dura 15 minutos, e o leitor do blog não é a SPA.
 *
 * Quem está na SPA renova sozinho: o `client.ts` dispara um `POST /auth/refresh`
 * ao ver o primeiro 401. Quem abre um link do blog três horas depois não passa
 * por lá — o `access_token` já expirou, o `refresh_token` continua válido, e o
 * PHP renderiza a página como se fosse um anônimo. O leitor ESTÁ logado na Bora
 * e o blog diz que não. Isso não parece um token vencido, parece um bug.
 *
 * A renovação precisa acontecer no navegador, e não tem como ser aqui no PHP:
 * o `refresh_token` tem `Path=/auth/refresh`, então ele nunca é enviado para
 * `/blog`. O servidor deste blog literalmente não o recebe.
 *
 * Então: uma tentativa, no navegador, e só onde a identidade muda o que a
 * pessoa vê (post individual — não a listagem, não o arquivo). Deu certo,
 * recarrega uma vez para o PHP enxergar a sessão. Deu errado, marca a aba e não
 * tenta de novo.
 *
 * ⚠️ A trava de `sessionStorage` é o que impede laço de recarga. Sem ela, um
 * refresh que responde 200 sem renovar o cookie recarregaria a página para
 * sempre.
 * ─────────────────────────────────────────────────────────────────────────────
 */
add_action('wp_enqueue_scripts', function (): void {
    if (!is_singular('post') || is_user_logged_in() || bora_identidade_url_api() === '') {
        return;
    }

    wp_register_script('bora-sessao', '', [], null, true);
    wp_enqueue_script('bora-sessao');

    wp_add_inline_script('bora-sessao', sprintf(
        'window.boraSessao=%s;',
        wp_json_encode(['api' => bora_identidade_url_api()])
    ), 'before');

    wp_add_inline_script('bora-sessao', <<<'JS'
(function () {
    var CHAVE = 'bora.blog.semSessao';

    try {
        if (sessionStorage.getItem(CHAVE) === '1') { return; }
    } catch (e) {
        // Navegador com storage bloqueado: não dá para garantir "uma vez só",
        // então não tenta nenhuma. Melhor não renovar do que recarregar em laço.
        return;
    }

    fetch(window.boraSessao.api + '/auth/refresh', {
        method: 'POST',
        credentials: 'include'
    })
        .then(function (r) {
            if (r.ok) {
                // Marca ANTES de recarregar: se a sessão renovada ainda não
                // bastar para o PHP, a próxima carga não tenta de novo.
                try { sessionStorage.setItem(CHAVE, '1'); } catch (e) {}
                window.location.reload();
                return;
            }
            try { sessionStorage.setItem(CHAVE, '1'); } catch (e) {}
        })
        .catch(function () {
            try { sessionStorage.setItem(CHAVE, '1'); } catch (e) {}
        });
})();
JS);
});

/**
 * Entrou de verdade, a marca sai — senão a trava acima sobreviveria à sessão
 * nova e o leitor ficaria uma aba inteira sem renovar.
 */
add_action('wp_enqueue_scripts', function (): void {
    if (!bora_identidade_e_ponte()) {
        return;
    }

    wp_register_script('bora-sessao-ok', '', [], null, true);
    wp_enqueue_script('bora-sessao-ok');
    wp_add_inline_script(
        'bora-sessao-ok',
        "try { sessionStorage.removeItem('bora.blog.semSessao'); } catch (e) {}"
    );
});
