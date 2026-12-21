# Base épinglée par digest : sans ça, Docker Hub déplace le tag 8.5-apache
# à chaque rebuild upstream → la couche extensions perd son cache → chaque
# deploy recompile intl/gd/... pendant ~5 min. Bumper le digest à la main
# pour passer à une base plus récente (PHP 8.5.14, Debian 13 « trixie »).
# 8.5.14 minimum : version de sécurité PHP du 17/12/2026 (3 critiques, dont deux dans
# mod_php : CVE-2026-151113, CVE-2026-150630 ; injection de commande CVE-2026-128988).
# Inclut 8.5.13 (CERTFR-2026-AVI-1580) et 8.5.12 (CVE-2026-109618/109619, RCE).
FROM php:8.5.14-apache@sha256:52245f6a7419677c7564380cd0ea12910198550b8bf041de9726ab13aabac570

# Extensions PHP requises
RUN apt-get update && apt-get install -y \
        libzip-dev \
        libpng-dev \
        libjpeg-dev \
        libfreetype6-dev \
        libonig-dev \
        libxml2-dev \
        libicu-dev \
        unzip \
        default-mysql-client \
    && docker-php-ext-configure gd --with-freetype --with-jpeg \
    && docker-php-ext-install \
        pdo_mysql \
        zip \
        gd \
        mbstring \
        fileinfo \
        exif \
        intl \
        pcntl \
    && apt-get clean && rm -rf /var/lib/apt/lists/*
# ImageMagick (ligne de commande) : conversion en JPEG des images que les
# modèles ne lisent pas — HEIC/HEIF des iPhone et des Mac, AVIF, TIFF des
# scanners (ImageConvert). Couche À PART, après les extensions : l'ajouter
# à la liste ci-dessus ferait recompiler toutes les extensions.
RUN apt-get update && apt-get install -y --no-install-recommends imagemagick \
    && apt-get clean && rm -rf /var/lib/apt/lists/*
# GD avec WebP : beaucoup de sites servent leur image d'aperçu (og:image) en
# WebP — sans lui, la fiche illustrée d'une réponse web perd ses images
# (PageMeta), et une image WebP ne se réduit nulle part (ImageBytes). GD est
# recompilé SEUL, dans une couche à part, pour garder le cache de celle des
# extensions (la recompiler prend ~5 min à chaque instance).
RUN apt-get update && apt-get install -y --no-install-recommends libwebp-dev \
    && docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp \
    && docker-php-ext-install gd \
    && php -r 'exit(function_exists("imagecreatefromwebp") ? 0 : 1);' \
    && apt-get clean && rm -rf /var/lib/apt/lists/*
# OPcache n'est plus à installer : depuis PHP 8.5 il est compilé dans PHP et
# actif d'office (`docker-php-ext-install opcache` échoue, faute de module).
# pcntl : arrêt PROPRE du worker de jobs. Sans lui, un `docker compose up`
# tue le process en plein milieu d'une génération — le job resterait « en
# cours » jusqu'au passage du reaper (2 min) au lieu de se terminer.

# Apache : activer mod_rewrite et mod_headers
RUN a2enmod rewrite headers

# Composer
COPY --from=composer:2 /usr/bin/composer /usr/bin/composer

# DocumentRoot → public/
ENV APACHE_DOCUMENT_ROOT=/var/www/html/public

RUN sed -i 's|/var/www/html|${APACHE_DOCUMENT_ROOT}|g' /etc/apache2/sites-available/000-default.conf \
    && sed -i 's|/var/www/html|${APACHE_DOCUMENT_ROOT}|g' /etc/apache2/apache2.conf \
    && sed -i 's|AllowOverride None|AllowOverride All|g' /etc/apache2/apache2.conf

WORKDIR /var/www/html

# Composer install d'abord (cache layer tant que composer.lock ne change pas)
COPY composer.json composer.lock ./
RUN composer install --no-dev --optimize-autoloader --no-interaction --no-scripts --no-autoloader

# Puis le code (cache bust ici à chaque changement de code, mais sans réinstaller composer)
COPY . .
RUN composer dump-autoload --optimize --no-dev

# Permissions sur storage et generated
RUN mkdir -p \
        storage/uploads \
        storage/logs \
        storage/cache \
        storage/ratelimit \
        storage/sessions \
        storage/profile_documents \
        storage/knowledge_bases \
        storage/branding \
        public/assets/img/generated \
        public/assets/img/branding \
        public/assets/img/avatars \
        public/assets/img/profils \
        public/assets/video/generated \
    && chown -R www-data:www-data storage public/assets/img public/assets/video \
    && chmod -R 775 storage public/assets/img public/assets/video

# PHP config production
# upload_max_filesize = la plus grande limite de FileExtractor::UPLOAD_LIMITS
# (50 Mo, PowerPoint) ; post_max_size au-dessus, pour l'enveloppe de l'envoi
# et les quelques fichiers d'un départ de workflow.
RUN cp /usr/local/etc/php/php.ini-production /usr/local/etc/php/php.ini \
    && echo "upload_max_filesize=50M" >> /usr/local/etc/php/php.ini \
    && echo "post_max_size=60M" >> /usr/local/etc/php/php.ini \
    && echo "memory_limit=256M" >> /usr/local/etc/php/php.ini \
    && echo "max_execution_time=120" >> /usr/local/etc/php/php.ini \
    && echo "max_file_uploads=20" >> /usr/local/etc/php/php.ini \
    && echo "session.upload_progress.enabled=0" >> /usr/local/etc/php/php.ini

COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

EXPOSE 80

# Santé du conteneur. `start-period` généreux : l'entrypoint attend MySQL puis
# applique les migrations avant qu'Apache n'écoute — sans ce délai, Docker
# déclarerait le conteneur malade pendant son démarrage normal.
# `curl` est fourni par l'image de base (vérifié : /usr/bin/curl).
HEALTHCHECK --interval=30s --timeout=5s --start-period=120s --retries=3 \
    CMD curl -fsS http://127.0.0.1/healthz > /dev/null || exit 1

ENTRYPOINT ["/entrypoint.sh"]
