# STG（設計書12.2・12.5）。一般の人には見せない: ベーシック認証と noindex。
terraform {
  required_version = ">= 1.10"

  required_providers {
    aws = {
      source  = "hashicorp/aws"
      version = "~> 6.0"
    }
  }

  backend "s3" {
    bucket       = "arujan-tfstate-06562a9f"
    key          = "stg/terraform.tfstate"
    region       = "ap-southeast-2"
    encrypt      = true
    use_lockfile = true
  }
}

provider "aws" {
  region = "ap-southeast-2"

  default_tags {
    tags = {
      project    = "arujan-fan-site"
      env        = "stg"
      managed_by = "terraform"
    }
  }
}

variable "basic_auth_credentials" {
  description = "STGのベーシック認証の「ユーザー名:パスワード」。リポジトリには入れず、TF_VAR_basic_auth_credentials で渡す"
  type        = string
  sensitive   = true

  validation {
    condition     = can(regex("^[^:]+:.{12,}$", var.basic_auth_credentials))
    error_message = "「ユーザー名:パスワード」の形で、パスワードは12文字以上にしてください。"
  }
}

data "aws_iam_openid_connect_provider" "github" {
  url = "https://token.actions.githubusercontent.com"
}

module "site" {
  source = "../../modules/site"

  name                   = "arujan-stg"
  github_oidc_arn        = data.aws_iam_openid_connect_provider.github.arn
  github_repository      = "yuichihomma/arujan-fan-site"
  deploy_ref_pattern     = "ref:refs/heads/*" # STGはどのブランチからでも出せる（12.2）
  basic_auth_credentials = var.basic_auth_credentials
  noindex                = true
}

output "site_url" {
  value = "https://${module.site.distribution_domain_name}"
}

output "bucket_name" {
  value = module.site.bucket_name
}

output "distribution_id" {
  value = module.site.distribution_id
}

output "deploy_role_arn" {
  value = module.site.deploy_role_arn
}
