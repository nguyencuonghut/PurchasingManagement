# Khôi phục từ backup trên NAS

Tài liệu cho **người vận hành thứ hai** (không phải người dựng hệ thống backup). Thiết kế và quyết định nằm ở `NAS_BACKUP_PLAN.md`.

**Mức độ đã kiểm chứng của từng phần** (đọc kỹ trước khi dùng):

| Phần | Trạng thái |
|---|---|
| A. Diễn tập khôi phục DB trên máy dev | **Đã chạy thật** ngày 05/11/2026, mọi lệnh bên dưới đã cho kết quả đúng |
| B. Khôi phục DB trên production | **Chưa diễn tập**, chỉ là quy trình đề xuất |
| C. Khôi phục uploads lên VPS | **Chưa diễn tập**, chỉ là quy trình đề xuất |
| D. Dựng lại sang VPS mới | **Chưa diễn tập**, mới là danh sách việc |

## Quy ước

Mỗi khối lệnh nói rõ máy nào chạy, ở dòng `echo "[MÁY] ..."` đầu khối:

| Nhãn | Máy | Cách nhận biết qua dấu nhắc |
|---|---|---|
| DEV | Máy làm việc (Manjaro, shell zsh) | dấu nhắc `❯` kèm thư mục |
| VPS | Server production, đăng nhập `root` | `root@1137693-01:...#` |
| NAS | Synology DS019, user `adm` | `adm@DS019:/$` |

Khối cho DEV không dùng dòng `#` (zsh tương tác không coi nó là chú thích).

**Bảo mật:** bản backup chứa `.env` có mật khẩu. Chỉ giải nén trên máy của bạn, không gửi qua chat hay email, và xóa sau khi xong (mục A.6).

## Bản backup nằm ở đâu

| Nơi | Nội dung | Thời gian giữ |
|---|---|---|
| NAS `/volume1/purchasing-backup/db` | `db_<ngày>_<giờ>.zip` (chứa `database.sql` và `.env`), kèm `.sha256`. Chỉ tin bản có file `.zip.ok` (NAS đã tự xác minh) | mọi bản trong 72 giờ, bản cuối ngày 30 ngày, bản cuối tháng 12 tháng, tối thiểu 7 bản |
| NAS `/volume1/purchasing-backup/uploads` | bản sao `supplier_reports` và `proposal_files`, không bao giờ xóa theo VPS | không giới hạn (file xóa ở app vẫn còn) |
| NAS `quarantine/` | bản DB hỏng đã bị cách ly, đừng dùng | |
| Snapshot Replication của NAS | ảnh chụp hằng ngày của cả thư mục | khoảng 30 ngày (xác nhận lại cấu hình) |
| Ổ cứng rời | **chưa thiết lập** | |

## A. Diễn tập khôi phục DB trên máy dev (đã chạy thật)

Dựng một MariaDB 10.11 dùng một lần bằng docker (cùng dòng với production, 10.11.13). Không dùng MariaDB cài sẵn trên máy dev: khác phiên bản và dump có `DROP TABLE`, dễ ghi đè dữ liệu dev.

### A.1 DEV: lấy bản mới nhất từ NAS

Phần trong dấu nháy đơn của `ssh` tự chạy trên NAS; không cần đăng nhập vào NAS. SSH hỏi mật khẩu của `adm` một lần.

```bash
echo "[DEV] A.1 lấy bản DB từ NAS"
mkdir -p ~/restore-drill && cd ~/restore-drill
ssh adm@172.16.2.252 'cd /volume1/purchasing-backup/db && L=$(ls -1 *.zip.ok | sort | tail -n 1) && L=${L%.ok} && tar cf - "$L" "$L.sha256"' | tar xf -
ls -l
sha256sum -c ./*.zip.sha256
unzip -o ./*.zip -d extracted
ls -la extracted
tail -n 2 extracted/database.sql
```

Phải thấy: `sha256sum` báo `OK`; `extracted` có `database.sql` (khoảng 5,3 MB) và `.env`; dòng cuối của `database.sql` là `-- Dump completed on ...`. Nếu thiếu một trong ba, dừng lại và đừng dùng bản này.

### A.2 DEV: dựng MariaDB 10.11

```bash
echo "[DEV] A.2 dựng container MariaDB 10.11"
docker run -d --name restore-drill -e MARIADB_ROOT_PASSWORD=drill-only -p 127.0.0.1:3307:3306 mariadb:10.11
until [ "$(docker logs restore-drill 2>&1 | grep -c 'ready for connections')" -ge 2 ]; do sleep 2; done; echo "MariaDB sẵn sàng thật"
docker exec restore-drill mariadb -uroot -pdrill-only -e "CREATE DATABASE purchasing_management CHARACTER SET utf8mb4"; echo "tạo DB thoát mã: $?"
```

