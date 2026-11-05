<?php

namespace App\Services;

use FilesystemIterator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Str;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Throwable;
use ZipArchive;

/**
 * Tạo file zip cho nút "Backup thủ công": chỉ gồm database.sql và .env (uploads đã có bản sao trên NAS).
 *
 * Là NƠI DUY NHẤT tạo zip thủ công (trước đây BackupController có một bản sao riêng của toàn bộ logic).
 * - Mỗi lần chạy dùng thư mục tạm có hậu tố ngẫu nhiên, nên hai request cùng giây không giẫm lên nhau.
 * - Có khóa (Cache::lock) chống chạy đồng thời.
 * - Mật khẩu DB đi qua file cấu hình quyền 0600 trong thư mục tạm, không nằm trên dòng lệnh (không lộ trong `ps`).
 * - Dọn thư mục tạm trong `finally`; việc dọn không bao giờ ném lỗi.
 */
class ManualBackupService
{
    private const LOCK_NAME = 'backup:manual';
    private const LOCK_SECONDS = 600;
    private const STALE_AFTER_SECONDS = 7200;

    public function __construct(
        private readonly ?string $baseDir = null,
        private readonly ?string $envPath = null,
    ) {
    }

    /**
     * @return string đường dẫn file zip; người gọi chịu trách nhiệm xóa file sau khi gửi (deleteFileAfterSend).
     *
     * @throws BackupBusyException nếu đang có backup thủ công khác chạy
     * @throws RuntimeException khi dump/đóng gói thất bại (thông báo không chứa mật khẩu)
     */
    public function create(): string
    {
        $lock = Cache::lock(self::LOCK_NAME, self::LOCK_SECONDS);
        if (! $lock->get()) {
            throw new BackupBusyException('Đang có một backup khác chạy.');
        }

        $dir = $this->baseDir ?? config('backup.manual_dir');
        $work = null;
        $zipPath = null;

        try {
            $this->purgeStale($dir);
            if (! is_dir($dir) && ! @mkdir($dir, 0750, true) && ! is_dir($dir)) {
                throw new RuntimeException("Không tạo được thư mục $dir");
            }

            $id = now()->format('Y-m-d_H-i-s') . '_' . Str::random(8);
            $work = $dir . '/manual-' . $id;
            $zipPath = $dir . '/backup_' . $id . '.zip';
            if (! mkdir($work, 0700)) {
                throw new RuntimeException('Không tạo được thư mục tạm');
            }

            $this->dumpDatabase($work);
            $this->copyEnv($work);
            $this->zip($work, $zipPath);

            return $zipPath;
        } catch (Throwable $e) {
            if ($zipPath !== null && is_file($zipPath)) {
                @unlink($zipPath);
            }
            throw $e;
        } finally {
            if ($work !== null) {
                $this->removeDir($work);
            }
            $lock->release();
        }
    }

    private function dumpDatabase(string $work): void
    {
        $cfg = config('database.connections.' . config('database.default'));
        if (! in_array($cfg['driver'] ?? '', ['mysql', 'mariadb'], true)) {
            throw new RuntimeException('Chỉ hỗ trợ backup MySQL/MariaDB');
        }
        foreach (['username', 'password', 'host', 'port', 'database'] as $key) {
            if (preg_match('/[\r\n]/', (string) ($cfg[$key] ?? ''))) {
                throw new RuntimeException("Giá trị cấu hình DB '$key' chứa ký tự xuống dòng");
            }
        }

        $cnf = $work . '/dump.cnf';
        $content = sprintf(
            "[client]\nuser=%s\npassword=%s\nhost=%s\nport=%s\n",
            $this->cnfValue((string) ($cfg['username'] ?? '')),
            $this->cnfValue((string) ($cfg['password'] ?? '')),
            $this->cnfValue((string) ($cfg['host'] ?? '127.0.0.1')),
            $this->cnfValue((string) ($cfg['port'] ?? '3306')),
        );
        if (file_put_contents($cnf, $content) === false) {
            throw new RuntimeException('Không ghi được file cấu hình tạm cho mysqldump');
        }
        chmod($cnf, 0600);

        $sql = $work . '/database.sql';
        $result = Process::timeout((int) config('backup.manual_timeout', 120))->run([
            config('backup.mysqldump_binary', 'mysqldump'),
            '--defaults-extra-file=' . $cnf,      // phải là tùy chọn đầu tiên
            '--single-transaction',
            '--routines',
            '--triggers',
            '--events',
            '--no-tablespaces',
            '--default-character-set=utf8mb4',
            '--result-file=' . $sql,
            (string) $cfg['database'],
        ]);

        if ($result->failed()) {
            $err = trim(Str::limit(trim($result->errorOutput()), 300));
            throw new RuntimeException('mysqldump lỗi (mã ' . $result->exitCode() . ')' . ($err !== '' ? ': ' . $err : ''));
        }
        if (! is_file($sql) || filesize($sql) === 0) {
            throw new RuntimeException('database.sql rỗng hoặc không được tạo');
        }
        if (! $this->endsWithDumpCompleted($sql)) {
            throw new RuntimeException('database.sql thiếu dòng "-- Dump completed" (dump bị cụt)');
        }
    }

