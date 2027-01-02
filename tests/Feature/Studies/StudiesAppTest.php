<?php

declare(strict_types=1);

namespace Tests\Feature\Studies;

use App\Modules\Accounting\Enums\AccountNature;
use App\Modules\Accounting\Enums\AccountType;
use App\Modules\Accounting\Models\Account;
use App\Modules\Accounting\Models\Budget;
use App\Modules\Projects\Models\Project;
use App\Modules\Studies\Models\AppDevice;
use App\Modules\Studies\Models\Broadcast;
use App\Modules\Studies\Models\Lead;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class StudiesAppTest extends StudiesTestCase
{
    private function enableProjects(): void
    {
        config(['projects.enabled' => true]);
        foreach ([['5', AccountType::EXPENSE, AccountNature::Debit], ['61', AccountType::EXPENSE, AccountNature::Debit], ['214', AccountType::LIABILITY, AccountNature::Credit]] as [$code, $type, $nature]) {
            Account::create(['code' => $code, 'name' => $code, 'type' => $type, 'nature' => $nature, 'is_transactional' => false, 'is_active' => true, 'level' => 1]);
        }
        $this->artisan('projects:install')->assertSuccessful();
        $this->grantAllToAdmin();
    }

    public function test_study_starts_a_real_project_with_budget_and_frozen_figures(): void
    {
        $this->enableProjects();
        $study = $this->published();
        $sizeId = $study->sizes()->where('name', '500 كتكوت')->value('id');

        $data = $this->postJson("/api/studies/{$study->id}/start-project", [
            'name' => 'مزرعة سوبا', 'size_id' => $sizeId, 'region_id' => $this->khartoum->id, 'start_date' => '2027-02-01',
        ])->assertCreated()->json('data');

        $project = Project::findOrFail($data['project_id']);
        $this->assertSame('planned', $project->status->value);
        $this->assertEquals(0, $project->supervisors_percent);
        $this->assertSame('مزرعة سوبا', $project->costCenter->name);

        $budget = Budget::with('lines')->findOrFail($data['budget_id']);
        $this->assertEquals(3100000, $budget->total_amount);
        $this->assertSame($project->cost_center_id, $budget->lines[0]->cost_center_id);
        $this->assertSame('2027-03-31', $budget->end_date->toDateString());

        $this->price($this->chick, 5000);
        $this->getJson("/api/studies/{$study->id}/projects")->assertOk()->assertJsonPath('data.0.planned.capital', 3245000);

        config(['projects.enabled' => false]);
        $this->postJson("/api/studies/{$study->id}/start-project", [
            'name' => 'آخر', 'size_id' => $sizeId, 'region_id' => $this->khartoum->id, 'start_date' => '2027-02-01',
        ])->assertUnprocessable();
    }

    public function test_public_app_needs_no_login_and_reveals_no_supplier_project_or_staff(): void
    {
        $this->enableProjects();
        $study = $this->published();
        $this->postJson("/api/studies/{$study->id}/start-project", [
            'name' => 'مشروع سري', 'size_id' => $study->sizes()->value('id'), 'region_id' => $this->khartoum->id, 'start_date' => '2027-02-01',
        ])->assertCreated();
        $draft = $this->study(['name' => 'مسودة سرية']);
        $this->app['auth']->forgetGuards();

        $home = $this->getJson('/api/studies-app/home')->assertOk()->assertJsonCount(2, 'data.regions');
        $list = $this->getJson("/api/studies-app/studies?region_id={$this->khartoum->id}")->assertOk()->assertJsonCount(1, 'data');
        $detail = $this->getJson("/api/studies-app/studies/{$study->id}?region_id={$this->khartoum->id}")->assertOk();
        foreach ([$home, $list, $detail] as $response) {
            $text = json_encode($response->json(), JSON_UNESCAPED_UNICODE);
            foreach (['سري', '0999999999', 'supplier', 'project', 'supervisor', 'created_by', 'member', $this->adminUser->email] as $secret) {
                $this->assertStringNotContainsString($secret, $text);
            }
        }

        $this->getJson("/api/studies-app/studies/{$draft->id}?region_id={$this->khartoum->id}")->assertNotFound();
        $this->getJson('/api/projects')->assertUnauthorized();
        $this->getJson('/api/studies')->assertUnauthorized();

        // لم يتغير شيء: رد فارغ يوفر رصيد المستخدم
        $this->getJson("/api/studies-app/studies/{$study->id}?region_id={$this->khartoum->id}", ['If-None-Match' => $detail->headers->get('ETag')])->assertStatus(304);
        $this->get($detail->json('data.image_url'))->assertOk();
        $this->assertCount(2, Storage::disk('private')->allFiles());
    }

    public function test_request_is_recorded_once_and_followed_to_commission(): void
    {
        $study = $this->published();
        $this->putJson('/api/studies/settings', ['whatsapp_phone' => '0912345678'])->assertOk()->assertJsonPath('data.whatsapp_phone', '249912345678');
        $this->postJson('/api/studies/supplier-terms', ['supplier_id' => $this->supplier->id, 'commission_type' => 'percent', 'commission_value' => 2.5])->assertSuccessful();

        $payload = [
            'uuid' => (string) Str::uuid(), 'study_id' => $study->id, 'size_id' => $study->sizes()->value('id'), 'region_id' => $this->khartoum->id,
            'name' => 'أحمد', 'phone' => '٠٩١٢٣٤٥٦٧٨', 'materials' => 'علف وكتاكيت',
        ];
        $first = $this->postJson('/api/studies-app/requests', $payload)->assertCreated();
        $this->assertStringStartsWith('https://wa.me/249912345678?text=', $first->json('data.whatsapp_url'));
        $this->postJson('/api/studies-app/requests', $payload)->assertOk()->assertJsonPath('data.number', $first->json('data.number'));
        $this->assertSame(1, Lead::count());
        $this->postJson('/api/studies-app/requests', ['phone' => '0912', 'uuid' => (string) Str::uuid()] + $payload)->assertUnprocessable();

        $url = '/api/studies/requests/' . $first->json('data.number');
        $this->putJson($url, ['status' => 'connected'])->assertUnprocessable()->assertJsonValidationErrors('supplier_id');
        $this->putJson($url, ['status' => 'connected', 'supplier_id' => $this->supplier->id])->assertOk()->assertJsonPath('data.phone', '0912345678');
        $this->putJson($url, ['status' => 'bought'])->assertUnprocessable()->assertJsonValidationErrors('deal_amount');
        $this->putJson($url, ['status' => 'bought', 'deal_amount' => 1000000])->assertOk()->assertJsonPath('data.commission_amount', 25000);
        $this->getJson('/api/studies/requests')->assertOk()->assertJsonPath('summary.commission_due', 25000);
        $this->putJson($url, ['status' => 'commission_paid'])->assertOk();
        $this->getJson('/api/studies/requests?status=commission_paid&search=0912345678')->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('summary.commission_paid', 25000)->assertJsonPath('summary.commission_due', 0);
        $this->putJson($url, ['fulfilment' => 'direct_sale'])->assertUnprocessable();
    }

    public function test_notification_reaches_region_devices_and_waits_when_firebase_is_down(): void
    {
        $directory = sys_get_temp_dir() . '/studies-fcm-' . uniqid();
        mkdir($directory);

        try {
            file_put_contents("{$directory}/openssl.cnf", "[req]\ndistinguished_name=dn\n[dn]\n");
            $key = openssl_pkey_new(['private_key_bits' => 2048, 'config' => "{$directory}/openssl.cnf"]);
            openssl_pkey_export($key, $pem, null, ['config' => "{$directory}/openssl.cnf"]);
            file_put_contents("{$directory}/firebase.json", json_encode(['project_id' => 'studies-test', 'client_email' => 'push@studies', 'private_key' => $pem]));
            config(['studies.firebase_credentials' => "{$directory}/firebase.json"]);

            foreach (['k1' => $this->khartoum, 'k2' => $this->khartoum, 'gone' => $this->khartoum, 'g1' => $this->gezira] as $token => $region) {
                $this->postJson('/api/studies-app/devices', ['fcm_token' => $token, 'platform' => 'android', 'region_id' => $region->id])->assertOk();
            }
            $this->postJson('/api/studies/notifications', ['title' => 'أسعار جديدة', 'body' => 'تحدث سعر العلف', 'region_id' => $this->khartoum->id])->assertCreated();

            $isDown = true;
            $reached = [];
            Http::fake([
                'oauth2.googleapis.com/*' => Http::response(['access_token' => 'token']),
                'fcm.googleapis.com/*'    => function ($request) use (&$isDown, &$reached) {
                    $token = $request->data()['message']['fid'];
                    if ($isDown) {
                        return Http::response([], 503);
                    }
                    if ($token === 'gone') {
                        return Http::response(['error' => ['details' => [['errorCode' => 'UNREGISTERED']]]], 404);
                    }
                    $reached[] = $token;

                    return Http::response(['name' => 'ok']);
                },
            ]);

            $this->artisan('studies:send-notifications')->assertSuccessful();
            $this->assertSame(Broadcast::QUEUED, Broadcast::firstOrFail()->status);

            $isDown = false;
            $this->artisan('studies:send-notifications')->assertSuccessful();
            $this->artisan('studies:send-notifications')->assertSuccessful();
            sort($reached);
            $this->assertSame(['k1', 'k2'], $reached);
            $broadcast = Broadcast::firstOrFail();
            $this->assertSame([Broadcast::SENT, 2, 1], [$broadcast->status, $broadcast->sent_count, $broadcast->failed_count]);
            $this->assertFalse(AppDevice::where('fcm_token', 'gone')->exists());
        } finally {
            array_map('unlink', glob("{$directory}/*"));
            rmdir($directory);
        }
    }
}
