variable "name" {
  description = "環境ごとの名前（例: arujan-stg）。リソース名の頭に付ける"
  type        = string
}

variable "github_oidc_arn" {
  description = "GitHub Actions用のOIDCのIDプロバイダーのARN（infra/shared で作る）"
  type        = string
}

variable "github_repository" {
  description = "デプロイを許すリポジトリ（owner/name）"
  type        = string
}

variable "deploy_ref_pattern" {
  description = "デプロイを許すブランチ。OIDCトークンの sub の後ろ半分（例: ref:refs/heads/main）"
  type        = string
}

variable "basic_auth_credentials" {
  description = "ベーシック認証の「ユーザー名:パスワード」。空ならかけない（PRD）"
  type        = string
  default     = ""
  sensitive   = true
}

variable "noindex" {
  description = "検索エンジンに載せない（X-Robots-Tag: noindex を付ける）"
  type        = bool
  default     = false
}
