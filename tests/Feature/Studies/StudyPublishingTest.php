<?php

declare(strict_types=1);

namespace Tests\Feature\Studies;

use App\Modules\Studies\Models\Price;

class StudyPublishingTest extends StudiesTestCase
{
    public function test_figures_are_calculated_for_every_size(): void
    {
        $study = $this->published();
        [$small, $large] = $this->appDetail($study)['sizes'];

        $this->assertEquals(900000, $large['setup_cost']);
        $this->assertEquals(3100000, $large['running_cost']);
        // (900,000 + 1,000,000 + نصف العلف 1,050,000) + 10%
        $this->assertEquals(3245000, $large['capital']);
        $this->assertEquals(5022500, $large['profit']);
        $this->assertEquals(3348333.33, $large['monthly_profit']);
        $this->assertEquals(1390000, $large['max_loss']);
        $this->assertSame(59, $large['payback_days']);
        $this->assertEquals(3434.9, $large['break_even']['price']);
        $this->assertSame('كيلو', $large['break_even']['unit']);
        $this->assertEquals([900000, 3100000], $large['step_budgets']);
        $this->assertSame(['good', 'expected', 'bad', 'disaster'], array_column($large['scenarios'], 'type'));
        $this->assertSame(4, $large['price_quality']['confirmed']);

        $this->assertEquals(1004500, $small['profit']);
        $this->assertEquals(278000, $small['max_loss']);
    }

    public function test_draft_saves_incomplete_but_publishing_lists_what_is_missing(): void
    {
        $id = $this->postJson('/api/studies', ['name' => 'فكرة'])->assertCreated()->json('data.id');
        $errors = $this->postJson("/api/studies/{$id}/status", ['status' => 'published'])->assertUnprocessable()->json('errors.study');
        $this->assertGreaterThan(8, count($errors));
        $this->postJson("/api/studies/{$id}/status", ['status' => 'coming_soon'])->assertUnprocessable();

        $study = $this->study();
        $this->getJson("/api/studies/{$study->id}/readiness")->assertOk()
            ->assertJsonPath('data.can_publish', false)
            ->assertJsonCount(1, 'data.blockers')
            ->assertJsonCount(4, 'data.regions.0.missing_prices');
        $missing = $this->getJson('/api/studies/prices')->json('missing.0');
        $this->assertCount(4, $missing['items']);
        $this->assertSame($this->khartoum->id, $missing['region_id']);
        $this->assertSame([$this->meat->id, 'sale'], [$missing['prices'][3]['item_id'], $missing['prices'][3]['type']]);
    }

    public function test_category_is_required_to_publish_and_reaches_the_app(): void
    {
        $study = $this->published();
        $this->getJson("/api/studies/{$study->id}")->assertJsonPath('data.category_label', 'زراعة وإنتاج حيواني');
        $this->getJson("/api/studies-app/studies?region_id={$this->khartoum->id}")->assertJsonPath('data.0.category', 'agriculture');
        $this->assertStringContainsString('فكرتك؟ سودنها.', $this->appDetail($study)['sizes'][0]['share_text']);

        $this->putJson("/api/studies/{$study->id}", ['category' => null])->assertUnprocessable()->assertJsonPath('errors.study.0', 'اختر تصنيف الدراسة.');
        $this->putJson("/api/studies/{$study->id}", ['category' => 'mining'])->assertJsonValidationErrors('category');
        $this->assertSame('agriculture', $study->refresh()->category->value);
    }

    public function test_study_whose_worst_case_is_still_profitable_is_refused(): void
    {
        $this->allPrices();
        $content = $this->content();
        $content['scenarios'][3]['output_loss_percent'] = 20;
        $study = $this->study($content);

        $this->postJson("/api/studies/{$study->id}/status", ['status' => 'published'])->assertUnprocessable();
        $problems = $this->getJson("/api/studies/{$study->id}/readiness")->json('data.regions.0.problems');
        $this->assertStringContainsString('كارثة', implode(' ', $problems));
    }

    public function test_missing_regional_price_hides_the_study_only_there(): void
    {
        $study = $this->published();
        $cage = Price::where('item_id', $this->cage->id)->firstOrFail();
        $cage->update(['region_id' => $this->khartoum->id]);

        $this->appDetail($study);
        $this->getJson("/api/studies-app/studies/{$study->id}?region_id={$this->gezira->id}")->assertNotFound()->assertJsonPath('code', 'study_unavailable');
        $this->getJson("/api/studies-app/studies?region_id={$this->gezira->id}")->assertOk()->assertJsonCount(0, 'data');
        $this->getJson("/api/studies-app/studies?region_id={$this->khartoum->id}")->assertOk()->assertJsonCount(1, 'data');
    }

    public function test_trial_and_old_prices_stay_visible_and_marked(): void
    {
        $study = $this->published();
        $this->price($this->chick, 2100, ['status' => 'trial']);
        Price::where('item_id', $this->cage->id)->update(['price_date' => today()->subDays(60)]);

        $size = $this->appDetail($study)['sizes'][0];
        $this->assertSame(1, $size['price_quality']['trial']);
        $this->assertSame(1, $size['price_quality']['old']);
        $this->assertStringContainsString('[تجريبي]', $size['share_text']);
        $this->assertStringContainsString('[سعر قديم]', $size['share_text']);
        $this->assertStringContainsString('ممكن تخسر', $size['share_text']);
    }

    public function test_editing_round_trips_keeps_size_ids_and_protects_a_published_study(): void
    {
        $study = $this->published();
        $saved = $this->getJson("/api/studies/{$study->id}")->assertOk()->json('data');
        $this->assertSame(1, $saved['items'][1]['step']);
        $this->assertEquals([100, 500], $saved['items'][1]['quantities']);

        $again = $this->putJson("/api/studies/{$study->id}", ['name' => 'دجاج لاحم'] + $saved)->assertOk()->json('data');
        $this->assertSame($saved['sizes'], $again['sizes']);
        $this->assertEquals($saved['items'], $again['items']);

        $this->putJson("/api/studies/{$study->id}", ['risks' => []])->assertUnprocessable()->assertJsonValidationErrors('study');
        $this->assertCount(1, $this->getJson("/api/studies/{$study->id}")->json('data.risks'));
        $this->putJson("/api/studies/{$study->id}", ['items' => []])->assertUnprocessable()->assertJsonValidationErrors(['sizes', 'steps']);
        $this->deleteJson("/api/studies/{$study->id}")->assertUnprocessable();
        $this->deleteJson("/api/studies/items/{$this->chick->id}")->assertUnprocessable();

        $other = $this->study(['name' => 'أخرى']);
        $this->putJson("/api/studies/{$other->id}", ['sizes' => $saved['sizes'], 'steps' => [], 'items' => []])->assertUnprocessable();
    }
}
