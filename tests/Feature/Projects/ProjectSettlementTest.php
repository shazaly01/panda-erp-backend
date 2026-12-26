<?php

declare(strict_types=1);

namespace Tests\Feature\Projects;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\AccountMapping;
use App\Modules\Accounting\Models\CostCenter;
use App\Modules\Accounting\Models\Voucher;
use App\Modules\Accounting\Services\CostCenterService;
use App\Modules\Accounting\Services\VoucherService;
use App\Modules\Projects\Models\Project;
use App\Modules\Shareholding\Models\Member;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Shareholding\ShareholdingTestCase;

class ProjectSettlementTest extends ShareholdingTestCase
{
    protected Member $osman;
    protected Member $hassan;

    protected function setUp(): void
    {
        parent::setUp();

        config(['projects.enabled' => true]);
        $this->account('5', 'تكلفة المبيعات', AccountType::EXPENSE, AccountNature::Debit, false);
        $this->account('61', 'المصروفات الإدارية', AccountType::EXPENSE, AccountNature::Debit, false);
        $this->artisan('projects:install')->assertSuccessful();
        $this->grantAllToAdmin();

        $this->osman = $this->member('عثمان');
        $this->hassan = $this->member('حسن');
    }

    public function test_module_is_closed_and_hidden_until_enabled(): void
    {
        config(['projects.enabled' => false, 'shareholding.enabled' => false]);

        $this->getJson('/api/projects')->assertNotFound()->assertJsonPath('code', 'projects_disabled');
        $hidden = app(\App\Http\Controllers\Api\BrandingController::class)->index()->resolve()['hidden_modules'];
        $this->assertContains('projects', $hidden);
        $this->assertContains('shareholding', $hidden);

        config(['projects.enabled' => true]);
        $hidden = app(\App\Http\Controllers\Api\BrandingController::class)->index()->resolve()['hidden_modules'];
        $this->assertNotContains('projects', $hidden);
    }

    public function test_project_creates_its_cost_center_and_takes_default_percent(): void
    {
        $id = $this->project('الترحيل');
        $this->getJson("/api/projects/{$id}")->assertOk()
            ->assertJsonPath('data.name', 'الترحيل')
            ->assertJsonPath('data.supervisors_percent', 30)
            ->assertJsonPath('data.supervisors.0.name', 'عثمان');

        $this->putJson("/api/projects/{$id}", ['name' => 'النقل'])->assertOk()->assertJsonPath('data.name', 'النقل');
        $this->assertDatabaseHas('cost_centers', ['name' => 'النقل']);

        $this->postJson('/api/projects', ['name' => 'خارجي', 'funding_type' => 'external'])->assertCreated()->assertJsonPath('data.supervisors_percent', 50);
    }

    public function test_overlapping_cost_centers_and_wrong_shares_are_refused(): void
    {
        $service = app(CostCenterService::class);
        $parent = $service->createCostCenter(['name' => 'المشاريع', 'is_active' => true]);
        $child = $service->createCostCenter(['name' => 'السوبرماركت', 'parent_id' => $parent->id, 'is_active' => true]);

        $this->postJson('/api/projects', ['cost_center_id' => $child->id, 'funding_type' => 'internal'])->assertCreated();
        $this->postJson('/api/projects', ['cost_center_id' => $child->id, 'funding_type' => 'internal'])->assertUnprocessable();
        $this->postJson('/api/projects', ['cost_center_id' => $parent->id, 'funding_type' => 'internal'])->assertUnprocessable();
        $this->postJson('/api/projects', ['name' => 'فرعي آخر', 'parent_cost_center_id' => $parent->id, 'funding_type' => 'internal'])->assertCreated();

        $this->postJson('/api/projects', ['name' => 'خطأ', 'funding_type' => 'internal', 'supervisors' => [
            ['party_type' => 'member', 'party_id' => $this->osman->id, 'share_percent' => 60],
        ]])->assertUnprocessable()->assertJsonValidationErrors('supervisors');
        $this->assertDatabaseMissing('cost_centers', ['name' => 'خطأ']);

        $this->assertThrows(fn () => $service->deleteCostCenter($child), ValidationException::class);
    }