Vòng chờ đợi dòng `ready for connections` **hai lần**: lần đầu là server tạm của image, lần hai mới là server thật. `mariadb-admin ping` không dùng được để chờ vì nó báo thành công cả khi server tạm chưa đặt xong mật khẩu root. Cần `sudo` trước `docker` nếu bạn chưa thuộc nhóm `docker`.

### A.3 DEV: nạp dump

```bash
echo "[DEV] A.3 nạp dump vào container"
cd ~/restore-drill
date
time docker exec -i restore-drill mariadb -uroot -pdrill-only purchasing_management < extracted/database.sql; echo "import thoát mã: $?"
docker exec restore-drill mariadb -uroot -pdrill-only purchasing_management -N -e "SHOW TABLES" | wc -l
date
```

Phải thấy: import thoát mã `0` không có dòng lỗi, dòng cuối ra `17`. Ngày 05/11/2026 mất 2,56 giây.

### A.4 So số dòng với production (cần quyền truy cập VPS)

Hai khối chạy **liền nhau**. Bản backup có thể cũ hơn production vài giờ, nên bảng nghiệp vụ lệch vài dòng (production nhiều hơn) là bình thường; `sessions`, `cache`, `jobs`, `activity_logs` lệch tự do. Dấu hiệu xấu: bảng nghiệp vụ trong bản khôi phục có **nhiều dòng hơn** production, hoặc ít hơn nhiều.

```bash
echo "[VPS] A.4 đếm số dòng từng bảng của production"
date
for t in $(mysql --defaults-extra-file=/root/.my-backup.cnf -N -e "SHOW TABLES" purchasing_management); do echo "$t $(mysql --defaults-extra-file=/root/.my-backup.cnf -N -e "SELECT COUNT(*) FROM \`$t\`" purchasing_management)"; done
```

```bash
echo "[DEV] A.4 đếm số dòng từng bảng của bản khôi phục"
date
for t in $(docker exec restore-drill mariadb -uroot -pdrill-only -N -e "SHOW TABLES" purchasing_management); do echo "$t $(docker exec restore-drill mariadb -uroot -pdrill-only -N -e "SELECT COUNT(*) FROM \`$t\`" purchasing_management)"; done
```

Đối chiếu `.env` bằng mã băm (không in giá trị). Hai dòng phải giống nhau, trừ khi `.env` có sửa sau lúc backup:

```bash
echo "[VPS] A.4 mã băm .env đang chạy"
sha256sum /var/www/PurchasingManagement/.env
```

```bash
echo "[DEV] A.4 mã băm .env trong bản backup"
sha256sum ~/restore-drill/extracted/.env
```

### A.5 Kiểm tra DB khôi phục trỏ đúng tới file uploads trên NAS

DEV xuất `file_path` từ DB khôi phục; phần trong dấu nháy đơn của `ssh` tự chạy trên NAS để kiểm từng file có tồn tại không.

```bash
echo "[DEV] A.5 kiểm tra file_path trong DB khôi phục có đủ file trên NAS không"
cd ~/restore-drill
docker exec restore-drill mariadb -uroot -pdrill-only -N purchasing_management -e "SELECT file_path FROM proposal_files UNION ALL SELECT file_path FROM quotation_files UNION ALL SELECT file_path FROM supplier_selection_reports WHERE file_path IS NOT NULL AND file_path <> ''" > paths.txt
wc -l paths.txt
ssh adm@172.16.2.252 'while IFS= read -r p; do [ -f "/volume1/purchasing-backup/uploads/$p" ] || echo "THIẾU: $p"; done' < paths.txt > missing.txt
echo "số file thiếu trên NAS: $(wc -l < missing.txt)"
head -10 missing.txt
```

Phải thấy `số file thiếu trên NAS: 0`. Nếu khác 0: (1) file thật sự thiếu trên NAS (lỗi đường ống kéo, nghiêm trọng), hoặc (2) file đã thiếu sẵn trên production (bản ghi mồ côi). Kiểm trên VPS bằng `ls /var/www/PurchasingManagement/storage/app/public/<đường dẫn>` để phân biệt.

### A.6 DEV: dọn dẹp

Thư mục này chứa `.env` có mật khẩu, nên xóa ngay sau khi xong.

```bash
echo "[DEV] A.6 dọn dẹp"
docker rm -f restore-drill
cd ~ && rm -rf ~/restore-drill
```

### Số đo thật (05/11/2026)

