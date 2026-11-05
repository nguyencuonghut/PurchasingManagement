<?php

namespace App\Http\Controllers;

use App\Models\BackupConfiguration;
use App\Services\AutoBackupService;
use App\Services\BackupBusyException;
use App\Services\BackupStatusService;
use App\Services\GoogleDriveService;
use App\Services\ManualBackupService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Session;
use Inertia\Inertia;

class BackupController extends Controller
{
    /**
     * Display backup page
     */
    public function index(BackupStatusService $status)
    {
        // Chỉ admin mới có quyền backup
        $user = request()->user();
        if (optional($user->role)->name !== 'Quản trị') {
            abort(403, 'Bạn không có quyền truy cập chức năng này.');
        }

        return Inertia::render('BackupIndex', [
            'backupStatus' => $status->get(),
        ]);
    }

    /**
     * Display auto backup configurations
     */
    public function configurations()
    {
        // Chỉ admin mới có quyền
        $user = request()->user();
        if (optional($user->role)->name !== 'Quản trị') {
            abort(403, 'Bạn không có quyền truy cập chức năng này.');
        }

        $configurations = BackupConfiguration::with(['creator', 'logs' => function($query) {
            $query->latest()->limit(3);
        }])
        ->get()
        ->map(function ($config) {
            // Add computed attributes for frontend
            $config->formatted_last_run_at = $config->formatted_last_run_at;
            $config->formatted_next_run_at = $config->formatted_next_run_at;
            $config->schedule_description = $config->schedule_description;
            return $config;
        });

        return Inertia::render('BackupConfigurations', [
            'configurations' => $configurations,
            'appBackupEnabled' => (bool) config('backup.app_backup_enabled'),
            'googleDriveEnabled' => (bool) config('backup.google_drive_enabled'),
        ]);
    }

    /**
     * Store new backup configuration
     */
    public function storeConfiguration(Request $request)
    {
        $user = $request->user();
        if (optional($user->role)->name !== 'Quản trị') {
            abort(403, 'Bạn không có quyền thực hiện thao tác này.');
        }

        if ($blocked = $this->appBackupDisabledResponse()) {
            return $blocked;
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'schedule' => 'required|array',
            'backup_options' => 'required|array',
            'notification_emails' => 'required|array|min:1',
            'notification_emails.*' => 'email',
            'retention_days' => 'required|integer|min:1|max:365',
            'google_drive_enabled' => 'boolean',
            'google_drive_config' => 'nullable|array'
        ]);

        // Google Drive đã ngừng dùng: chỉ nhận khi được bật tường minh bằng cấu hình
        $driveEnabled = (bool) config('backup.google_drive_enabled') && $request->boolean('google_drive_enabled');

        // Get Google Drive config with tokens from session if enabled
        $googleDriveConfig = null;
        if ($driveEnabled) {
            $sessionConfig = Session::get('google_drive_config');
            if ($sessionConfig && isset($sessionConfig['tokens'])) {
                $googleDriveConfig = $sessionConfig;
            } elseif ($request->google_drive_config) {
                // Fallback to request config but log warning
                Log::warning('Google Drive enabled but no tokens in session, using request config');
                $googleDriveConfig = $request->google_drive_config;
            }
        }

        $config = BackupConfiguration::create([
            'name' => $request->name,
            'schedule' => $request->schedule,
            'backup_options' => $request->backup_options,
            'google_drive_enabled' => $driveEnabled,
            'google_drive_config' => $googleDriveConfig,
            'notification_emails' => $request->notification_emails,
            'retention_days' => $request->retention_days,
            'created_by' => $user->id
        ]);

        // Tính toán next_run_at
        $config->updateNextRunTime();

