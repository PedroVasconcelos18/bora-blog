# bora-blog

Blog da Bora: WordPress sobre [Bedrock](https://roots.io/bedrock/), banco SQLite
em arquivo, para rodar no Railway e ser servido em `www.borajuntos.app/blog` por
um rewrite da Vercel.

O **porquê** de cada decisão está em `../playbook-produto-em-wordpress.md`. Este
README é a operação — e a parte que o playbook não cobre: a **ponte de
identidade** com a Bora.

> **Estado: validado localmente, ainda não está no ar.** A origem no Railway não
> existe, e por isso o `vercel.json` do `bora-frontend` aponta para um host
> `.invalid`. Ver [Subir para produção](#subir-para-produção).

---

## O que este blog tem de diferente

O playbook descreve dois blogs em que o leitor cria conta **no WordPress**. Aqui
não: quem lê o blog já tem conta na Bora, e é essa identidade que vale.

```text
www.borajuntos.app/*        → SPA + landing (Vercel, repo bora-frontend)
www.borajuntos.app/blog/*   → este serviço (Railway)
api.borajuntos.app/*        → NestJS (Railway, repo bora-backend)
```

O `/blog` ser **subdiretório** e não subdomínio é o que torna tudo isto possível
sem CORS novo: a página do blog é a **mesma origem** da SPA.

| | |
| --- | --- |
| Cookie `access_token` | `httpOnly`, `domain=.borajuntos.app`, `path=/`, 15 min |
| Logo | o navegador manda para `/blog`, a Vercel repassa, **o PHP recebe** |
| CORS do backend | já permite `https://www.borajuntos.app` — nada muda |
| Comentário | é comentário nativo do WordPress: moderação, spam e lixeira prontos |

🔴 **O host canônico é `www`.** `borajuntos.app` responde **308** para
`www.borajuntos.app`. Com `WP_HOME` no apex, toda URL REST que o WordPress gera
apontaria para o apex, o navegador recusaria o redirect no preflight, e a
curtida pararia de registrar sem nada aparecer no `curl` (§4.11).

---

## A ponte de identidade

`web/app/mu-plugins/bora-identidade.php`. Em uma frase: o filtro
`determine_current_user` troca o cookie da Bora por um usuário do WordPress,
e daí para baixo é WordPress normal.

```text
cookie access_token  →  GET api/auth/me  →  {id,email,name}  →  usuário WP espelho
     (do navegador)      (cache 5 min)                          (assinante)
```

### Por que perguntar ao backend em vez de validar o JWT aqui

Validar localmente com o `JWT_ACCESS_SECRET` seria mais rápido e é **o que não
fazemos**. WordPress é a maior superfície de ataque desta infraestrutura; uma
cópia do segredo aqui significaria que invadir o blog é poder forjar token de
qualquer usuário da Bora — inclusive nos endpoints de pagamento.

**Este serviço não guarda segredo nenhum do backend.** O preço é uma chamada
HTTP a cada 5 minutos por leitor, e o troco é que uma conta removida no backend
deixa de valer aqui em minutos, sozinha.

### Como o usuário do WordPress é escolhido

Nesta ordem, e a ordem é a segurança:

1. pela meta `bora_user_id` — a relação de verdade;
2. pelo e-mail, **só para quem não tem `edit_posts`**;
3. criando um assinante novo.

🔴 **O passo 2 recusa quem publica.** Sem essa recusa, bastaria existir uma conta
na Bora com o e-mail de um editor para essa conta virar editor do blog. Casar
uma conta privilegiada é decisão manual:

```bash
wp user meta update <login> bora_user_id <uuid-da-bora>
```

`bin/verificar-ponte.sh` testa exatamente esse caso — cria a conta impostora e
exige que a ponte a recuse.

### Como a equipe entra

**`https://www.borajuntos.app/blog/wp/wp-admin/`** — e só isso. Você digita o
destino; o WordPress pede a senha e te devolve lá.

Durante o login a URL vira `wp-login.php?redirect_to=…&reauth=1`, que é feia e
é do próprio WordPress. Ela é transitória e **não deve ser removida**: o
`reauth` é o que limpa um cookie velho antes de mostrar o formulário. Tirá-lo
para embelezar a barra de endereço reabre o risco de laço entre wp-admin e
wp-login — que já aconteceu aqui uma vez e trancou todo mundo para fora.

⚠️ Existe uma escotilha (`wp-login.php?wp=1`) que pula o desvio de leitor. Ela
não está documentada como caminho normal de propósito: serve para o dia em que
a passagem acima regredir. Sem uma segunda entrada, um laço tranca todo mundo
para fora e a única saída é o banco.

### O que isso muda no WordPress

| | |
| --- | --- |
| `users_can_register` | **0**, e travado também em código (`option_users_can_register`) |
| `comment_registration` | **1** — comentar exige sessão da Bora |
| `wp-login.php` | leitor com sessão vai para o blog, sem sessão vai para o `/login` da SPA |
| **Porta da equipe** | **`/blog/wp/wp-admin/`** — você digita o destino e o WordPress pede a senha |
| Recuperação de senha | **fechada** para quem entra pela ponte (`allow_password_reset`) |
| Cache | `Vary: Cookie` sempre; `no-store` quando há sessão |

### O nonce se comporta diferente aqui

`rest_cookie_check_errors` do core retorna **antes** de checar nonce quando não
há cookie de autenticação do WordPress — que é o nosso caso. Consequência: um
leitor da Bora é autenticado no REST sem `X-WP-Nonce`.

🔴 Então **não é o nonce que protege este endpoint de CSRF**, é o `SameSite=Lax`
do cookie da Bora. Se o backend um dia afrouxar para `SameSite=None`, a rota de
curtida fica exposta e precisa de defesa própria.

### Token de 15 minutos

Quem abre um link do blog horas depois tem `access_token` vencido e
`refresh_token` válido — e o PHP renderizaria a página como anônimo. O PHP **não
pode** renovar: o `refresh_token` tem `Path=/auth/refresh` e nunca chega aqui.

A renovação é no navegador, uma vez por aba, só em post individual, com trava de
`sessionStorage` contra laço de recarga. Está no fim de `bora-identidade.php`.

---

## Rodar local

```bash
cp env.exemplo .env          # ⚠️ não é `.env.example`: as permissões desta
                             #    máquina bloqueiam escrita em `.env*`
bin/subir-local.sh           # builda e sobe em http://localhost:8080
bin/subir-local.sh --limpo   # apaga o volume: volta ao primeiro boot
```

- blog: <http://localhost:8080/>
- painel: <http://localhost:8080/wp/wp-admin/> (`pedro` / `local-so-para-desenvolvimento`)

**Container, não `php -S`.** Os bugs mais caros desta imagem não existem fora do
container: os dois MPMs do Apache, o Composer como root, o volume ausente, o
pacote de idioma baixado no build.

Para exercitar a ponte é preciso o backend ao lado:

```bash
cd ../bora-backend && docker compose up -d && npm run start:dev
```

⚠️ De dentro do container, o host é `host.docker.internal` — `localhost` seria o
próprio container. Sem backend, o blog sobe igual e a ponte fica desligada, com
o motivo no log (é o mesmo modo degradado de produção sem `BORA_API_URL`).

---

## Testar

Duas coisas diferentes, e confundir as duas é como se chega em produção sem
saber.

```bash
bin/verificar-blog.sh http://localhost:8080 pt-BR noindex   # 15 testes
bin/verificar-ponte.sh                                      # 15 testes
```

| | |
| --- | --- |
| `verificar-blog.sh` | **somente leitura** (GET/HEAD). Pode rodar contra produção a qualquer hora — e o melhor momento é logo depois de um deploy. |
| `verificar-ponte.sh` | **escreve**: cria conta, curte, comenta. Recusa hostname que não seja local. |

Nenhum dos dois pega clique nem layout. `curl` fica verde enquanto o botão não
sai do lugar (§4.5) — isso é navegador.

---

## Subir para produção

Nada disto foi feito ainda. Na ordem, porque a ordem importa:

1. **Repo no GitHub** (`bora-blog`) e push.
2. **Serviço no Railway**, buildando desse repo.
   ⚠️ Confirme que o push **dispara deploy** empurrando, não presumindo: o
   Railway builda de um repo sem que o GitHub App necessariamente o enxergue.
3. **Volume montado em `/data`, ANTES do primeiro deploy**, com nome único no
   Railway inteiro — sugerido `bora-blog-dados`. O entrypoint aborta se `/data`
   não existir, de propósito: falha visível é melhor que site em branco.
4. **Variáveis** (ver `env.exemplo`), com salts novas de
   <https://roots.io/salts.html>:

   ```bash
   WP_ENV=production
   WP_HOME=https://www.borajuntos.app/blog      # www, não apex (§4.11)
   WP_SITEURL=https://www.borajuntos.app/blog/wp
   BORA_API_URL=https://api.borajuntos.app
   BORA_APP_URL=                                 # vazio: o app é a raiz do mesmo domínio
   DB_ENGINE=sqlite
   DB_DIR=/data/database/
   BORA_LOCALE=pt_BR
   BORA_TIMEZONE=America/Sao_Paulo
   BORA_RESEND_CHAVE=re_…                        # a mesma conta Resend do backend
   BORA_EMAIL_REMETENTE=no-reply@borajuntos.app
   ```

   ⚠️ `BORA_APP_URL` vazio: a CLI do Railway **rejeita valor vazio**
   (`BORA_APP_URL=` dá erro de argumento). Simplesmente não defina — o
   `application.php` faz `env('BORA_APP_URL') ?: ''`.

5. **Provisionar**: adicione `BORA_PROVISIONAR=1`, `BORA_ADMIN_USER`,
   `BORA_ADMIN_SENHA`, `BORA_ADMIN_EMAIL`, `BORA_TITULO`. O log termina em
   `bora-blog: provisionado.`
6. **Remova as cinco variáveis do passo 5.** Já cumpriram o papel.
7. **Aponte o `/blog`**: em `bora-frontend/vercel.json`, troque
   `ORIGEM-DO-BLOG-NAO-CONFIGURADA.invalid` pelo host do serviço nas **duas**
   regras. Deploy.
8. **Confirme os dois deploys.** O erro mais caro do playbook foi monitorar o
   Railway e presumir a Vercel.

Depois do corte:

```bash
bin/verificar-blog.sh https://www.borajuntos.app/blog pt-BR index
```

E no navegador, que é o que `curl` não vê: entre na Bora, abra um post, **curta
e comente**.

### Sem healthcheck, de propósito

Não configure `healthcheckPath`. O Railway bate em `http://<host>:$PORT/` com a
porta explícita no `Host`, e o `redirect_canonical` responde 301 para a mesma URL
sem a porta — loop de restart (§4.8). Saúde se confere por log: o Apache
registra `AH00163` ao subir.

### Uma réplica, sempre

SQLite é um arquivo em disco local. Duas réplicas gravando corrompem o banco. É
o limite real desta escolha; escalar exige trocar para MariaDB antes
(`DB_ENGINE=mysql`, o `application.php` mantém os dois caminhos vivos).

---

## Backup

Volume não é backup. O arquivo **é** o banco inteiro: posts, comentários,
usuários espelho.

🔴 **`railway volume` resolve o nome dentro do projeto vinculado ao diretório
atual, e não pergunta nada.** Com dois projetos usando o mesmo nome de volume,
rodar do diretório errado baixa o banco do outro site — mesma mensagem de
`Downloaded`, arquivo de outro produto. Por isso o nome daqui é
`bora-blog-dados` e não `blog-volume`.

```bash
cd ~/projects/bora/bora-blog     # ← o passo que não pode faltar
railway status                   # tem que dizer o projeto do blog
railway volume files -v bora-blog-dados download /database/.ht.sqlite ./backup-$(date +%F).sqlite
```

**Abra o que baixou.** Backup que ninguém abriu não é backup:

```bash
sqlite3 backup.sqlite "PRAGMA integrity_check;"
sqlite3 backup.sqlite "SELECT user_login, user_email FROM wp_users;"
sqlite3 backup.sqlite "SELECT option_value FROM wp_options WHERE option_name='bora_comentarios_configurados';"
```

---

## Estrutura

| | |
| --- | --- |
| `config/application.php` | wp-config do Bedrock + reconstrução da requisição pública (§4.10) |
| `docker/docker-entrypoint.sh` | volume, porta, MPM, provisionamento, idioma, fuso, opções de comentário |
| `web/app/mu-plugins/bora-identidade.php` | **a ponte** — cookie da Bora → usuário do WordPress |
| `web/app/mu-plugins/bora-curtidas.php` | curtida, uma linha de meta por usuário |
| `web/app/mu-plugins/bora-acesso.php` | leitor entra pela Bora e nunca alcança o wp-admin |
| `web/app/mu-plugins/bora-email.php` | `wp_mail()` pela API HTTP do Resend (§4.14) |
| `web/app/themes/bora/` | tema filho do Twenty Twenty-Five, sem build |

O tema não tem build: paleta, tipografia e CSS vivem em `theme.json`. Os valores
vêm de `bora-frontend/src/styles/tokens.css`, copiados e não aproximados.

⚠️ O `theme.json` declara alias para os **8** slugs de cor que o tema pai
referencia (`base`, `contrast`, `accent-1..6`). Trocar a paleta do pai sem isso
deixa `var()` morto — e `var()` que não resolve **não é erro**, a propriedade
cai para o valor herdado, em silêncio (§4.15). `verificar-blog.sh` confere isso
no HTML servido.

---

## Idioma, data e fuso

Trocar de idioma é `BORA_LOCALE` nas variáveis — vale para core, tema e plugins,
porque os `.mo` vêm na imagem (o Dockerfile os baixa no build).

⚠️ Definir `WPLANG` no wp-config **não funciona**: `get_locale()` lê a opção do
banco com `false !== $db_locale`, e a opção existe desde a instalação com valor
vazio, sobrescrevendo a constante (§4.12). O entrypoint aponta a opção uma vez,
só quando está vazia — trocar pelo painel continua valendo.

O instalador grava `date_format`, `time_format` e a categoria padrão traduzidos
pelo locale **ativo na hora da instalação**. O entrypoint pergunta ao próprio
WordPress qual é o formato do locale e troca só o que ainda for o default inglês
(§4.13).
