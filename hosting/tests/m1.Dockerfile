FROM debian:bookworm-slim
RUN apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends php-cli php-sqlite3 php-mbstring php-xml php-zip php-curl python3 procps ca-certificates && rm -rf /var/lib/apt/lists/*
