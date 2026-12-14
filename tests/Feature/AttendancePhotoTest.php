<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class AttendancePhotoTest extends TestCase
{
    use RefreshDatabase;

    private const string VALID_PNG_DATA_URI = 'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII=';

    public function test_attendance_hadir_without_realtime_photo_is_rejected(): void
    {
        $student = User::factory()->create([
            'role' => 'siswa',
            'status' => 'approved',
            'dudi_lat' => -6.402484,
            'dudi_lng' => 106.794241,
        ]);

        $response = $this->actingAs($student)->post(route('attendance.store'), [
            'status' => 'Hadir',
            'lat' => -6.402484,
            'lng' => 106.794241,
        ]);

        $response->assertSessionHasErrors('foto_realtime');
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_attendance_hadir_with_invalid_photo_payload_is_rejected(): void
    {
        $student = User::factory()->create([
            'role' => 'siswa',
            'status' => 'approved',
            'dudi_lat' => -6.402484,
            'dudi_lng' => 106.794241,
        ]);

        $response = $this->actingAs($student)->post(route('attendance.store'), [
            'status' => 'Hadir',
            'lat' => -6.402484,
            'lng' => 106.794241,
            'foto_realtime' => 'data:image/png;base64,'.base64_encode('not-a-real-image'),
        ]);

        $response->assertSessionHasErrors('foto_realtime');
        $this->assertDatabaseCount('attendances', 0);
    }

    public function test_attendance_hadir_stores_realtime_photo_on_private_disk(): void
    {
        Storage::fake('local');

        $student = User::factory()->create([
            'role' => 'siswa',
            'status' => 'approved',
            'dudi_lat' => -6.402484,
            'dudi_lng' => 106.794241,
        ]);

        $response = $this->actingAs($student)->post(route('attendance.store'), [
            'status' => 'Hadir',
            'lat' => -6.402484,
            'lng' => 106.794241,
            'foto_realtime' => self::VALID_PNG_DATA_URI,
        ]);

        $response->assertRedirect();

        $attendance = Attendance::where('user_id', $student->id)->firstOrFail();
        $this->assertNotNull($attendance->foto);
        Storage::disk('local')->assertExists($attendance->foto);
    }

    public function test_attendance_izin_succeeds_without_realtime_photo(): void
    {
        $student = User::factory()->create([
            'role' => 'siswa',
            'status' => 'approved',
        ]);

        $response = $this->actingAs($student)->post(route('attendance.store'), [
            'status' => 'Izin',
            'alasan' => 'Keperluan keluarga',
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('attendances', [
            'user_id' => $student->id,
            'status' => 'Izin',
            'foto' => null,
        ]);
    }

    public function test_attendance_photo_route_enforces_role_and_ownership_authorization(): void
    {
        Storage::fake('local');

        $mentor = User::factory()->create(['role' => 'mentor', 'status' => 'approved']);
        $pembimbing = User::factory()->create(['role' => 'pembimbing', 'status' => 'approved']);
        $student = User::factory()->create([
            'role' => 'siswa',
            'status' => 'approved',
            'mentor_id' => $mentor->id,
        ]);
        $otherStudent = User::factory()->create(['role' => 'siswa', 'status' => 'approved']);

        $photoPath = "attendance-photos/{$student->id}/test.png";
        Storage::disk('local')->put($photoPath, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNk+A8AAQUBAScY42YAAAAASUVORK5CYII='));

        $attendance = Attendance::create([
            'user_id' => $student->id,
            'tanggal' => now()->toDateString(),
            'jam_masuk' => '08:00:00',
            'status' => 'Hadir',
            'foto' => $photoPath,
            'lokasi' => 'PT. Ciptadra Softindo',
        ]);

        $this->actingAs($student)->get(route('attendance.photo', $attendance))->assertOk();
        $this->actingAs($mentor)->get(route('attendance.photo', $attendance))->assertOk();
        $this->actingAs($pembimbing)->get(route('attendance.photo', $attendance))->assertOk();
        $this->actingAs($otherStudent)->get(route('attendance.photo', $attendance))->assertForbidden();
    }
}
