<?php

namespace Tests\Unit;

use App\Services\BackupBusyException;
use App\Services\ManualBackupService;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

/**
 * Không chạy mysqldump thật: Process::fake() thay thế, và nội dung database.sql do test tự ghi.
 * Không dùng DB.
 */
class ManualBackupServiceTest extends TestCase
{
    private string $tmp;
    private string $envFile;
    private string $dir;

    /** Ghi lại những gì lần gọi mysqldump giả "nhìn thấy" lúc nó chạy. */
    private array $seen = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->tmp = sys_get_temp_dir() . '/backup-test-' . bin2hex(random_bytes(6));
        mkdir($this->tmp, 0700, true);
        $this->dir = $this->tmp . '/backups';
        $this->envFile = $this->tmp . '/env-source';
        file_put_contents($this->envFile, "APP_KEY=base64:test\nDB_PASSWORD=p@ss\"word\\x\n");

        config([
            'database.default' => 'mysql',
            'database.connections.mysql' => [
                'driver' => 'mysql', 'host' => 'db.test', 'port' => '3307', 'database' => 'shop',
                'username' => 'appuser', 'password' => 'p@ss"word\\x #1',
            ],
            'backup.mysqldump_binary' => 'mysqldump',
        ]);
        $this->seen = [];
    }

    protected function tearDown(): void
    {
        $this->rrm($this->tmp);
        parent::tearDown();
    }

    private function rrm(string $p): void
    {
        if (is_dir($p) && ! is_link($p)) {
            foreach (scandir($p) as $e) {
                $e === '.' || $e === '..' || $this->rrm("$p/$e");
            }
            @rmdir($p);
        } elseif (file_exists($p)) {
            @unlink($p);
        }
    }

    private function service(): ManualBackupService
    {
        return new ManualBackupService($this->dir, $this->envFile);
    }

    /** Dựng mysqldump giả: ghi $sql vào --result-file, trả mã thoát $exit. */
    private function fakeDump(string $sql, int $exit = 0, string $stderr = ''): void
    {
        Process::fake(function (PendingProcess $p) use ($sql, $exit, $stderr): ProcessResult {
            $cmd = (array) $p->command;
            $this->seen['command'] = $cmd;
            foreach ($cmd as $arg) {
                if (str_starts_with($arg, '--result-file=')) {
                    file_put_contents(substr($arg, 14), $sql);
                }
                if (str_starts_with($arg, '--defaults-extra-file=')) {
                    $cnf = substr($arg, 22);
                    $this->seen['cnf'] = file_get_contents($cnf);
                    $this->seen['cnf_perms'] = fileperms($cnf) & 0777;
                }
            }

            return Process::result('', $stderr, $exit);
        });
    }

    private const GOOD_SQL = "-- MariaDB dump\nCREATE TABLE t (id int);\nINSERT INTO t VALUES (1);\n-- Dump completed on 2026-11-05  9:05:01\n";

    private function leftovers(): array
    {
        return is_dir($this->dir) ? array_values(array_diff(scandir($this->dir), ['.', '..'])) : [];
    }

    public function test_tao_zip_chi_gom_database_sql_va_env(): void
    {
        $this->fakeDump(self::GOOD_SQL);

        $zip = $this->service()->create();

        $z = new ZipArchive();
        $this->assertTrue($z->open($zip, ZipArchive::CHECKCONS));
        $this->assertSame(2, $z->numFiles);
        $this->assertSame(self::GOOD_SQL, $z->getFromName('database.sql'));
        $this->assertSame(file_get_contents($this->envFile), $z->getFromName('.env'));
        $z->close();
    }

    public function test_sau_khi_xong_chi_con_file_zip_thu_muc_tam_bi_xoa(): void
    {
        $this->fakeDump(self::GOOD_SQL);

        $zip = $this->service()->create();

        $this->assertSame([basename($zip)], $this->leftovers());
    }

    public function test_mat_khau_khong_nam_tren_dong_lenh_ma_o_file_cau_hinh_quyen_0600(): void
    {
        $this->fakeDump(self::GOOD_SQL);

        $this->service()->create();

        $this->assertStringNotContainsString('p@ss', implode(' ', $this->seen['command']));
        $this->assertStringStartsWith('--defaults-extra-file=', $this->seen['command'][1], 'phải là tùy chọn đầu tiên');
        $this->assertSame(0600, $this->seen['cnf_perms']);
        // ký tự " và \ trong mật khẩu được thoát đúng
        $this->assertStringContainsString('password="p@ss\\"word\\\\x #1"', $this->seen['cnf']);
        $this->assertStringContainsString('user="appuser"', $this->seen['cnf']);
        $this->assertStringContainsString('port="3307"', $this->seen['cnf']);
    }

    public function test_mysqldump_loi_thi_nem_loi_va_khong_de_lai_file(): void
    {
        $this->fakeDump('', 2, "mysqldump: Got error: 1045: Access denied\n");

        try {
            $this->service()->create();
            $this->fail('phải ném RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('mã 2', $e->getMessage());
            $this->assertStringContainsString('Access denied', $e->getMessage());
            $this->assertStringNotContainsString('p@ss', $e->getMessage());
        }
        $this->assertSame([], $this->leftovers());
    }

    public function test_dump_bi_cut_thieu_dong_dump_completed_thi_tu_choi(): void
    {
        $this->fakeDump("CREATE TABLE t (id int);\nINSERT INTO t VALUES (1);\n");

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Dump completed');
        try {
            $this->service()->create();
        } finally {
            $this->assertSame([], $this->leftovers());
        }
    }

    public function test_dump_rong_thi_tu_choi(): void
    {
        $this->fakeDump('');

        $this->expectException(RuntimeException::class);
        try {
            $this->service()->create();
        } finally {
            $this->assertSame([], $this->leftovers());
        }
    }

    public function test_thieu_env_thi_nem_loi_va_khong_de_lai_file(): void
    {
        $this->fakeDump(self::GOOD_SQL);
        unlink($this->envFile);

        try {
            $this->service()->create();
            $this->fail('phải ném RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('.env', $e->getMessage());
        }
        $this->assertSame([], $this->leftovers());
    }

    public function test_dang_co_backup_khac_chay_thi_tu_choi_va_chay_lai_duoc_sau_khi_nha_khoa(): void
    {
        $this->fakeDump(self::GOOD_SQL);

        $held = Cache::lock('backup:manual', 60);
        $this->assertTrue($held->get());
        try {
            $this->service()->create();
            $this->fail('phải ném BackupBusyException');
        } catch (BackupBusyException) {
            // đúng
        }
        $this->assertSame([], $this->leftovers(), 'bị từ chối thì không được tạo gì');
        Process::assertNothingRan();

        $held->release();
        $this->assertFileExists($this->service()->create());
    }

    public function test_khoa_duoc_nha_ca_khi_loi_nen_lan_sau_van_chay_duoc(): void
    {
        $this->fakeDump('', 2);
        try {
            $this->service()->create();
        } catch (RuntimeException) {
        }

        $this->fakeDump(self::GOOD_SQL);
        $this->assertFileExists($this->service()->create());
    }

    public function test_hai_lan_lien_tiep_trong_cung_giay_khong_giam_len_nhau(): void
    {
        $this->fakeDump(self::GOOD_SQL);

        $a = $this->service()->create();
        $b = $this->service()->create();

        $this->assertNotSame($a, $b);
        $this->assertFileExists($a);
        $this->assertFileExists($b);
    }

    public function test_don_cac_file_tam_cu_do_lan_chay_bi_kill_de_lai_nhung_khong_dung_file_khac(): void
    {
        mkdir($this->dir, 0750, true);
        $old = time() - 3 * 3600;
        mkdir("{$this->dir}/manual-old/sub", 0700, true);
        file_put_contents("{$this->dir}/manual-old/sub/database.sql", 'x');
        touch("{$this->dir}/manual-old", $old);
        file_put_contents("{$this->dir}/backup_old.zip", 'x');
        touch("{$this->dir}/backup_old.zip", $old);
        file_put_contents("{$this->dir}/backup_new.zip", 'x');           // còn mới: giữ
        file_put_contents("{$this->dir}/note.txt", 'x');                  // tên lạ: không đụng
        touch("{$this->dir}/note.txt", $old);

        $this->fakeDump(self::GOOD_SQL);
        $zip = $this->service()->create();

        $left = $this->leftovers();
        sort($left);
        $expected = ['backup_new.zip', basename($zip), 'note.txt'];
        sort($expected);
        $this->assertSame($expected, $left);
    }
}
