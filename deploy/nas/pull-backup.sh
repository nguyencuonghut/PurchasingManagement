#!/bin/bash
# Chạy trên NAS bằng Task Scheduler, mỗi giờ:   timeout 10800 /volume1/scripts/pull-backup.sh
# Kéo db/ và uploads/ từ VPS, xác minh bản DB, kiểm độ mới, retention. Thoát mã khác 0 nếu có bất kỳ lỗi nào.
set -uo pipefail        # cố ý KHÔNG dùng set -e: mỗi bước tự ghi nhận lỗi để các bước sau vẫn chạy
umask 027

HERE=$(cd "$(dirname "$0")" && pwd)
. "$HERE/prune.sh"

VPS=${VPS:-nasbackup@VPS_HOST}
DST=${DST:-/volume1/purchasing-backup}
KEYDIR=${KEYDIR:-/volume1/scripts/.ssh}        # ngoài shared folder; thư mục 700, key 600
SSH_PORT=${SSH_PORT:-22}
PULL_UPLOADS=${PULL_UPLOADS:-1}                 # đặt 0 ở giai đoạn chỉ kéo DB (chưa cấu hình key uploads)
BWLIMIT=${BWLIMIT:-}                           # KB/s; chỉ đặt khi kéo uploads lần đầu (để trống = không giới hạn)
FRESH_MIN=${FRESH_MIN:-180}                    # cảnh báo nếu bản DB mới nhất cũ hơn 3 giờ
KEEP_HOURLY_MIN=${KEEP_HOURLY_MIN:-4320}       # 72 giờ: PHẢI >= cửa sổ giờ của VPS (48 giờ), xem mục 3.2
KEEP_DAILY_DAYS=${KEEP_DAILY_DAYS:-30}
KEEP_MONTHLY_DAYS=${KEEP_MONTHLY_DAYS:-365}
MIN_KEEP=${MIN_KEEP:-7}
DISK_WARN_PCT=${DISK_WARN_PCT:-85}

mkdir -p "$DST/db" "$DST/uploads" "$DST/logs" "$DST/state" || exit 1
LOG=$DST/logs/pull-$(date +%F).log
log()  { echo "$(date '+%F %T') $*" | tee -a "$LOG"; }
FAIL=0
fail() { log "LỖI: $*"; FAIL=1; }

# Khóa chống chạy chồng (không phụ thuộc flock, vì chưa chắc DSM có)
LOCKDIR=$DST/state/lock
if ! mkdir "$LOCKDIR" 2>/dev/null; then
  oldpid=$(cat "$LOCKDIR/pid" 2>/dev/null || true)
  if [ -n "$oldpid" ] && kill -0 "$oldpid" 2>/dev/null; then
    log "lần chạy trước (PID $oldpid) còn chạy, bỏ qua lần này"; exit 0
  fi
  log "khóa cũ (PID '$oldpid' không còn), xóa và chạy tiếp"
  rm -rf "$LOCKDIR"; mkdir "$LOCKDIR" || exit 1
fi
echo $$ > "$LOCKDIR/pid"
trap 'rm -rf "$LOCKDIR"' EXIT

# Khi bị dừng (timeout, tắt task): kết thúc rsync con cho gọn, để phần tải dở được giữ trong .rsync-partial
RSYNC_PID=""
on_term() {
  log "nhận tín hiệu dừng, kết thúc rsync"
  if [ -n "$RSYNC_PID" ]; then kill "$RSYNC_PID" 2>/dev/null; wait "$RSYNC_PID" 2>/dev/null; fi
  exit 143
}
trap on_term TERM INT HUP

ssh_cmd() {
  echo "ssh -p $SSH_PORT -i $KEYDIR/$1 -o IdentitiesOnly=yes -o BatchMode=yes -o StrictHostKeyChecking=yes -o UserKnownHostsFile=$KEYDIR/known_hosts -o ConnectTimeout=30 -o ServerAliveInterval=30 -o ServerAliveCountMax=4"
}

# pull <tên> <key> <thư-mục-đích> [tùy chọn rsync thêm...]
# rsync mã 24 (file biến mất giữa chừng) là bình thường, không phải lỗi.
pull() {
  local name=$1 key=$2 dest=$3; shift 3
  rsync -rt --no-perms --no-owner --no-group --partial-dir=.rsync-partial --timeout=300 \
        "$@" -e "$(ssh_cmd "$key")" "$VPS:/" "$dest/" >> "$LOG" 2>&1 &
  RSYNC_PID=$!
  wait "$RSYNC_PID"; local rc=$?
  RSYNC_PID=""
  case $rc in
    0|24) log "kéo $name xong (rsync mã $rc)";;
    *)    fail "rsync $name thất bại, mã $rc (xem $LOG)";;
  esac
}

# 1. DB zip. Bản đã có thì bỏ qua; file đang ghi dở (.part) và .ok do VPS gửi thì không lấy;
#    bản đã bị cách ly thì không kéo lại.
touch "$DST/state/bad-exclude.list"
pull db id_db "$DST/db" --ignore-existing --exclude='*.part' --exclude='*.ok' --exclude-from="$DST/state/bad-exclude.list" ${BWLIMIT:+--bwlimit=$BWLIMIT}

# 2. Uploads: mirror, KHÔNG dùng --delete
if [ "$PULL_UPLOADS" = 1 ]; then
  pull uploads id_uploads "$DST/uploads" ${BWLIMIT:+--bwlimit=$BWLIMIT}
