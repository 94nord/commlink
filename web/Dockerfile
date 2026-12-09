# syntax=docker/dockerfile:1

# ── Stage 1: build the SPA (throwaway) ────────────────────────────────────────
FROM node:24-alpine AS build

WORKDIR /app

COPY package.json package-lock.json ./
RUN npm ci

COPY . .

ARG VITE_API_URL
ENV VITE_API_URL=${VITE_API_URL}

# Unset in prod, where the socket carries updates and the poll stays slow.
ARG VITE_POLL_MS
ENV VITE_POLL_MS=${VITE_POLL_MS}

RUN npm run build

# ── Stage 2: static file server (nginx) ───────────────────────────────────────
FROM nginx:alpine AS web

COPY docker/nginx/default.conf.template /etc/nginx/templates/default.conf.template
COPY --from=build /app/dist /usr/share/nginx/html

EXPOSE 80
