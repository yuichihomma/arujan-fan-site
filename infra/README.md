# infra（公開サイトのAWS構成）

設計書: [docs/rebuild/design.md](../docs/rebuild/design.md) 12.5。

| ディレクトリ | 中身 | 状態ファイルのキー |
|---|---|---|
| `shared/` | GitHub Actions用のOIDCのIDプロバイダー（アカウントに1つ。STG・PRDで共有） | `shared/terraform.tfstate` |
| `envs/stg/` | STG（`modules/site` を呼ぶ） | `stg/terraform.tfstate` |
| `modules/site/` | S3・CloudFront・OAC・CloudFront Functions・デプロイ用IAMロール | — |

状態ファイルは S3 `arujan-tfstate-06562a9f`（ap-southeast-2）に置く。このバケットは手で作ったもので、Terraformでは管理しない。

## 使い方

```bash
aws login --region ap-southeast-2      # 先にログイン（アクセスキーは作らない）。Terraformはこのログインをそのまま使い、期限が来ても自動で更新する

cd infra/shared && terraform init && terraform plan
cd infra/envs/stg && terraform init && TF_VAR_basic_auth_credentials='ユーザー名:パスワード' terraform plan
```

`terraform apply` は人が手元で実行する（GitHub Actionsでは plan だけ）。

`aws configure export-credentials` で認証情報を環境変数に入れないこと。期限が短く、CloudFrontの作成を待っている間に切れて、apply が途中で止まる（2026-12-06 に起きた）。
