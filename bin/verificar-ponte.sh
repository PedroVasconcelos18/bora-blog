#!/usr/bin/env bash
#
# Verifica a ponte de identidade: cookie da Bora → usuário do WordPress.
#
#   bin/verificar-ponte.sh                                   # local, padrões
#   bin/verificar-ponte.sh http://localhost:8080 http://127.0.0.1:3000
#
# ⚠️ ESTE ESCREVE. Diferente de `verificar-blog.sh`, aqui há POST: cria conta na
# Bora, curte, comenta. NÃO RODE CONTRA PRODUÇÃO — ele deixaria conta e
# comentário de teste no blog de verdade. O guarda abaixo recusa hostname que
# não seja local.
#
# Cada teste existe porque é uma coisa que pode quebrar em silêncio:
# identidade que não atravessa, curtida que aceita anônimo, e — o mais caro —
# um casamento por e-mail que promoveria um leitor a editor.

set -uo pipefail

BLOG="${1:-http://localhost:8080}"
API="${2:-http://127.0.0.1:3000}"
BLOG="${BLOG%/}"; API="${API%/}"

case "$BLOG" in
    http://localhost*|http://127.0.0.1*) ;;
    *) echo "recusando: '$BLOG' não é local. Este script escreve." >&2; exit 2 ;;
esac

SENHA='PonteLocal2026!'
LEITOR="leitor.ponte@bora.test"

falhas=0; total=0
verde()   { printf '  \033[32m✓\033[0m %s\n' "$1"; }
vermelho(){ printf '  \033[31m✗\033[0m %s\n' "$1"; printf '      esperado: %s\n      obtido:   %s\n' "$2" "$3"; }
checar()  { total=$((total+1)); if [ "$2" = "$3" ]; then verde "$1"; else vermelho "$1" "$2" "$3"; falhas=$((falhas+1)); fi; }
conter()  { total=$((total+1)); case "$4" in *"$2"*) verde "$1";; *) vermelho "$1" "conter '$2'" "$3"; falhas=$((falhas+1));; esac; }
# Nome de cabeçalho não tem caixa canônica — o HTTP/2 usa minúsculas e um proxy
# no caminho normaliza. Comparar com caixa fixa reprova por motivo errado.
conterI() { total=$((total+1)); if printf '%s' "$4" | grep -qi -- "$2"; then verde "$1"; else vermelho "$1" "conter '$2' (ignorando caixa)" "$3"; falhas=$((falhas+1)); fi; }
naoconter(){ total=$((total+1)); case "$4" in *"$2"*) vermelho "$1" "NÃO conter '$2'" "$3"; falhas=$((falhas+1));; *) verde "$1";; esac; }

# Entra na Bora e devolve o access_token. Cria a conta se ainda não existir —
# o script tem que rodar duas vezes seguidas sem preparo manual.
entrar() {
    local email="$1" nome="$2" corpo
    curl -s -o /dev/null -X POST "$API/auth/signup" -H 'Content-Type: application/json' \
        -d "{\"email\":\"$email\",\"name\":\"$nome\",\"password\":\"$SENHA\"}"
    corpo=$(curl -s -D - -o /dev/null -X POST "$API/auth/login" -H 'Content-Type: application/json' \
        -d "{\"email\":\"$email\",\"password\":\"$SENHA\"}")
    printf '%s' "$corpo" | awk 'tolower($0) ~ /^set-cookie: access_token=/ {
        sub(/^[Ss]et-[Cc]ookie: access_token=/,""); sub(/;.*/,""); print }' | tr -d '\r'
}

echo
echo "ponte: $BLOG  ←  $API"
echo

# ── Pré-requisitos ───────────────────────────────────────────────────────────
if [ "$(curl -s -o /dev/null -w '%{http_code}' --max-time 5 "$API/health")" != "200" ]; then
    echo "  backend não responde em $API — suba com \`npm run start:dev\`" >&2
    exit 2
fi

TOKEN=$(entrar "$LEITOR" "Leitor da Ponte")
if [ -z "$TOKEN" ]; then
    echo "  não consegui uma sessão na Bora para $LEITOR" >&2
    exit 2
fi

