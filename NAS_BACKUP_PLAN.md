# Kế hoạch triển khai: Backup về NAS Synology (NAS kéo)

> Trạng thái: **kế hoạch; script ở phụ lục đã chạy thử cục bộ, chưa chạy trên VPS và NAS thật.**
> Cập nhật lần cuối: 2026-11-04 (sau phiên review phản biện và kiểm tra trực tiếp production).
> Cột "Trạng thái" trong các bảng: **Đã chốt** = bạn đã quyết định; **Mặc định đề xuất** = tôi chọn tạm, chưa được duyệt.

## 0. Hiện trạng production (kiểm tra 2026-11-04)

**Không có bản backup nào dùng được.** Chuỗi lỗi hiện tại:

| Điều quan sát | Bằng chứng |
|---|---|
| Config 1 (DB + `.env`, 18:00 hằng ngày) ghi `success` 1/11, 2/11 và chạy tay 3/11, mỗi lần 1–3 giây, nhưng **không có file nào trên Google Drive** | `backup_logs` #775, #777, #778. Code ghi `success` kể cả khi upload Drive lỗi (`GoogleDriveService::uploadFile` nuốt exception và trả `null`) và luôn xóa zip ([AutoBackupService.php:108-110](app/Services/AutoBackupService.php#L108-L110)) |
| Config 2 (DB + `.env` + uploads, 11:45) ghi `success` 1/11 và 2/11, mỗi lần khoảng 1 phút 50 giây | `backup_logs` #774, #776. Zip 1,8 GB tạo được khi chạy bằng scheduler (CLI), nhưng cũng không tới được Drive |
| **Mọi lần chạy bằng web đều chết giữa lúc zip**: config 2 lúc 10:22 ngày 3/11 và ba lần nút "Backup thủ công" sáng 4/11 | Log #779 kẹt `running` mãi, không có dòng lỗi. Log web ghi `original_memory_limit: 128M`, CLI là `-1` |
| Lần 10:48:34 là lỗi khác: **hai request cùng một giây** dùng chung thư mục tạm, chạy đua nhau | `laravel.log`: hai dòng "Starting backup process" cùng giây, rồi `mkdir(): File exists`, `copy(): No such file`, rồi bước dọn dẹp cũng ném lỗi |
| Mỗi lần chết để lại rác không ai dọn: **khoảng 9 GB** trong `storage/app/backups` (3 thư mục tạm × 1,8 GB + 3 file `.zip.xxxxxx` ~1,2 GB) | `ls -la`, `du -sh`. Đĩa `/`: 40 GB, đã dùng 28 GB, trống 10 GB |

| Dữ kiện | Giá trị |
|---|---|
| Uploads thực tế | `storage/app/public/supplier_reports` 1,6 GB và `storage/app/public/proposal_files` 226 MB. **Không còn thư mục nào khác** trong `public`. `storage/app/private` chỉ 8 KB (rỗng) |
| `database.sql` | 5,3 MB, 17 bảng (dump cứu hộ ngày 4/11 đã kiểm: số bảng khớp, có dòng `-- Dump completed`) |
| Queue worker | Đang chạy: `queue:work --sleep=3 --tries=3 --max-time=3600` (không có `--timeout`, mặc định 60 giây; `retry_after` là 90 giây) |
| Scheduler | Cron `schedule:run` chạy mỗi phút (log "Auto backup command started" mỗi phút) |
| PHP | User `www-data`. CLI: `memory_limit=-1`, `max_execution_time=0` (CLI luôn báo 0). Web: `memory_limit=128M`. `disable_functions` rỗng |
| Tài khoản DB của app | `root` (nên dùng user riêng chỉ-đọc cho việc dump, xem Slice 1) |
| Hạ tầng VPS | Ubuntu 24.04.3 LTS; **Apache2** (không phải nginx) + **MariaDB 10.11.13** (không phải MySQL) + Supervisor. `config:cache` **không** bật. `APP_TIMEZONE=Asia/Ho_Chi_Minh`. Có `rrsync`, `unzip` và `curl`; **chưa có `zip`**. Mọi bảng đều InnoDB. SMTP của app: `mail.honghafeed.com.vn:587` (STARTTLS), người gửi `no-reply@honghafeed.com.vn` |
| Chưa biết | Toàn bộ phía NAS (khối lệnh kiểm tra NAS đã lỡ chạy trên VPS), giới hạn thời gian của PHP web (ba lần chết đều cách lúc bắt đầu request khoảng 90 giây) |

### 0.1. Việc làm ngay (trước mọi slice)

- [ ] Copy `/root/rescue/database.sql.gz` (sha256 `6eb196d7…dc0792`), `database.sql` và `.env` ra khỏi VPS, so lại sha256. **Bản trong `/root/rescue` chưa phải backup vì còn nằm trên chính VPS.** Copy xong thì xóa `/root/rescue` (có `.env`).
- [ ] Dọn rác sau khi chắc không còn tiến trình backup nào (`pgrep -af 'artisan|zip'` chỉ thấy queue worker):
  ```bash
  cd /var/www/PurchasingManagement/storage/app/backups
  ls -la
  rm -rf auto_backup_2_2026-11-03_10-22-21 backup_2026-11-04_10-45-44 backup_2026-11-04_10-47-06 backup_2026-11-04_10-48-34 *.zip.*
  df -h /
  ```
- [ ] (Tùy chọn) Tắt hai config cũ (`is_active = 0`) cho tới khi Slice 1 chạy: chúng không tạo ra bản backup nào, chỉ tốn đĩa và gửi mail "thành công" giả. Lưu ý chạy tay một config còn làm dời lịch tự động: chạy tay config 1 lúc 10:16 ngày 3/11 đã đẩy `next_run_at` sang 18:00 ngày 4/11 và bỏ lượt 18:00 ngày 3/11.
- [ ] Đánh dấu log #779 (kẹt `running`) là `failed`, để trang backup không hiện sai.

## 1. Mục tiêu

- Backup tự động DB, `.env` và file upload (ảnh, PDF, Excel) từ VPS production (Viettel) về NAS Synology DS918+ (DSM 7.1.1, Btrfs, còn nhiều dung lượng).
- Thay Google Drive (token cá nhân hay hết hạn, và hiện đang im lặng thất bại).
- **RPO của DB: tối đa 1 giờ.** Uploads: tối đa 1 giờ. Bản trên ổ cứng rời: tối đa 7 ngày (đổi ổ hằng tuần). **RTO: chưa chốt** (câu hỏi mở số 2, mục 8).
- Không mở cổng NAS ra internet, không dùng VPN hay dịch vụ bên thứ ba.
- Một người vận hành. **Mọi lỗi phải tự báo chủ động**, không dựa vào việc người vận hành nhớ kiểm tra.

**Không nằm trong phạm vi:** đa đích backup, restore tự động trong app.
**Rủi ro đã chấp nhận (đã chốt):** không mã hóa nội dung backup, kể cả `.env` và ổ cứng rời. Mất ổ cứng rời hoặc NAS bị xâm nhập đồng nghĩa lộ toàn bộ DB, uploads và bí mật của production (APP_KEY, mật khẩu MySQL, cấu hình mail). Nếu xảy ra, phải đổi ngay mật khẩu DB, APP_KEY và mật khẩu mail.

## 2. Quyết định

