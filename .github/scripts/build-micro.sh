#!/bin/sh
# Build spc's micro.sfx (static PHP runtime) in the current directory.
# Linux: run inside an Alpine (musl) container, so spc needs no musl cross toolchain.
# Requires: ./spc, PHP_VERSION, EXTENSIONS.
set -e

retry() {
    for i in 1 2 3; do
        "$@" && return 0
        echo "Attempt $i of '$*' failed, retrying in 15s..."
        sleep 15
    done
    return 1
}

if [ -f /etc/alpine-release ]; then
    apk add --no-cache bash build-base autoconf automake libtool cmake pkgconf curl xz \
        linux-headers bison flex re2c git perl
fi

# doctor stops at the first fix that fails; ensure spc's own pkg-config explicitly.
./spc doctor --auto-fix || true
retry ./spc install-pkg pkg-config
./spc doctor || true

retry ./spc download --with-php="${PHP_VERSION}" --for-extensions="${EXTENSIONS}" --prefer-pre-built
./spc build "${EXTENSIONS}" --build-micro
