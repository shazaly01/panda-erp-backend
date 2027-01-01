<?php

declare(strict_types=1);

namespace App\Modules\Clinic\Http\Controllers;

use App\Http\Controllers\Controller;
use App\Modules\Clinic\Http\Requests\Doctor\StoreDoctorPhotoRequest;
use App\Modules\Clinic\Http\Resources\DoctorResource;
use App\Modules\Clinic\Models\Doctor;
use Illuminate\Foundation\Auth\Access\AuthorizesRequests;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;

class DoctorPhotoController extends Controller
{
    use AuthorizesRequests;

    /** عام دون دخول لأن الزائر يتصفح الأطباء. لكل صورة اسم جديد، فتُحفظ على الهاتف دون أن تظهر صورة قديمة بعد تغييرها. */
    public function show(string $file): StreamedResponse
    {
        $path = Doctor::PHOTO_DIRECTORY . '/' . $file;

        abort_unless(
            Doctor::where('avatar_path', $path)->exists() && Storage::disk('private')->exists($path),
            404,
            'الصورة غير موجودة.'
        );

        return Storage::disk('private')->response($path, null, [
            'Cache-Control'          => 'public, max-age=31536000, immutable',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function store(StoreDoctorPhotoRequest $request, Doctor $doctor): DoctorResource
    {
        $this->authorize('update', $doctor);

        $photo = $request->file('photo');
        $path = $photo->storeAs(Doctor::PHOTO_DIRECTORY, Str::uuid() . '.' . $photo->extension(), 'private');
        $this->replacePhoto($doctor, $path);

        return (new DoctorResource($doctor))->additional(['message' => 'تم حفظ صورة الطبيب.']);
    }

    public function destroy(Doctor $doctor): DoctorResource
    {
        $this->authorize('update', $doctor);

        $this->replacePhoto($doctor, null);

        return (new DoctorResource($doctor))->additional(['message' => 'تم حذف صورة الطبيب.']);
    }

    /** القديمة تُحذف بعد حفظ الجديدة، فلا يبقى الطبيب دون صورة إن فشل الحفظ. */
    private function replacePhoto(Doctor $doctor, ?string $path): void
    {
        $old = $doctor->avatar_path;
        $doctor->update(['avatar_path' => $path]);

        if ($old !== null) {
            Storage::disk('private')->delete($old);
        }

        $doctor->load(['user', 'specialty', 'medicalCenters']);
    }
}
