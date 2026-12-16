# Shared by the two release scripts. Source it from the hris folder; do not run it.

# The backend and frontend release separately; only one may change the server at a time.
if command -v flock >/dev/null; then
    exec 9>.deploy.lock
    flock 9
fi

compose() { docker compose --env-file .env.prod -f docker-compose.prod.yml "$@"; }

# Sign in to Docker Hub in a throwaway folder, leaving the server's own sign-ins alone.
docker_login() {
    [ -n "${DOCKERHUB_TOKEN:-}" ] || return 0
    plugins="${HOME}/.docker/cli-plugins"
    DOCKER_CONFIG=$(mktemp -d)
    export DOCKER_CONFIG
    trap 'rm -rf "$DOCKER_CONFIG"' EXIT
    if [ -d "$plugins" ]; then ln -s "$plugins" "$DOCKER_CONFIG/cli-plugins"; fi
    printf '%s' "$DOCKERHUB_TOKEN" | docker login -u "$DOCKERHUB_USERNAME" --password-stdin
}

wait_until_up() {
    bind=$(sed -n 's/^HTTP_BIND=//p' .env.prod)
    curl -fsS -o /dev/null --retry 20 --retry-delay 3 --retry-all-errors "http://$bind/up"
    echo "HRIS is up on $bind."
}