else
  log "bỏ qua uploads (PULL_UPLOADS=0)"
fi

# 3. Xác minh bản DB chưa có .ok (.ok chỉ do NAS tạo)
# Kiểm nội dung zip: dùng unzip nếu có; DSM không có sẵn unzip thì dùng python3; không có cả hai thì chỉ kiểm sha256.
ZIPCHECK=${ZIPCHECK:-auto}        # auto | unzip | python | none
if [ "$ZIPCHECK" = auto ]; then
  if command -v unzip > /dev/null 2>&1; then ZIPCHECK=unzip
  elif command -v python3 > /dev/null 2>&1; then ZIPCHECK=python
  else ZIPCHECK=none; fi
fi
[ "$ZIPCHECK" != none ] || log "CẢNH BÁO: NAS không có unzip lẫn python3, chỉ kiểm sha256, không kiểm nội dung zip"
check_zip() {
  case $ZIPCHECK in
    unzip)
      unzip -tq -- "$1" > /dev/null 2>&1 &&
        unzip -p -- "$1" database.sql 2> /dev/null | tail -n 1 | grep -q -- '-- Dump completed'
      ;;
    python)
      python3 - "$1" > /dev/null 2>&1 <<'PY'
import sys, zipfile
with zipfile.ZipFile(sys.argv[1]) as z:
    if z.testzip() is not None or "database.sql" not in z.namelist():
        sys.exit(1)
    tail = b""
    with z.open("database.sql") as f:
        while True:
            chunk = f.read(1 << 20)
            if not chunk:
                break
            tail = (tail + chunk)[-4096:]
lines = [l for l in tail.splitlines() if l.strip()]
sys.exit(0 if lines and b"-- Dump completed" in lines[-1] else 1)
PY
      ;;
    *) return 0 ;;
  esac
}
cd "$DST/db" || { fail "không vào được $DST/db"; exit 1; }
for z in db_*.zip; do
  [ -e "$z" ] || continue
  [ -e "$z.ok" ] && continue
  if [ ! -e "$z.sha256" ]; then
    a=$(age_min "$z")
    [ "$a" -gt 60 ] && fail "$z chưa có .sha256 sau $a phút (dump trên VPS dừng giữa chừng?)"
    continue
  fi
  if sha256sum -c "$z.sha256" > /dev/null 2>&1 && check_zip "$z"; then
    touch "$z.ok"; log "đã xác minh $z"
  else
    fail "bản hỏng, đã cách ly: $z"
    mkdir -p "$DST/quarantine"
    mv -f -- "$z" "$z.sha256" "$DST/quarantine/"
    printf '/%s\n/%s\n' "$z" "$z.sha256" >> "$DST/state/bad-exclude.list"
  fi
done

# 3b. Mỗi ngày kiểm lại sha256 các bản đã .ok (phát hiện bản hỏng ngầm trên đĩa NAS).
#     Bản hỏng được cách ly nhưng KHÔNG đưa vào danh sách loại trừ, nên nếu VPS còn bản tốt thì sẽ được kéo lại.
today=$(date +%F)
if [ "$(cat "$DST/state/last-reverify" 2>/dev/null)" != "$today" ]; then
  for z in db_*.zip; do
    [ -e "$z.ok" ] || continue
    if ! sha256sum -c "$z.sha256" > /dev/null 2>&1; then
      fail "bản đã xác minh nay bị hỏng trên NAS, đã cách ly: $z"
      mkdir -p "$DST/quarantine"
      mv -f -- "$z" "$DST/quarantine/"
      mv -f -- "$z.sha256" "$z.ok" "$DST/quarantine/" 2> /dev/null
    fi
  done
  echo "$today" > "$DST/state/last-reverify"
fi

# 4. Độ mới: chỉ tính bản ĐÃ xác minh, đo theo mtime của zip (rsync -t giữ giờ tạo trên VPS)
newest=$(ls -1 db_*.zip.ok 2>/dev/null | sort | tail -n 1)
if [ -z "$newest" ]; then
  fail "chưa có bản DB nào được xác minh"
else
  nz=${newest%.ok}; a=$(age_min "$nz")
  if [ "$a" -lt -5 ]; then fail "mtime của $nz nằm ở tương lai ($a phút)"
  elif [ "$a" -gt "$FRESH_MIN" ]; then fail "bản DB mới nhất ($nz) đã $a phút tuổi, ngưỡng $FRESH_MIN"; fi
fi

# 5. Retention (chỉ xét bản đã xác minh) + dọn log + kiểm dung lượng NAS
prune_tiered "$DST/db" .ok "$KEEP_HOURLY_MIN" "$KEEP_DAILY_DAYS" "$KEEP_MONTHLY_DAYS" "$MIN_KEEP"
find "$DST/logs" -name 'pull-*.log' -mtime +60 -delete 2>/dev/null
used=$(df -P "$DST" | awk 'NR==2 {gsub("%","",$5); print $5}')
[ "${used:-0}" -ge "$DISK_WARN_PCT" ] && fail "volume NAS đã dùng ${used}% (ngưỡng $DISK_WARN_PCT%)"

printf '%s FAIL=%s bản-DB-mới-nhất=%s\n' "$(date '+%F %T')" "$FAIL" "${nz:-không có}" > "$DST/logs/last-run.txt"
exit $FAIL
