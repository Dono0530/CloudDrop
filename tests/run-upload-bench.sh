#!/bin/sh
set -eu
umask 077
test -f UploadStorage.php
test -f CryptoManager.php
test -f upload-http-bench.php
work=$(mktemp -d ./http-bench.XXXXXXXX)
cp CryptoManager.php UploadStorage.php upload-http-bench.php "$work/"
cd "$work"
head -c 32 /dev/urandom | base64 | tr -d '\n' > secret
export PHP_CLI_SERVER_WORKERS=4
setsid php84 -d session.use_strict_mode=0 -d post_max_size=16M -d memory_limit=96M -S 127.0.0.1:19862 upload-http-bench.php >server.log 2>&1 &
server=$!
trap 'kill -TERM -"$server" 2>/dev/null || true; rm -f secret' EXIT
sleep 1
bench() { php84 -d memory_limit=256M upload-http-bench.php 19862 "$@"; }
for i in 1 2 3; do
    for v in v1 v2; do bench "$v" 100 8 2 1; done
done
for size in 4 8 12; do
    for p in 1 2 4; do bench v2 100 "$size" "$p" 1; done
done
for v in v1 v2; do bench "$v" 100 8 2 2; done