| # | Quyết định | Lý do | Trạng thái |
|---|---|---|---|
| 1 | **NAS chủ động kéo** từ VPS bằng `rsync` qua SSH cổng 22 | NAS sau tường lửa chỉ cần đi ra; VPS không có đường vào NAS. Lưu ý: NAS vẫn nhận dữ liệu từ máy không tin cậy, nên rsync chạy với quyền hạn chế (`-rt --no-perms --no-owner --no-group`, không `--delete`, không theo symlink) | Đã chốt |
| 2 | Uploads **không nén**, NAS rsync thẳng thư mục, không `--delete` | Ảnh/PDF/xlsx vốn đã nén; rsync chỉ chuyển phần mới | Đã chốt |
| 3 | **Giai đoạn đầu: script bash độc lập trên VPS** (cron của root, mỗi giờ) tạo zip DB + `.env`. Vai trò của app trong việc tạo backup (Slice 4) **chưa chốt**, xem câu hỏi mở số 1 | Đường tạo backup trong app đã hỏng nhiều kiểu (mục 0, Slice 4); script độc lập không phụ thuộc scheduler, queue, deploy hay giới hạn PHP, dễ kiểm thử | Mặc định đề xuất |
| 4 | Lịch sử phiên bản uploads bằng **Btrfs snapshot** hằng ngày (giữ 30 ngày) trên NAS | rsync ghi đè file đổi; snapshot giữ bản cũ. Giới hạn: file tạo và sửa trong cùng ngày không có bản cũ trong snapshot | Đã chốt |
| 5 | **RPO của DB 1 giờ**: dump mỗi giờ, NAS kéo mỗi giờ | DB chỉ 5,3 MB, dump dưới 1 giây | **Đã chốt** |
| 6 | Retention **theo tầng**, chỉ tính bản đã xác minh: VPS giữ 48 giờ + 14 ngày; NAS giữ 72 giờ + 30 ngày + 12 tháng, tối thiểu 7 bản (mục 3.2) | Thay cho "giữ 7 bản, xóa sau 60 ngày": với dump mỗi giờ, 7 bản chỉ phủ 7 tiếng | Mặc định đề xuất (số cụ thể) |
| 7 | **Không mã hóa** backup (kể cả `.env` và ổ rời) | Giữ đơn giản; chấp nhận rủi ro ở mục 1 | **Đã chốt** |
| 8 | **VPS tự canh NAS** bằng heartbeat (mục 3.3) | Cảnh báo nằm hoàn toàn trên NAS thì NAS tắt hay treo là im lặng; hệ thống cũ vừa im lặng hỏng nhiều ngày | **Đã chốt** |
| 9 | **Nút "Backup thủ công" trong app chỉ tải DB + `.env`** (vài MB, vài giây) | Gói 1,8 GB uploads trong request web là nguyên nhân chết 4 lần; uploads đã có trên NAS | **Đã chốt** |
| 10 | Hai key SSH riêng (DB và uploads), mỗi key `rrsync -ro` một thư mục | Mỗi key chỉ thấy đúng thư mục của nó. Đây chỉ giảm nhầm cấu hình, **không** bảo vệ `.env` khỏi NAS vì cả hai key cùng nằm trên NAS | Đã chốt |
| 11 | Bản backup nằm trong phạm vi copy ra ổ cứng rời hằng ngày | Giữ chuỗi: VPS, NAS, ổ cứng offline ở nơi khác | Đã chốt |
| 12 | **Thứ tự: DB và restore drill trước, uploads sau** | Hiện không có backup nào dùng được; DB là dữ liệu không thay thế được, nhỏ, nhanh và dễ kiểm chứng; uploads lớn, chậm, và rủi ro cho VPS | Mặc định đề xuất (suy ra từ Câu 1) |

## 3. Kiến trúc

```
VPS (production)                                          NAS (sau tường lửa)
┌────────────────────────────────────┐  SSH :22 (NAS gọi ra)  ┌─────────────────────────────────┐
│ cron root, mỗi giờ: db-backup.sh   │ <──────────────────────│ DSM Task Scheduler (mỗi giờ):   │
│  → /var/backups/purchasing/ready/  │   key "db" (rrsync -ro)│  1. kéo ready/ → db/            │
│ storage/app/public (uploads)       │   key "up" (rrsync -ro)│  2. kéo uploads → uploads/      │
│                                    │                        │  3. xác minh, cách ly bản hỏng  │
│ nas-pull-wrapper: mỗi lần NAS kết  │                        │  4. kiểm độ mới, retention      │
│  nối thì ghi heartbeat             │                        │ Btrfs snapshot hằng ngày        │
│ cron root, 30 phút: watchdog.sh    │                        └───────────────┬─────────────────┘
│  → mail nếu dump cũ / NAS im >3h   │                                        │ copy hằng ngày
└────────────────────────────────────┘                                        ▼
                                                                  Ổ cứng rời (đổi hằng tuần)
```

### 3.1. Hợp đồng giữa VPS và NAS

Giao diện duy nhất giữa hai phía. Giữ ổn định thì hai bên sửa độc lập được. Bất kỳ thứ gì tạo ra file theo hợp đồng này (script bash, hoặc app nếu sau này được giao việc) đều phải tuân thủ.

**VPS: `/var/backups/purchasing/ready/`** (ngoài web root)

| File | Ý nghĩa |
|---|---|
| `db_{YYYY-MM-DD_HH-MM-SS}.zip` | Chứa `database.sql` (kết thúc bằng dòng `-- Dump completed`) và `.env`. Giờ theo múi giờ hệ điều hành của VPS |
| `db_….zip.sha256` | Nội dung `<hash>  <tên file>`. **Ghi sau cùng**, nên là dấu hiệu bản đã hoàn tất |
| `*.part` | Đang ghi, NAS bỏ qua |

Thứ tự ghi: `zip.part` → rename thành `.zip` → `sha256.part` → rename thành `.sha256`.

Quyền: thư mục `2750` (chủ `root`, nhóm `nasbackup`), file `640`.

**NAS: `/volume1/purchasing-backup/`**

| Thư mục | Nội dung |
|---|---|
| `db/` | Bản kéo từ `ready/`, cộng `.ok` do **NAS** tạo (nghĩa là sha256 khớp và `unzip -t` đạt và dump có dòng cuối). Không bao giờ lấy `.ok` từ VPS |
| `uploads/` | Mirror của `storage/app/public` |
| `quarantine/` | Bản hỏng bị cách ly để xem xét, không xóa |
| `logs/` | Log mỗi ngày (`pull-YYYY-MM-DD.log`) và `last-run.txt` (trạng thái lần chạy gần nhất) |
| `state/` | Khóa chống chạy chồng, danh sách bản hỏng không kéo lại, mốc kiểm lại sha256 |

### 3.2. Retention (và bất biến phải giữ)

Chỉ xét bản **đã xác minh** (VPS: có `.sha256`; NAS: có `.ok`). Giữ:

| | Mọi bản trong | Bản cuối của mỗi ngày trong | Bản cuối của mỗi tháng trong | Tối thiểu |
|---|---|---|---|---|
| VPS | 48 giờ | 14 ngày | không | 3 bản |
| NAS | 72 giờ | 30 ngày | 365 ngày | 7 bản |

Dung lượng: mỗi bản khoảng 1 MB (DB 5,3 MB, zip nén). VPS giữ khoảng 62 bản, NAS khoảng 105 bản: dưới 150 MB.

**Bất biến: cửa sổ giữ của NAS phải bao trùm cửa sổ của VPS.** Nếu NAS xóa một bản mà VPS còn giữ, `--ignore-existing` coi nó là "chưa có" và kéo lại mỗi giờ (đã gặp khi thử). Đổi số ở một phía thì phải kiểm lại phía kia. Nếu NAS tắt quá 48 giờ, các bản theo giờ ở giữa sẽ mất, nhưng vẫn còn bản cuối mỗi ngày trong 14 ngày.

### 3.3. Cảnh báo: ai canh ai

| Sự cố | Ai phát hiện | Cách báo |
|---|---|---|
| `mysqldump` lỗi, đĩa VPS thiếu, dump cụt, zip hỏng | `db-backup.sh` trên VPS | Mail ngay từ VPS bằng `curl` qua SMTP trong `.env` (không phụ thuộc PHP/Laravel) |
| Không có bản dump mới quá 3 giờ | `watchdog.sh` trên VPS | Mail (tối đa 1 mail mỗi 6 giờ mỗi loại) |
| **NAS ngừng kéo** (tắt, treo, mất mạng, hỏng SMTP của DSM) | `watchdog.sh` trên VPS, nhờ heartbeat | Mail nếu quá 3 giờ không có kết nối |
| Bản trên NAS hỏng, hoặc `database.sql` cụt dù sha256 khớp | `pull-backup.sh` trên NAS | Cách ly bản đó, script thoát mã 1, DSM gửi mail |
| Hỏng ngầm trên đĩa NAS (bit rot) | `pull-backup.sh`, kiểm lại sha256 mỗi ngày | Cách ly, script thoát mã 1; VPS còn bản tốt thì kéo lại |
| NAS đầy trên 85%, VPS còn dưới 1 GB trống | NAS script / `watchdog.sh` | Mail |

