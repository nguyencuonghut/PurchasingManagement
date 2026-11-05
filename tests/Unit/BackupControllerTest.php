<?php

namespace Tests\Unit;

use App\Http\Controllers\BackupController;
use App\Models\BackupConfiguration;
use App\Models\BackupLog;
use App\Models\Role;
use App\Models\User;
use App\Services\AutoBackupService;
use App\Services\BackupBusyException;
use App\Services\ManualBackupService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Mockery;
use RuntimeException;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Tests\TestCase;

/**
 * Gọi thẳng các hàm của controller với user và model dựng trong bộ nhớ, nên không cần DB.
 * Các nhánh bị chặn phải trả về TRƯỚC khi chạm tới DB (nếu chạm tới thì test lỗi vì không có kết nối).
 */
class BackupControllerTest extends TestCase
{
    private function requestAs(?string $roleName, array $data = []): Request
    {
        $user = (new User())->forceFill(['id' => 1, 'name' => 'tester']);
        $user->setRelation('role', $roleName === null ? null : (new Role())->forceFill(['name' => $roleName]));

        $request = Request::create('/backup', 'POST', $data);
        $request->setUserResolver(fn () => $user);

        return $request;
    }

    private function flash(RedirectResponse $r): array
    {
        return $r->getSession()->get('flash');
    }

    public function test_khong_phai_quan_tri_thi_bi_403_khi_tai_backup(): void
    {
        $service = Mockery::mock(ManualBackupService::class);
        $service->shouldNotReceive('create');

        try {
            (new BackupController())->backup($this->requestAs('Nhân viên'), $service);
            $this->fail('phải bị từ chối');
        } catch (HttpException $e) {
            $this->assertSame(403, $e->getStatusCode());
        }
    }

    public function test_quan_tri_tai_duoc_file_zip_va_file_bi_xoa_sau_khi_gui(): void
    {
        $zip = tempnam(sys_get_temp_dir(), 'bk');
        file_put_contents($zip, 'zipdata');
        $service = Mockery::mock(ManualBackupService::class);
        $service->shouldReceive('create')->once()->andReturn($zip);

        $response = (new BackupController())->backup($this->requestAs('Quản trị'), $service);

        $this->assertInstanceOf(BinaryFileResponse::class, $response);
        $this->assertStringContainsString('attachment', $response->headers->get('Content-Disposition'));
        $this->assertMatchesRegularExpression('/backup_\d{4}-\d{2}-\d{2}_\d{2}-\d{2}-\d{2}\.zip/', $response->headers->get('Content-Disposition'));
        $this->assertTrue((fn () => $this->deleteFileAfterSend)->call($response), 'file tạm phải được xóa sau khi gửi');
        @unlink($zip);
    }

    public function test_dang_co_backup_khac_chay_thi_bao_loi_ro_rang_khong_tai_file(): void
    {
        $service = Mockery::mock(ManualBackupService::class);
        $service->shouldReceive('create')->once()->andThrow(new BackupBusyException('busy'));

        $response = (new BackupController())->backup($this->requestAs('Quản trị'), $service);

        $this->assertInstanceOf(RedirectResponse::class, $response);
        $this->assertSame('error', $this->flash($response)['type']);
        $this->assertStringContainsString('backup khác', $this->flash($response)['message']);
    }

    public function test_loi_khi_tao_backup_thi_hien_ly_do_that_thay_vi_im_lang(): void
    {
        $service = Mockery::mock(ManualBackupService::class);
        $service->shouldReceive('create')->once()->andThrow(new RuntimeException('mysqldump lỗi (mã 2): Access denied'));

        $response = (new BackupController())->backup($this->requestAs('Quản trị'), $service);

        $this->assertSame('error', $this->flash($response)['type']);
        $this->assertStringContainsString('Access denied', $this->flash($response)['message']);
    }

    public function test_khi_backup_trong_ung_dung_tat_thi_khong_tao_duoc_cau_hinh_moi(): void
    {
        config(['backup.app_backup_enabled' => false]);

        $response = (new BackupController())->storeConfiguration($this->requestAs('Quản trị', ['name' => 'x']));

        $this->assertSame('error', $this->flash($response)['type']);
        $this->assertStringContainsString('tạm dừng', $this->flash($response)['message']);
    }

    public function test_khi_backup_trong_ung_dung_tat_thi_khong_kich_hoat_duoc(): void
    {
        config(['backup.app_backup_enabled' => false]);
        $config = Mockery::mock(BackupConfiguration::class)->makePartial();
        $config->shouldNotReceive('update');

        $response = (new BackupController())->toggleConfiguration($this->requestAs('Quản trị', ['is_active' => true]), $config);

        $this->assertSame('error', $this->flash($response)['type']);
    }

    public function test_tam_dung_cau_hinh_luon_duoc_phep_ke_ca_khi_backup_trong_ung_dung_tat(): void
    {
        config(['backup.app_backup_enabled' => false]);
        $config = Mockery::mock(BackupConfiguration::class)->makePartial();
        $config->shouldReceive('update')->once()->with(['is_active' => false]);

        $response = (new BackupController())->toggleConfiguration($this->requestAs('Quản trị', ['is_active' => false]), $config);

        $this->assertSame('success', $this->flash($response)['type']);
    }

    public function test_chuoi_false_gui_len_tu_form_cung_duoc_hieu_la_tat_khong_phai_bat(): void
    {
        // Trước đây `'is_active' => $request->is_active` lưu nguyên chuỗi; "false" là chuỗi khác rỗng nên dễ thành true
        config(['backup.app_backup_enabled' => false]);
        $config = Mockery::mock(BackupConfiguration::class)->makePartial();
        $config->shouldReceive('update')->once()->with(['is_active' => false]);

        $response = (new BackupController())->toggleConfiguration($this->requestAs('Quản trị', ['is_active' => 'false']), $config);

        $this->assertSame('Đã tạm dừng cấu hình backup', $this->flash($response)['message']);
    }

    public function test_khi_backup_trong_ung_dung_tat_thi_khong_chay_tay_duoc(): void
    {
        config(['backup.app_backup_enabled' => false]);
        $auto = Mockery::mock(AutoBackupService::class);
        $auto->shouldNotReceive('executeBackup');

        $response = (new BackupController())->runConfiguration($this->requestAs('Quản trị'), new BackupConfiguration(), $auto);

        $this->assertSame('error', $this->flash($response)['type']);
    }

    public function test_khi_duoc_bat_co_chu_dich_thi_chay_tay_van_hoat_dong_va_bao_dung_ket_qua(): void
    {
        config(['backup.app_backup_enabled' => true]);
        $failed = (new BackupLog())->forceFill(['status' => 'failed', 'error_message' => 'hết dung lượng']);
        $auto = Mockery::mock(AutoBackupService::class);
        $auto->shouldReceive('executeBackup')->once()->andReturn($failed);

        $response = (new BackupController())->runConfiguration($this->requestAs('Quản trị'), new BackupConfiguration(), $auto);

        $this->assertSame('error', $this->flash($response)['type']);
        $this->assertStringContainsString('hết dung lượng', $this->flash($response)['message']);
    }

    public function test_khong_phai_quan_tri_thi_khong_chay_tay_duoc_du_co_bat(): void
    {
        config(['backup.app_backup_enabled' => true]);
        $auto = Mockery::mock(AutoBackupService::class);
        $auto->shouldNotReceive('executeBackup');

        $this->expectException(HttpException::class);
        (new BackupController())->runConfiguration($this->requestAs('Nhân viên'), new BackupConfiguration(), $auto);
    }

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }
}
