# syntax=docker/dockerfile:1
# Web image (Next.js). The node user already has UID 1000.
FROM node:24-alpine

ENV HOME=/tmp \
    npm_config_cache=/tmp/.npm \
    NEXT_TELEMETRY_DISABLED=1 \
    NPM_CONFIG_UPDATE_NOTIFIER=false \
    NPM_CONFIG_FUND=false

WORKDIR /app
EXPOSE 3000
