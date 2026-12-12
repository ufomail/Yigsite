# 艺个站 Yigsite —— 单文件数据、零外部依赖
#
# 为什么用 CLI 镜像而不是 php-fpm + nginx：
# 本包是"下载即跑"的单站演示/自建场景，内置服务器足够，镜像更小、依赖更少；
# 需要生产级并发时，请按 docs 里的 nginx + php-fpm 方式部署（本 Dockerfile 不承担该职责）。
FROM php:8.2-cli

# 依赖只装必需扩展：SQLite（数据库）、mbstring（中文）、gd/zip（上传与导出按需）
RUN apt-get update \
    && apt-get install -y --no-install-recommends libsqlite3-dev libpng-dev libzip-dev unzip \
    && docker-php-ext-install pdo_sqlite mbstring gd zip \
    && rm -rf /var/lib/apt/lists/*

WORKDIR /app
COPY . /app

# 运行时目录可写（缓存 / 会话 / 上传）
RUN mkdir -p runtime public/uploads database \
    && chmod -R 777 runtime public/uploads database

EXPOSE 9000

# 内置服务器绑定 0.0.0.0，容器外可访问
CMD ["php", "think", "run", "-p", "9000", "-H", "0.0.0.0"]