        return redirect()->back()->with('flash', [
            'type' => 'success',
            'message' => 'Cấu hình backup đã được tạo thành công!'
        ]);
    }

    /**
     * Test Google Drive connection
     */
    public function testGoogleDrive(Request $request, GoogleDriveService $googleDriveService)
    {
        $user = $request->user();
        if (optional($user->role)->name !== 'Quản trị') {
            abort(403, 'Bạn không có quyền thực hiện thao tác này.');
        }

        try {
            // Get tokens from session instead of request config
            $tokens = Session::get('google_drive_tokens');

            if (!$tokens) {
                return response()->json([
                    'success' => false,
                    'message' => '❌ Chưa có tokens Google Drive. Vui lòng kết nối lại.'
                ]);
            }

            // Set tokens for the service
            $googleDriveService->setTokens($tokens);

            // Test connection by trying to get user info or list a folder
            if ($googleDriveService->testConnection()) {
                return response()->json([
                    'success' => true,
                    'message' => '✅ Kết nối Google Drive thành công! Có thể upload backup.'
                ]);
            } else {
                return response()->json([
                    'success' => false,
                    'message' => '❌ Không thể kết nối với Google Drive. Tokens có thể đã hết hạn.'
                ]);
            }
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => '❌ Lỗi kết nối: ' . $e->getMessage()
            ]);
        }
    }    /**
     * Update backup configuration
     */
    public function updateConfiguration(Request $request, BackupConfiguration $configuration)
    {
        $user = $request->user();
        if (optional($user->role)->name !== 'Quản trị') {
            abort(403, 'Bạn không có quyền thực hiện thao tác này.');
        }

        $request->validate([
            'name' => 'required|string|max:255',
            'schedule' => 'required|array',
            'backup_options' => 'required|array',
            'notification_emails' => 'required|array|min:1',
            'notification_emails.*' => 'email',
            'retention_days' => 'required|integer|min:1|max:365',
            'google_drive_enabled' => 'boolean',
            'google_drive_config' => 'nullable|array'
        ]);

        $driveEnabled = (bool) config('backup.google_drive_enabled') && $request->boolean('google_drive_enabled');

        // Get Google Drive config with tokens from session if enabled
        $googleDriveConfig = null;
        if ($driveEnabled) {
            $sessionConfig = Session::get('google_drive_config');
            if ($sessionConfig && isset($sessionConfig['tokens'])) {
                $googleDriveConfig = $sessionConfig;
            } elseif ($request->google_drive_config) {
                // Keep existing config if no new session config
                $googleDriveConfig = $request->google_drive_config;
            } elseif ($configuration->google_drive_config) {
                // Keep existing database config
                $googleDriveConfig = $configuration->google_drive_config;
            }
        }

        $attributes = [
            'name' => $request->name,
            'schedule' => $request->schedule,
            'backup_options' => $request->backup_options,
            'google_drive_enabled' => $driveEnabled,
            'notification_emails' => $request->notification_emails,
            'retention_days' => $request->retention_days,
        ];
        if ($driveEnabled) {
            $attributes['google_drive_config'] = $googleDriveConfig;
        }
        // Khi Google Drive đang tắt, giữ nguyên token đã lưu (không xóa dữ liệu của người dùng khi tắt tính năng)
        $configuration->update($attributes);

        // Tính toán lại next_run_at
        $configuration->updateNextRunTime();

        return redirect()->back()->with('flash', [
            'type' => 'success',
            'message' => 'Cấu hình backup đã được cập nhật thành công!'
        ]);
    }

    /**
     * Delete backup configuration
     */
    public function deleteConfiguration(Request $request, BackupConfiguration $configuration)
    {
        $user = $request->user();
        if (optional($user->role)->name !== 'Quản trị') {
            abort(403, 'Bạn không có quyền thực hiện thao tác này.');
        }

        $configName = $configuration->name;

        // Delete related logs first
        $configuration->logs()->delete();

        // Delete the configuration
        $configuration->delete();

        return redirect()->back()->with('flash', [
            'type' => 'success',
            'message' => "Đã xóa cấu hình backup '{$configName}' thành công"
        ]);
    }

    /**
     * Toggle backup configuration active status
     */
    public function toggleConfiguration(Request $request, BackupConfiguration $configuration)
    {
        $user = $request->user();
        if (optional($user->role)->name !== 'Quản trị') {
            abort(403, 'Bạn không có quyền thực hiện thao tác này.');
        }

        // Tạm dừng thì luôn được; kích hoạt chỉ khi backup tự động trong ứng dụng được bật có chủ đích
        if ($request->boolean('is_active') && ($blocked = $this->appBackupDisabledResponse())) {
            return $blocked;
        }

        $configuration->update([
            'is_active' => $request->boolean('is_active')
        ]);

        return redirect()->back()->with('flash', [
            'type' => 'success',
            'message' => $request->boolean('is_active') ? 'Đã kích hoạt cấu hình backup' : 'Đã tạm dừng cấu hình backup'
        ]);
    }

    /**
     * Manual run backup configuration
     */
    public function runConfiguration(Request $request, BackupConfiguration $configuration, AutoBackupService $autoBackupService)
    {
        $user = $request->user();
        if (optional($user->role)->name !== 'Quản trị') {
            abort(403, 'Bạn không có quyền thực hiện thao tác này.');
        }

        if ($blocked = $this->appBackupDisabledResponse()) {
            return $blocked;
        }

        try {
            $log = $autoBackupService->executeBackup($configuration);

            if ($log->status === 'success') {
                return redirect()->back()->with('flash', [
                    'type' => 'success',
                    'message' => 'Backup đã được thực hiện thành công!'
                ]);
            } else {
                return redirect()->back()->with('flash', [
                    'type' => 'error',
                    'message' => 'Backup thất bại: ' . $log->error_message
                ]);
            }
        } catch (\Throwable $e) {
            return redirect()->back()->with('flash', [
                'type' => 'error',
                'message' => 'Có lỗi xảy ra: ' . $e->getMessage()
            ]);
        }
    }

    /**
     * Nút "Backup thủ công": tải về DB + .env.
     * Uploads không nằm trong bản tải này vì đã có bản sao trên NAS (trước đây gộp 1,8 GB uploads trong một request web).
     */
    public function backup(Request $request, ManualBackupService $manualBackup)
    {
        // Chỉ admin mới có quyền backup
        $user = $request->user();
        if (optional($user->role)->name !== 'Quản trị') {
            abort(403, 'Bạn không có quyền thực hiện backup.');
        }

        try {
            $zipPath = $manualBackup->create();
        } catch (BackupBusyException $e) {
            return redirect()->route('backup.index')->with('flash', [
                'type' => 'error',
                'message' => 'Đang có một backup khác chạy. Vui lòng thử lại sau ít phút.',
            ]);
        } catch (\Throwable $e) {
            Log::error('Manual backup failed: ' . $e->getMessage(), ['exception' => get_class($e)]);

            return redirect()->route('backup.index')->with('flash', [
                'type' => 'error',
                'message' => 'Backup thất bại: ' . $e->getMessage(),
            ]);
        }

        Log::info('Manual backup downloaded', ['user_id' => $user->id, 'size' => @filesize($zipPath)]);

        return response()
            ->download($zipPath, 'backup_' . now()->format('Y-m-d_H-i-s') . '.zip')
            ->deleteFileAfterSend(true);
    }

    /**
     * Backup tự động do ứng dụng tạo đã được thay bằng script + NAS (xem config/backup.php).
     * Trả về response chặn thao tác, hoặc null nếu tính năng được bật có chủ đích.
     */
    private function appBackupDisabledResponse()
    {
        if (config('backup.app_backup_enabled')) {
            return null;
        }

        return redirect()->back()->with('flash', [
            'type' => 'error',
            'message' => 'Backup tự động trong ứng dụng đã tạm dừng vì đã chuyển sang backup về NAS. Xem trạng thái ở trang "Backup thủ công".',
        ]);
    }
}
