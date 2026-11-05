#!/bin/bash
# Hàm dùng chung cho VPS và NAS. Dùng bằng: . prune.sh  (không chạy trực tiếp)

# Tuổi của file, tính bằng phút (theo mtime).
age_min() { echo $(( ( $(date +%s) - $(stat -c %Y -- "$1") ) / 60 )); }

# prune_tiered DIR HẬU_TỐ_XÁC_MINH GIỮ_GIỜ_PHÚT GIỮ_NGÀY GIỮ_THÁNG_NGÀY GIỮ_TỐI_THIỂU
# Chỉ xét bản đã xác minh (có file <zip><hậu tố>: ".sha256" trên VPS, ".ok" trên NAS). Giữ:
#   - mọi bản trong GIỮ_GIỜ_PHÚT phút gần nhất
#   - bản mới nhất của mỗi ngày, trong GIỮ_NGÀY ngày
#   - bản mới nhất của mỗi tháng, trong GIỮ_THÁNG_NGÀY ngày
#   - GIỮ_TỐI_THIỂU bản mới nhất, bất kể tuổi
prune_tiered() {
  local dir=$1 oks=$2 hmin=$3 ddays=$4 mdays=$5 minkeep=$6
  local -A seen_day=() seen_month=()
  local n=0 f base day month age keep list
  list=$(cd "$dir" && for z in db_*.zip; do [ -e "$z" ] && [ -e "$z$oks" ] && echo "$z"; done | sort -r)
  while IFS= read -r f; do
    [ -n "$f" ] || continue
    n=$((n + 1))
    base=${f#db_}; base=${base%.zip}; day=${base%%_*}; month=${day%-*}
    age=$(age_min "$dir/$f")
    keep=0
    [ "$n" -le "$minkeep" ] && keep=1
    [ "$age" -le "$hmin" ] && keep=1
    if [ -z "${seen_day[$day]:-}" ]; then
      seen_day[$day]=1
      [ "$age" -le $((ddays * 1440)) ] && keep=1
    fi
    if [ -z "${seen_month[$month]:-}" ]; then
      seen_month[$month]=1
      [ "$age" -le $((mdays * 1440)) ] && keep=1
    fi
    if [ "$keep" -eq 0 ]; then
      rm -f -- "$dir/$f" "$dir/$f.sha256" "$dir/$f.ok"
    fi
  done <<< "$list"
}
