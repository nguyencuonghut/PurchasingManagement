<?php

namespace Tests\Unit;

use App\Services\BackupStatusService;
use Carbon\Carbon;
use Tests\TestCase;

/** Dựng thư mục ready/ và heartbeat giả bằng file thật với mtime tùy ý. Không dùng DB. */
class BackupStatusServiceTest extends TestCase
{
    private string $tmp;
    private string $ready;
    private string $hb;
    private Carbon $now;

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/status-test-' . bin2hex(random_bytes(6));
        $this->ready = $this->tmp . '/ready';
        $this->hb = $this->tmp . '/hb';
        mkdir($this->ready, 0750, true);
        mkdir($this->hb, 0750, true);
        $this->now = Carbon::parse('2026-11-05 10:00:00', 'Asia/Ho_Chi_Minh');
    }

    protected function tearDown(): void
    {
        foreach (glob($this->ready . '/*') ?: [] as $f) {
            @unlink($f);
        }
        foreach (glob($this->hb . '/*') ?: [] as $f) {
            @unlink($f);
        }
        @rmdir($this->ready);
        @rmdir($this->hb);
        @rmdir($this->tmp);
        parent::tearDown();
    }

    private function svc(): BackupStatusService
    {
        return new BackupStatusService($this->ready, $this->hb, 180);
    }

    private function ago(int $minutes): int
    {
        return $this->now->getTimestamp() - $minutes * 60;
    }

    /** Tạo một bản DB hoàn tất (zip + sha256), zip có mtime cách đây $minutes phút. */
    private function dump(string $stamp, int $minutes, bool $withSha = true, int $size = 700): void
    {
        $zip = "{$this->ready}/db_$stamp.zip";
        file_put_contents($zip, str_repeat('x', $size));
        touch($zip, $this->ago($minutes));
        if ($withSha) {
            file_put_contents("$zip.sha256", "abc  db_$stamp.zip\n");
            touch("$zip.sha256", $this->ago($minutes));
        }
    }

    private function beat(string $key, int $minutes): void
    {
        touch("{$this->hb}/$key");
        touch("{$this->hb}/$key", $this->ago($minutes));
    }

    public function test_moi_thu_on_thi_level_ok(): void
    {
        $this->dump('2026-11-05_08-05-01', 115);
        $this->dump('2026-11-05_09-05-01', 55, size: 760000);
        $this->beat('db', 45);
        $this->beat('up', 45);

        $s = $this->svc()->get($this->now);

        $this->assertSame('ok', $s['level']);
        $this->assertSame([], $s['messages']);
        $this->assertSame('db_2026-11-05_09-05-01.zip', $s['latest']['name']);
        $this->assertSame(55, $s['latest']['age_minutes']);
        $this->assertSame(760000, $s['latest']['size']);
        $this->assertSame(2, $s['completed_count']);
        $this->assertSame(45, $s['heartbeats']['db']['age_minutes']);
        $this->assertFalse($s['heartbeats']['db']['stale']);
    }

    public function test_ban_dang_ghi_do_chua_co_sha256_khong_duoc_tinh(): void
    {
        $this->dump('2026-11-05_08-05-01', 115);
        $this->dump('2026-11-05_09-05-01', 5, withSha: false);   // zip đã có nhưng chưa hoàn tất
        $this->beat('db', 5);

        $s = $this->svc()->get($this->now);

        $this->assertSame('db_2026-11-05_08-05-01.zip', $s['latest']['name']);
        $this->assertSame(1, $s['completed_count']);
    }

    public function test_file_part_va_ten_la_bi_bo_qua(): void
    {
        $this->dump('2026-11-05_08-05-01', 115);
        file_put_contents("{$this->ready}/db_2026-11-05_09-05-01.zip.part", 'x');
        file_put_contents("{$this->ready}/random.zip.sha256", 'x');
        $this->beat('db', 5);

        $s = $this->svc()->get($this->now);

        $this->assertSame(1, $s['completed_count']);
        $this->assertSame('db_2026-11-05_08-05-01.zip', $s['latest']['name']);
    }

    public function test_ban_moi_nhat_qua_cu_thi_bao_loi(): void
    {
        $this->dump('2026-11-05_05-05-01', 235);
        $this->beat('db', 10);

        $s = $this->svc()->get($this->now);

        $this->assertSame('error', $s['level']);
        $this->assertStringContainsString('235 phút', $s['messages'][0]);
    }

    public function test_thu_muc_ready_rong_thi_bao_loi(): void
    {
        $this->beat('db', 10);

        $s = $this->svc()->get($this->now);

        $this->assertSame('error', $s['level']);
        $this->assertNull($s['latest']);
        $this->assertSame(0, $s['completed_count']);
    }

    public function test_nas_chua_tung_ket_noi_thi_bao_loi(): void
    {
        $this->dump('2026-11-05_09-05-01', 55);

        $s = $this->svc()->get($this->now);

        $this->assertSame('error', $s['level']);
        $this->assertFalse($s['heartbeats']['db']['exists']);
        $this->assertNull($s['heartbeats']['db']['last_at']);
    }

    public function test_heartbeat_db_cu_qua_nguong_thi_bao_loi_ke_ca_khi_dump_van_moi(): void
    {
        $this->dump('2026-11-05_09-05-01', 55);
        $this->beat('db', 200);   // NAS đã ngừng kéo, nhưng VPS vẫn dump

        $s = $this->svc()->get($this->now);

        $this->assertSame('error', $s['level']);
        $this->assertTrue($s['heartbeats']['db']['stale']);
        $this->assertStringContainsString('200 phút', implode(' ', $s['messages']));
    }

    public function test_uploads_chua_tung_cau_hinh_thi_khong_bao_loi(): void
    {
        $this->dump('2026-11-05_09-05-01', 55);
        $this->beat('db', 10);   // không có heartbeat `up`

        $s = $this->svc()->get($this->now);

        $this->assertSame('ok', $s['level']);
        $this->assertFalse($s['heartbeats']['up']['exists']);
        $this->assertFalse($s['heartbeats']['up']['stale']);
    }

    public function test_uploads_da_tung_keo_roi_ngung_thi_bao_loi(): void
    {
        $this->dump('2026-11-05_09-05-01', 55);
        $this->beat('db', 10);
        $this->beat('up', 300);

        $s = $this->svc()->get($this->now);

        $this->assertSame('error', $s['level']);
        $this->assertTrue($s['heartbeats']['up']['stale']);
    }

    public function test_khong_doc_duoc_thu_muc_ready_thi_level_unknown_va_van_co_heartbeat(): void
    {
        $this->beat('db', 10);
        $svc = new BackupStatusService($this->tmp . '/khong-ton-tai', $this->hb, 180);

        $s = $svc->get($this->now);

        $this->assertSame('unknown', $s['level']);
        $this->assertStringContainsString('setfacl', $s['messages'][0]);
        $this->assertNull($s['latest']);
        $this->assertTrue($s['heartbeats']['db']['exists']);
    }

    public function test_dung_nguong_thi_chua_bao_loi(): void
    {
        $this->dump('2026-11-05_09-05-01', 180);   // đúng 180 phút: chưa "quá"
        $this->beat('db', 180);

        $this->assertSame('ok', $this->svc()->get($this->now)['level']);
    }
}