    public function test_full_agreed_example_from_project_profit_to_members(): void
    {
        $transport = $this->project('الترحيل', [60, 40]);
        $market = $this->project('السوبرماركت');
        $this->profit('2025-06-01', 1000000, $this->centerOf($transport));
        $this->loss('2025-07-01', 200000, $this->centerOf($market));
        $this->loss('2025-08-01', 100000);

        $this->terms();
        $this->cooperativePolicy();
        $ahmed = $this->member('أحمد');
        $sara = $this->member('سارة');
        $this->buy($ahmed, 15, '2025-01-01');
        $this->buy($sara, 10, '2025-05-01');

        // لا اعتماد قبل حساب نصيب المشرفين
        $draft = $this->postJson('/api/shareholding/distributions', ['fiscal_year_id' => $this->year->id])->assertCreated()->assertJsonCount(2, 'warnings');
        $approve = fn (int $id) => $this->postJson("/api/shareholding/distributions/{$id}/approve", ['decision_ref' => 'ج-1', 'decision_date' => '2025-12-31', 'entry_date' => '2025-12-31']);
        $approve($draft->json('data.id'))->assertUnprocessable()->assertJsonValidationErrors('fiscal_year_id');

        $this->getJson("/api/projects/{$transport}/settlement-preview?fiscal_year_id={$this->year->id}")->assertOk()->assertJsonPath('data.supervisors_amount', 300000);
        $this->settle($transport)->assertCreated()
            ->assertJsonPath('data.supervisors_amount', 300000)
            ->assertJsonPath('data.lines.0.amount', 180000)
            ->assertJsonPath('data.lines.1.amount', 120000);
        $this->settle($market)->assertCreated()
            ->assertJsonPath('data.supervisors_amount', 0)
            ->assertJsonPath('data.loss_carried_forward', 200000)
            ->assertJsonPath('data.journal_entry_id', null);

        $distribution = $this->postJson('/api/shareholding/distributions', ['fiscal_year_id' => $this->year->id])->assertOk()
            ->assertJsonPath('data.surplus', 400000)
            ->assertJsonPath('data.members_amount', 260000)
            ->assertJsonPath('warnings', []);
        $this->assertEquals([$ahmed->id => 180000, $sara->id => 80000], array_column($distribution->json('data.members'), 'amount', 'member_id'));
        $approve($distribution->json('data.id'))->assertOk();
        $this->assertBooksAreRight();
    }

    public function test_loss_is_covered_before_supervisors_share_of_next_year(): void
    {
        $id = $this->project('الترحيل');
        $this->loss('2025-03-01', 1000, $this->centerOf($id));
        $this->settle($id)->assertCreated();

        $this->profit('2026-03-01', 5000, $this->centerOf($id));
        $this->settle($id, $this->nextYear->id)->assertCreated()
            ->assertJsonPath('data.loss_brought_forward', 1000)
            ->assertJsonPath('data.base_amount', 4000)
            ->assertJsonPath('data.supervisors_amount', 1200);
        $this->assertBooksAreRight();
    }

    public function test_opening_loss_is_covered_first(): void
    {
        $id = $this->project('الترحيل', [100], ['opening_loss' => 400]);
        $this->profit('2025-03-01', 1000, $this->centerOf($id));

        $this->settle($id)->assertCreated()->assertJsonPath('data.supervisors_amount', 180);
        $this->putJson("/api/projects/{$id}", ['opening_loss' => 0])->assertUnprocessable();
    }

    public function test_supervisor_is_paid_and_paid_settlement_cannot_be_cancelled(): void
    {
        $id = $this->project('الترحيل', [50, 50]);
        $this->profit('2025-03-01', 1000, $this->centerOf($id));
        $settlement = $this->settle($id)->assertCreated()->json('data.id');
        $this->settle($id)->assertUnprocessable();

        $pay = fn (array $data = []) => $this->postJson('/api/projects/supervisors/pay', ['party_type' => 'member', 'party_id' => $this->osman->id, 'date' => '2025-12-31', 'box_id' => $this->box->id, ...$data]);
        $pay(['amount' => 151])->assertUnprocessable();
        $pay()->assertCreated()->assertJsonPath('voucher.amount', 150);
        $this->getJson('/api/projects/supervisors/balances')->assertOk()->assertJsonPath('total', 150)->assertJsonPath('data.0.name', 'حسن');

        $cancel = fn () => $this->postJson("/api/projects/settlements/{$settlement}/cancel", ['reason' => 'خطأ']);
        $cancel()->assertUnprocessable();
        app(VoucherService::class)->unpostVoucher(Voucher::latest('id')->first());
        $cancel()->assertOk()->assertJsonPath('data.status', 'cancelled');

        $payable = Account::findOrFail(AccountMapping::where('key', 'projects_supervisors_payable')->value('account_id'));
        $this->assertSame(0.0, round($payable->getCurrentBalance(), 2));
        $this->settle($id)->assertCreated()->assertJsonPath('data.supervisors_amount', 300);
        $this->assertBooksAreRight();
    }

