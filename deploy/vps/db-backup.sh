#!/bin/bash
# Chạy trên VPS bằng cron của root, mỗi giờ. Tạo db_<thời-gian>.zip (database.sql + .env) theo hợp đồng mục 3.1.
set -euo pipefail
umask 027

HERE=$(cd "$(dirname "$0")" && pwd)
. "$HERE/prune.sh"

APP=${APP:-/var/www/PurchasingManagement}
BASE=${BASE:-/var/backups/purchasing}
OUT=$BASE/ready
CNF=${CNF:-/root/.my-backup.cnf}          # [client] user=backup / password=... (chmod 600)
DB=${DB:-purchasing_management}
MYSQLDUMP=${MYSQLDUMP:-mysqldump}
DUMP_OPTS=${DUMP_OPTS:---single-transaction --routines --triggers --events --no-tablespaces --default-character-set=utf8mb4}
MIN_FREE_MB=${MIN_FREE_MB:-1024}
KEEP_HOURLY_MIN=${KEEP_HOURLY_MIN:-2880}  # giữ mọi bản trong 48 giờ
KEEP_DAILY_DAYS=${KEEP_DAILY_DAYS:-14}    # rồi giữ bản cuối ngày trong 14 ngày
NOTIFY=${NOTIFY:-$HERE/notify.sh}

work=""
fail() { echo "LỖI: $*" >&2; exit 1; }
on_exit() {
  local rc=$?
  [ -n "$work" ] && rm -rf "$work"
  if [ "$rc" -ne 0 ]; then
    "$NOTIFY" "Dump DB lỗi trên $(hostname)" "db-backup.sh thoát mã $rc lúc $(date '+%F %T'). Xem log của cron."
  fi
}
trap on_exit EXIT

[ -d "$OUT" ] || fail "$OUT chưa có (tạo một lần: install -d -m 2750 -o root -g nasbackup $OUT)"
exec 9>"$BASE/.lock"
flock -n 9 || { echo "Lần chạy trước còn chạy, bỏ qua"; trap - EXIT; exit 0; }

avail=$(df --output=avail -m "$OUT" | tail -n 1 | tr -d ' ')
[ "$avail" -ge "$MIN_FREE_MB" ] || fail "đĩa trống ${avail}MB, cần tối thiểu ${MIN_FREE_MB}MB"

name=db_$(date +%F_%H-%M-%S)
work=$(mktemp -d "$BASE/.work.XXXXXX")

# 1. Dump. Lỗi mysqldump (mã khác 0) làm script dừng nhờ set -e.
# shellcheck disable=SC2086
"$MYSQLDUMP" --defaults-extra-file="$CNF" $DUMP_OPTS "$DB" > "$work/database.sql"
tail -n 1 "$work/database.sql" | grep -q -- '-- Dump completed' || fail "database.sql thiếu dòng '-- Dump completed' (dump bị cụt)"
size=$(stat -c %s "$work/database.sql")
[ "$size" -ge 10240 ] || fail "database.sql chỉ ${size} byte, quá nhỏ"
if [ -f "$BASE/.last_dump_size" ]; then
  prev=$(cat "$BASE/.last_dump_size")
  if [ "$size" -lt $((prev / 2)) ]; then
    "$NOTIFY" "Dump DB nhỏ bất thường" "database.sql còn ${size} byte, bản trước ${prev} byte. Vẫn lưu bản này, hãy kiểm tra."
  fi
fi
echo "$size" > "$BASE/.last_dump_size"

# 2. .env + đóng gói + tự kiểm
[ -f "$APP/.env" ] || fail "không thấy $APP/.env"
cp "$APP/.env" "$work/.env"
( cd "$work" && zip -q -9 "$name.zip" database.sql .env )
unzip -tq "$work/$name.zip" >/dev/null || fail "zip vừa tạo không qua unzip -t"
unzip -p "$work/$name.zip" database.sql | tail -n 1 | grep -q -- '-- Dump completed' || fail "database.sql trong zip bị cụt"

# 3. Công bố theo đúng thứ tự hợp đồng: zip.part -> zip -> sha256.part -> sha256 (sha256 ghi sau cùng)
cp "$work/$name.zip" "$OUT/$name.zip.part"
mv "$OUT/$name.zip.part" "$OUT/$name.zip"
( cd "$OUT" && sha256sum "$name.zip" > "$name.zip.sha256.part" && mv "$name.zip.sha256.part" "$name.zip.sha256" )
echo "$(date '+%F %T') OK $name.zip (${size} byte SQL)"

# 4. Dọn: file .part mồ côi quá 60 phút, rồi retention
find "$OUT" -maxdepth 1 -name '*.part' -mmin +60 -delete
prune_tiered "$OUT" .sha256 "$KEEP_HOURLY_MIN" "$KEEP_DAILY_DAYS" 0 3
