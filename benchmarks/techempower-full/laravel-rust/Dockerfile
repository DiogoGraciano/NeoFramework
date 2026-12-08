FROM rust:1.99-bookworm AS builder

WORKDIR /app
COPY techempower-full/laravel-rust/Cargo.toml ./
COPY techempower-full/laravel-rust/src ./src
RUN cargo build --release

FROM debian:bookworm-slim
RUN apt-get update && apt-get install -y --no-install-recommends ca-certificates libssl3 && rm -rf /var/lib/apt/lists/*
WORKDIR /app
RUN mkdir -p public resources/views storage/logs storage/app
COPY --from=builder /app/target/release/laravel-rust-bench /app/bench

ENV APP_NAME="Laravel Rust Bench" \
    APP_ENV=production \
    APP_DEBUG=false \
    APP_KEY="base64:AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=" \
    APP_URL="http://127.0.0.1:8080" \
    LOG_CHANNEL=stderr \
    LOG_LEVEL=error \
    SERVER_HOST=0.0.0.0 \
    SERVER_PORT=8080 \
    DB_CONNECTION=postgres \
    DATABASE_URL="postgres://benchmarkdbuser:benchmarkdbpass@127.0.0.1:5432/hello_world?sslmode=disable" \
    DB_MAX_CONNECTIONS=64

EXPOSE 8080
CMD ["/app/bench"]
