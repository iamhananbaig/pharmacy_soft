# Build the React app, then serve it with nginx; /api is passed to the PHP-FPM container.
FROM node:22.21.1-alpine AS build
WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci --no-audit --no-fund
COPY . .
RUN npm run build

FROM nginx:1.28.0-alpine
COPY docker/nginx.conf /etc/nginx/conf.d/default.conf
COPY --from=build /app/dist /usr/share/nginx/html
EXPOSE 80
# Checked every second while starting (so `up --wait` returns as soon as nginx answers), then every 30 s
HEALTHCHECK --interval=30s --timeout=5s --retries=3 --start-period=30s --start-interval=1s CMD wget -q -O /dev/null http://127.0.0.1/up || exit 1
