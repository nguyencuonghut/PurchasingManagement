<?php

namespace App\Services;

use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Đọc trạng thái hệ thống backup thật (script trên VPS + NAS) để hiển thị trong ứng dụng.
 * Chỉ ĐỌC: tên/kích thước/giờ của bản DB trong ready/, và mtime của file heartbeat (mỗi lần NAS kết nối thì ghi lại).
 */
class BackupStatusService
{
    public function __construct(
        private readonly ?string $readyDir = null,
        private readonly ?string $heartbeatDir = null,
        private readonly ?int $staleMinutes = null,
    ) {
    }

    /**
     * level: ok | error | unknown. `messages` là các lý do cần chú ý, để hiển thị nguyên văn.
     */
    public function get(?CarbonInterface $now = null): array
    {
        $now ??= Carbon::now();
        $stale = $this->staleMinutes ?? (int) config('backup.stale_minutes', 180);
        $readyDir = $this->readyDir ?? config('backup.ready_dir');
        $hbDir = $this->heartbeatDir ?? config('backup.heartbeat_dir');

        $messages = [];
        $level = 'ok';

        // 1. Bản DB đã hoàn tất (có .sha256: script ghi sau cùng) mới nhất trong ready/
        $latest = null;
        $completed = 0;
        $names = is_dir($readyDir) ? @scandir($readyDir) : false;
        if ($names === false) {
            $level = 'unknown';
            $messages[] = 'Không đọc được thư mục backup trên VPS (' . $readyDir . '). Cần cấp quyền liệt kê cho người chạy PHP: setfacl -m u:www-data:rx ' . $readyDir;
        } else {
            $done = array_values(array_filter(
                $names,
                fn ($n) => preg_match('/^db_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}\.zip\.sha256$/', $n) === 1
                    && is_file($readyDir . '/' . substr($n, 0, -7))
            ));
            sort($done);
            $completed = count($done);
            if ($completed === 0) {
                $level = 'error';
                $messages[] = 'Chưa có bản DB hoàn tất nào trong thư mục backup trên VPS.';
            } else {
                $zip = $readyDir . '/' . substr(end($done), 0, -7);
                $mtime = @filemtime($zip);
                $latest = [
                    'name' => basename($zip),
                    'size' => @filesize($zip) ?: null,
                    'at' => $this->iso($mtime),
                    'age_minutes' => $this->ageMinutes($now, $mtime),
                ];
                if ($latest['age_minutes'] !== null && $latest['age_minutes'] > $stale) {
                    $level = 'error';
                    $messages[] = "Bản DB mới nhất đã {$latest['age_minutes']} phút tuổi (ngưỡng $stale phút): cron dump trên VPS có thể đã ngừng.";
                }
            }
        }

        // 2. Heartbeat của NAS. `db` bắt buộc; `up` (uploads) chưa từng có thì coi là chưa cấu hình, không báo lỗi.
        $heartbeats = [];
        foreach (['db' => 'Kéo bản DB', 'up' => 'Kéo uploads'] as $key => $label) {
            $mtime = @filemtime($hbDir . '/' . $key);
            $exists = $mtime !== false;
            $age = $exists ? $this->ageMinutes($now, $mtime) : null;
            $isStale = $exists && $age !== null && $age > $stale;
            $heartbeats[$key] = [
                'key' => $key,
                'label' => $label,
                'exists' => $exists,
                'last_at' => $exists ? $this->iso($mtime) : null,
                'age_minutes' => $age,
                'stale' => $isStale,
            ];
            if ($key === 'db' && ! $exists) {
                $level = 'error';
                $messages[] = 'NAS chưa từng kết nối để kéo bản DB (không có heartbeat).';
            } elseif ($isStale) {
                $level = 'error';
                $messages[] = "NAS không kéo '$key' đã $age phút (ngưỡng $stale phút): kiểm tra NAS và Task Scheduler.";
            }
        }

        return [
            'level' => $level,
            'messages' => $messages,
            'stale_minutes' => $stale,
            'latest' => $latest,
            'completed_count' => $completed,
            'heartbeats' => $heartbeats,
            'checked_at' => $now->toIso8601String(),
        ];
    }

    private function ageMinutes(CarbonInterface $now, int|false $mtime): ?int
    {
        return $mtime === false ? null : max(0, intdiv($now->getTimestamp() - $mtime, 60));
    }

    private function iso(int|false $mtime): ?string
    {
        return $mtime === false ? null : Carbon::createFromTimestamp($mtime, config('app.timezone'))->toIso8601String();
    }
}
