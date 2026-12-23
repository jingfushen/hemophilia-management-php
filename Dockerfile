FROM php:7.4-fpm-alpine

# 安装系统依赖
RUN apk add --no-cache \
    nginx \
    supervisor \
    mysql-client \
    bash \
    curl \
    && docker-php-ext-install pdo pdo_mysql

# 复制应用
COPY . /var/www/html

# Nginx 配置
COPY docker/nginx.conf /etc/nginx/http.d/default.conf

# PHP-FPM 配置
RUN mv "$PHP_INI_DIR/php.ini-production" "$PHP_INI_DIR/php.ini" \
    && sed -i 's/display_errors = Off/display_errors = Off/' "$PHP_INI_DIR/php.ini"

# Supervisor 配置
COPY docker/supervisord.conf /etc/supervisor/conf.d/supervisord.conf
COPY docker/entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

# 创建日志和数据目录
RUN mkdir -p /var/www/html/logs /var/www/html/uploads/dicom \
    && chown -R www-data:www-data /var/www/html/uploads /var/www/html/logs \
    && chmod -R 755 /var/www/html

EXPOSE 80

ENTRYPOINT ["/entrypoint.sh"]
