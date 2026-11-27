FROM php:8.3-cli-bookworm
RUN apt-get update && apt-get install -y --no-install-recommends curl libpq-dev && docker-php-ext-install pdo_pgsql && if ! php -m | grep -qx curl; then apt-get install -y --no-install-recommends libcurl4-openssl-dev && docker-php-ext-install curl; fi && rm -rf /var/lib/apt/lists/*
WORKDIR /app
COPY common.php index.php ./
RUN mkdir -p /data
EXPOSE 8006
CMD ["php", "-S", "0.0.0.0:8006", "index.php"]
