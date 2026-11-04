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
| Chưa biết | Distro VPS, có `rrsync`/`zip`/`unzip` không, MySQL hay MariaDB và phiên bản, `config:cache`, `APP_TIMEZONE`, web server (không thấy cấu hình ở `/etc/php/*/fpm` và `/etc/nginx`) |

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
| `mysqldump` lỗi, đĩa VPS thiếu, dump cụt, zip hỏng | `db-backup.sh` trên VPS | Mail ngay từ VPS (không phụ thuộc app) |
| Không có bản dump mới quá 3 giờ | `watchdog.sh` trên VPS | Mail (tối đa 1 mail mỗi 6 giờ mỗi loại) |
| **NAS ngừng kéo** (tắt, treo, mất mạng, hỏng SMTP của DSM) | `watchdog.sh` trên VPS, nhờ heartbeat | Mail nếu quá 3 giờ không có kết nối |
| Bản trên NAS hỏng, hoặc `database.sql` cụt dù sha256 khớp | `pull-backup.sh` trên NAS | Cách ly bản đó, script thoát mã 1, DSM gửi mail |
| Hỏng ngầm trên đĩa NAS (bit rot) | `pull-backup.sh`, kiểm lại sha256 mỗi ngày | Cách ly, script thoát mã 1; VPS còn bản tốt thì kéo lại |
| NAS đầy trên 85%, VPS còn dưới 1 GB trống | NAS script / `watchdog.sh` | Mail |

Heartbeat được ghi **lúc NAS kết nối**, nên chứng minh NAS còn sống và còn gọi ra, không chứng minh lần kéo đã xong; phần "kéo xong và hợp lệ" do script NAS báo. VPS và NAS cùng chết một lúc thì không ai báo (chấp nhận).

## 4. Các slice

Mỗi slice đứng độc lập và kiểm chứng được. Slice 0 đến 3 **không sửa code app**.

### Slice 0: Dữ kiện còn thiếu (không code, khoảng 15 phút)

Phần lớn đã điền ở mục 9. Còn lại, chạy trên VPS và NAS:

- [ ] VPS: distro, `which rrsync zip unzip mysqldump msmtp mail`, `mysql --version` (MySQL hay MariaDB, phiên bản), `config:cache` có bật không, `APP_TIMEZONE`, web server nào đang phục vụ.
- [ ] VPS: `sudo -u www-data` ghi được vào `/var/backups/purchasing/ready/` không (chỉ cần nếu sau này app ghi vào đó), và user `nasbackup` (sẽ tạo) đọc được `storage/app/public` không (`namei -l` theo từng cấp thư mục).
- [ ] NAS: `bash --version` (cần bản 4 trở lên vì script dùng mảng kết hợp), `rsync --version`, có `unzip` không (không có thì script chỉ kiểm sha256, mất bước kiểm nội dung zip), `stat -c`, cổng SMTP đã cấu hình trong DSM Notification chưa, DSM có Snapshot Replication chưa.
- [ ] NAS: Task Scheduler có chạy được bằng user DSM riêng (không phải root) không.

**Xong khi:** mục 9 đã điền đủ.

### Slice 1: Đường ống DB (VPS dump hằng giờ, NAS kéo, heartbeat, cảnh báo)

Mục tiêu: có backup **đầy đủ và có giá trị bảo vệ thật** trong vài ngày, trước khi đụng tới uploads hay app.

VPS:
- [ ] MySQL: tạo user `backup@localhost` với quyền tối thiểu (xem Phụ lục A), file `/root/.my-backup.cnf` quyền `600`. Không dùng `root` của app và không đặt mật khẩu trên dòng lệnh.
- [ ] Cài `zip`, `unzip` và một công cụ gửi mail độc lập với app (ví dụ `msmtp` dùng cùng SMTP với `MAIL_*` trong `.env`), rồi sửa `notify.sh` cho đúng.
- [ ] Tạo user `nasbackup` **có shell `/bin/sh`** (không phải `nologin`, vì sshd chạy `command=` qua shell của user), home và `~/.ssh` do `root` sở hữu để user không sửa được `authorized_keys`. Phụ lục A.
- [ ] Cài `db-backup.sh`, `watchdog.sh`, `prune.sh`, `notify.sh`, `nas-pull-wrapper`; thư mục `ready/` quyền `2750 root:nasbackup`; thư mục heartbeat `/var/lib/nasbackup-hb`.
- [ ] `authorized_keys` của `nasbackup`: **chỉ key `db`** trong slice này (key `up` thêm ở Slice 3).
- [ ] Cron của root: dump mỗi giờ (phút 05), watchdog mỗi 30 phút.

