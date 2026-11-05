#!/bin/bash
# Chạy trên VPS bằng cron của root, mỗi 30 phút. Canh: (1) dump có mới không, (2) NAS có còn kéo không, (3) đĩa.
# Mỗi loại cảnh báo gửi tối đa 1 mail mỗi SPAM_MIN phút; hết lỗi thì tự reset.
set -uo pipefail

HERE=$(cd "$(dirname "$0")" && pwd)
. "$HERE/prune.sh"

BASE=${BASE:-/var/backups/purchasing}
OUT=$BASE/ready
HB=${HB:-/var/lib/nasbackup-hb}
AK=${AK:-/home/nasbackup/.ssh/authorized_keys}
MAX_MIN=${MAX_MIN:-180}
MIN_FREE_MB=${MIN_FREE_MB:-1024}
SPAM_MIN=${SPAM_MIN:-360}
NOTIFY=${NOTIFY:-$HERE/notify.sh}
STATE=$BASE/.watchdog
mkdir -p "$STATE"

# alert <loại> <nội dung>   |   ok <loại>
alert() {
  local stamp=$STATE/$1
  echo "CẢNH BÁO [$1] $2"
  if [ -e "$stamp" ] && [ "$(age_min "$stamp")" -lt "$SPAM_MIN" ]; then return; fi
  # Chỉ đánh dấu "đã báo" khi gửi mail thành công; gửi lỗi thì lần chạy sau thử lại
  "$NOTIFY" "Backup: $1 trên $(hostname)" "$2" && : > "$stamp"
}
ok() { rm -f "$STATE/$1"; }

# 1. Bản dump đã hoàn tất (có .sha256) mới nhất
newest=$(ls -1 "$OUT"/db_*.zip.sha256 2>/dev/null | sort | tail -n 1)
if [ -z "$newest" ]; then
  alert dump "Không có bản dump hoàn tất nào trong $OUT"
else
  a=$(age_min "${newest%.sha256}")
  if [ "$a" -gt "$MAX_MIN" ]; then alert dump "Bản dump mới nhất đã $a phút tuổi (ngưỡng $MAX_MIN)"; else ok dump; fi
fi

# 2. NAS còn kéo không (heartbeat do nas-pull-wrapper ghi). Key `db` luôn được canh; key `up` (uploads, Slice 3)
#    chỉ được canh khi đã có dòng của nó trong authorized_keys, để giai đoạn chỉ-DB không báo nhầm.
for k in db up; do
  if [ "$k" = up ] && ! grep -q 'nas-pull-wrapper up ' "$AK" 2> /dev/null; then ok "nas-$k"; continue; fi
  if [ ! -e "$HB/$k" ]; then
    alert "nas-$k" "Chưa có heartbeat '$k': NAS chưa từng kết nối bằng key này"
  else
    a=$(age_min "$HB/$k")
    if [ "$a" -gt "$MAX_MIN" ]; then alert "nas-$k" "NAS không kéo '$k' đã $a phút (ngưỡng $MAX_MIN)"; else ok "nas-$k"; fi
  fi
done

# 3. Đĩa
avail=$(df --output=avail -m "$BASE" | tail -n 1 | tr -d ' ')
if [ "$avail" -lt "$MIN_FREE_MB" ]; then alert disk "Đĩa VPS còn ${avail}MB (< ${MIN_FREE_MB}MB)"; else ok disk; fi
