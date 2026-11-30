"""对象存储初始化，由 docker/install.sh 在 python:3.12-slim 容器里执行（minio==7.2.20）。可重复执行。

- 建 bucket（默认 cmsai），设匿名只读：只放行 s3:GetObject，不给 ListBucket（ 决策 2）；
- 建应用账号并只授权这一个 bucket 的读写删、列举与对象 ACL 读写（同上决策 1：应用不用根凭据；ACL 两项见 ）。

环境变量：S3_ENDPOINT（host:port）、S3_ROOT_KEY、S3_ROOT_SECRET、S3_APP_KEY、S3_APP_SECRET、S3_BUCKET。
用 MinIO 的 Python SDK 是因为 RustFS 的用户管理接口与 MinIO 兼容、请求体要按 madmin 格式加密，而 minio/mc 已不再提供下载。
"""
import json
import os
import sys
import tempfile

from minio import Minio
from minio.credentials import StaticProvider
from minio.minioadmin import MinioAdmin

endpoint = os.environ["S3_ENDPOINT"]
bucket = os.environ.get("S3_BUCKET", "cmsai")
root_key, root_secret = os.environ["S3_ROOT_KEY"], os.environ["S3_ROOT_SECRET"]
app_key, app_secret = os.environ["S3_APP_KEY"], os.environ["S3_APP_SECRET"]
policy_name = bucket + "-app"

client = Minio(endpoint, access_key=root_key, secret_key=root_secret, secure=False, region="us-east-1")
if not client.bucket_exists(bucket):
    client.make_bucket(bucket)
    print(f"bucket {bucket}：已创建")
else:
    print(f"bucket {bucket}：已存在")

client.set_bucket_policy(bucket, json.dumps({
    "Version": "2012-10-17",
    "Statement": [{"Effect": "Allow", "Principal": {"AWS": ["*"]}, "Action": ["s3:GetObject"], "Resource": [f"arn:aws:s3:::{bucket}/*"]}],
}))
print("匿名只读策略：已设置（只允许读取对象，不允许列目录）")

admin = MinioAdmin(endpoint=endpoint, credentials=StaticProvider(root_key, root_secret), secure=False)
with tempfile.NamedTemporaryFile("w", suffix=".json", delete=False) as f:
    json.dump({
        "Version": "2012-10-17",
        "Statement": [{
            "Effect": "Allow",
            # GetObjectAcl/PutObjectAcl：flysystem 的 copy() 默认保留可见性，先读源对象 ACL 再带 ACL 复制；
            # 模板包新版本、设计器发布都靠 copy，缺这两项一律 AccessDenied。
            "Action": ["s3:GetObject", "s3:PutObject", "s3:DeleteObject", "s3:ListBucket", "s3:GetObjectAcl", "s3:PutObjectAcl"],
            "Resource": [f"arn:aws:s3:::{bucket}", f"arn:aws:s3:::{bucket}/*"],
        }],
    }, f)
admin.policy_add(policy_name, f.name)
os.unlink(f.name)
admin.user_add(app_key, app_secret)
try:
    admin.attach_policy([policy_name], user=app_key)
except ValueError:
    # RustFS 用 AEAD ID 2 加密这个响应，SDK 解不开；策略本身已生效，下面用 user_info 复核。
    pass
info = json.loads(admin.user_info(app_key))
if policy_name not in str(info.get("policyName", "")).split(","):
    sys.exit(f"应用账号没有挂上策略 {policy_name}：{info}")
print(f"应用账号：已创建并只授权 bucket {bucket}")
