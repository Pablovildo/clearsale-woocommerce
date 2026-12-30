#!/bin/sh
# Genera dist/clearsale-woocommerce.zip con el último commit, listo para instalar en WordPress.
set -e
cd "$(dirname "$0")/.."
mkdir -p dist
git archive --format=zip --prefix=clearsale-woocommerce/ -o dist/clearsale-woocommerce.zip HEAD
echo "dist/clearsale-woocommerce.zip"
