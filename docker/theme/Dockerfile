# Образ ocn-node: Node и зависимости Vite темы AI Simple (контекст сборки — ocn/theme).
ARG NODE_VERSION=26
FROM node:${NODE_VERSION}-alpine
WORKDIR /app
RUN chown node:node /app
USER node
COPY --chown=node:node package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
