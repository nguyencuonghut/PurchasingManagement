<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Backup tự động trong ứng dụng được thay bằng script trên VPS + NAS (NAS_BACKUP_PLAN.md).
 * Cấu hình cũ chỉ ẩn trên giao diện thì vẫn chạy và vẫn upload/xóa file trên Google Drive, nên tắt luôn trong dữ liệu.
 *
 * Không xóa gì: token Google Drive trong `google_drive_config` được giữ nguyên (xóa/mã hóa ở Slice 5-6).
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::table('backup_configurations')->update([
            'is_active' => false,
            'google_drive_enabled' => false,
        ]);
    }

    public function down(): void
    {
        // Không khôi phục: không còn biết cấu hình nào đã bật trước đó, và bật lại là việc có chủ đích (BACKUP_APP_ENABLED).
    }
};