NAS:
- [ ] Tạo shared folder `purchasing-backup`, **đặt quota** cho nó; tạo key `id_db`; `ssh` tay một lần để lưu host key vào đúng `known_hosts` của script (`-o UserKnownHostsFile=$KEYDIR/known_hosts`). Thư mục key đặt **ngoài** shared folder, quyền `700`, key `600`.
- [ ] Cài `pull-backup.sh` và `prune.sh`. Task Scheduler chạy mỗi giờ (phút 15, sau khi VPS dump xong): `PULL_UPLOADS=0 VPS=nasbackup@IP_VPS KEYDIR=/volume1/scripts/.ssh timeout 3h /bin/bash /volume1/scripts/pull-backup.sh`. Bật gửi mail khi script thoát bất thường. Phụ lục A.
- [ ] Btrfs snapshot hằng ngày, giữ khoảng 30 ngày, cho shared folder.

**Xong khi:** một ngày chạy trọn vẹn không cần can thiệp, NAS có đủ bản DB theo giờ, và các **bài kiểm tra lỗi** sau đều cho kết quả đúng (những mục đánh dấu ✓ đã được kiểm chứng cục bộ ở phụ lục, nhưng vẫn phải thử lại trên máy thật):
- (a) Chặn SSH rồi chạy script: nhận mail từ DSM. ✓ (thoát mã khác 0)
- (b) Tắt Task Scheduler trên NAS 4 giờ: nhận mail từ **VPS** về việc NAS ngừng kéo. ✓ (watchdog)
- (c) Đổi sai mật khẩu trong `/root/.my-backup.cnf`: nhận mail từ VPS, không có zip mới nào được công bố; sau đó sửa lại. ✓
- (d) Sửa một byte trong zip trên VPS trước khi NAS kéo: NAS cách ly bản đó và báo lỗi, lần sau không kéo lại. ✓
- (e) Ngắt mạng giữa lúc kéo: không có file cụt mang tên cuối, lần sau kéo tiếp được. ✓
- (f) NAS tắt 1 ngày rồi bật lại: tự bù các bản còn trên VPS (xem giới hạn ở mục 3.2).

### Slice 2: Restore drill và runbook

Mục tiêu: chứng minh bản backup khôi phục được, và đo thời gian thật. Làm ngay sau Slice 1.

- [ ] Import `database.sql` từ bản trên NAS vào một DB tạm **cùng loại và cùng major version với production** (dump MySQL 8 có thể không nhập được vào MariaDB của DSM vì collation `utf8mb4_0900_ai_ci`). So sánh số dòng các bảng chính với production. Lưu ý bảng `sessions`, `cache`, `jobs`, `failed_jobs` nằm trong dump: **đừng chạy queue worker trên DB tạm**, nếu không các job cũ sẽ gửi lại mail.
- [ ] Giải nén `.env` và kiểm tra khớp với `.env` đang chạy.
- [ ] Viết `docs/NAS_BACKUP_RESTORE.md` (thư mục `docs/` chưa có): từng bước khôi phục từ NAS và từ ổ cứng rời, thời gian ước tính, và cách xử lý khi **dựng lại sang VPS mới**: cài OS, nginx, PHP, composer, cron `schedule:run`, queue worker, `.env`, APP_KEY, phân quyền, `storage:link`; host key SSH của VPS mới sẽ làm `StrictHostKeyChecking=yes` thất bại cho tới khi cập nhật `known_hosts` trên NAS (cảnh báo sẽ nổ, đúng chỗ, nhưng runbook phải nhắc).
- [ ] Xác định chiều đẩy uploads từ NAS lên VPS mới, vì key hiện tại chỉ-đọc và NAS nằm sau tường lửa.

