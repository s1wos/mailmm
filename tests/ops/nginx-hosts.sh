#!/bin/sh
set -eu

root=$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)
scratch=$(mktemp -d)
container=''
cleanup() {
    if [ -n "$container" ]; then docker rm -f "$container" >/dev/null; fi
    rm -rf "$scratch"
}
trap cleanup EXIT

mkdir -p "$scratch/www/public" "$scratch/www/acme/.well-known/acme-challenge" "$scratch/cert"
printf '%s' website > "$scratch/www/public/marker.txt"
printf '%s' challenge > "$scratch/www/acme/.well-known/acme-challenge/marker"
openssl req -x509 -newkey rsa:2048 -nodes -days 1 -subj '/CN=web.example.test' \
    -addext 'subjectAltName=DNS:web.example.test,DNS:mx.example.test' \
    -keyout "$scratch/cert/privkey.pem" -out "$scratch/cert/fullchain.pem" 2>/dev/null

start_nginx() {
    container=$(docker run -d --network none \
        -v "$root/deploy/nginx/nginx.conf:/etc/nginx/nginx.conf:ro" \
        -v "$root/$1:/etc/nginx/conf.d/default.conf:ro" \
        -v "$root/deploy/nginx/upstreams.conf:/etc/nginx/conf.d/mailmm-upstreams.conf:ro" \
        -v "$root/deploy/nginx/locations.conf:/etc/nginx/mailmm/locations.conf:ro" \
        -v "$scratch/www:/var/www:ro" \
        -v "$scratch/cert:/etc/letsencrypt/live/web.example.test:ro" \
        --entrypoint nginx nginx:stable-alpine -g 'daemon off;')
    docker exec "$container" nginx -t
}

# The test container has only loopback. Every name connects to that same listener.
request() {
    docker exec "$container" curl -sS --noproxy '*' --connect-to '::127.0.0.1:' \
        --max-time 5 --cacert /etc/letsencrypt/live/web.example.test/fullchain.pem "$@"
}

expect() {
    expected=$1
    shift
    actual=$(request "$@")
    if [ "$actual" != "$expected" ]; then
        printf 'Expected <%s>, got <%s> for %s\n' "$expected" "$actual" "$*" >&2
        exit 1
    fi
}

check_http() {
    for host in web.example.test mx.example.test; do
        expect challenge -f "http://$host/.well-known/acme-challenge/marker"
    done
    for path in /marker.txt /admin/login /api/messages /app/; do
        expect 421 -o /dev/null -w '%{http_code}' "http://unlisted.test$path"
    done
}

start_nginx deploy/nginx/http.example.conf
check_http
for host in web.example.test localhost 127.0.0.1 '[::1]' nginx; do
    expect website -f "http://$host/marker.txt"
done
expect '301 http://web.example.test/marker.txt?a=1' -o /dev/null -w '%{http_code} %{redirect_url}' \
    'http://mx.example.test/marker.txt?a=1'
docker rm -f "$container" >/dev/null
container=''

start_nginx deploy/nginx/https.example.conf
check_http
for origin in http://web.example.test http://mx.example.test https://mx.example.test; do
    expect '301 https://web.example.test/marker.txt?a=1' -o /dev/null -w '%{http_code} %{redirect_url}' \
        "$origin/marker.txt?a=1"
done
expect website -f https://web.example.test/marker.txt
for host in web.example.test mx.example.test; do
    expect 421 -o /dev/null -w '%{http_code}' -H 'Host: unlisted.test' "https://$host/marker.txt"
done

# curl reports a refused TLS handshake as 35. Certificate validation errors are 60.
tls_status=0
request https://unlisted.test/marker.txt >/dev/null 2>&1 || tls_status=$?
if [ "$tls_status" -ne 35 ]; then
    printf 'Expected TLS handshake refusal for an unlisted name, got curl status %s\n' "$tls_status" >&2
    exit 1
fi
printf '%s\n' 'nginx host policy passed (HTTP bootstrap and TLS)'
