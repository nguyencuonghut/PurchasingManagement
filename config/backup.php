<?php

/*
 * Cấu hình chức năng backup trong ứng dụng.
 *
 * Việc backup thật (dump DB mỗi giờ, kéo về NAS) do script trên VPS và NAS đảm nhiệm, xem NAS_BACKUP_PLAN.md.
 * Ứng dụng chỉ (1) cho tải tay DB + .env và (2) hiển thị trạng thái của hệ thống kia.
 */
return [

    // Thư mục chứa các bản DB đã hoàn tất do script trên VPS tạo (cron root). Ứng dụng chỉ ĐỌC (tên, kích thước, giờ).
    // Thư mục này mặc định chỉ root và nhóm nasbackup vào được; cần cấp thêm quyền liệt kê cho người chạy PHP:
    //   setfacl -m u:www-data:rx /var/backups/purchasing/ready
    // (không cấp quyền đọc nội dung file: file trong đó chứa .env)
    'ready_dir' => env('BACKUP_READY_DIR', '/var/backups/purchasing/ready'),

    // Thư mục heartbeat do nas-pull-wrapper ghi mỗi lần NAS kết nối (file `db` và `up`).
    'heartbeat_dir' => env('BACKUP_HEARTBEAT_DIR', '/var/lib/nasbackup-hb'),

    // Quá ngưỡng này (phút) mà chưa có bản DB mới, hoặc NAS chưa kết nối, thì trang backup cảnh báo.
    // Giữ bằng ngưỡng của watchdog trên VPS (MAX_MIN, mặc định 180).
    'stale_minutes' => (int) env('BACKUP_STALE_MINUTES', 180),

    // Nơi tạo file tạm cho nút "Backup thủ công" (DB + .env).
    'manual_dir' => storage_path('app/backups'),
    'mysqldump_binary' => env('BACKUP_MYSQLDUMP', 'mysqldump'),
    'manual_timeout' => (int) env('BACKUP_MANUAL_TIMEOUT', 120),

    // Backup tự động do chính ứng dụng tạo (AutoBackupService, lịch trong trang "Auto Backup") đã được thay bằng
    // script + NAS. Tắt mặc định: không tạo/kích hoạt/chạy cấu hình, và scheduler không gọi backup:run-scheduled.
    // Chỉ bật lại (true) khi có chủ đích; xem Slice 4 trong NAS_BACKUP_PLAN.md về các lỗi đã biết của đường này.
    'app_backup_enabled' => filter_var(env('BACKUP_APP_ENABLED', false), FILTER_VALIDATE_BOOLEAN),

    // Google Drive: đã ngừng dùng (upload lỗi vẫn bị ghi là "thành công", token lưu rõ trong DB).
    'google_drive_enabled' => filter_var(env('BACKUP_GOOGLE_DRIVE_ENABLED', false), FILTER_VALIDATE_BOOLEAN),
];
