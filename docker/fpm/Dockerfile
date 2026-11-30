# cmsai-fpm:php8.3——nginx + php-fpm 一套的 PHP 镜像（php-fpm 与三个 worker、scheduler 共用）。
# 构建：docker build -t cmsai-fpm:php8.3 docker/fpm
# 扩展清单与 docker/frankenphp/Dockerfile 保持一致（install-php-extensions 是同一个安装器）。
FROM php:8.3-fpm
COPY --from=mlocati/php-extension-installer:2 /usr/bin/install-php-extensions /usr/local/bin/
RUN install-php-extensions pdo_mysql redis gd zip intl bcmath pcntl
COPY php-fpm/zz-cmsai.conf /usr/local/etc/php-fpm.d/zz-cmsai.conf