**Xong khi:** một người khác ngoài bạn làm theo runbook khôi phục được vào DB tạm, và thời gian đo được ghi vào tài liệu (đó là RTO thực tế).

### Slice 3: Đường ống uploads (kéo 1,8 GB thật)

Mục tiêu: thêm uploads vào đường ống đã chạy ổn. Chỉ đọc nên không ảnh hưởng production, nhưng lần kéo đầu tốn I/O.

- [ ] VPS: thêm key `up` vào `authorized_keys` với `nas-pull-wrapper up /var/www/PurchasingManagement/storage/app/public` (không phải thư mục cha, để không lộ `.env`). Đảm bảo `nasbackup` đọc được (ưu tiên ACL cho đúng thư mục, **không** thêm `nasbackup` vào nhóm của `www-data`).
- [ ] NAS: tạo key `id_uploads`, lưu host key; đổi `PULL_UPLOADS` về mặc định (1).
- [ ] **Lần kéo đầu chạy tay, ngoài giờ làm việc, có giới hạn băng thông** và chạy nền bằng `nohup` (DSM thường không có `tmux`): `nohup env BWLIMIT=5000 PULL_UPLOADS=1 VPS=... KEYDIR=... /bin/bash /volume1/scripts/pull-backup.sh &`. Theo dõi tải I/O của VPS. Task hằng giờ tự bỏ qua khi lần kéo đầu còn chạy (khóa chống chạy chồng).
- [ ] Thiết lập quy trình copy ra ổ cứng rời (công cụ và lịch do bạn chọn).

**Xong khi:**
- File upload mới trong app xuất hiện trên NAS trong vòng 1 giờ, thời gian lần kéo đầu và các lần sau được ghi lại.
- (a) Xóa file ở app thì file vẫn còn trên NAS. ✓ (b) Sửa file ở app thì NAS cập nhật. ✓ (c) Sửa file ở app rồi qua đêm: bản cũ còn trong snapshot (chỉ đúng với file đã tồn tại từ trước snapshot gần nhất).
- (d) Restore drill của Slice 2 mở được vài file uploads (ảnh, PDF, Excel) từ NAS, từ snapshot và từ ổ rời. Khi khôi phục nhớ loại thư mục `.rsync-partial`.

### Slice 4: App (phạm vi chưa chốt, xem câu hỏi mở số 1)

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

**Bắt buộc làm dù chọn hướng nào:**
- [ ] Nút "Backup thủ công" chỉ tải DB + `.env` (quyết định 9). Có khóa chống bấm trùng, thư mục tạm có hậu tố ngẫu nhiên, dọn dẹp trong `finally`, bắt `\Throwable`. Gộp thành một nơi tạo zip thay vì hai bản sao.
- [ ] Ẩn Google Drive **và** tắt `google_drive_enabled` / `is_active` trong dữ liệu config cũ (ẩn UI chưa đủ, config cũ vẫn upload và xóa file trong thư mục Drive).
- [ ] Trang backup hiện: bản DB đã hoàn tất mới nhất trong `ready/`, **heartbeat của NAS** (đọc mtime của `/var/lib/nasbackup-hb/db` và `up`), cảnh báo quá hạn, và đúng trạng thái thành công/thất bại (truy vấn `status='success'` riêng; hiển thị flash thật).

**Chỉ nếu app vẫn là nơi tạo backup (hướng "app tạo"):** sửa các lỗi 1, 2, 3, 5, 6, 10; ghi zip đúng thứ tự hợp đồng vào `ready/`; chạy thủ công qua Job (`$timeout` lớn hơn thời gian chạy và nhỏ hơn `retry_after`, queue riêng để không chặn mail); tách lớp chạy lệnh để test được; thêm test PHPUnit cho thứ tự ghi file, trạng thái khi mysqldump lỗi, và chống chạy trùng. Chạy song song với script ở Slice 1 một thời gian (tên file khác nhau) và đối chiếu.

**Hướng "script vĩnh viễn, app chỉ hiển thị":** bỏ việc tạo backup khỏi app; xóa `AutoBackupService`/cấu hình lịch/Drive sau khi đã chuyển đổi; các lỗi 1, 2, 3, 5, 6, 10, 11, 13 không còn áp dụng.