| Bước | Thời gian |
|---|---|
| Nạp `database.sql` 5,3 MB vào MariaDB 10.11 | 2,56 giây |
| Từ lúc lấy bản đến lúc nạp xong (có kéo image Docker lần đầu) | khoảng 2 phút, phần lớn là tải image |

Chưa đo: B, C, D bên dưới. Đó mới là RTO thật khi sự cố xảy ra.

## B. Khôi phục DB trên production (CHƯA diễn tập)

Chỉ làm khi DB production hỏng hoặc mất. Tôi chưa chạy quy trình này. Làm theo thứ tự và dừng nếu bước nào cho kết quả lạ.

1. **VPS:** đưa ứng dụng vào bảo trì và dừng queue worker để không ghi vào DB trong lúc khôi phục: `cd /var/www/PurchasingManagement && php artisan down`, rồi `supervisorctl status` và dừng tiến trình queue worker.
2. **VPS:** nếu DB còn truy cập được, dump trạng thái hiện tại để có đường lùi: `mysqldump --defaults-extra-file=/root/.my-backup.cnf --single-transaction purchasing_management > /root/before-restore.sql`.
3. **DEV:** lấy bản đã xác minh theo A.1, rồi chép `database.sql` lên VPS (NAS không đẩy lên VPS được, vì khóa của NAS chỉ-đọc): `scp ~/restore-drill/extracted/database.sql root@171.244.140.90:/root/restore.sql`.
4. **VPS:** nạp vào DB production. Dump có `DROP TABLE IF EXISTS` nên các bảng được thay thế hoàn toàn: `mysql -u root -p purchasing_management < /root/restore.sql`.
5. **VPS:** kiểm số dòng như A.4, rồi `php artisan up` và khởi động lại queue worker.
6. Xóa `/root/restore.sql` khi xong.

## C. Khôi phục uploads lên VPS (CHƯA diễn tập)

NAS chỉ-đọc và nằm sau tường lửa, nên đi qua máy DEV làm trung gian (hai chặng):

```bash
echo "[DEV] C.1 kéo uploads từ NAS về DEV (loại thư mục tạm)"
mkdir -p ~/restore-uploads
rsync -a --exclude='.rsync-partial' adm@172.16.2.252:/volume1/purchasing-backup/uploads/ ~/restore-uploads/
```

```bash
echo "[DEV] C.2 đẩy uploads từ DEV lên VPS"
rsync -a ~/restore-uploads/ root@171.244.140.90:/var/www/PurchasingManagement/storage/app/public/
```

Rồi trên **VPS** đặt lại chủ sở hữu cho đúng người chạy PHP: `chown -R www-data:www-data /var/www/PurchasingManagement/storage/app/public`. Kiểm số file bằng `find ... -type f | wc -l` ở cả hai phía.

## D. Dựng lại sang VPS mới (CHƯA diễn tập)

Các việc cần làm, theo thứ tự. Chưa có thời gian đo.

1. Cài hệ điều hành và phần mềm giống production: **Apache2** (không phải nginx), PHP (ghi lại phiên bản hiện tại bằng `php -v` trên VPS cũ khi còn có thể), MariaDB 10.11, Composer, Supervisor, các extension PHP mà ứng dụng cần.
2. Lấy mã nguồn, chạy `composer install`.
3. Đặt `.env` từ bản backup (đã có `APP_KEY` đúng, không tạo mới, vì dữ liệu mã hóa phụ thuộc vào khóa này). Sửa lại các giá trị đặc thù của máy mới nếu cần.
4. Khôi phục DB (B.3 và B.4) và uploads (C).
5. `php artisan storage:link`, đặt quyền, cấu hình Apache vhost, cron `* * * * * cd /var/www/PurchasingManagement && php artisan schedule:run`, Supervisor cho queue worker.
6. **Đưa NAS kéo từ VPS mới:** đổi `VPS=nasbackup@IP_MỚI` trong Task Scheduler của NAS. Host key của VPS mới khác nên `StrictHostKeyChecking=yes` sẽ thất bại cho tới khi cập nhật `known_hosts` trên NAS (cảnh báo sẽ nổ, đúng chỗ). Cài lại user `nasbackup`, các script trong `deploy/vps/`, và thêm lại khóa của NAS vào `authorized_keys`.

## Ghi lại sau mỗi lần diễn tập

| Ngày | Người làm | Phần (A/B/C/D) | Thời gian | Vướng mắc |
|---|---|---|---|---|
| 05/11/2026 | người dựng hệ thống | A | xem bảng số đo ở trên | vòng chờ MariaDB (đã sửa trong A.2) |