Heartbeat được ghi **lúc NAS kết nối**, nên chứng minh NAS còn sống và còn gọi ra, không chứng minh lần kéo đã xong; phần "kéo xong và hợp lệ" do script NAS báo. VPS và NAS cùng chết một lúc thì không ai báo (chấp nhận).

## 4. Các slice

Mỗi slice đứng độc lập và kiểm chứng được. Slice 0 đến 3 **không sửa code app**.

### Slice 0: Dữ kiện còn thiếu (không code, khoảng 15 phút)

Phía VPS đã xong (mục 9). Còn lại:

- [x] VPS: distro, `rrsync`/`zip`/`unzip`, phiên bản DB, `config:cache`, `APP_TIMEZONE`, web server, engine các bảng (xem mục 9).
- [ ] VPS: `sudo -u www-data` ghi được vào `/var/backups/purchasing/ready/` không (chỉ cần nếu sau này app ghi vào đó), và user `nasbackup` (sẽ tạo) đọc được `storage/app/public` không (`namei -l` theo từng cấp thư mục).
- [x] NAS (xem mục 9): DSM 7.1.1-42962 update 9, bash 4.4.23, **rsync 3.1.2 (cũ)**, **không có `unzip`** (có `python3`), có `stat`, `timeout`, `flock`.
- [x] NAS: `stat -c %Y` ra đúng một con số, `timeout 2 sleep 5` thoát mã `124`, Python 3.8.12 (đã kiểm 2026-11-04).
- [x] NAS: `df -P /volume1 | tail -1` ra `/dev/mapper/cachedev_0 11220937608 4976085148 6244852460 45% /volume1` (đúng định dạng, cột 5 là `45%`; còn trống khoảng 6,2 TB); `mkdir /tmp/x && rmdir /tmp/x` chạy không lỗi (đã kiểm 2026-11-04).
- [x] NAS (giao diện DSM): SMTP trong Notification đã cấu hình và **gửi thử thành công**; **Snapshot Replication đã cài, chưa cấu hình** (cấu hình sau khi tạo shared folder `purchasing-backup` ở Slice 1).
- [x] NAS: `/volume1` là **Btrfs** (`type btrfs`, có `synoacl`, `ssd`; đã kiểm 2026-11-04), nên shared folder tạo trên đó chụp snapshot được.
- [ ] NAS (giao diện DSM): gói MariaDB có cài không và phiên bản nào (chỉ cần cho restore drill, Slice 2).
- [ ] NAS: Task Scheduler có chạy được bằng user DSM riêng (không phải root) không.

**Xong khi:** mục 9 đã điền đủ.

### Slice 1: Đường ống DB (VPS dump hằng giờ, NAS kéo, heartbeat, cảnh báo)

Mục tiêu: có backup **đầy đủ và có giá trị bảo vệ thật** trong vài ngày, trước khi đụng tới uploads hay app.

VPS:
- [x] MariaDB: tạo user `backup@localhost` với quyền tối thiểu (xem Phụ lục A), file `/root/.my-backup.cnf` quyền `600`. Không dùng `root` của app và không đặt mật khẩu trên dòng lệnh. (Xong 2026-11-04; dump thật bằng user này: mã 0, 17 bảng, 5,35 MB.)
- [x] Cài `zip` (`apt install zip`; `unzip` và `curl` đã có). **Không cần cài công cụ gửi mail**: `notify.sh` dùng `curl` và đọc `MAIL_*` trực tiếp từ `.env` (cùng một nơi lưu mật khẩu SMTP, không nhân đôi). Tạo `notify.conf` cạnh script với `ALERT_TO=...` rồi chạy tay `notify.sh "thử" "nội dung"` để chắc nhận được mail thật (kiểm cả hộp thư rác). (Xong; mail thử đã đến hộp thư.)
- [x] Tạo user `nasbackup` **có shell `/bin/sh`** (không phải `nologin`, vì sshd chạy `command=` qua shell của user), home và `~/.ssh` do `root` sở hữu để user không sửa được `authorized_keys`. Phụ lục A.
- [x] Cài `db-backup.sh`, `watchdog.sh`, `prune.sh`, `notify.sh`, `nas-pull-wrapper`; thư mục `ready/` quyền `2750 root:nasbackup`; thư mục heartbeat `/var/lib/nasbackup-hb`. (Xong; chạy tay một lần ra zip + sha256 đúng, `sha256sum -c` OK, zip chứa `database.sql` và `.env`.)
- [x] `authorized_keys` của `nasbackup`: **chỉ key `db`** trong slice này (key `up` thêm ở Slice 3).
- [x] Cron của root: dump mỗi giờ (phút 05), watchdog mỗi 30 phút. (Xong 2026-11-04; dump chạy đều cả đêm, xem phía NAS.)

NAS:
- [x] Tạo shared folder `purchasing-backup`, **đặt quota** cho nó; tạo key `id_db`; `ssh` tay một lần để lưu host key vào đúng `known_hosts` của script (`-o UserKnownHostsFile=$KEYDIR/known_hosts`). Thư mục key đặt **ngoài** shared folder, quyền `700`, key `600`. (Xong 2026-11-04: folder, key `id_db`, `known_hosts` với fingerprint đã so khớp VPS. Quota 200 GB đã đặt, xác nhận 2026-11-05.)
- [x] Cài `pull-backup.sh` và `prune.sh`. **Lần chạy đầu chạy tay với `rsync -v`**: NAS có rsync 3.1.2, VPS có rrsync 3.2.7, chưa từng thử cặp này; nếu rrsync từ chối option nào thì xem thông báo và bỏ option đó. Task Scheduler chạy mỗi giờ (phút 15, sau khi VPS dump xong): `PULL_UPLOADS=0 VPS=nasbackup@IP_VPS KEYDIR=/volume1/scripts/.ssh timeout 10800 /bin/bash /volume1/scripts/pull-backup.sh`. Bật gửi mail khi script thoát bất thường. Phụ lục A. (Đã cài và chạy tay lần đầu 2026-11-04: thoát mã 0, `FAIL=0`, bản DB về đủ 762519 byte, sha256 + nội dung zip (python3) đạt, tạo `.ok`; **rsync 3.1.2 với rrsync 3.2.7 chạy được, không option nào bị từ chối**; heartbeat được ghi. Task Scheduler đã tạo và chạy hằng giờ: 9 bản liên tiếp từ 23:05 ngày 04/11 đến 07:05 ngày 05/11, mỗi bản có `.ok` ở phút :15.)
- [x] Btrfs snapshot hằng ngày, giữ khoảng 30 ngày, cho shared folder. (Xong 2026-11-05, trước khi bật uploads ở Slice 3. Lịch **hằng ngày** đã xác nhận; thời gian giữ chưa xác nhận lại (đề xuất 30 ngày). Ước tính dung lượng snapshot dưới 0,5 GB cho 30 ngày, chưa đo: kiểm sau vài ngày. Lịch thứ Bảy trong ảnh Snapshot Replication là của thư mục ActiveBackupforBusiness, không phải của thư mục này.)

**Xong khi:** một ngày chạy trọn vẹn không cần can thiệp, NAS có đủ bản DB theo giờ, và các **bài kiểm tra lỗi** sau đều cho kết quả đúng (những mục đánh dấu ✓ đã được kiểm chứng cục bộ ở phụ lục, nhưng vẫn phải thử lại trên máy thật):
- (a) Chặn SSH rồi chạy script: nhận mail từ DSM. ✓ **Đã xong trên máy thật (2026-11-05)**: đặt `SSH_PORT=2299`, script thoát mã 1, DSM gửi mail "Task Scheduler has completed a scheduled task" (trạng thái `1 (Interrupted)`, kèm 2 dòng lỗi của script). DSM ghi nhãn múi giờ `GMT` nhưng số giờ là giờ địa phương. Lưu ý lúc thử: sau khi lưu lệnh phải bấm Run, vì task chỉ chạy ở phút :15.
- (b) Tắt Task Scheduler trên NAS 4 giờ: nhận mail từ **VPS** về việc NAS ngừng kéo. ✓ (watchdog)
- (c) Đổi sai mật khẩu trong `/root/.my-backup.cnf`: nhận mail từ VPS, không có zip mới nào được công bố; sau đó sửa lại. ✓
- (d) Sửa một byte trong zip trên VPS trước khi NAS kéo: NAS cách ly bản đó và báo lỗi, lần sau không kéo lại. ✓
- (e) Ngắt mạng giữa lúc kéo: không có file cụt mang tên cuối, lần sau kéo tiếp được. ✓
- (f) NAS tắt 1 ngày rồi bật lại: tự bù các bản còn trên VPS (xem giới hạn ở mục 3.2).
- (g) Chạy tay `notify.sh` trên VPS: nhận được mail thật từ `mail.honghafeed.com.vn`. ✓ **Đã xong trên máy thật (2026-11-05)** sau khi sửa lỗi nội dung trống (xem mục 7, bug 4).