    private function copyEnv(string $work): void
    {
        $src = $this->envPath ?? base_path('.env');
        if (! is_file($src)) {
            throw new RuntimeException('Không thấy file .env');
        }
        if (! copy($src, $work . '/.env')) {
            throw new RuntimeException('Không sao chép được .env');
        }
        chmod($work . '/.env', 0600);
    }

    private function zip(string $work, string $zipPath): void
    {
        $zip = new ZipArchive();
        $r = $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::EXCL);
        if ($r !== true) {
            throw new RuntimeException("Không tạo được file zip (mã $r)");
        }
        foreach (['database.sql', '.env'] as $name) {
            if (! $zip->addFile($work . '/' . $name, $name)) {
                $zip->close();
                throw new RuntimeException("Không thêm được $name vào zip");
            }
        }
        // close() mới là lúc dữ liệu thật sự được ghi; trước đây kết quả này không được kiểm tra
        if (! $zip->close()) {
            throw new RuntimeException('Ghi file zip thất bại');
        }

        $check = new ZipArchive();
        $ok = $check->open($zipPath, ZipArchive::CHECKCONS) === true
            && $check->numFiles === 2
            && $check->locateName('database.sql') !== false
            && $check->locateName('.env') !== false;
        $check->close();
        if (! $ok) {
            throw new RuntimeException('File zip vừa tạo không hợp lệ');
        }
    }

    /** Xóa thư mục tạm và zip tạm do các lần chạy bị kill để lại (chỉ các tên do chính dịch vụ này tạo). */
    public function purgeStale(string $dir, ?int $now = null): void
    {
        if (! is_dir($dir)) {
            return;
        }
        $now ??= time();
        foreach (@scandir($dir) ?: [] as $entry) {
            if (! preg_match('/^(manual-.+|backup_.+\.zip)$/', $entry)) {
                continue;
            }
            $path = $dir . '/' . $entry;
            $mtime = @filemtime($path);
            if ($mtime !== false && $now - $mtime > self::STALE_AFTER_SECONDS) {
                is_dir($path) ? $this->removeDir($path) : @unlink($path);
            }
        }
    }

    private function removeDir(string $dir): void
    {
        if (! is_dir($dir)) {
            return;
        }
        try {
            $it = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::CHILD_FIRST
            );
            foreach ($it as $f) {
                $f->isDir() && ! $f->isLink() ? @rmdir($f->getPathname()) : @unlink($f->getPathname());
            }
            @rmdir($dir);
        } catch (Throwable) {
            // dọn dẹp không bao giờ được ném lỗi
        }
    }

    private function endsWithDumpCompleted(string $file): bool
    {
        $size = filesize($file);
        $fh = fopen($file, 'rb');
        if ($fh === false) {
            return false;
        }
        fseek($fh, max(0, $size - 1024));
        $tail = (string) stream_get_contents($fh);
        fclose($fh);
        $lines = preg_split('/\R/', trim($tail));

        return str_contains((string) end($lines), '-- Dump completed');
    }

    /** Giá trị cho file cấu hình kiểu my.cnf: đặt trong nháy kép, thoát \ và ". */
    private function cnfValue(string $v): string
    {
        return '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $v) . '"';
    }
}
