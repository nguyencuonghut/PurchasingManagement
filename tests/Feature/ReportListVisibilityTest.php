<?php

namespace Tests\Feature;

use App\Models\Department;
use App\Models\Role;
use App\Models\SupplierSelectionReport;
use App\Models\User;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Ai thấy phiếu nào trong trang danh sách /supplier_selection_reports (đi qua route, middleware, controller thật).
 *
 * Cần MariaDB/MySQL THẬT (có whereHas, enum, khóa ngoại). Vì `migrate:fresh` xóa sạch DB, test này CHỈ chạy khi tên DB
 * kết thúc bằng `_test`; mặc định bị bỏ qua, nên `php artisan test` không bao giờ động tới DB phát triển trong .env.
 *
 * Chạy:
 *   docker run -d --name purchasing-test-db -e MARIADB_ROOT_PASSWORD=x -e MARIADB_DATABASE=purchasing_test \
 *       -p 127.0.0.1:3399:3306 mariadb:10.11
 *   DB_CONNECTION=mysql DB_HOST=127.0.0.1 DB_PORT=3399 DB_DATABASE=purchasing_test DB_USERNAME=root DB_PASSWORD=x \
 *       php artisan test --filter=ReportListVisibilityTest
 *
 * Lỗi thực tế đã dẫn tới test này (2026-12): Admin Thu Mua tạo phiếu và chọn Admin Thu Mua KHÁC thì chính người tạo
 * không thấy phiếu trong danh sách (bộ lọc chỉ xét adm_id), nên không gửi duyệt được.
 */
class ReportListVisibilityTest extends TestCase
{
    private static bool $migrated = false;

    private Department $tm;

    /** @var array<string,int> */
    private array $roles;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        $db = (string) config('database.connections.' . config('database.default') . '.database');
        if (! str_ends_with($db, '_test')) {
            $this->markTestSkipped("Chỉ chạy trên DB có tên kết thúc bằng _test (đang là '$db'): test này xóa sạch DB.");
        }

        if (! self::$migrated) {
            Artisan::call('migrate:fresh', ['--force' => true]);
            Artisan::call('db:seed', ['--class' => 'RoleSeeder', '--force' => true]);
            Artisan::call('db:seed', ['--class' => 'DepartmentSeeder', '--force' => true]);
            self::$migrated = true;
        }

        DB::beginTransaction();
        $this->withoutVite();
        $this->tm = Department::where('code', 'TM')->firstOrFail();
        $this->roles = Role::pluck('id', 'name')->all();
    }

    protected function tearDown(): void
    {
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function user(string $name, string $role): User
    {
        return User::create([
            'name' => $name,
            'email' => 'u' . (++$this->seq) . '@example.test',
            'password' => 'x',
            'status' => 'On',
            'role_id' => $this->roles[$role],
            'department_id' => $this->tm->id,
        ]);
    }

    private function report(User $creator, ?User $admin, string $status = 'draft'): SupplierSelectionReport
    {
        return SupplierSelectionReport::create([
            'code' => '2026/TM/' . (++$this->seq),
            'description' => 'test',
            'file_path' => 'x',
            'creator_id' => $creator->id,
            'adm_id' => $admin?->id,
            'status' => $status,
        ]);
    }

    /** @return int[] id các phiếu mà $viewer thấy trong danh sách (trang 1, mọi phiếu của test này) */
    private function listedIds(User $viewer): array
    {
        $ids = [];
        $this->actingAs($viewer)->get('/supplier_selection_reports?per_page=1000')
            ->assertOk()
            // Closure thường, KHÔNG dùng arrow fn: arrow fn bắt biến theo giá trị nên `&$ids` sẽ không ghi ra ngoài.
            ->assertInertia(function (Assert $page) use (&$ids) {
                $page->component('SupplierSelectionReportIndex')
                    ->where('reports.data', function ($data) use (&$ids) {
                        $ids = collect($data)->pluck('id')->sort()->values()->all();

                        return true;
                    });
            });

        return $ids;
    }

    public function test_admin_thu_mua_sees_a_report_they_created_even_when_another_admin_is_chosen(): void
    {
        $adminA = $this->user('Admin A', 'Admin Thu Mua');
        $adminB = $this->user('Admin B', 'Admin Thu Mua');
        $mine = $this->report($adminA, $adminB, 'draft');

        $this->assertSame([$mine->id], $this->listedIds($adminA));
    }

    public function test_admin_thu_mua_still_sees_reports_assigned_to_them_by_someone_else(): void
    {
        $adminA = $this->user('Admin A', 'Admin Thu Mua');
        $staff = $this->user('Staff', 'Nhân viên mua hàng');
        $assigned = $this->report($staff, $adminA, 'director_approved');

        $this->assertSame([$assigned->id], $this->listedIds($adminA));
    }

    public function test_admin_thu_mua_does_not_see_reports_unrelated_to_them(): void
    {
        $adminA = $this->user('Admin A', 'Admin Thu Mua');
        $adminB = $this->user('Admin B', 'Admin Thu Mua');
        $staff = $this->user('Staff', 'Nhân viên mua hàng');
        $this->report($staff, $adminB, 'director_approved');
        $this->report($adminB, $adminB, 'draft');

        $this->assertSame([], $this->listedIds($adminA));
    }

    public function test_nhan_vien_mua_hang_sees_own_draft_but_not_a_colleagues_draft(): void
    {
        $a = $this->user('A', 'Nhân viên mua hàng');
        $b = $this->user('B', 'Nhân viên mua hàng');
        $admin = $this->user('Admin', 'Admin Thu Mua');
        $own = $this->report($a, $admin, 'draft');
        $this->report($b, $admin, 'draft');

        $this->assertSame([$own->id], $this->listedIds($a));
    }
}