    public function test_late_invoice_after_settlement_blocks_distribution_until_recalculated(): void
    {
        $this->terms(100, 0);
        $this->cooperativePolicy();
        $this->buy($this->osman, 10, '2025-01-01');

        $id = $this->project('الترحيل');
        $this->profit('2025-03-01', 1000, $this->centerOf($id));
        $settlement = $this->settle($id)->assertCreated()->json('data.id');
        $this->loss('2025-04-01', 100, $this->centerOf($id));

        $this->postJson('/api/shareholding/distributions', ['fiscal_year_id' => $this->year->id])->assertCreated()->assertJsonCount(1, 'warnings');

        $this->postJson("/api/projects/settlements/{$settlement}/cancel", ['reason' => 'فاتورة متأخرة'])->assertOk();
        $this->settle($id)->assertCreated()->assertJsonPath('data.supervisors_amount', 270);
        $this->postJson('/api/shareholding/distributions', ['fiscal_year_id' => $this->year->id])->assertOk()->assertJsonCount(0, 'warnings')->assertJsonPath('data.surplus', 630);
    }

    public function test_year_overview_shows_each_project_result_and_what_is_left_to_do(): void
    {
        $transport = $this->project('الترحيل');
        $market = $this->project('السوبرماركت');
        $idle = $this->project('المخبز');
        $this->profit('2025-06-01', 1500, $this->centerOf($transport));
        $this->loss('2025-06-02', 500, $this->centerOf($transport));
        $this->loss('2025-07-01', 200, $this->centerOf($market));
        $this->profit('2025-07-01', 9999);

        $rows = fn (): array => collect($this->getJson("/api/projects/year-overview?fiscal_year_id={$this->year->id}")->assertOk()->json('data'))->keyBy('id')->all();

        $before = $rows();
        $this->assertEquals([1500, 500, 1000], [$before[$transport]['revenues'], $before[$transport]['expenses'], $before[$transport]['profit']]);
        $this->assertEquals([0, 200, -200], [$before[$market]['revenues'], $before[$market]['expenses'], $before[$market]['profit']]);
        $this->assertNotNull($before[$transport]['pending_reason']);
        $this->assertNull($before[$transport]['settlement']);
        $this->assertNull($before[$idle]['pending_reason']);

        // نصيب المشرفين يظهر وحده ولا يغيّر ربح المشروع
        $this->settle($transport)->assertCreated();
        $after = $rows();
        $this->assertEquals([1500, 500, 1000], [$after[$transport]['revenues'], $after[$transport]['expenses'], $after[$transport]['profit']]);
        $this->assertEquals(300, $after[$transport]['settlement']['supervisors_amount']);
        $this->assertNull($after[$transport]['pending_reason']);

        $this->loss('2025-12-01', 100, $this->centerOf($transport));
        $this->assertStringContainsString('تغيّر ربح', $rows()[$transport]['pending_reason']);
    }

    public function test_project_with_settlement_is_kept_and_without_it_is_deleted_leaving_its_cost_center(): void
    {
        $used = $this->project('الترحيل');
        $this->profit('2025-03-01', 1000, $this->centerOf($used));
        $this->settle($used)->assertCreated();
        $this->deleteJson("/api/projects/{$used}")->assertUnprocessable();

        $unused = $this->project('المخبز');
        $center = $this->centerOf($unused);
        $this->deleteJson("/api/projects/{$unused}")->assertOk();
        $this->assertNotNull(CostCenter::find($center));
    }

    /**
     * @param array<int, int> $shares حصة عثمان ثم حسن
     */
    protected function project(string $name, array $shares = [100], array $data = []): int
    {
        $members = [$this->osman, $this->hassan];

        return $this->postJson('/api/projects', [
            'name' => $name, 'funding_type' => 'internal',
            'supervisors' => array_map(fn (int $share, int $i): array => ['party_type' => 'member', 'party_id' => $members[$i]->id, 'share_percent' => $share], $shares, array_keys($shares)),
            ...$data,
        ])->assertCreated()->json('data.id');
    }

    protected function centerOf(int $projectId): int
    {
        return (int) Project::findOrFail($projectId)->cost_center_id;
    }

    protected function settle(int $projectId, ?int $yearId = null)
    {
        return $this->postJson("/api/projects/{$projectId}/settle", ['fiscal_year_id' => $yearId ?? $this->year->id]);
    }
}
