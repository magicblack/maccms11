# cmsai-frankenphp:php8.3——FrankenPHP classic 运行时镜像，也是 docker/test/Dockerfile 的基础镜像。
# 构建：docker build -t cmsai-frankenphp:php8.3 docker/frankenphp
# 扩展清单与 docker/fpm/Dockerfile 保持一致。pcntl 让 think-queue 的 --timeout 生效（pcntl_alarm）。
FROM dunglas/frankenphp:php8.3
RUN install-php-extensions pdo_mysql redis gd zip intl bcmath pcntl