**Xong khi:** bấm nút thủ công không bị timeout và trang hiện đúng trạng thái, kể cả khi NAS ngừng kéo (heartbeat cũ thì trang phải cảnh báo).

### Slice 5: Chuyển đổi và dọn dẹp

- [ ] Chạy song song một tuần với hệ thống cũ nếu còn bật, rồi tắt hẳn.
- [ ] Thay `GOOGLE_DRIVE_SETUP.md` bằng tài liệu cài đặt NAS (hoặc trỏ tới tài liệu này); thêm biến NAS vào `.env.example` nếu có.
- [ ] Xoay vòng log (`backup-scheduler.log`, `laravel.log`) hoặc bỏ dòng log mỗi phút.
- [ ] Sửa link trong tài liệu (`../app/...` thành `app/...`, vì tài liệu nằm ở repo root).

### Slice 6 (tùy chọn): Củng cố

- [ ] Hyper Backup sang NAS thứ hai để đỡ phụ thuộc thao tác tay copy ổ cứng.
- [ ] Btrfs scrub hằng tháng; restore tự động hằng tháng vào MySQL/MariaDB dùng một lần (container) cùng major version với production, rồi so số dòng.
- [ ] Nâng DSM lên 7.2.x (kiểm tra tương thích DS918+); immutable snapshot theo tôi nhớ chỉ có từ 7.2, cần kiểm tra.
- [ ] Xóa hẳn code Google Drive.

## 5. Rủi ro

| Rủi ro | Cách giảm |
|---|---|
| Lần kéo uploads đầu làm nặng VPS production | Slice 3: chạy ngoài giờ, `BWLIMIT`, theo dõi I/O |
| NAS tắt quá 48 giờ nên mất các bản theo giờ ở giữa | Vẫn còn bản cuối mỗi ngày trong 14 ngày trên VPS; VPS tự cảnh báo sau 3 giờ không có kết nối |
| DB và uploads chụp ở hai thời điểm khác nhau | Chấp nhận lệch vài file; NAS kéo uploads ngay sau khi kéo DB |
| **Mất ổ cứng rời hoặc NAS bị xâm nhập: lộ toàn bộ dữ liệu và `.env`** | **Rủi ro đã chấp nhận (mục 1).** Quy trình ứng phó: đổi mật khẩu DB, APP_KEY, mật khẩu mail. Giữ quyền thư mục NAS chặt, chỉ admin truy cập |
| VPS bị chiếm có thể làm đầy NAS hoặc gài file lạ | Quota shared folder; rsync không theo symlink, không áp quyền/chủ sở hữu từ VPS; cảnh báo NAS đầy 85% |
| Hỏng ngầm trên đĩa NAS | Kiểm lại sha256 mỗi ngày; Btrfs scrub hằng tháng (Slice 6) |
| `rrsync` không có hoặc khác đường dẫn theo distro | Slice 0 kiểm tra; dự phòng là script `command=` tự viết (wrapper ở Phụ lục A đã gọi `rrsync` bằng đường dẫn tuyệt đối) |
| `fail2ban` trên VPS cấm IP văn phòng nếu NAS đăng nhập sai nhiều lần, có thể khóa luôn người vận hành | Kiểm tra cấu hình `fail2ban`; cân nhắc whitelist IP văn phòng |
| DB mất đồng bộ nếu bảng không dùng InnoDB (`--single-transaction` chỉ nhất quán với InnoDB) | Slice 0: kiểm engine của các bảng |
| Chuỗi ổ cứng rời phụ thuộc người | Slice 6: Hyper Backup sang NAS thứ hai |
| Bản DB zip chứa `.env`, nên 48 bản trên VPS đều chứa bí mật | Quyền thư mục `2750`, file `640`; chấp nhận theo quyết định 7 |

## 6. Phụ lục A: cài đặt (chưa chạy thử trên máy thật, cần chỉnh theo máy thật)

**MySQL: user chỉ-đọc cho việc dump** (chạy bằng quyền admin; tên DB lấy từ `.env`):

