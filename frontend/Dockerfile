FROM node:22.23.5-slim AS dev

WORKDIR /app

RUN apt-get update && apt-get install -y git && rm -rf /var/lib/apt/lists/*

COPY package*.json ./
RUN npm ci

COPY . .

EXPOSE 4321
CMD ["npm", "run", "dev"]

FROM dev AS build
RUN npm run build

# Production: only the built server and runtime dependencies.
FROM node:22.23.5-slim AS prod

WORKDIR /app
ENV NODE_ENV=production HOST=0.0.0.0 PORT=4321

COPY package*.json ./
RUN npm ci --omit=dev && npm cache clean --force

COPY --from=build /app/dist ./dist

USER node
EXPOSE 4321
CMD ["node", "dist/server/entry.mjs"]
