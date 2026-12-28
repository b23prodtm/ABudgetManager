# Default Dockerfile for local Docker Compose / CI (`docker compose build`
# in the root compose, which builds every service). balenaCloud resolves
# Dockerfile.<arch> first (Dockerfile.armv7hf / Dockerfile.aarch64 /
# Dockerfile.amd64, copied from the balena-photo-cropper model); this file
# also works on its own because it selects the binary from the build
# platform (TARGETARCH, set by BuildKit) or, failing that, `uname -m`.
# Official cloudflare/cloudflared image has no linux/arm/v7 variant, so this
# image wraps the official pinned cloudflared binary (SHA256 from the
# upstream release, verified at build time) on Alpine.
FROM alpine:3.19

ARG CLOUDFLARED_VERSION=2026.12.2
ARG TARGETARCH

RUN apk add --no-cache ca-certificates \
    && arch="${TARGETARCH:-$(uname -m)}" \
    && case "${arch}" in \
        arm|armhf|armv7hf|armv7l) asset="cloudflared-linux-armhf"; sha256="b27d4805874a1731e11ef0830a586e3bc522fd17530c3feecc897897fcb6d7ab" ;; \
        arm64|aarch64) asset="cloudflared-linux-arm64"; sha256="4dcab96c353485a9b7f3919c2762f2875560553469460c821a696b6f16e2d947" ;; \
        amd64|x86_64) asset="cloudflared-linux-amd64"; sha256="758796d8fdea3c095a6899865e50a7a80b99d12d63a6e0e881ac14dcb1da51c2" ;; \
        *) echo "Unsupported architecture: ${arch}" >&2; exit 1 ;; \
    esac \
    && wget -qO /usr/local/bin/cloudflared \
        "https://github.com/cloudflare/cloudflared/releases/download/${CLOUDFLARED_VERSION}/${asset}" \
    && echo "${sha256}  /usr/local/bin/cloudflared" | sha256sum -c - \
    && chmod +x /usr/local/bin/cloudflared \
    && cloudflared --version

COPY entrypoint.sh /entrypoint.sh
RUN chmod +x /entrypoint.sh

ENV HOME=/tmp
USER nobody

ENTRYPOINT ["/entrypoint.sh"]