### Slice 2: Restore drill và runbook

Mục tiêu: chứng minh bản backup khôi phục được, và đo thời gian thật. Làm ngay sau Slice 1.

- [x] Import `database.sql` từ bản trên NAS vào một DB tạm **cùng loại và cùng major version với production, tức MariaDB 10.11** (gói MariaDB của DSM 7.1 có thể là bản thấp hơn; nếu vậy dùng container MariaDB 10.11 trên NAS, hoặc dựng tạm trên máy khác). So sánh số dòng các bảng chính với production. Lưu ý bảng `sessions`, `cache`, `jobs`, `failed_jobs` nằm trong dump: **đừng chạy queue worker trên DB tạm**, nếu không các job cũ sẽ gửi lại mail. (Làm 2026-11-05 trên DEV bằng container `mariadb:10.11` (bản 10.11.19; production 10.11.13): lấy bản `db_2026-11-05_09-05-01.zip` từ NAS, `sha256sum` OK, nạp **2,56 giây**, thoát mã 0, đủ 17 bảng, không lỗi DEFINER/routine/event. So số dòng với production lúc 10:06: 12 bảng bằng nhau, 5 bảng production nhiều hơn do hoạt động sau 09:05 (activity_logs +9, sessions +18, quotation_files +2, proposal_files +1, supplier_selection_reports +1); không bảng nào ít hơn. Lưu ý khi viết runbook: chờ `ready for connections` xuất hiện hai lần trong log container trước khi tạo DB, vì `mariadb-admin ping` báo thành công cả khi server tạm chưa đặt xong mật khẩu root.)
- [x] Giải nén `.env` và kiểm tra khớp với `.env` đang chạy. (Xong: sha256 của `.env` trong bản backup trùng với `.env` đang chạy trên production.)
- [x] Kiểm tra DB khôi phục trỏ đúng tới file uploads trên NAS: 6583 `file_path` (proposal_files 638 + quotation_files 4173 + supplier_selection_reports 1772), **0 file thiếu** trên NAS (2026-11-05). Chỉ kiểm file tồn tại trên bản NAS hiện tại; chưa kiểm từ snapshot hay ổ rời, chưa mở thử nội dung.
- [~] Viết `docs/NAS_BACKUP_RESTORE.md` (thư mục `docs/` chưa có) (**Đã có bản nháp 2026-11-05**: phần A (diễn tập DB trên máy dev) dựa trên lệnh đã chạy thật; phần B, C, D là quy trình đề xuất **chưa diễn tập**, tài liệu đánh dấu rõ. Cần người thứ hai chạy thử theo tài liệu.): từng bước khôi phục từ NAS và từ ổ cứng rời, thời gian ước tính, và cách xử lý khi **dựng lại sang VPS mới**: cài OS, Apache2 (production dùng Apache2, không phải nginx), PHP, composer, cron `schedule:run`, queue worker, `.env`, APP_KEY, phân quyền, `storage:link`; host key SSH của VPS mới sẽ làm `StrictHostKeyChecking=yes` thất bại cho tới khi cập nhật `known_hosts` trên NAS (cảnh báo sẽ nổ, đúng chỗ, nhưng runbook phải nhắc).
- [ ] Xác định chiều đẩy uploads từ NAS lên VPS mới, vì key hiện tại chỉ-đọc và NAS nằm sau tường lửa.

**Xong khi:** một người khác ngoài bạn làm theo runbook khôi phục được vào DB tạm, và thời gian đo được ghi vào tài liệu (đó là RTO thực tế).

### Slice 3: Đường ống uploads (kéo 1,8 GB thật)

Mục tiêu: thêm uploads vào đường ống đã chạy ổn. Chỉ đọc nên không ảnh hưởng production, nhưng lần kéo đầu tốn I/O.

- [x] VPS: thêm key `up` vào `authorized_keys` với `nas-pull-wrapper up /var/www/PurchasingManagement/storage/app/public` (không phải thư mục cha, để không lộ `.env`). Đảm bảo `nasbackup` đọc được (ưu tiên ACL cho đúng thư mục, **không** thêm `nasbackup` vào nhóm của `www-data`). (Xong 2026-11-05; `nasbackup` đọc được `storage/app/public` ngay: 6592 file, 0 symlink, không cần ACL. Lưu ý: thư mục từ gốc app xuống uploads đang là 777, xem mục 5.)
- [x] NAS: tạo key `id_uploads`, lưu host key; đổi `PULL_UPLOADS` về mặc định (1). (Xong 2026-11-05; đã bỏ `PULL_UPLOADS=0` khỏi task hằng giờ sau khi lần kéo đầu khớp checksum, nên từ đó mỗi lần chạy kéo cả DB lẫn uploads.)
- [x] **Lần kéo đầu chạy tay, ngoài giờ làm việc, có giới hạn băng thông** và chạy nền bằng `nohup` (DSM thường không có `tmux`): `nohup env BWLIMIT=5000 PULL_UPLOADS=1 VPS=... KEYDIR=... /bin/bash /volume1/scripts/pull-backup.sh &`. Theo dõi tải I/O của VPS. Task hằng giờ tự bỏ qua khi lần kéo đầu còn chạy (khóa chống chạy chồng). (Xong 2026-11-05 09:14 đến 09:20: **khoảng 6 phút** với `BWLIMIT=5000`, rsync mã 0; VPS 6592 file / NAS 6592 file; khóa chống chạy chồng hoạt động thật: lần chạy 09:15 của task bị bỏ qua khi lần kéo đầu còn chạy. `du -sb` lệch 581.152 byte vì Btrfs tính kích thước thư mục bằng 2 lần tổng độ dài tên file (6592 × 88 byte), không phải dữ liệu lệch. So checksum toàn bộ (`rsync -rcn --itemize-changes`): không có file nào khác, thoát mã 0.)
- [ ] Thiết lập quy trình copy ra ổ cứng rời (công cụ và lịch do bạn chọn).

**Xong khi:**
- File upload mới trong app xuất hiện trên NAS trong vòng 1 giờ, thời gian lần kéo đầu và các lần sau được ghi lại.
- (a) Xóa file ở app thì file vẫn còn trên NAS. ✓ (b) Sửa file ở app thì NAS cập nhật. ✓ (c) Sửa file ở app rồi qua đêm: bản cũ còn trong snapshot (chỉ đúng với file đã tồn tại từ trước snapshot gần nhất).
- (d) Restore drill của Slice 2 mở được vài file uploads (ảnh, PDF, Excel) từ NAS, từ snapshot và từ ổ rời. Khi khôi phục nhớ loại thư mục `.rsync-partial`.

### Slice 4: App (phần bắt buộc đã làm; phần theo hướng chưa chốt, xem câu hỏi mở số 1)

Danh sách lỗi đã xác nhận trong code hiện tại:

| # | Lỗi | Vị trí / bằng chứng |
|---|---|---|
| 1 | Backup lỗi không dời `next_run_at`: chỉ nhánh success gọi `updateNextRunTime()`, nên config lỗi **chạy lại mỗi phút**, mỗi lần một `BackupLog` failed và một mail. Chỉ bắt `\Exception`, nên tiến trình bị kill để log kẹt `running` mãi (đã gặp: #779) | [AutoBackupService.php:127-130](app/Services/AutoBackupService.php#L127-L130), [:151](app/Services/AutoBackupService.php#L151) |
| 2 | "Success giả": zip luôn bị xóa; upload Drive lỗi vẫn `success`; không có đích nào vẫn `success` và vẫn gửi mail "thành công" | [AutoBackupService.php:108-110](app/Services/AutoBackupService.php#L108-L110), `GoogleDriveService::uploadFile` |
| 3 | `$zip->close()` không được kiểm tra | [BackupController.php:496](app/Http/Controllers/BackupController.php#L496) và bản trong service |
| 4 | Nút thủ công chạy trong request web; tên thư mục tạm chỉ có giây nên hai request cùng giây giẫm lên nhau; `catch` dọn dẹp tự ném lỗi (`unlink` file không tồn tại) | [BackupController.php:353](app/Http/Controllers/BackupController.php#L353), [:518](app/Http/Controllers/BackupController.php#L518) |
| 5 | Thư mục tạm và zip tạm không được dọn khi tiến trình chết; không có cơ chế dọn `storage/app/backups` | mục 0 |
| 6 | `env()` gọi 5 lần mỗi nơi (sẽ trả `null` nếu bật `config:cache`); mật khẩu mysqldump truyền qua dòng lệnh `--password=` (lộ trong `ps`) | [AutoBackupService.php:199-216](app/Services/AutoBackupService.php#L199-L216), [BackupController.php:371-389](app/Http/Controllers/BackupController.php#L371-L389) |
| 7 | `BackupController` có **bản sao riêng** của toàn bộ logic backup; sửa `AutoBackupService` không đụng tới nút thủ công | [BackupController.php:369-522](app/Http/Controllers/BackupController.php#L369-L522) |
| 8 | Chạy tay một config làm dời lịch tự động (mục 0.1) | `BackupConfiguration::updateNextRunTime()` |
| 9 | UI hiện toast "Backup thành công" cứng; flash của controller không được trang nào hiển thị; `lastBackupTime` tính cả log failed | [BackupConfigurations.vue:321-354](resources/js/Pages/BackupConfigurations.vue#L321-L354) |
| 10 | Worker `--timeout` mặc định 60 giây và `retry_after` 90 giây: một Job backup quá 60 giây bị kill, quá 90 giây bị giao lại và chạy trùng. `ShouldBeUnique` chỉ chống đẩy trùng | [config/queue.php:42](config/queue.php#L42) |
| 11 | Nhiều `BackupConfiguration`, cho phép weekly/monthly và `env_file` mặc định `false`; hợp đồng và cảnh báo ở mục 3 giả định đúng một luồng hằng giờ | [BackupConfigModal.vue](resources/js/Components/BackupConfigModal.vue) |
| 12 | Token Google lưu plaintext và được gửi nguyên xuống frontend; `GoogleDriveService` ghi token và URL upload vào log | `BackupController.php:30-69`, `GoogleDriveService.php:276,324-338` |
| 13 | Không có test nào cho backup; `exec()` gọi trực tiếp nên khó test; `phpunit.xml` đã comment DB test | `tests/` |
| 14 | Log không xoay vòng: một dòng "Auto backup command started" mỗi phút | `AutoBackupCommand.php:39`, `routes/console.php:16` |

**Bắt buộc làm dù chọn hướng nào** (làm 2026-11-05; mã chưa triển khai lên production, xem "Triển khai" bên dưới):
- [x] Nút "Backup thủ công" chỉ tải DB + `.env` (quyết định 9). `ManualBackupService` là **nơi duy nhất** tạo zip (đã xóa bản sao riêng trong `BackupController`, 523 xuống 363 dòng): thư mục tạm có hậu tố ngẫu nhiên; `Cache::lock` chống chạy đồng thời (hiện thông báo "đang có backup khác chạy"); mật khẩu DB qua file cấu hình quyền 0600 trong thư mục tạm, không nằm trên dòng lệnh; kiểm dòng `-- Dump completed` và kết quả `$zip->close()`, mở lại zip kiểm tính hợp lệ; dọn trong `finally` (việc dọn không bao giờ ném lỗi); bắt `\Throwable`; tự dọn file tạm cũ hơn 2 giờ do tiến trình bị kill để lại. Thay `env()` bằng `config('database...')`.
- [x] Ẩn Google Drive **và** tắt dữ liệu cũ: migration `2026_11_05_100000_disable_legacy_app_backup_configurations` đặt `is_active=0, google_drive_enabled=0` cho mọi cấu hình (token Drive được **giữ nguyên**, chưa xóa); thêm hai cờ trong `config/backup.php`, đều tắt mặc định: `BACKUP_GOOGLE_DRIVE_ENABLED` (giao diện ẩn; server luôn lưu `google_drive_enabled=false`; `AutoBackupService` không upload hay xóa trên Drive) và `BACKUP_APP_ENABLED` (không tạo, không kích hoạt, không chạy tay được cấu hình; `backup:run-scheduled` không còn được lên lịch mỗi phút nên hết dòng log mỗi phút).
- [x] Trang backup hiện: bản DB hoàn tất mới nhất trong `ready/`, **heartbeat của NAS** (`db` và `up`), số bản đang giữ, và cảnh báo khi quá 180 phút (`BackupStatusService`; mức `ok`/`error`/`unknown`); trang cấu hình hiển thị thông báo **thật** từ server thay cho toast "thành công" viết cứng; "Thành công gần nhất" chỉ tính log `success`. Lỗi đã biết còn lại: trang chỉ xét vài log gần nhất của mỗi cấu hình (server giới hạn 3 log), nên có thể hiện "Chưa có" dù từng có bản thành công cũ hơn; chấp nhận vì trang này không còn là nơi theo dõi chính.

**Kiểm chứng đã làm:** 34 test PHPUnit không cần DB (`tests/Unit/ManualBackupServiceTest`, `BackupStatusServiceTest`, `BackupControllerTest`), kiểm bằng cách cố ý phá code 9 chỗ (bỏ chmod 0600, không nhả khóa, bỏ kiểm dump cụt, đưa mật khẩu lên dòng lệnh, không dọn thư mục tạm, cho kích hoạt khi đang tắt, bỏ chặn chạy tay, `is_active` lưu nguyên chuỗi, không xóa file sau khi gửi): test đều bắt được. `vite build` thành công. Migration thử trên MariaDB 10.11 với schema do chính các migration tạo và dữ liệu mẫu: cấu hình bị tắt, token còn nguyên. **Chưa làm:** thử trên production, bấm nút thật trên trình duyệt, xem giao diện (chưa mở trình duyệt để nhìn); mysqldump thật cũng chưa chạy qua `ManualBackupService` (test dùng `Process::fake`).

**Triển khai lên production (chưa làm)**, theo thứ tự:
1. VPS: lấy mã mới, `php artisan migrate --force` (**tắt mọi cấu hình backup cũ**), build giao diện như quy trình deploy hiện có.
2. VPS: cấp quyền liệt kê thư mục `ready/` cho người chạy PHP (không cấp quyền đọc nội dung vì file trong đó chứa `.env`): `setfacl -m u:www-data:rx /var/backups/purchasing/ready`; kiểm: `sudo -u www-data ls /var/backups/purchasing/ready | tail -2`. Chưa cấp thì trang hiện mức `unknown` kèm đúng lệnh này.
3. Kiểm trên trình duyệt (tài khoản Quản trị): trang Backup hiện "Bình thường", bản DB mới nhất không quá 1 giờ, hai heartbeat dưới 1 giờ; bấm "Tải backup" nhận được zip gồm `database.sql` và `.env`; trên VPS `ls storage/app/backups` không còn file/thư mục tạm; `ps` lúc đang dump không thấy mật khẩu.
4. Thử cảnh báo: khi NAS ngừng kéo quá 180 phút (hoặc đặt `BACKUP_STALE_MINUTES=1` tạm thời) trang phải hiện "Cần chú ý" kèm lý do.

**Chỉ nếu app vẫn là nơi tạo backup (hướng "app tạo"):** sửa các lỗi 1, 2, 3, 5, 6, 10; ghi zip đúng thứ tự hợp đồng vào `ready/`; chạy thủ công qua Job (`$timeout` lớn hơn thời gian chạy và nhỏ hơn `retry_after`, queue riêng để không chặn mail); tách lớp chạy lệnh để test được; thêm test PHPUnit cho thứ tự ghi file, trạng thái khi mysqldump lỗi, và chống chạy trùng. Chạy song song với script ở Slice 1 một thời gian (tên file khác nhau) và đối chiếu.

**Hướng "script vĩnh viễn, app chỉ hiển thị":** bỏ việc tạo backup khỏi app; xóa `AutoBackupService`/cấu hình lịch/Drive sau khi đã chuyển đổi; các lỗi 1, 2, 3, 5, 6, 10, 11, 13 không còn áp dụng.

**Xong khi:** bấm nút thủ công không bị timeout và trang hiện đúng trạng thái, kể cả khi NAS ngừng kéo (heartbeat cũ thì trang phải cảnh báo). *Trạng thái: logic đã kiểm bằng test; chưa kiểm trên production (xem "Triển khai" ở trên).*

**Hướng hiện tại:** mặc định `BACKUP_APP_ENABLED=false` nghĩa là đang đi theo hướng "script vĩnh viễn, app chỉ hiển thị", nhưng chưa xóa code (`AutoBackupService`, `GoogleDriveService`, giao diện cấu hình): việc xóa là Slice 5-6 và chỉ làm khi câu hỏi mở số 1 được chốt. Các lỗi 1, 2, 5, 10, 11, 12, 13 trong bảng trên vẫn còn trong code đó, không ảnh hưởng gì khi cờ tắt.

### Slice 5: Chuyển đổi và dọn dẹp

- [ ] Chạy song song một tuần với hệ thống cũ nếu còn bật, rồi tắt hẳn.
- [ ] Thay `GOOGLE_DRIVE_SETUP.md` bằng tài liệu cài đặt NAS (hoặc trỏ tới tài liệu này); thêm biến NAS vào `.env.example` nếu có.
- [ ] Xoay vòng log (`backup-scheduler.log`, `laravel.log`) hoặc bỏ dòng log mỗi phút.
- [ ] Sửa link trong tài liệu (`../app/...` thành `app/...`, vì tài liệu nằm ở repo root).

### Slice 6 (tùy chọn): Củng cố

- [ ] Hyper Backup sang NAS thứ hai để đỡ phụ thuộc thao tác tay copy ổ cứng.
- [ ] Btrfs scrub hằng tháng; restore tự động hằng tháng vào MySQL/MariaDB dùng một lần (container) cùng major version với production, rồi so số dòng.
- [ ] Nâng DSM lên 7.2.x (kiểm tra tương thích DS918+): rsync trên DSM 7.1.1 chỉ là 3.1.2 (cũ, xem mục 5); immutable snapshot theo tôi nhớ chỉ có từ 7.2, cần kiểm tra.
- [ ] Xóa hẳn code Google Drive.

## 5. Rủi ro

| Rủi ro | Cách giảm |
|---|---|
| Lần kéo uploads đầu làm nặng VPS production | Slice 3: chạy ngoài giờ, `BWLIMIT`, theo dõi I/O |
| NAS tắt quá 48 giờ nên mất các bản theo giờ ở giữa | Vẫn còn bản cuối mỗi ngày trong 14 ngày trên VPS; VPS tự cảnh báo sau 3 giờ không có kết nối |
| DB và uploads chụp ở hai thời điểm khác nhau | Chấp nhận lệch vài file; NAS kéo uploads ngay sau khi kéo DB |
| **Mất ổ cứng rời hoặc NAS bị xâm nhập: lộ toàn bộ dữ liệu và `.env`** | **Rủi ro đã chấp nhận (mục 1).** Quy trình ứng phó: đổi mật khẩu DB, APP_KEY, mật khẩu mail. Giữ quyền thư mục NAS chặt, chỉ admin truy cập |
| **rsync 3.1.2 trên NAS đã cũ**: NAS là phía rsync client nhận dữ liệu từ VPS, nên nếu VPS bị chiếm thì lỗi bảo mật của rsync client cũ là đường tấn công vào NAS (theo trí nhớ, nhóm lỗi CVE-2024-12084 đến 12088 công bố đầu 2025 được vá ở rsync 3.4.0; cần đối chiếu thông báo của Synology cho DSM 7.1.1) | Cập nhật DSM lên bản mới nhất còn hỗ trợ DS918+ (Slice 6, nên làm sớm); không chạy script bằng root nếu được; giữ SSH key của NAS đúng quyền |
| VPS bị chiếm có thể làm đầy NAS hoặc gài file lạ | Quota shared folder; rsync không theo symlink, không áp quyền/chủ sở hữu từ VPS; cảnh báo NAS đầy 85% |
| Thư mục từ gốc ứng dụng xuống `storage/app/public` đang có quyền 777 trên VPS (phát hiện 2026-11-05) | Không ảnh hưởng backup (kéo chỉ-đọc). Mọi tài khoản trên VPS ghi được vào mã nguồn và uploads. Xử lý riêng: đổi chủ sang `www-data`, thư mục 755/775, file 644 (cần thử, có thể làm app lỗi nếu sửa vội) |
| Hỏng ngầm trên đĩa NAS | Kiểm lại sha256 mỗi ngày; Btrfs scrub hằng tháng (Slice 6) |
| `rrsync` không có hoặc khác đường dẫn theo distro | Slice 0 kiểm tra; dự phòng là script `command=` tự viết (wrapper ở Phụ lục A đã gọi `rrsync` bằng đường dẫn tuyệt đối) |
| **Mọi cảnh báo phụ thuộc một máy chủ mail** (`mail.honghafeed.com.vn`): cảnh báo của VPS đi qua nó, và cảnh báo của NAS cũng cần SMTP (có thể cùng máy chủ). Máy chủ mail sập thì không ai biết backup hỏng | `notify.sh` luôn ghi thêm vào syslog của VPS (`logger`); trang backup trong app hiện heartbeat và bản mới nhất (Slice 4); cân nhắc kênh thứ hai (ví dụ nhắn tin) về sau |
| `fail2ban` trên VPS cấm IP văn phòng nếu NAS đăng nhập sai nhiều lần, có thể khóa luôn người vận hành | Kiểm tra cấu hình `fail2ban`; cân nhắc whitelist IP văn phòng |
| DB mất đồng bộ nếu bảng không dùng InnoDB (`--single-transaction` chỉ nhất quán với InnoDB) | Đã kiểm 2026-11-04: mọi bảng đều InnoDB. Kiểm lại nếu thêm bảng mới bằng engine khác |
| Chuỗi ổ cứng rời phụ thuộc người | Slice 6: Hyper Backup sang NAS thứ hai |
| Bản DB zip chứa `.env`, nên 48 bản trên VPS đều chứa bí mật | Quyền thư mục `2750`, file `640`; chấp nhận theo quyết định 7 |

## 6. Phụ lục A: cài đặt (chưa chạy thử trên máy thật, cần chỉnh theo máy thật)

**MariaDB 10.11: user chỉ-đọc cho việc dump** (chạy bằng quyền admin; tên DB lấy từ `.env`):

```sql
CREATE USER 'backup'@'localhost' IDENTIFIED BY '<mật-khẩu-mạnh>';
GRANT SELECT, SHOW VIEW, TRIGGER, LOCK TABLES, EVENT ON purchasing_management.* TO 'backup'@'localhost';
-- --routines có thể cần thêm quyền đọc mysql.proc; nếu mysqldump báo thiếu quyền khi dump routines
-- thì cấp thêm đúng theo thông báo lỗi (chưa thử trên MariaDB 10.11 thật).
-- DUMP_OPTS mặc định có --no-tablespaces (để khỏi cần quyền PROCESS). Nếu mysqldump của MariaDB
-- báo option không hợp lệ, đặt biến DUMP_OPTS bỏ --no-tablespaces.
```

`/root/.my-backup.cnf` (quyền `600`):

```ini
[client]
user=backup
password=<mật-khẩu-mạnh>
```

**VPS: user, thư mục, file** (tên file triển khai như tiêu đề từng mục ở Phụ lục B; khi triển khai, lưu vào repo tại `deploy/vps/` và `deploy/nas/`):

```bash
# user nasbackup: PHẢI có shell (sshd chạy command= qua shell của user); home và ~/.ssh thuộc root
useradd -m -s /bin/sh nasbackup
chown root:root /home/nasbackup && chmod 755 /home/nasbackup
mkdir -p /home/nasbackup/.ssh && chown root:root /home/nasbackup/.ssh && chmod 755 /home/nasbackup/.ssh

install -d -m 2750 -o root -g nasbackup /var/backups/purchasing/ready
install -d -m 755 -o nasbackup -g nasbackup /var/lib/nasbackup-hb
install -d -m 755 /usr/local/lib/purchasing-backup
install -m 755 db-backup.sh watchdog.sh prune.sh notify.sh /usr/local/lib/purchasing-backup/
install -m 755 nas-pull-wrapper /usr/local/sbin/nas-pull-wrapper

# Người nhận cảnh báo (thay bằng địa chỉ thật). notify.sh tự đọc SMTP từ .env của app, nên không cần cài công cụ mail.
echo 'ALERT_TO="nguoi-van-hanh@honghafeed.com.vn"' > /usr/local/lib/purchasing-backup/notify.conf
chmod 600 /usr/local/lib/purchasing-backup/notify.conf
/usr/local/lib/purchasing-backup/notify.sh "Thử cảnh báo" "Nếu nhận được thư này thì notify.sh hoạt động"
```

`/home/nasbackup/.ssh/authorized_keys` (thuộc `root`, quyền `644`; Slice 1 chỉ dòng `db`, Slice 3 thêm dòng `up`):

```
command="/usr/local/sbin/nas-pull-wrapper db /var/backups/purchasing/ready",restrict ssh-ed25519 AAAA... nas-db
command="/usr/local/sbin/nas-pull-wrapper up /var/www/PurchasingManagement/storage/app/public",restrict ssh-ed25519 AAAA... nas-uploads
```

Kiểm tra từ NAS: `ssh -i <key> -o UserKnownHostsFile=<known_hosts> nasbackup@VPS_HOST` không kèm lệnh phải ra một lỗi của rrsync (ví dụ "Not invoked via sshd"). Nếu ra "This account is currently not available" thì shell của user là `nologin`.

**Cron của root trên VPS** (`crontab -e`):

```
5 * * * *    /usr/local/lib/purchasing-backup/db-backup.sh >> /var/log/purchasing-db-backup.log 2>&1
*/30 * * * * /usr/local/lib/purchasing-backup/watchdog.sh >> /var/log/purchasing-watchdog.log 2>&1
```

**NAS: Task Scheduler** (User-defined script, mỗi giờ lúc phút 15, bật "gửi chi tiết chạy qua email" khi script thoát bất thường; cần cấu hình SMTP trong DSM Notification):

```
PULL_UPLOADS=0 VPS=nasbackup@IP_VPS KEYDIR=/volume1/scripts/.ssh timeout 10800 /bin/bash /volume1/scripts/pull-backup.sh
```

Nếu Task Scheduler cho chọn user, ưu tiên một user DSM riêng (không phải root) sở hữu shared folder `purchasing-backup`.

## 7. Phụ lục B: script đã chạy thử cục bộ

**Đã kiểm chứng cục bộ (101 kiểm tra, tất cả đạt):** 22 kiểm tra đơn vị (script dump VPS và hàm retention), 43 kiểm tra tích hợp (script NAS chạy qua **sshd thật** với `command=` là wrapper, `rrsync -ro` thật, `restrict`), 14 kiểm tra watchdog, 22 kiểm tra `notify.sh` (SMTP giả cục bộ có STARTTLS, TLS ngầm, xác thực). Môi trường: rsync 3.5.1, OpenSSH 10.6, bash 5.3; `mysqldump` và `zip` dùng bản giả (stub); curl 8.22 với SMTP giả bằng Python.

Các kịch bản đã chạy:
- Dump: thành công (zip + sha256 đúng định dạng, quyền `640`, không còn `.part`); `mysqldump` lỗi giữa chừng; dump thiếu dòng `-- Dump completed`; thiếu đĩa; dump nhỏ bất thường; thiếu `.env`.
- Retention: 2400 bản theo giờ (100 ngày) cho đúng số bản mong đợi ở cả hai phía; bản chưa xác minh không bị đụng tới; **bất biến "NAS ⊇ VPS" cho kết quả không có bản nào bị kéo lại**.
- NAS: lần kéo đầu; kéo lại không đổi; xóa và sửa file uploads; key `db` không đẩy được file lên VPS; zip hỏng (sha256 lệch); `.ok` giả do VPS gửi cộng zip rác; zip có sha256 khớp nhưng `database.sql` cụt; zip thiếu `.sha256` quá 60 phút; bản mới nhất quá cũ; mtime ở tương lai; chặn SSH (sai cổng); rsync mã 24 (bình thường) và 23 (lỗi); **ngắt giữa chừng khi kéo zip lớn** (không có file cụt mang tên cuối, không còn rsync mồ côi, lần sau kéo tiếp đúng); hai lần chạy chồng; khóa cũ do PID đã chết; heartbeat không ghi được mà vẫn kéo được; `PULL_UPLOADS=0`; kiểm lại sha256 hằng ngày phát hiện bản hỏng ngầm và kéo lại bản tốt; **kiểm nội dung zip bằng `python3` khi NAS không có `unzip`** (zip tốt, `database.sql` cụt, zip hỏng CRC mà sha256 vẫn khớp, không có công cụ nào thì chỉ cảnh báo).
- Watchdog: không báo khi ổn; **giai đoạn chỉ-DB (chưa có key `up`) không báo nhầm, và key `db` vẫn được canh khi không đọc được `authorized_keys`**; báo NAS im, dump cũ, thiếu heartbeat, thiếu `.sha256`, thiếu đĩa; chống spam; tự reset khi hết lỗi; **gửi mail thất bại thì không đánh dấu "đã báo"** nên lần sau thử lại.
- `notify.sh`: STARTTLS và xác thực (PLAIN/LOGIN); TLS ngầm (`MAIL_ENCRYPTION=ssl`); server không cần xác thực (`MAIL_USERNAME=null`); mật khẩu có `#`, `"`, `\`, khoảng trắng; nhiều người nhận; chủ đề và nội dung tiếng Việt nhiều dòng giải mã đúng; **mật khẩu không xuất hiện trên dòng lệnh của curl**; **thư chỉ có CRLF (không CR CR LF, không LF trần), kể cả khi chạy với curl giả kiểu cũ**; sai mật khẩu, server không chạy, thiếu `ALERT_TO`, `MAIL_MAILER` không phải smtp, `.env` không tồn tại; đối chứng: server bắt buộc TLS thì gửi không TLS bị từ chối.

**Đã kiểm chứng trên máy thật (2026-11-04):** `mysqldump` MariaDB 10.11 với user `backup` (mã 0, 17 bảng, 5,35 MB), `zip`/`unzip -t` thật, `db-backup.sh` chạy tay (zip + sha256 + quyền đúng), **gửi mail thật qua `mail.honghafeed.com.vn`** (thư đến hộp thư, nội dung hiện đủ sau khi sửa), **Task Scheduler hằng giờ** (một đêm không cần can thiệp), cron dump và watchdog trên VPS (watchdog không báo nhầm sau khi sửa), **mail của DSM khi script thoát lỗi (bài (a))**, mail từ VPS khi dump lỗi (bài (c): sai mật khẩu, không công bố zip nào), `nas-pull-wrapper` và heartbeat qua sshd thật, **cặp rsync 3.1.2 (NAS) với rrsync 3.2.7 (VPS)**, kiểm nội dung zip bằng `python3` của DSM, `stat -c`, `timeout`, `df -P` trên DSM, đăng nhập `nasbackup` bằng khóa `id_db` với host key đã so fingerprint.

**Chưa kiểm chứng (phải thử trên máy thật):** các bài kiểm tra lỗi (b) đến (f) của Slice 1, Btrfs snapshot (cấu hình Snapshot Replication), quota shared folder, thời gian kéo uploads 1,8 GB, chạy các thao tác dọn bản cũ (`prune_tiered`) với dữ liệu thật sau vài ngày.

**Bốn bug đã bắt được và đã sửa (hai bug đầu khi thử cục bộ, hai bug sau chỉ lộ ra trên máy thật, 2026-11-05):** (1) wrapper dùng `: > file` để ghi heartbeat, nhưng `:` là special builtin nên lỗi redirect làm `sh` thoát và chặn luôn backup; đã đổi sang `touch ... || true`. (2) `timeout` chỉ kill script, rsync con vẫn sống tiếp (và chạy chồng với lần kế); đã chạy rsync nền, `wait`, và `trap` tín hiệu dừng. (3) Watchdog canh cả heartbeat `up` ngay từ Slice 1 dù chưa cấp key `up`, nên cứ 6 giờ gửi một mail "nas-up" báo nhầm; đã đổi: `up` chỉ được canh khi `authorized_keys` có dòng `nas-pull-wrapper up`. (4) Mail gửi qua curl 8.5 của Ubuntu 24.04 có chủ đề nhưng **nội dung trống**; nghi do `curl --crlf` đổi LF thành CR CR LF; đã bỏ `--crlf` và ghi sẵn CRLF cho cả thư (đã xác nhận trên VPS thật 2026-11-05: mail thử hiện đủ nội dung; nguyên nhân chính xác vẫn là suy đoán, vì chưa kiểm trực tiếp curl 8.5).

### B.1. `prune.sh` (dùng chung VPS và NAS)

```bash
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
```

### B.2. `db-backup.sh` (VPS)

```bash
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
```

### B.3. `notify.sh` (VPS; gửi mail bằng `curl`, đọc cấu hình SMTP từ `.env` của app)

```bash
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
```

### B.4. `nas-pull-wrapper` (VPS, đặt trong `authorized_keys`)

```sh
#!/bin/sh
# Dùng trong authorized_keys của user nasbackup trên VPS:
#   command="/usr/local/sbin/nas-pull-wrapper db /var/backups/purchasing/ready",restrict ssh-ed25519 AAAA... nas-db
# Ghi "heartbeat" (mỗi lần NAS kết nối) rồi chạy rrsync chỉ-đọc. Tham số: <tên-key> <thư-mục>
HB=${HB:-/var/lib/nasbackup-hb}
RRSYNC=${RRSYNC:-/usr/bin/rrsync}
touch "$HB/$1" 2>/dev/null || true   # lỗi ghi heartbeat không được chặn việc backup
exec "$RRSYNC" -ro "$2"
```

### B.5. `watchdog.sh` (VPS)

```bash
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
```

### B.6. `pull-backup.sh` (NAS)

```bash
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
```

## 8. Câu hỏi mở

1. **Slice 4: app có còn là nơi tạo backup không?** Đề xuất của tôi: giữ script bash làm bản vĩnh viễn, app chỉ hiển thị trạng thái và tải DB + `.env`; quyết định sau khi Slice 1 chạy ổn khoảng một tuần. Lập luận ban đầu "app chết 4 lần" cần chỉnh lại: đường scheduler (CLI) vẫn zip được 1,8 GB; hỏng là ở khâu giao hàng (Drive) và ở đường web. Lý do còn lại là độc lập với deploy/artisan và dễ kiểm chứng tính hợp lệ.
2. **RTO và khôi phục sang VPS mới:** chấp nhận mất bao lâu khi VPS hỏng? Uploads đẩy từ NAS (sau tường lửa) lên VPS mới bằng cách nào (NAS đẩy bằng key khác, hay qua máy trung gian)? Slice 2 sẽ đo con số thật.
3. **Ai là người làm restore drill ngoài bạn** (Slice 2 yêu cầu một người khác làm theo runbook)?
4. **Dữ kiện Slice 0 còn thiếu** (mục 9 bên dưới).

## 9. Kết quả Slice 0 (điền tiếp)

| Mục | Giá trị |
|---|---|
| Thư mục uploads thực tế | `storage/app/public/supplier_reports` và `storage/app/public/proposal_files`; không còn thư mục nào khác trong `public`; `storage/app/private` rỗng |
| Dung lượng uploads | 1,8 GB (1,6 GB + 226 MB) |
| Dung lượng `database.sql` | 5,3 MB, 17 bảng |
| Distro VPS / user PHP | Ubuntu 24.04.3 LTS / `www-data` |
| Có `rrsync` / `zip` / `unzip` | `rrsync`: có (`/usr/bin/rrsync`, rsync 3.2.7). `unzip`: có. **`zip`: chưa cài.** Gửi mail: dùng `curl` (đã có) + SMTP trong `.env`, không cần cài gì |
| MySQL hay MariaDB, phiên bản | **MariaDB 10.11.13** |
| Engine các bảng | Mọi bảng đều InnoDB (truy vấn bảng không-InnoDB trả về rỗng) |
| `config:cache` trên production | **Không bật** (không có `bootstrap/cache/config.php`), nên `env()` hiện vẫn hoạt động |
| `APP_TIMEZONE` trên production | `Asia/Ho_Chi_Minh` (`APP_ENV=production`) |
| Web server / giới hạn PHP của web | **Apache2** (không phải nginx/PHP-FPM); Supervisor đang chạy. Web `memory_limit=128M`. Giới hạn thời gian chưa biết: ba lần chết đều cách lúc bắt đầu request khoảng 90 giây (10:22:21, 10:45:44, 10:47:06). Không còn quan trọng nếu nút thủ công chỉ tải DB + `.env` |
| NAS: DSM | **7.1.1-42962 update 9** (user SSH `adm`) |
| NAS: bash / rsync | **bash 4.4.23** (đủ cho mảng kết hợp); **rsync 3.1.2**, protocol 31 (cũ, xem rủi ro ở mục 5) |
| NAS: công cụ | Có `stat`, `timeout`, `flock`, `python3`. **Không có `unzip`** (script tự dùng `python3` để kiểm nội dung zip) |
| NAS: đã kiểm | `stat -c %Y` hoạt động, `timeout` nhận số giây và thoát mã 124 khi hết giờ, Python 3.8.12 |
| NAS: `df -P /volume1` | `/dev/mapper/cachedev_0 11220937608 4976085148 6244852460 45% /volume1` (cột 5 = `45%`, còn trống khoảng 6,2 TB; có SSD cache) |
| NAS: SMTP / Snapshot | SMTP trong DSM Notification: **đã cấu hình, gửi thử thành công**. Snapshot Replication: **đã cài, chưa cấu hình** |
| NAS: filesystem | `/volume1` là **Btrfs** (`rw,nodev,relatime,ssd,synoacl,space_cache=v2,auto_reclaim_space`). Có `synoacl` (ACL của Synology): rsync đã dùng `--no-perms --no-owner --no-group` nên không đụng tới ACL |
| NAS: chưa kiểm | Gói MariaDB và phiên bản (Slice 2), Task Scheduler chạy được bằng user riêng không (quyết định khi tạo task; dự phòng là root) |
| SMTP của app (`.env`) | `MAIL_MAILER=smtp`, `MAIL_HOST=mail.honghafeed.com.vn`, `MAIL_PORT=587`, không đặt `MAIL_ENCRYPTION` (cổng 587: STARTTLS), `MAIL_FROM_ADDRESS=no-reply@honghafeed.com.vn` |
| Queue worker đang chạy | **Có**: `queue:work --sleep=3 --tries=3 --max-time=3600` |
| Cron `schedule:run` | **Có** (chạy mỗi phút) |
| Backup hiện tại còn chạy | **Không** (success giả, không có file; mục 0) |
| Đĩa VPS | 40 GB, dùng 28 GB (gồm khoảng 9 GB rác backup), trống 10 GB |

## 10. Thay đổi so với bản 2026-11-03

- Thêm mục 0 (hiện trạng thật) và đảo thứ tự slice: DB và restore drill trước, uploads sau.
- RPO DB 1 giờ: dump hằng giờ, retention theo tầng (mục 3.2) thay cho "7 bản, 60 ngày", kèm bất biến NAS ⊇ VPS.
- Hợp đồng đổi tên `auto_backup_{configId}_…` thành `db_…` (không còn phụ thuộc cấu hình nhiều config của app); `.ok` chỉ do NAS tạo.
- Bỏ câu "có thể bỏ Slice 2 nếu Slice 4 làm xong" (đảo ngược rủi ro: backup lại phụ thuộc app). Script bash là bản chính ở giai đoạn đầu.
- Cảnh báo từ VPS gửi bằng `curl` đọc SMTP từ `.env` (không cài thêm gói, không phụ thuộc app).
- Thêm cảnh báo do VPS tự canh (heartbeat + watchdog); script NAS ghi log và trạng thái, kiểm độ mới theo bản đã xác minh.
- Sửa lỗi script cũ: `--partial` cộng `--ignore-existing` để lại zip cụt vĩnh viễn; `set -e` cộng rsync mã 24 làm bỏ dở các bước sau; không có timeout và khóa chạy chồng; chạy root với `-a`; user "không shell" làm `command=` không chạy; sha256 chỉ chứng minh truyền tải; `.ok` do VPS gửi được tin; bản hỏng được tính vào "7 bản" retention.
- Nút thủ công chỉ tải DB + `.env`; liệt kê 14 lỗi đã xác nhận trong code (Slice 4); sửa link `../app/...`.
- Ghi rõ rủi ro không mã hóa là **đã chấp nhận**.
