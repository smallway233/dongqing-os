# syntax=docker/dockerfile:1
# =============================================================================
# 冬青 OS · 生产镜像（ThinkPHP 8 + PHP-FPM + Nginx 单容器）
#
# 构建：docker build -t dongqing-os .
# 运行：docker run -d --name dongqing-os -p 8080:8080 \
#         -v "$PWD/public/uploads:/var/www/html/public/uploads" \
#         dongqing-os
# 首次启动后打开 http://<host>:8080/oobe 完成安装向导（数据库与管理员设置会写入 .env）
#
# 说明：
#   - 站点根目录为 /var/www/html/public，容器监听 8080
#   - 首次启动无需准备 .env：访问 http://<host>:8080/oobe 按向导填写数据库与管理员信息，
#     向导会把配置写入容器内的 /var/www/html/.env（也可继续外部挂载 .env 覆盖）
#   - 挂载宿主机目录时请确保 PHP-FPM 用户可写：chown -R 82:82 <目录>
# =============================================================================

FROM php:8.3-fpm-alpine

ARG VERSION=dev
ARG VCS_REF=unknown
ARG BUILD_DATE=unknown

ENV TZ=Asia/Shanghai \
    APP_ENV=production

LABEL org.opencontainers.image.title="dongqing-os" \
      org.opencontainers.image.description="冬青 OS · 基于 ThinkPHP 8 的个人网站" \
      org.opencontainers.image.version="${VERSION}" \
      org.opencontainers.image.revision="${VCS_REF}" \
      org.opencontainers.image.created="${BUILD_DATE}" \
      org.opencontainers.image.licenses="MIT"

# 1. 运行时依赖 + 编译依赖（编完即删，避免镜像膨胀）；扩展按项目要求：pdo_mysql / mbstring / gd(webp) / opcache
#    mbstring 需要 oniguruma，gd 需要 libjpeg-turbo / freetype / libwebp / libpng
RUN set -eux; \
    apk add --no-cache \
        nginx \
        supervisor \
        tzdata \
        unzip \
        oniguruma \
        libjpeg-turbo \
        freetype \
        libwebp \
        libpng; \
    apk add --no-cache --virtual .build-deps \
        $PHPIZE_DEPS \
        oniguruma-dev \
        libjpeg-turbo-dev \
        freetype-dev \
        libwebp-dev \
        libpng-dev \
        zlib-dev; \
    docker-php-ext-configure gd --with-freetype --with-jpeg --with-webp; \
    docker-php-ext-install -j"$(nproc)" pdo_mysql mbstring gd opcache; \
    apk del --no-network .build-deps; \
    rm -rf /tmp/pear /var/cache/apk/*

COPY --from=composer:2 /usr/bin/composer /usr/local/bin/composer

WORKDIR /var/www/html

# 2. 先只装依赖，源码变动时可复用该层缓存
COPY composer.json composer.lock ./
RUN composer install \
        --no-dev \
        --no-interaction \
        --no-progress \
        --prefer-dist \
        --no-scripts \
        --no-autoloader

# 3. 拷贝源码，生成优化后的自动加载文件（会执行 service:discover / vendor:publish）
#    预置一个空的 www-data 可写 .env：首次启动无需挂载/编辑 .env，访问 /oobe 安装向导即可完成配置
COPY . .
RUN composer dump-autoload --no-dev --optimize --classmap-authoritative \
    && mkdir -p runtime public/uploads \
    && touch .env \
    && chown -R www-data:www-data runtime public/uploads \
    && chown www-data:www-data .env

# 4. 服务配置：nginx + php-fpm 由 supervisor 统一托管
RUN set -eux; \
    rm -f /usr/local/etc/php-fpm.d/www.conf /usr/local/etc/php-fpm.d/docker.conf /usr/local/etc/php-fpm.d/zz-docker.conf; \
    mkdir -p /var/lib/nginx/tmp/client_body /var/lib/nginx/tmp/proxy /var/lib/nginx/tmp/fastcgi /var/lib/nginx/tmp/scgi /var/lib/nginx/tmp/uwsgi; \
    chown -R nginx:nginx /var/lib/nginx
COPY docker/nginx.conf /etc/nginx/nginx.conf
COPY docker/php-fpm.conf /usr/local/etc/php-fpm.d/zz-dongqing.conf
COPY docker/php.ini /usr/local/etc/php/conf.d/zz-dongqing.ini
COPY docker/supervisord.conf /etc/supervisord.conf

EXPOSE 8080

STOPSIGNAL SIGTERM

# 健康检查走 nginx 静态资源，不依赖数据库可用性
HEALTHCHECK --interval=30s --timeout=5s --start-period=20s --retries=3 \
    CMD wget -q -T 3 -O /dev/null http://127.0.0.1:8080/favicon.ico || exit 1

CMD ["/usr/bin/supervisord", "-c", "/etc/supervisord.conf", "-n"]
