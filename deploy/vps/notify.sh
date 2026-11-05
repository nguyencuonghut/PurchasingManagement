#!/bin/bash
# notify.sh <chủ đề> <nội dung>
# Gửi mail cảnh báo bằng curl, đọc cấu hình SMTP trực tiếp từ .env của app (MAIL_HOST, MAIL_PORT, MAIL_USERNAME,
# MAIL_PASSWORD, MAIL_FROM_ADDRESS, MAIL_ENCRYPTION hoặc MAIL_SCHEME). Không cần PHP/Laravel, không cài thêm gói.
# Người nhận khai báo trong notify.conf cạnh file này, ví dụ:   ALERT_TO="a@honghafeed.com.vn, b@honghafeed.com.vn"
# Biến tùy chọn: ENV_FILE, NOTIFY_TLS (reqd mặc định | try | none), NOTIFY_CURL_OPTS (ví dụ --cacert file khi dùng chứng chỉ riêng).
# Hỗ trợ dạng giá trị .env: KEY=abc, KEY="a b", KEY='a b', KEY=abc # ghi chú. Không hỗ trợ nội suy ${VAR}.
set -uo pipefail
HERE=$(cd "$(dirname "$0")" && pwd)
[ -f "$HERE/notify.conf" ] && . "$HERE/notify.conf"
ENV_FILE=${ENV_FILE:-/var/www/PurchasingManagement/.env}
ALERT_TO=${ALERT_TO:-}
NOTIFY_TLS=${NOTIFY_TLS:-reqd}
NOTIFY_CURL_OPTS=${NOTIFY_CURL_OPTS:-}
subject=${1:-(không có chủ đề)}
body=${2:-}

# Luôn ghi lại cục bộ, kể cả khi gửi mail thất bại
logger -t purchasing-backup -- "$subject: $body" 2> /dev/null || true
echo "CẢNH BÁO: $subject: $body" >&2

die() { echo "notify.sh: $*" >&2; exit 1; }

env_get() {   # env_get KEY: in giá trị đã bỏ nháy; rỗng nếu không có
  local line v
  line=$(grep -m1 -E "^[[:space:]]*(export[[:space:]]+)?$1=" "$ENV_FILE" 2> /dev/null) || return 0
  v=${line#*=}
  v=$(printf '%s' "$v" | sed -E 's/^[[:space:]]+//')
  case $v in
    \"*) printf '%s' "$v" | sed -E 's/^"(.*)"[[:space:]]*(#.*)?$/\1/; s/\\"/"/g; s/\\\\/\\/g' ;;
    \'*) printf '%s' "$v" | sed -E "s/^'(.*)'[[:space:]]*(#.*)?\$/\\1/" ;;
    *)   printf '%s' "$v" | sed -E 's/[[:space:]]+#.*$//; s/[[:space:]]+$//' ;;
  esac
}
esc() { printf '%s' "$1" | sed -e 's/\\/\\\\/g' -e 's/"/\\"/g'; }   # để đưa vào file cấu hình của curl

[ -n "$ALERT_TO" ] || die "chưa đặt ALERT_TO (người nhận) trong $HERE/notify.conf"
[ -r "$ENV_FILE" ] || die "không đọc được $ENV_FILE"
mailer=$(env_get MAIL_MAILER)
[ -z "$mailer" ] || [ "$mailer" = smtp ] || die "MAIL_MAILER=$mailer, script chỉ hỗ trợ smtp"

smtp_host=$(env_get MAIL_HOST); smtp_port=$(env_get MAIL_PORT); smtp_port=${smtp_port:-587}
smtp_user=$(env_get MAIL_USERNAME); smtp_pass=$(env_get MAIL_PASSWORD)
from=$(env_get MAIL_FROM_ADDRESS); enc=$(env_get MAIL_ENCRYPTION); scheme=$(env_get MAIL_SCHEME)
[ "$smtp_user" = null ] && smtp_user=""
[ "$smtp_pass" = null ] && smtp_pass=""
[ -n "$from" ] || from=$smtp_user
[ -n "$smtp_host" ] || die "thiếu MAIL_HOST trong $ENV_FILE"
case $from in *@*) ;; *) die "thiếu MAIL_FROM_ADDRESS hợp lệ" ;; esac

tls=()
if [ "$scheme" = smtps ] || [ "$enc" = ssl ] || [ "$smtp_port" = 465 ]; then
  url=smtps://$smtp_host:$smtp_port            # TLS ngay từ đầu kết nối (cổng 465)
else
  url=smtp://$smtp_host:$smtp_port             # STARTTLS (cổng 587)
  case $NOTIFY_TLS in
    reqd) tls=(--ssl-reqd) ;;
    try)  tls=(--ssl) ;;
    *)    tls=() ;;
  esac
fi

rcpt=()
for r in $(printf '%s' "$ALERT_TO" | tr ',;' '  '); do rcpt+=(--mail-rcpt "$r"); done
[ "${#rcpt[@]}" -gt 0 ] || die "ALERT_TO rỗng"

# Chủ đề và nội dung mã hóa base64 để giữ nguyên tiếng Việt qua mọi máy chủ mail.
# Cả thư ghi sẵn bằng CRLF, nên KHÔNG dùng `curl --crlf`. Trên VPS thật (curl 8.5, Ubuntu 24.04) thư gửi kèm --crlf
# có chủ đề nhưng nội dung trống; nghi nguyên nhân: curl đổi MỌI LF thành CRLF kể cả LF đã có CR (thành CR CR LF),
# làm mất ranh giới header/nội dung. Ghi sẵn CRLF thì không phụ thuộc cách curl xử lý.
host=$(hostname)
msg=$(mktemp); trap 'rm -f "$msg"' EXIT
{
  printf 'From: Purchasing Backup <%s>\r\n' "$from"
  printf 'To: %s\r\n' "$ALERT_TO"
  printf 'Subject: =?UTF-8?B?%s?=\r\n' "$(printf '%s' "[Purchasing backup] $subject" | base64 -w0)"
  printf 'Date: %s\r\n' "$(date -R)"
  printf 'Message-ID: <%s.%s@%s>\r\n' "$(date +%s)" "$$" "$host"
  printf 'MIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: base64\r\n\r\n'
  printf 'Máy chủ: %s\nThời gian: %s\n\n%s\n' "$host" "$(date '+%F %T')" "$body" | base64 -w 76 | sed 's/$/\r/'
} > "$msg"

run_curl() {
  # shellcheck disable=SC2086
  curl --silent --show-error --connect-timeout 20 --max-time 60 $NOTIFY_CURL_OPTS \
       "${tls[@]}" --url "$url" --mail-from "$from" "${rcpt[@]}" -T "$msg" "$@"
}
if [ -n "$smtp_user" ]; then
  # Mật khẩu đi qua stdin (-K -), không xuất hiện trên dòng lệnh / trong `ps`
  printf 'user = "%s:%s"\n' "$(esc "$smtp_user")" "$(esc "$smtp_pass")" | run_curl -K -
else
  run_curl
fi
rc=$?
[ "$rc" -eq 0 ] || echo "notify.sh: gửi mail thất bại (curl mã $rc)" >&2
exit "$rc"
