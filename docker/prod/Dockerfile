# syntax=docker/dockerfile:1
#
# Workspace — image de PRODUCTION (beta8 [X-PREREQ-INFRA], plan 4.2) : le sujet du soak de 72 h ([STAB-01])
# et de la mesure SPK-01. L'image de développement (docker/Dockerfile, étape waffle_dev_base, celle du
# conteneur waffle-dev) ne partage aucune étape avec celle-ci et n'est pas modifiée.
#
# Contexte de construction = la RACINE d'un export propre du monorepo, jamais l'arbre de travail : l'export
# ne contient que les commits enregistrés, sans .env, vendor/ ni fichier ignoré par git, si bien que le digest
# de l'image correspond à un ensemble de commits connu. Commandes complètes : bench/soak/README.md.
#   bench/scripts/clean-export.py export --out <dossier>
#   docker build -f <dossier>/workspace/docker/prod/Dockerfile -t waffle-workspace:prod <dossier>
#   bench/scripts/clean-export.py check-image waffle-workspace:prod --record <fichier>
#
# Posture : celle de l'étape prod du squelette (utilisateur non root, préchargement OPcache,
# validate_timestamps=0), plus les artefacts AOT compilés ici, à la construction, dans un dossier que le
# worker ne peut pas écrire : le chargeur des normaliseurs compilés refuse, hors dev et test, un build que le
# worker peut modifier.
ARG FRANKEN_VERSION='1.13.6'
ARG PHP_VERSION='8'
ARG OS='trixie'
# Le digest de l'image de base, celui du squelette : à changer AVEC FRANKEN_VERSION (Docker résout
# `étiquette@digest` par le seul digest ; `wfl images:pin --verify` le signale).
ARG FRANKEN_DIGEST='@sha256:16459935c294791b28d6895cc4b155b99c0bdbb61c7cacc63ac96785db12ca57'

# -----------------------------------------------------------------------------
# Étape 1 : base — les extensions de l'étape base du squelette.
# -----------------------------------------------------------------------------
FROM dunglas/frankenphp:${FRANKEN_VERSION}-php${PHP_VERSION}-${OS}${FRANKEN_DIGEST} AS prod_base

ENV APP_ENV=prod \
    SERVER_NAME=":80" \
    FRANKENPHP_CONFIG="worker ./public/index.php"

