ARG BASE_IMAGE=churchcrm/crm:latest-php8-apache
FROM ${BASE_IMAGE}

# The production image sets this from the install-source change onward; the
# adapter builds on the latest released image, which predates it, so set it
# here to keep the adapter image equivalent.
ENV CHURCHCRM_INSTALL_SOURCE=docker
# The in-app updater is off in a container: the image is the update.
ENV CHURCHCRM_CONTAINER=1

# Render has no Blueprint user override for initializing an attached disk.
# Root is required only so the entrypoint can initialize a root-owned disk:
# it chowns the disk to www-data and Apache serves as UID 33 (VERIFICATION.md).
# The Semgrep last-user-is-root rule is excluded for this design; see
# .semgrep/README.md.
USER root
COPY --chmod=755 docker/apache/persistent-entrypoint.sh /usr/local/bin/churchcrm-entrypoint
RUN sed -i 's/^expose_php.*$/expose_php = Off/g' "$PHP_INI_DIR/php.ini" && \
    mkdir -p /var/lib/churchcrm && \
    chown www-data:www-data /var/lib/churchcrm && \
    printf '<Directory /var/lib/churchcrm>\n    Require all denied\n</Directory>\n' > /etc/apache2/conf-enabled/churchcrm-persistent.conf
ENTRYPOINT ["churchcrm-entrypoint"]
CMD ["apache2-foreground"]
