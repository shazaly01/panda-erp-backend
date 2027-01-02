<?php

declare(strict_types=1);

namespace Tests\Feature\Studies;

use App\Models\User;
use App\Modules\Studies\Models\Price;
use Laravel\Sanctum\Sanctum;

class StudyPricesTest extends StudiesTestCase
{
    public function test_module_is_closed_until_enabled_and_needs_permission(): void
    {
        Sanctum::actingAs(User::factory()->create());
        $this->getJson('/api/studies/prices')->assertForbidden();
        $this->getJson('/api/studies')->assertForbidden();
        $this->getJson('/api/studies/requests')->assertForbidden();

        config(['studies.enabled' => false]);
        $this->getJson('/api/studies')->assertNotFound()->assertJsonPath('code', 'studies_disabled');
        $this->getJson('/api/studies-app/home')->assertNotFound();
        $this->assertContains('studies', app(\App\Http\Controllers\Api\BrandingController::class)->index()->resolve()['hidden_modules']);
    }

    public function test_price_following_the_dollar_becomes_an_estimate_and_returns_confirmed(): void
    {
        $this->postJson('/api/studies/prices', ['prices' => [['item_id' => $this->feed->id, 'type' => 'purchase', 'status' => 'confirmed', 'price' => 60000]]])
            ->assertUnprocessable()->assertJsonValidationErrors('prices.0.price_date');

        $this->dollar(600, 20);
        $id = $this->price($this->feed, 60000, ['price_date' => today()->subDays(10)->toDateString()]);
        $this->price($this->chick, 2000, ['price_date' => today()->subDays(10)->toDateString()]);
        $row = fn (string $name): array => collect($this->getJson('/api/studies/prices')->assertOk()->json('data'))->firstWhere('item_name', $name);

        // أقل من 1% لا يغير حالته
        $this->dollar(603, 5);
        $this->assertSame('confirmed', $row('علف')['today']['status']);

        $this->dollar(667);
        $this->assertEquals(66700, $row('علف')['today']['price']);
        $this->assertSame('estimated', $row('علف')['today']['status']);
        $this->assertEquals(60000, $row('علف')['recorded_price']);
        $this->assertSame('confirmed', $row('كتكوت')['today']['status']);

        $this->postJson("/api/studies/prices/{$id}/confirm")->assertCreated();
        $this->assertSame('confirmed', $row('علف')['today']['status']);
        $this->assertEquals(60000, $row('علف')['today']['price']);
        $this->postJson("/api/studies/prices/{$id}/confirm")->assertUnprocessable();
        $this->assertSame(2, Price::where('item_id', $this->feed->id)->count());
    }

    public function test_board_puts_old_prices_first_and_deleting_restores_the_previous(): void
    {
        $this->price($this->cage, 800000, ['price_date' => today()->subDays(31)->toDateString()]);
        $this->price($this->chick, 2000, ['price_date' => today()->subDays(3)->toDateString()]);
        $board = $this->getJson('/api/studies/prices')->assertOk();
        $board->assertJsonPath('data.0.item_name', 'عنبر')->assertJsonPath('data.0.today.is_old', true)->assertJsonPath('data.1.today.is_old', false);

        $wrong = $this->price($this->cage, 9);
        $this->deleteJson("/api/studies/prices/{$wrong}")->assertOk();
        $this->assertEquals(800000, $this->getJson('/api/studies/prices')->json('data.0.today.price'));

        $this->putJson("/api/studies/items/{$this->cage->id}", ['unit' => 'متر'])->assertUnprocessable()->assertJsonValidationErrors('unit');
        $this->postJson('/api/studies/prices', ['prices' => [['item_id' => $this->cage->id, 'type' => 'purchase', 'status' => 'estimated', 'price' => 5]]])->assertUnprocessable();
    }

    public function test_regional_price_wins_unless_it_is_old_and_the_general_is_fresh(): void
    {
        $study = $this->published();
        $chickIn = fn ($region): array => collect($this->appDetail($study, $region)['sizes'][0]['lines'])->firstWhere('name', 'كتكوت');

        $regional = $this->price($this->chick, 2500, ['region_id' => $this->gezira->id]);
        $this->assertEquals(2500, $chickIn($this->gezira)['price']);
        $this->assertFalse($chickIn($this->gezira)['is_general']);
        $this->assertEquals(2000, $chickIn($this->khartoum)['price']);
        $this->assertTrue($chickIn($this->khartoum)['is_general']);

        Price::whereKey($regional)->update(['price_date' => today()->subDays(40)]);
        $this->assertEquals(2000, $chickIn($this->gezira)['price']);
    }
}