# pcntl : l'arrêt propre de `bin/waffle queue:work` sur SIGTERM ; redis : le limiteur, les disjoncteurs, le
# cache et la file ; pdo_pgsql : le pool de connexions ; apcu : le stockage des métriques entre workers.
RUN apt-get update && apt-get install -y --no-install-recommends \
    acl \
    file \
    git \
    libyaml-dev \
    zip \
    unzip \
    && install-php-extensions \
        apcu \
        gd \
        intl \
        opcache \
        pcntl \
        pdo_pgsql \
        pdo_mysql \
        redis \
        zip \
        yaml \
    && echo "apc.enable_cli=1" >> "$PHP_INI_DIR/conf.d/docker-php-ext-apcu.ini" \
    && apt-get clean && rm -rf /var/lib/apt/lists/*

COPY workspace/docker/prod/Caddyfile /etc/caddy/Caddyfile
COPY workspace/docker/prod/app.ini $PHP_INI_DIR/conf.d/

# -----------------------------------------------------------------------------
# Étape 2 : construction — dépendances de production, chargeur et artefacts AOT.
# -----------------------------------------------------------------------------
FROM prod_base AS prod_builder

COPY --from=composer:2.11.2@sha256:919efe8e62179c71dfd31fad035fd671fe7454211c6b2aa30a10af0ab4acedba /usr/bin/composer /usr/bin/composer

# Les paquets waffle-commons arrivent par des dépôts « path » (../<paquet>) que le composer.json du workspace
# déclare en lien symbolique : sous `--no-dev`, un lien vers un arbre absent de l'image ne servirait à rien.
# Chaque dossier nommé par le composer.json est copié à côté du workspace, puis le verrou passe ces paquets
# en copie (transport-options.symlink = false) : vendor/ reçoit de vrais dossiers.
WORKDIR /waffle-commons/workspace
COPY workspace/composer.json workspace/composer.lock ./
RUN --mount=type=bind,source=.,target=/export \
    set -eu; \
    php -r '$c = json_decode(file_get_contents("composer.json"), true, 512, JSON_THROW_ON_ERROR); foreach ($c["repositories"] ?? [] as $r) { if (($r["type"] ?? "") === "path") { echo basename($r["url"]), "\n"; } }' > /tmp/path-packages; \
    while read -r package; do \
        if [ ! -d "/export/${package}" ]; then echo "paquet absent de l'export : ${package}" >&2; exit 1; fi; \
        cp -R "/export/${package}" "/waffle-commons/${package}"; \
    done < /tmp/path-packages; \
    php -r '$l = json_decode(file_get_contents("composer.lock"), true, 512, JSON_THROW_ON_ERROR); foreach (["packages", "packages-dev"] as $k) { foreach ($l[$k] ?? [] as $i => $p) { if (($p["dist"]["type"] ?? "") === "path") { $l[$k][$i]["transport-options"]["symlink"] = false; } } } file_put_contents("composer.lock", json_encode($l, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n");'; \
    composer install --no-dev --no-scripts --no-progress --no-interaction --prefer-dist; \
    if find vendor -type l | grep -q .; then echo "un lien symbolique reste dans vendor/" >&2; find vendor -type l >&2; exit 1; fi

COPY workspace/app ./app
COPY workspace/bin ./bin
COPY workspace/config ./config
COPY workspace/public ./public
COPY workspace/migrations ./migrations

# Le chargeur AVANT le préchargement : Composer ne tourne jamais sous opcache.preload.
RUN composer dump-autoload --optimize --classmap-authoritative --no-dev

# Artefacts AOT (RFC-019, API-02), compilés par root dans var/cache : le conteneur, la table de routage et les
# normaliseurs des DTO. La console démarre le kernel de production, qui exige ses secrets : des valeurs jetables,
# tirées pour cette seule commande, ne restent dans aucune couche. Aucun artefact ne porte de valeur de
# configuration (le compilateur n'émet que des définitions par nom de classe).
RUN set -eu; \
    secret() { php -r 'echo bin2hex(random_bytes(32));'; }; \
    env APP_ENV=prod APP_DEBUG=0 \
        APP_SECRET="$(secret)" WAFFLE_CSRF_SECRET="$(secret)" WAFFLE_AUTH_SECRET="$(secret)" \
        WAFFLE_AUTH_ASSERTION_SECRET="$(secret)" WAFFLE_AUTH_JWT_SECRET="$(secret)" \
        WAFFLE_AUTH_OAUTH_SECRET="$(secret)" METRICS_TOKEN="$(secret)" WAFFLE_DEMO_API_KEY="$(secret)" \
        REDIS_DSN='redis://redis:6379' DB_HOST=postgres DB_PORT=5432 DB_NAME=waffle DB_USER=waffle DB_PASSWORD=unused \
        sh -c 'php bin/waffle container:compile && php bin/waffle route:compile && php bin/waffle serializer:compile --source=app'; \
    test -s var/cache/CompiledContainer.php; \
    test -s var/cache/routes.trie.php; \
    test -d var/cache/serializer

# -----------------------------------------------------------------------------
# Étape 3 : production — non root ; seuls var/log, var/uploads, var/data, /config et /data sont modifiables.
# -----------------------------------------------------------------------------
FROM prod_base AS prod

ARG USER=waffle
ARG UID=1000
ARG GID=1000

# XDG_* : l'état de Caddy (autosave.json, certificats) hors de l'arborescence de l'application. WAFFLE_AOT=1 :
# le kernel sert les artefacts compilés ; le contrôle de parité du soak lance un second conteneur avec 0.
ENV APP_ENV=prod \
    XDG_CONFIG_HOME=/config \
    XDG_DATA_HOME=/data \
    WAFFLE_AOT=1

RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini"

WORKDIR /app
COPY --from=prod_builder --link /waffle-commons/workspace/vendor /app/vendor
COPY --from=prod_builder --link /waffle-commons/workspace/app /app/app
COPY --from=prod_builder --link /waffle-commons/workspace/bin /app/bin
COPY --from=prod_builder --link /waffle-commons/workspace/config /app/config
COPY --from=prod_builder --link /waffle-commons/workspace/public /app/public
COPY --from=prod_builder --link /waffle-commons/workspace/migrations /app/migrations
COPY --from=prod_builder --link /waffle-commons/workspace/var/cache /app/var/cache
COPY --from=prod_builder --link /waffle-commons/workspace/composer.json /app/composer.json

# Le préchargement seulement ici, une fois le code en place.
RUN echo "opcache.validate_timestamps = 0" >> "$PHP_INI_DIR/conf.d/app.ini" \
    && echo "opcache.preload=/app/config/preload.php" >> "$PHP_INI_DIR/conf.d/app.ini"

# L'utilisateur en dernier, après les étapes root. Le code et var/cache restent à root (lecture seule pour le
# worker) ; le binaire frankenphp garde CAP_NET_BIND_SERVICE (posé par l'image de base) pour écouter sur :80.
RUN groupadd -g ${GID} ${USER} \
    && useradd -u ${UID} -g ${USER} -d /app -s /usr/sbin/nologin ${USER} \
    && mkdir -p var/log var/uploads var/data /config /data \
    && chown -R ${USER}:${USER} var/log var/uploads var/data /config /data
USER ${USER}

CMD [ "frankenphp", "run", "--config", "/etc/caddy/Caddyfile" ]