POST=$(curl -s "$BLOG/wp-json/wp/v2/posts?per_page=1" | python3 -c 'import sys,json;d=json.load(sys.stdin);print(d[0]["id"],d[0]["link"])')
ID=${POST%% *}; URL=${POST#* }

# 🔴 A régua é o que o SITE declara, não o que foi digitado na linha de comando.
#
# Quando se testa a origem diretamente (que é a forma de produção: a Vercel
# remove o /blog antes de repassar), `$BLOG` é o host da origem e o home é o
# público. Comparar redirecionamento com `$BLOG` reprova código correto.
HOME_DECLARADO=$(curl -s "$BLOG/wp-json" | python3 -c 'import sys,json;print(json.load(sys.stdin)["home"].rstrip("/"))')

# ── Identidade atravessa ─────────────────────────────────────────────────────
echo "identidade"
anon=$(curl -s "$URL")
logado=$(curl -s "$URL" -H "Cookie: access_token=$TOKEN")

conter    "deslogado vê o convite para entrar" 'class="must-log-in' "HTML anônimo" "$anon"
conter    "deslogado: curtir vira link de login" 'bora-curtir-deslogado' "HTML anônimo" "$anon"
conter    "logado é reconhecido pelo nome da Bora" 'Comentando como <strong>Leitor da Ponte' "HTML com sessão" "$logado"
naoconter "logado não vê o convite para entrar" 'class="must-log-in' "HTML com sessão" "$logado"

# 🔴 O link de login NÃO pode ser o do WordPress: o leitor não tem senha de
# WordPress e não pode recuperá-la. Tem que apontar para a SPA.
naoconter "login do botão não é o wp-login" 'wp-login.php' "href do botão anônimo" \
    "$(printf '%s' "$anon" | grep -oE 'class="bora-curtir bora-curtir-deslogado" href="[^"]*"')"

# ── Cache ────────────────────────────────────────────────────────────────────
echo
echo "cache"
# Sem isto, um intermediário serviria a página renderizada para um leitor a
# outro — com o nome dele no formulário de comentário.
conterI "Vary: Cookie mesmo anônimo" "^vary:.*cookie" "cabeçalhos anônimos" "$(curl -sI "$URL")"
conterI "no-store quando há sessão" "no-store" "cabeçalhos com sessão" \
    "$(curl -sI "$URL" -H "Cookie: access_token=$TOKEN")"

# ── Curtida ──────────────────────────────────────────────────────────────────
echo
echo "curtida"
r1=$(curl -s -X POST "$BLOG/wp-json/bora/v1/curtidas/$ID" -H "Cookie: access_token=$TOKEN")
r2=$(curl -s -X POST "$BLOG/wp-json/bora/v1/curtidas/$ID" -H "Cookie: access_token=$TOKEN")
checar "curtir liga"   "true"  "$(printf '%s' "$r1" | python3 -c 'import sys,json;print(str(json.load(sys.stdin)["minha"]).lower())')"
checar "curtir desliga" "false" "$(printf '%s' "$r2" | python3 -c 'import sys,json;print(str(json.load(sys.stdin)["minha"]).lower())')"
checar "anônimo não curte" "401" \
    "$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BLOG/wp-json/bora/v1/curtidas/$ID")"

# ── Comentário ───────────────────────────────────────────────────────────────
echo
echo "comentário"
destino=$(curl -s -o /dev/null -w '%{redirect_url}' -X POST "$BLOG/wp/wp-comments-post.php" \
    -H "Cookie: access_token=$TOKEN" \
    --data-urlencode "comment=verificação automática $(date +%s)" \
    --data-urlencode "comment_post_ID=$ID")
conter "comentário com sessão é aceito" "$URL" "Location do 302" "$destino"
# `unapproved` é a moderação do primeiro comentário de cada autor — o filtro de
# spam mais barato que existe. Se sumir, alguém desligou comment_previously_approved.
conter "primeiro comentário fica retido" "unapproved=" "Location do 302" "$destino"
checar "anônimo não comenta" "403" \
    "$(curl -s -o /dev/null -w '%{http_code}' -X POST "$BLOG/wp/wp-comments-post.php" \
        --data-urlencode "comment=anonimo" --data-urlencode "comment_post_ID=$ID")"

# ── A corrida de primeira vez ────────────────────────────────────────────────
#
# 🔴 Este teste existe porque o bug ACONTECEU, e porque o sintoma dele mente.
#
# Duas requisições simultâneas do MESMO leitor novo passam juntas pela busca
# (nenhuma acha nada) e as duas tentam inserir. Uma ganha; a outra recebia
# `existing_user_login` e a ponte desistia — renderizando a página de DESLOGADO
# para quem tinha acabado de entrar. Um F5 consertava, o que faz parecer "o
# login não funcionou" em vez de "corrida na criação do espelho".
#
# Medido antes da correção: 3 de 4 requisições paralelas caíam. Não é hipotético
# — a navegação logo após o login carrega a página enquanto o Rank Math já
# resolve o usuário no `after_setup_theme`.
#
# ⚠️ O leitor precisa ser INÉDITO a cada execução, senão o teste passa sem
# exercitar nada: com o espelho já criado, a primeira busca acha e o caminho de
# criação nunca roda.
echo
echo "corrida de primeira vez"
INEDITO="leitor.corrida.$$@bora.test"
TOKEN_NOVO=$(entrar "$INEDITO" "Leitor Inédito")

if [ -z "$TOKEN_NOVO" ]; then
    echo "  (pulado: não consegui uma sessão para $INEDITO)"
else
    tmp=$(mktemp -d)
    for i in 1 2 3 4 5 6; do
        curl -s "$URL" -H "Cookie: access_token=$TOKEN_NOVO" -o "$tmp/$i.html" &
    done
    wait

    logadas=0
    for i in 1 2 3 4 5 6; do
        # ⚠️ A evidência é `Comentando como <strong>`, NÃO a classe `bora-como`:
        # a classe aparece na folha de estilo de TODA página, inclusive a de
        # deslogado. Procurar por ela faz o teste passar sempre — foi assim que
        # esta corrida quase passou batida.
        grep -q 'Comentando como <strong>' "$tmp/$i.html" && logadas=$((logadas + 1))
    done
    rm -rf "$tmp"

    checar "6 requisições simultâneas de um leitor novo, todas logadas" "6" "$logadas"
fi

# ── wp-admin: as quatro portas do §4.17 ──────────────────────────────────────
#
# 🔴 Aqui elas são MAIS frágeis que no playbook, e a razão é o desenho.
#
# O §4.17 pendura a porta 2 em `admin_init`. Isso funciona quando o leitor tem
# cookie do WordPress: o `auth_redirect()` do `admin.php` valida o cookie, deixa
# passar, e `admin_init` dispara. Aqui não há cookie do WordPress — o
# `auth_redirect()` desvia para `wp-login.php?reauth=1` antes de `admin_init`
# existir, e o leitor caía num formulário pedindo uma senha que ele não tem.
#
# Por isso a porta 2 mudou para `init`. Estes testes existem para essa regressão
# não voltar em silêncio: ela não quebra nada visível, só reabre a porta.
echo
echo "wp-admin"
checar "leitor no wp-admin volta para o blog" "$HOME_DECLARADO/" \
    "$(curl -s -o /dev/null -w '%{redirect_url}' "$BLOG/wp/wp-admin/" -H "Cookie: access_token=$TOKEN")"

# 🔴 O destino depende de o leitor JÁ ter sessão, e confundir os dois é um beco.
#
# Com sessão: mandar para a tela de login da Bora faria ele digitar a senha de
# novo para voltar ao lugar de onde saiu. Vai para o blog.
destino_logado=$(curl -s -o /dev/null -w '%{redirect_url}' "$BLOG/wp/wp-login.php" -H "Cookie: access_token=$TOKEN")
naoconter "leitor logado no wp-login não vê formulário do WordPress" "wp-login" "destino" "$destino_logado"
naoconter "…e NÃO é mandado para uma tela de login de novo" "/login" "destino" "$destino_logado"
checar    "…vai para o blog" "$HOME_DECLARADO/" "$destino_logado"

# Sem sessão: aí sim o login da Bora — é o que permite curtir e comentar depois.
destino_anon=$(curl -s -o /dev/null -w '%{redirect_url}' "$BLOG/wp/wp-login.php")
naoconter "leitor anônimo no wp-login não vê formulário do WordPress" "wp-login" "destino" "$destino_anon"
conter    "…é mandado para o login da SPA" "/login" "destino" "$destino_anon"

# A PORTA DA EQUIPE é /wp-admin/: você digita o destino, o WordPress pede a
# senha. Se isto parar de levar ao formulário, ninguém entra no painel.
destino_admin=$(curl -s -o /dev/null -w '%{redirect_url}' "$BLOG/wp/wp-admin/")
conter "porta da equipe: /wp-admin leva ao formulário do WordPress" "wp-login" "destino" "$destino_admin"
naoconter "…e não cai no login da Bora" "/login?redirect" "destino" "$destino_admin"

checar "a porta da equipe (?wp=1) mostra o formulário" "200" \
    "$(curl -s -o /dev/null -w '%{http_code}' "$BLOG/wp/wp-login.php?wp=1")"

# 🔴 O GET acima NÃO prova que dá para entrar, e por um tempo ele passou
# enquanto a tela não deixava ninguém entrar.
#
# O formulário do wp-login faz POST para `wp-login.php` SEM query string — o
# `?wp=1` não vai junto. A primeira versão da porta olhava só o `?wp`, então o
# GET exibia o formulário e o POST era desviado antes de o WordPress olhar a
# senha: nenhum cookie de autenticação, e o admin em laço.
#
# ⚠️ Um `curl` postando em `wp-login.php?wp=1` também passaria — carregando o
# parâmetro que o formulário real não carrega. Por isso este teste posta na URL
# NUA, exatamente como o navegador faz.
if [ -n "${SENHA_WP:-}" ]; then
    cabecalhos=$(curl -s -D - -o /dev/null "$BLOG/wp/wp-login.php" \
        --data-urlencode "log=${USUARIO_WP:-pedro}" \
        --data-urlencode "pwd=$SENHA_WP" \
        --data-urlencode "redirect_to=$BLOG/wp/wp-admin/" \
        --data-urlencode "testcookie=1")

    # A evidência é o cookie de sessão. Um 302 sozinho não vale: o desvio para o
    # login da Bora TAMBÉM era 302.
    if printf '%s' "$cabecalhos" | grep -qi 'set-cookie: wordpress_logged_in'; then
        verde "o POST do formulário autentica de verdade"
    else
        vermelho "o POST do formulário autentica de verdade" \
                 "Set-Cookie: wordpress_logged_in..." \
                 "$(printf '%s' "$cabecalhos" | grep -ci 'set-cookie') cabeçalho(s) Set-Cookie, nenhum de sessão"
        falhas=$((falhas + 1))
    fi
    total=$((total + 1))
else
    echo "  (pulado: defina SENHA_WP para exercitar o POST do formulário)"
fi

# Sessão expirada: o auth_redirect manda para wp-login SEM ?wp=1. Desviar isso
# trancaria o administrador para fora na primeira expiração.
destino_reauth=$(curl -s -o /dev/null -w '%{redirect_url}' \
    "$BLOG/wp/wp-login.php?redirect_to=%2Fwp%2Fwp-admin%2F&reauth=1")
checar "sessão expirada não é desviada para o app" "" "$destino_reauth"

# admin-ajax mora em wp-admin mas é endpoint de FRONTEND. Barrá-lo quebraria
# funcionalidade de leitor sem nada indicar o motivo. 400 é a resposta do
# próprio admin-ajax para uma action inexistente — ou seja, ele respondeu.
checar "admin-ajax NÃO é barrado" "" \
    "$(curl -s -o /dev/null -w '%{redirect_url}' "$BLOG/wp/wp-admin/admin-ajax.php?action=inexistente" -H "Cookie: access_token=$TOKEN")"

# ── 🔴 O teste que mais importa ──────────────────────────────────────────────
#
# `bora_identidade_usuario_wp` casa por e-mail quando ainda não há meta. Sem a
# recusa explícita para quem tem `edit_posts`, bastaria existir uma conta na
# Bora com o e-mail de um editor para essa conta virar editor do blog.
#
# Aqui criamos exatamente essa conta e exigimos que a ponte NÃO a reconheça.
echo
echo "privilégio"
admin_email=$(curl -s "$BLOG/wp-json/wp/v2/users/1" >/dev/null 2>&1; echo "dev@example.com")
TOKEN_ADMIN=$(entrar "$admin_email" "Impostor")

if [ -z "$TOKEN_ADMIN" ]; then
    echo "  (pulado: não consegui criar conta na Bora com $admin_email)"
else
    html=$(curl -s "$URL" -H "Cookie: access_token=$TOKEN_ADMIN")
    naoconter "conta da Bora com e-mail de editor NÃO vira editor" 'Comentando como' \
        "HTML com o token do impostor" "$html"
    conter    "…e continua vendo o convite de entrar" 'class="must-log-in' \
        "HTML com o token do impostor" "$html"
fi

echo
if [ "$falhas" -eq 0 ]; then
    printf '\033[32m%d de %d passaram.\033[0m\n\n' "$total" "$total"
else
    printf '\033[31m%d de %d falharam.\033[0m\n\n' "$falhas" "$total"
fi
exit $((falhas > 0))
