ARG DRUPAL_DOCKER_TAG=8.4

# Build all four Drupal widgets without requiring Docker inside the build pod.
FROM node:24-alpine AS react-build
WORKDIR /app
COPY frontend/asuntomyynti-react/package.json frontend/asuntomyynti-react/package-lock.json ./
RUN HUSKY=0 npm ci --no-audit --no-fund
COPY frontend/asuntomyynti-react/ ./
RUN npm run drupal:build

FROM ghcr.io/city-of-helsinki/drupal-docker-base:${DRUPAL_DOCKER_TAG}

COPY / /var/www/html/
WORKDIR /var/www/html
RUN composer install --no-progress --profile --prefer-dist --no-interaction --no-dev --optimize-autoloader

# Only the generated widgets enter the runtime image, not Node dependencies.
COPY --from=react-build /app/dist/react/ /var/www/html/public/modules/custom/asu_apartment_search/assets/react/
RUN for variant in hitas hitas_upcoming haso haso_upcoming; do \
			for asset in asu_react_runtime-main.js asu_react_vendors.js asu_react_main.js asu_react_main.css; do \
				test -s "public/modules/custom/asu_apartment_search/assets/react/$variant/$asset" || exit 1; \
			done; \
		done \
		&& chmod -R a+rX public/modules/custom/asu_apartment_search/assets/react

# Copy ALL deploy scripts
COPY docker/openshift/entrypoints/ /entrypoints
RUN chmod +x /entrypoints/*

COPY docker/openshift/init.sh /

# Copy cron scripts
RUN mkdir /crons
COPY docker/openshift/crons/ /crons
COPY docker/openshift/cron-entrypoint.sh /usr/local/bin/cron-entrypoint
RUN chmod +x /crons/* /usr/local/bin/cron-entrypoint

# Copy nginx overrides.
COPY docker/openshift/custom.locations /etc/nginx/conf.d/custom.locations

# Project-specific ini settings
COPY docker/openshift/php-ini-overrides.ini /etc/php84/conf.d/
