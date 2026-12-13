#!/usr/bin/env bash
# 站群 API 客户端 —— 登录 / 请求 / 冒烟 / 体检 / 蓝图检查 / 上传。
# 依赖：curl、sed（不需要 jq）。用法见 README.md。
set -euo pipefail

# 可选：从 GT_API_CONFIG 指向的文件加载配置（key=value，口令不写在里面）
if [ -n "${GT_API_CONFIG:-}" ]; then
  [ -f "$GT_API_CONFIG" ] || { echo "错误：GT_API_CONFIG 文件不存在：$GT_API_CONFIG" >&2; exit 1; }
  # shellcheck disable=SC1090
  . "$GT_API_CONFIG"
fi

: "${GT_API_BASE:?请先设置 GT_API_BASE（或设 GT_API_CONFIG 指向配置文件）}"
BASE="${GT_API_BASE%/}"
TOKEN_FILE="${GT_API_TOKEN_FILE:-./.gt-api-token}"

die()  { echo "错误：$*" >&2; exit 1; }
tmpf() { mktemp 2>/dev/null || echo "./.gt-tmp.$$"; }

# 登录并把 token 写入本地凭据文件，最后打印 token
login() {
  : "${GT_API_USER:?请先设置 GT_API_USER}"
  : "${GT_API_PASS:?请先设置 GT_API_PASS}"
  local resp tok
  resp=$(curl -sS -X POST "$BASE/auth/login" \
    -H 'Content-Type: application/json' \
    --data-raw "{\"username\":\"$GT_API_USER\",\"password\":\"$GT_API_PASS\"}")
  tok=$(printf '%s' "$resp" | sed -n 's/.*"token":"\([^" ]*\)".*/\1/p')
  [ -n "$tok" ] || die "登录失败：$resp"
  printf '%s' "$tok" > "$TOKEN_FILE"
  printf '%s' "$tok"
}

# 优先用已有 token；没有就登录（不做 refresh，refresh 会作废当前 token）
current_token() {
  if [ -s "$TOKEN_FILE" ]; then
    cat "$TOKEN_FILE"
  else
    login
  fi
}

req() { # req <METHOD> <PATH> [JSON]
  local method="$1" path="$2" body="${3:-}" tok
  tok=$(current_token)
  if [ -n "$body" ]; then
    curl -sS -X "$method" "$BASE$path" \
      -H "Authorization: Bearer $tok" \
      -H 'Content-Type: application/json' \
      --data-raw "$body"
  else
    curl -sS -X "$method" "$BASE$path" -H "Authorization: Bearer $tok"
  fi
}

smoke() {
  echo "== 1/3 健康检查（公开）"
  curl -sS "$BASE/system/health"; echo
  echo "== 2/3 登录"
  local tok; tok=$(login)
  echo "token 前缀：${tok:0:16}…（已写入 $TOKEN_FILE）"
  echo "== 3/3 我的账号与可管理站点"
  req GET /auth/me; echo
  echo "== 完成：能同时看到健康检查与站点列表，说明接入正常"
}

# 体检：链路 + 授权 + 契约 + 站点级连通（装好第一次跑、报障前先跑）
doctor() {
  local tok f ok=1
  tok=$(current_token)

  echo "== 1/5 服务健康（公开）"
  curl -sS "$BASE/system/health" | head -c 400; echo

  echo "== 2/5 账号与授权站点"
  f=$(tmpf); curl -sS -H "Authorization: Bearer $tok" "$BASE/auth/me" > "$f"
  head -c 600 "$f"; echo
  grep -q '"sites"' "$f" || { echo "  ! 未看到 sites 列表：该账号可能没有站点授权"; ok=0; }
  rm -f "$f"

  echo "== 3/5 契约指纹（openapi 是权威契约）"
  f=$(tmpf); curl -sS -o "$f" -w '   http=%{http_code} bytes=%{size_download}\n' "$BASE/system/openapi"
  sed -n 's/.*"version":"\([^"]*\)".*/   openapi version=\1/p' "$f" | head -1
  rm -f "$f"

  echo "== 4/5 区块契约（block-types）"
  f=$(tmpf); curl -sS -H "Authorization: Bearer $tok" "$BASE/system/block-types" > "$f"
  echo "   block_types=$(grep -o '"block_type"' "$f" | wc -l | tr -d ' ')"
  grep -q '"block_type"' "$f" || { echo "  ! block-types 为空：检查账号权限或契约版本"; ok=0; }
  rm -f "$f"

  echo "== 5/5 站点级连通（可选）"
  if [ -n "${GT_DOCTOR_SITE:-}" ]; then
    curl -sS -H "Authorization: Bearer $tok" "$BASE/sites/$GT_DOCTOR_SITE/health" | head -c 400; echo
  else
    echo "   （跳过；设 GT_DOCTOR_SITE=<site> 可体检某个站点）"
  fi

  echo ""
  if [ "$ok" = "1" ]; then echo "== 体检结论：正常（无阻断项）"; else echo "== 体检结论：有警告项（见上面的 !）"; fi
}

# 蓝图检查：本地强制 dry_run=1，只看计划不落库
check() {
  local file="${1:-}"
  [ -n "$file" ] || die "用法：gt-api.sh check <blueprint.json>"
  [ -f "$file" ] || die "文件不存在：$file"
  local tmp tok; tmp=$(tmpf)
  sed 's/"dry_run"[[:space:]]*:[[:space:]]*0/"dry_run": 1/' "$file" > "$tmp"
  tok=$(current_token)
  curl -sS -X POST "$BASE/sites/apply" \
    -H "Authorization: Bearer $tok" -H 'Content-Type: application/json' \
    --data-binary @"$tmp"
  rm -f "$tmp"
}

upload() { # upload <site> <file>
  [ -n "${1:-}" ] && [ -n "${2:-}" ] || die "用法：gt-api.sh upload <site> <file>"
  local tok; tok=$(current_token)
  curl -sS -X POST "$BASE/upload/image?site=$1" -H "Authorization: Bearer $tok" -F "file=@$2"
}

case "${1:-}" in
  login)  login; echo ;;
  get)    [ -n "${2:-}" ] || die "用法：gt-api.sh get <path>";  req GET  "$2" ;;
  post)   [ -n "${2:-}" ] || die "用法：gt-api.sh post <path> '<json>'"; req POST "$2" "${3:-}" ;;
  upload) upload "${2:-}" "${3:-}" ;;
  smoke)  smoke ;;
  doctor) doctor ;;
  check)  check "${2:-}" ;;
  *) die "用法：gt-api.sh smoke|doctor|check <blueprint.json>|login|get <path>|post <path> '<json>'|upload <site> <file>" ;;
esac