```sql
CREATE USER 'backup'@'localhost' IDENTIFIED BY '<mật-khẩu-mạnh>';
GRANT SELECT, SHOW VIEW, TRIGGER, LOCK TABLES, EVENT ON purchasing_management.* TO 'backup'@'localhost';
-- --routines có thể cần thêm SHOW_ROUTINE (MySQL >= 8.0.20) hoặc SELECT trên mysql.proc (MySQL 5.7/MariaDB).
-- Nếu mysqldump báo thiếu quyền PROCESS thì giữ --no-tablespaces (đã có sẵn trong DUMP_OPTS);
-- nếu báo option không hợp lệ (MariaDB), đặt DUMP_OPTS bỏ --no-tablespaces.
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
PULL_UPLOADS=0 VPS=nasbackup@IP_VPS KEYDIR=/volume1/scripts/.ssh timeout 3h /bin/bash /volume1/scripts/pull-backup.sh
```

Nếu Task Scheduler cho chọn user, ưu tiên một user DSM riêng (không phải root) sở hữu shared folder `purchasing-backup`.

## 7. Phụ lục B: script đã chạy thử cục bộ

**Đã kiểm chứng (68 kiểm tra, tất cả đạt):** 22 kiểm tra đơn vị (script dump VPS và hàm retention), 38 kiểm tra tích hợp (script NAS chạy qua **sshd thật** với `command=` là wrapper, `rrsync -ro` thật, `restrict`), 8 kiểm tra watchdog. Môi trường: rsync 3.5.1, OpenSSH 10.6, bash 5.3; `mysqldump`, `zip` và mail dùng bản giả (stub) trong thử nghiệm.

Các kịch bản đã chạy:
- Dump: thành công (zip + sha256 đúng định dạng, quyền `640`, không còn `.part`); `mysqldump` lỗi giữa chừng; dump thiếu dòng `-- Dump completed`; thiếu đĩa; dump nhỏ bất thường; thiếu `.env`.
- Retention: 2400 bản theo giờ (100 ngày) cho đúng số bản mong đợi ở cả hai phía; bản chưa xác minh không bị đụng tới; **bất biến "NAS ⊇ VPS" cho kết quả không có bản nào bị kéo lại**.
- NAS: lần kéo đầu; kéo lại không đổi; xóa và sửa file uploads; key `db` không đẩy được file lên VPS; zip hỏng (sha256 lệch); `.ok` giả do VPS gửi cộng zip rác; zip có sha256 khớp nhưng `database.sql` cụt; zip thiếu `.sha256` quá 60 phút; bản mới nhất quá cũ; mtime ở tương lai; chặn SSH (sai cổng); rsync mã 24 (bình thường) và 23 (lỗi); **ngắt giữa chừng khi kéo zip lớn** (không có file cụt mang tên cuối, không còn rsync mồ côi, lần sau kéo tiếp đúng); hai lần chạy chồng; khóa cũ do PID đã chết; heartbeat không ghi được mà vẫn kéo được; `PULL_UPLOADS=0`; kiểm lại sha256 hằng ngày phát hiện bản hỏng ngầm và kéo lại bản tốt.
- Watchdog: không báo khi ổn; báo NAS im, dump cũ, thiếu heartbeat, thiếu `.sha256`, thiếu đĩa; chống spam; tự reset khi hết lỗi.

**Chưa kiểm chứng (phải thử trên máy thật):** DSM (bash 4.4, busybox, `stat -c`, `unzip`), Task Scheduler và mail của DSM, `mysqldump` và MySQL thật, `zip`/`unzip` thật trên VPS, gửi mail thật, chạy bằng root và hành vi chown/ACL, Btrfs snapshot, rsync/rrsync phiên bản cũ hơn trên DSM và VPS, thời gian kéo uploads 1,8 GB.

**Hai bug đã bắt được trong lúc thử và đã sửa:** (1) wrapper dùng `: > file` để ghi heartbeat, nhưng `:` là special builtin nên lỗi redirect làm `sh` thoát và chặn luôn backup; đã đổi sang `touch ... || true`. (2) `timeout` chỉ kill script, rsync con vẫn sống tiếp (và chạy chồng với lần kế); đã chạy rsync nền, `wait`, và `trap` tín hiệu dừng.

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
    "$NOTIFY" "Dump DB lỗi trên $(hostname)" "vps-db-backup.sh thoát mã $rc lúc $(date '+%F %T'). Xem log của cron."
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

