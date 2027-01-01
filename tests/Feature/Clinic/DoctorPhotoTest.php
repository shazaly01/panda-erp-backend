<?php

declare(strict_types=1);

namespace Tests\Feature\Clinic;

use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Spatie\Permission\Models\Permission;

class DoctorPhotoTest extends ClinicTestCase
{
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('private');
        $this->manager = User::factory()->create();
        $this->manager->givePermissionTo(Permission::where('name', 'clinic.doctors.update')->get());
    }

    private function upload(User $actor, UploadedFile $file): TestResponse
    {
        return $this->as($actor)->postJson("/api/clinic/doctors/{$this->doctor->id}/photo", ['photo' => $file]);
    }

    private function catalogPhoto(): ?string
    {
        return $this->guest()->getJson("/api/clinic/patient/catalog/doctors/{$this->doctor->id}")->assertOk()->json('data.photo_path');
    }

    #[Test]
    public function guest_sees_the_uploaded_photo_and_replacing_it_removes_the_old_one(): void
    {
        $this->assertNull($this->catalogPhoto());

        $first = $this->upload($this->manager, UploadedFile::fake()->image('a.png', 600, 600))->assertOk()->json('data.photo_path');
        $this->assertSame($first, $this->catalogPhoto());
        $response = $this->guest()->get("/api/{$first}")->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->assertStringContainsString('immutable', (string) $response->headers->get('Cache-Control'));

        $second = $this->upload($this->manager, UploadedFile::fake()->image('b.png', 600, 600))->assertOk()->json('data.photo_path');
        $this->assertNotSame($first, $second);
        $this->guest()->get("/api/{$first}")->assertNotFound();
        $this->assertCount(1, Storage::disk('private')->allFiles());
    }

    #[Test]
    public function deleting_returns_the_doctor_to_no_photo(): void
    {
        $this->upload($this->manager, UploadedFile::fake()->image('a.png', 600, 600))->assertOk();

        $this->as($this->manager)->deleteJson("/api/clinic/doctors/{$this->doctor->id}/photo")->assertOk()->assertJsonPath('data.photo_path', null);

        $this->assertNull($this->catalogPhoto());
        $this->assertSame([], Storage::disk('private')->allFiles());
    }

    #[Test]
    public function only_who_can_edit_doctors_may_change_the_photo(): void
    {
        $this->upload($this->receptionist, UploadedFile::fake()->image('a.png', 600, 600))->assertForbidden();
        $this->as($this->receptionist)->deleteJson("/api/clinic/doctors/{$this->doctor->id}/photo")->assertForbidden();
        $this->guest()->postJson("/api/clinic/doctors/{$this->doctor->id}/photo")->assertUnauthorized();
    }

    #[Test]
    public function photos_that_cannot_be_transparent_or_are_too_small_are_refused(): void
    {
        $this->upload($this->manager, UploadedFile::fake()->image('a.jpg', 600, 600))->assertJsonValidationErrorFor('photo');
        $this->upload($this->manager, UploadedFile::fake()->image('a.png', 100, 100))->assertJsonValidationErrorFor('photo');
        $this->upload($this->manager, UploadedFile::fake()->create('a.png', 10, 'text/plain'))->assertJsonValidationErrorFor('photo');
    }
}
