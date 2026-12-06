FROM wordpress:php8.3-apache

RUN apt-get update \
    && apt-get install -y --no-install-recommends unzip less default-mysql-client \
    && rm -rf /var/lib/apt/lists/*

# Install WP-CLI for automated WordPress, WooCommerce, and fixture bootstrapping.
RUN curl -fsSL --retry 4 --retry-delay 3 https://raw.githubusercontent.com/wp-cli/builds/gh-pages/phar/wp-cli.phar -o /usr/local/bin/wp \
    && chmod +x /usr/local/bin/wp

# Pre-download WooCommerce into WordPress source plugins directory so clean starts are fast and deterministic.
RUN curl -fsSL --retry 4 --retry-delay 3 https://downloads.wordpress.org/plugin/woocommerce.latest-stable.zip -o /tmp/woocommerce.zip \
    && unzip -q /tmp/woocommerce.zip -d /usr/src/wordpress/wp-content/plugins \
    && rm -f /tmp/woocommerce.zip \
    && chown -R www-data:www-data /usr/src/wordpress/wp-content/plugins/woocommerce

COPY php-custom.ini /usr/local/etc/php/conf.d/zz-tour-booking.ini
COPY apache-env.conf /etc/apache2/conf-available/tour-booking-env.conf
COPY wp-cli.yml /etc/wp-cli/config.yml
COPY apache2-tb /usr/local/bin/apache2-tb
COPY tb-entrypoint.sh /usr/local/bin/tb-entrypoint.sh

RUN sed -i 's/\r$//' /usr/local/bin/apache2-tb /usr/local/bin/tb-entrypoint.sh /etc/apache2/conf-available/tour-booking-env.conf /etc/wp-cli/config.yml /usr/local/etc/php/conf.d/zz-tour-booking.ini \
    && chmod +x /usr/local/bin/apache2-tb /usr/local/bin/tb-entrypoint.sh \
    && a2enconf tour-booking-env

ENV WP_CLI_CONFIG_PATH=/etc/wp-cli/config.yml

ENTRYPOINT ["/usr/local/bin/tb-entrypoint.sh"]
CMD ["apache2-foreground"]
