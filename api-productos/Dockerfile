FROM php:8.3-cli-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends curl && if ! php -m | grep -qx pdo_sqlite; then apt-get install -y --no-install-recommends libsqlite3-dev && docker-php-ext-install pdo_sqlite; fi && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY common.php index.php ./
RUN mkdir -p /data
EXPOSE 8002
CMD ["php", "-S", "0.0.0.0:8002", "index.php"]
