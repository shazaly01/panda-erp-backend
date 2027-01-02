<?php

declare(strict_types=1);

namespace Tests\Feature\Studies;

use App\Models\Permission;
use App\Modules\Core\Models\Partner;
use App\Modules\Studies\Models\Item;
use App\Modules\Studies\Models\Region;
use App\Modules\Studies\Models\Study;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\ApiTestCase;

/**
 * دراسة دجاج لاحم بحجمين في الخرطوم والجزيرة. الأرقام للاختبار فقط
 */
abstract class StudiesTestCase extends ApiTestCase
{
    protected Region $khartoum;
    protected Region $gezira;
    protected Item $chick;
    protected Item $feed;
    protected Item $cage;
    protected Item $meat;
    protected Partner $supplier;

    protected function setUp(): void
    {
        parent::setUp();

        config(['studies.enabled' => true]);
        $this->actingAsAdmin();
        $this->artisan('studies:install')->assertSuccessful();
        $this->grantAllToAdmin();
        Storage::fake('private');

        $this->khartoum = Region::where('name', 'الخرطوم')->firstOrFail();
        $this->gezira = Region::where('name', 'الجزيرة')->firstOrFail();
        Region::whereKey([$this->khartoum->id, $this->gezira->id])->update(['is_active' => true]);

        $this->chick = Item::create(['name' => 'كتكوت', 'unit' => 'كتكوت']);
        $this->feed = Item::create(['name' => 'علف', 'unit' => 'جوال', 'follows_dollar' => true]);
        $this->cage = Item::create(['name' => 'عنبر', 'unit' => 'عنبر']);
        $this->meat = Item::create(['name' => 'لحم دجاج', 'unit' => 'كيلو']);

        $this->supplier = Partner::create(['partner_code' => 'SUP-SECRET', 'type' => 'company', 'name' => 'مورد سري', 'is_supplier' => true, 'phone' => '0999999999']);
    }

    protected function grantAllToAdmin(): void
    {
        $this->adminUser->roles()->first()->givePermissionTo(Permission::where('guard_name', 'api')->get());
    }

    protected function dollar(float $rate, int $daysAgo = 0): void
    {
        $this->postJson('/api/studies/dollar-rates', ['rate' => $rate, 'rate_date' => today()->subDays($daysAgo)->toDateString()])->assertCreated();
    }

    protected function price(Item $item, float $price, array $extra = []): int
    {
        return $this->postJson('/api/studies/prices', ['prices' => [$extra + [
            'item_id' => $item->id, 'type' => 'purchase', 'status' => 'confirmed', 'price' => $price, 'supplier_id' => $this->supplier->id,
        ]]])->assertCreated()->json('data.0.id');
    }

    protected function allPrices(): void
    {
        $this->dollar(600, 20);
        $this->price($this->chick, 2000);
        $this->price($this->feed, 60000);
        $this->price($this->cage, 900000);
        $this->price($this->meat, 9000, ['type' => 'sale']);
    }

    protected function content(array $extra = []): array
    {
        $scenario = fn (string $type, float $loss, float $price = 0, float $cost = 0): array => [
            'type' => $type, 'output_loss_percent' => $loss, 'sale_price_percent' => $price, 'cost_percent' => $cost, 'note' => null,
        ];

        return $extra + [
            'name' => 'تربية دجاج لاحم', 'category' => 'agriculture', 'summary' => 'دورة قصيرة', 'cycle_days' => 45, 'setup_days' => 14, 'reserve_percent' => 10,
            'reviewed_by_name' => 'د. بيطري', 'region_ids' => [$this->khartoum->id, $this->gezira->id],
            'sizes' => [['name' => '100 كتكوت'], ['name' => '500 كتكوت']],
            'steps' => [
                ['title' => 'تجهيز العنبر', 'phase' => 'setup', 'start_day' => 1, 'duration_days' => 14],
                ['title' => 'استلام الكتاكيت', 'phase' => 'running', 'start_day' => 15, 'duration_days' => 45],
            ],
            'items' => [
                ['item_id' => $this->cage->id, 'section' => 'setup', 'step' => 0, 'quantities' => [1, 1]],
                ['item_id' => $this->chick->id, 'section' => 'running', 'step' => 1, 'quantities' => [100, 500]],
                ['item_id' => $this->feed->id, 'section' => 'running', 'step' => 1, 'upfront_percent' => 50, 'quantities' => [7, 35]],
                ['item_id' => $this->meat->id, 'section' => 'output', 'quantities' => [190, 950]],
            ],
            'scenarios' => [$scenario('good', 3, 10), $scenario('expected', 5), $scenario('bad', 15, -15, 10), $scenario('disaster', 80)],
            'risks' => [['title' => 'نفوق', 'impact' => 'خسارة القطيع', 'prevention' => 'التحصين في موعده']],
        ];
    }

    protected function study(array $extra = []): Study
    {
        $id = $this->postJson('/api/studies', $this->content($extra))->assertCreated()->json('data.id');
        $this->post("/api/studies/{$id}/photo", ['photo' => UploadedFile::fake()->image('p.jpg', 800, 500)], ['Accept' => 'application/json'])->assertOk();

        return Study::findOrFail($id);
    }

    protected function published(): Study
    {
        $this->allPrices();
        $study = $this->study();
        $this->postJson("/api/studies/{$study->id}/status", ['status' => 'published'])->assertOk()->assertJsonPath('data.status', 'published');

        return $study;
    }

    protected function appDetail(Study $study, ?Region $region = null): array
    {
        return $this->getJson("/api/studies-app/studies/{$study->id}?region_id=" . ($region ?? $this->khartoum)->id)->assertOk()->json('data');
    }
}
