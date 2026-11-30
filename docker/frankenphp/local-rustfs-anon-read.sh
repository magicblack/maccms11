#!/usr/bin/env bash
# 本机 cmsai-rustfs（127.0.0.1:9000）匿名只读：仅 s3:GetObject on cmsai/*（与生产 Caddy /storage 一致）。
# 新装 RustFS 或桶策略被清掉后执行一次即可。
set -euo pipefail
# 凭据从环境变量取，仓库里不写默认值：RUSTFS_ACCESS_KEY=… RUSTFS_SECRET_KEY=… bash docker/frankenphp/local-rustfs-anon-read.sh
KEY="${RUSTFS_ACCESS_KEY:?需要 RUSTFS_ACCESS_KEY}"
SECRET="${RUSTFS_SECRET_KEY:?需要 RUSTFS_SECRET_KEY}"
# 与 `.env` 的 `FILESYSTEM_S3_ENDPOINT` 一致（Docker Desktop 常为 http://192.168.65.254:9000）
ENDPOINT="${RUSTFS_ENDPOINT:-http://127.0.0.1:9000}"
POLICY='{"Version":"2012-10-17","Statement":[{"Effect":"Allow","Principal":"*","Action":["s3:GetObject"],"Resource":["arn:aws:s3:::cmsai/*"]}]}'
# 开发环境是 network_mode: host，容器里的 127.0.0.1 要指到宿主，所以 aws-cli 也走 host 网络
docker run --rm --network host \
  -e AWS_ACCESS_KEY_ID="$KEY" \
  -e AWS_SECRET_ACCESS_KEY="$SECRET" \
  amazon/aws-cli:2.15.0 \
  s3api put-bucket-policy \
  --endpoint-url "$ENDPOINT" \
  --bucket cmsai \
  --policy "$POLICY"
echo "ok: cmsai bucket anonymous GetObject"
