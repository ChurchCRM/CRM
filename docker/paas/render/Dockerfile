FROM churchcrm/crm:latest-php8-apache

# Render has no Blueprint user override for initializing an attached disk.
# Root is required only so the entrypoint can initialize a root-owned disk:
# it chowns the disk to www-data and Apache serves as UID 33 (VERIFICATION.md).
# nosemgrep: dockerfile.security.last-user-is-root.last-user-is-root
USER root
COPY --chmod=755 docker/apache/persistent-entrypoint.sh /usr/local/bin/churchcrm-entrypoint
RUN mkdir -p /var/lib/churchcrm && \
    chown www-data:www-data /var/lib/churchcrm && \
    printf '<Directory /var/lib/churchcrm>\n    Require all denied\n</Directory>\n' > /etc/apache2/conf-enabled/churchcrm-persistent.conf
ENTRYPOINT ["churchcrm-entrypoint"]
CMD ["apache2-foreground"]
