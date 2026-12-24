<?php

declare(strict_types=1);

namespace Tests\Feature\Clinic;

use App\Modules\Clinic\Models\Patient;
use App\Modules\Clinic\Models\PatientAccount;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;

class PatientAuthTest extends ClinicTestCase
{
    private const URL = '/api/clinic/patient/auth';

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.brqsms.api_token' => 'token', 'services.brqsms.sender_id' => 'PANDA']);
        Http::preventStrayRequests();
        Http::fake(['dash.brqsms.com/*' => Http::response(['status' => 'success'])]);
    }

    private function requestCode(string $phone = '0912345678'): string
    {
        $this->guest()->postJson(self::URL . '/otp/request', ['phone' => $phone])->assertOk()->assertJsonMissingPath('debug_otp');

        return $this->lastCode();
    }

    private function lastCode(): string
    {
        preg_match('/\d{6}/', (string) Http::recorded()->last()[0]['message'], $match);

        return $match[0];
    }

    #[Test]
    public function every_patient_route_is_closed_when_the_app_is_disabled(): void
    {
        config(['clinic.patient_app.enabled' => false]);

        $this->guest()->postJson(self::URL . '/otp/request', ['phone' => '0912345678'])->assertNotFound()->assertJsonPath('code', 'patient_app_disabled');
        $this->as($this->account())->getJson(self::URL . '/me')->assertNotFound();
        $this->as($this->receptionist)->getJson('/api/clinic/visits')->assertOk();
        Http::assertNothingSent();
    }

    #[Test]
    public function new_patient_registers_with_code_then_name(): void
    {
        $code = $this->requestCode('٠٩١٢ ٣٤٥ ٦٧٨');
        Http::assertSent(fn (Request $r) => $r['recipient'] === '249912345678');

        $token = $this->postJson(self::URL . '/otp/verify', ['phone' => '+249912345678', 'otp' => $code])
            ->assertOk()->assertJsonPath('registration_required', true)->assertJsonMissingPath('token')->json('registration_token');
        $this->assertSame(0, PatientAccount::count());

        $session = $this->postJson(self::URL . '/complete-profile', ['registration_token' => $token, 'full_name' => 'سارة محمد', 'gender' => 'female'])
            ->assertCreated()->assertJsonPath('data.self_profile.full_name', 'سارة محمد')->json('token');

        $this->app['auth']->forgetGuards();
        $this->withToken($session)->getJson(self::URL . '/me')->assertOk()->assertJsonPath('data.phone', '249912345678');
        $this->assertSame(1, Patient::count());

        $this->guest()->postJson(self::URL . '/complete-profile', ['registration_token' => $token, 'full_name' => 'آخر', 'gender' => 'male'])->assertUnprocessable();
    }

    #[Test]
    public function existing_patient_logs_in_directly_and_the_code_works_once(): void
    {
        $this->account();
        $code = $this->requestCode();

        $this->postJson(self::URL . '/otp/verify', ['phone' => '0912345678', 'otp' => $code])
            ->assertOk()->assertJsonPath('registration_required', false)->assertJsonStructure(['token']);
        $this->postJson(self::URL . '/otp/verify', ['phone' => '0912345678', 'otp' => $code])->assertUnprocessable();
    }

    #[Test]
    public function suspended_account_cannot_log_in(): void
    {
        $this->account()->update(['status' => 'suspended']);

        $this->postJson(self::URL . '/otp/verify', ['phone' => '0912345678', 'otp' => $this->requestCode()])->assertJsonValidationErrors('phone');
    }

    #[Test]
    public function code_is_cancelled_after_five_wrong_attempts(): void
    {
        $code = $this->requestCode();
        $wrong = $code === '000000' ? '111111' : '000000';

        foreach (range(1, 5) as $ignored) {
            $this->postJson(self::URL . '/otp/verify', ['phone' => '0912345678', 'otp' => $wrong])->assertUnprocessable();
        }

        $this->postJson(self::URL . '/otp/verify', ['phone' => '0912345678', 'otp' => $code])->assertUnprocessable();
    }

    #[Test]
    public function code_expires_and_resending_is_limited_per_phone(): void
    {
        $code = $this->requestCode();
        $this->postJson(self::URL . '/otp/request', ['phone' => '0912345678'])->assertStatus(429)->assertHeader('Retry-After');

        $this->travel(6)->minutes();
        $this->postJson(self::URL . '/otp/verify', ['phone' => '0912345678', 'otp' => $code])->assertUnprocessable();

        $this->requestCode();
        $this->travel(2)->minutes();
        $this->requestCode();
        $this->travel(2)->minutes();
        $this->postJson(self::URL . '/otp/request', ['phone' => '0912345678'])->assertStatus(429);
        $this->postJson(self::URL . '/otp/request', ['phone' => '0999999999'])->assertOk();
    }

    #[Test]
    public function daily_cap_protects_the_shared_sms_balance(): void
    {
        config(['clinic.patient_app.otp.daily_cap' => 1]);

        $this->requestCode('0911111111');
        $this->postJson(self::URL . '/otp/request', ['phone' => '0922222222'])->assertStatus(503);
        Http::assertSentCount(1);
    }

    #[Test]
    public function provider_failure_lets_the_patient_retry_immediately(): void
    {
        Http::swap(new \Illuminate\Http\Client\Factory());
        Http::fake(['*' => Http::sequence()->push(['status' => 'error'], 200)->push(['status' => 'success'], 200)]);

        $this->postJson(self::URL . '/otp/request', ['phone' => '0912345678'])->assertStatus(503);
        $this->postJson(self::URL . '/otp/request', ['phone' => '0912345678'])->assertOk();
    }

    #[Test]
    public function code_is_never_exposed_outside_local_environment(): void
    {
        config(['clinic.patient_app.otp.expose_code' => true]);

        $this->postJson(self::URL . '/otp/request', ['phone' => '0912345678'])->assertOk()->assertJsonMissingPath('debug_otp');
    }

    #[Test]
    public function sms_can_use_the_local_phone_format(): void
    {
        config(['clinic.patient_app.otp.sms_phone_format' => 'local']);

        $this->requestCode();
        Http::assertSent(fn (Request $r) => $r['recipient'] === '0912345678');
    }

    #[Test]
    public function patient_and_staff_tokens_are_isolated(): void
    {
        $this->as($this->account())->getJson('/api/clinic/visits')->assertUnauthorized();
        $this->as($this->receptionist)->getJson(self::URL . '/me')->assertUnauthorized();
    }

    #[Test]
    public function patient_can_use_authorised_endpoints(): void
    {
        $account = $this->account();
        $this->patient('سارة', $account);

        $this->as($account)->getJson('/api/clinic/patient/profiles')->assertOk()->assertJsonCount(1, 'data');
    }
}