### B.3. `notify.sh` (VPS; sửa cho đúng công cụ gửi mail)

```sh
#!/bin/sh
# notify.sh <chủ đề> <nội dung>
# Gửi mail cho người vận hành. Sửa dòng dưới cho đúng công cụ gửi mail trên VPS (msmtp, mail...).
echo "$2" | mail -s "[Purchasing backup] $1" "${MAIL_TO:-admin@example.com}"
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
  "$NOTIFY" "Backup: $1 trên $(hostname)" "$2"
  : > "$stamp"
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

# 2. NAS còn kéo không (heartbeat do nas-pull-wrapper ghi)
for k in db up; do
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
# Chạy trên NAS bằng Task Scheduler, mỗi giờ:   timeout 3h /volume1/scripts/pull-backup.sh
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
have_unzip=0; command -v unzip >/dev/null 2>&1 && have_unzip=1
[ "$have_unzip" -eq 1 ] || log "CẢNH BÁO: NAS không có unzip, chỉ kiểm sha256, không kiểm nội dung zip"
check_zip() {
  [ "$have_unzip" -eq 1 ] || return 0
  unzip -tq -- "$1" > /dev/null 2>&1 || return 1
  unzip -p -- "$1" database.sql 2>/dev/null | tail -n 1 | grep -q -- '-- Dump completed' || return 1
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
| Distro VPS / user PHP | chưa biết / `www-data` |
| Có `rrsync` / `zip` / `unzip` | chưa kiểm |
| MySQL hay MariaDB, phiên bản | chưa kiểm |
| `config:cache` trên production | chưa kiểm |
| `APP_TIMEZONE` trên production | chưa kiểm (log hiện giờ địa phương) |
| Web server / giới hạn PHP của web | chưa biết (không thấy `/etc/php/*/fpm`, `/etc/nginx`); web `memory_limit=128M` |
| Queue worker đang chạy | **Có**: `queue:work --sleep=3 --tries=3 --max-time=3600` |
| Cron `schedule:run` | **Có** (chạy mỗi phút) |
| Backup hiện tại còn chạy | **Không** (success giả, không có file; mục 0) |
| Đĩa VPS | 40 GB, dùng 28 GB (gồm khoảng 9 GB rác backup), trống 10 GB |

## 10. Thay đổi so với bản 2026-11-03

- Thêm mục 0 (hiện trạng thật) và đảo thứ tự slice: DB và restore drill trước, uploads sau.
- RPO DB 1 giờ: dump hằng giờ, retention theo tầng (mục 3.2) thay cho "7 bản, 60 ngày", kèm bất biến NAS ⊇ VPS.
- Hợp đồng đổi tên `auto_backup_{configId}_…` thành `db_…` (không còn phụ thuộc cấu hình nhiều config của app); `.ok` chỉ do NAS tạo.
- Bỏ câu "có thể bỏ Slice 2 nếu Slice 4 làm xong" (đảo ngược rủi ro: backup lại phụ thuộc app). Script bash là bản chính ở giai đoạn đầu.
- Thêm cảnh báo do VPS tự canh (heartbeat + watchdog); script NAS ghi log và trạng thái, kiểm độ mới theo bản đã xác minh.
- Sửa lỗi script cũ: `--partial` cộng `--ignore-existing` để lại zip cụt vĩnh viễn; `set -e` cộng rsync mã 24 làm bỏ dở các bước sau; không có timeout và khóa chạy chồng; chạy root với `-a`; user "không shell" làm `command=` không chạy; sha256 chỉ chứng minh truyền tải; `.ok` do VPS gửi được tin; bản hỏng được tính vào "7 bản" retention.
- Nút thủ công chỉ tải DB + `.env`; liệt kê 14 lỗi đã xác nhận trong code (Slice 4); sửa link `../app/...`.
- Ghi rõ rủi ro không mã hóa là **đã chấp nhận**.
