FROM golang:1.27-bookworm AS builder

WORKDIR /app
COPY techempower-full/laravel-go/go.mod techempower-full/laravel-go/main.go ./
RUN go mod tidy && CGO_ENABLED=0 go build -ldflags="-s -w" -o /bench .

FROM debian:bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates && rm -rf /var/lib/apt/lists/*
WORKDIR /app
RUN mkdir -p public storage/logs storage/app
COPY --from=builder /bench /app/bench

ENV APP_NAME="Laravel Go Bench" \
    APP_ENV=production \
    APP_DEBUG=false \
    APP_KEY="base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=" \
    APP_URL="http://127.0.0.1:8080" \
    LOG_CHANNEL=stderr \
    LOG_LEVEL=error \
    SERVER_HOST=0.0.0.0 \
    SERVER_PORT=8080 \
    DATABASE_URL="postgres://benchmarkdbuser:benchmarkdbpass@127.0.0.1:5432/hello_world?sslmode=disable" \
    DB_MAX_CONNECTIONS=64

EXPOSE 8080
CMD ["/app/bench"]
