#!/bin/sh
# Run once on the server, as root: gets a certificate and adds the Nginx site.
# Other sites are left alone, and a configuration that Nginx rejects is removed again.
#   sh ~/hris/deploy/server-setup.sh you@example.com
set -eu

email=${1:?Give an email address for certificate expiry notices}
domain=hris.pavicontech.com
here=$(cd "$(dirname "$0")" && pwd)
site=/etc/nginx/sites-available/$domain
link=/etc/nginx/sites-enabled/$domain

for tool in docker nginx certbot; do
    command -v "$tool" >/dev/null || { echo "$tool is not installed." >&2; exit 1; }
done

enable_site() {
    ln -sfn "$site" "$link"
    if ! nginx -t; then
        rm -f "$link"
        echo "Nginx rejected the configuration; the site was not enabled." >&2
        exit 1
    fi
    systemctl reload nginx
}

if [ ! -f "/etc/letsencrypt/live/$domain/fullchain.pem" ]; then
    mkdir -p /var/www/certbot
    cat > "$site" <<EOF
server {
    listen 80;
    listen [::]:80;
    server_name $domain;
    location /.well-known/acme-challenge/ { root /var/www/certbot; }
    location / { return 404; }
}
EOF
    enable_site
    certbot certonly --webroot -w /var/www/certbot -d "$domain" \
        --deploy-hook "systemctl reload nginx" --non-interactive --agree-tos -m "$email"
fi

cp "$here/nginx-$domain.conf" "$site"
enable_site
echo "Done. https://$domain serves the application once a release has been deployed."
