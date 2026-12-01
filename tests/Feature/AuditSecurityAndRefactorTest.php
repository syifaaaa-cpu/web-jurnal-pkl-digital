<?php

namespace Tests\Feature;

use App\Models\Grade;
use App\Models\Logbook;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AuditSecurityAndRefactorTest extends TestCase
{
    use RefreshDatabase;

    public function test_grade_calculate_final_and_predicate_boundaries(): void
    {
        $this->assertSame(['nilai_akhir' => 85.0, 'predikat' => 'A'], Grade::calculateFinalAndPredicate(85, 85));
        $this->assertSame(['nilai_akhir' => 75.0, 'predikat' => 'B'], Grade::calculateFinalAndPredicate(75, 75));
        $this->assertSame(['nilai_akhir' => 60.0, 'predikat' => 'C'], Grade::calculateFinalAndPredicate(60, 60));
        $this->assertSame(['nilai_akhir' => 59.6, 'predikat' => 'D'], Grade::calculateFinalAndPredicate(60, 59));
    }

    public function test_admin_plotting_rejects_non_mentor_user_as_mentor_id(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'approved']);
        $student = User::factory()->create(['role' => 'siswa', 'status' => 'approved']);
        $notAMentor = User::factory()->create(['role' => 'siswa', 'status' => 'approved']);

        $response = $this->actingAs($admin)->post(route('admin.plotting.store'), [
            'student_ids' => [$student->id],
            'tempat_dudi' => 'PT Uji Keamanan',
            'mentor_id' => $notAMentor->id,
        ]);

        $response->assertSessionHasErrors('mentor_id');
    }

    public function test_exports_render_blade_views_with_xss_escaping(): void
    {
        $admin = User::factory()->create(['role' => 'admin', 'status' => 'approved']);
        $pembimbing = User::factory()->create(['role' => 'pembimbing', 'status' => 'approved']);
        $student = User::factory()->create([
            'role' => 'siswa',
            'status' => 'approved',
            'name' => '<script>alert(1)</script>Budi',
            'tempat_dudi' => 'PT Aman Sentosa',
        ]);

        Logbook::create([
            'user_id' => $student->id,
            'tanggal' => now()->toDateString(),
            'jam_kerja' => '08:00 - 17:00',
            'judul_kegiatan' => '<b>Belajar Laravel</b>',
            'deskripsi' => 'Membuat fitur ekspor',
            'status' => 'Approved',
        ]);

        $laporan = $this->actingAs($admin)->get(route('admin.export.laporan'));
        $laporan->assertOk();
        $laporan->assertDontSee('<script>alert(1)</script>', false);
        $laporan->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;Budi', false);

        $sertifikat = $this->actingAs($admin)->get(route('admin.export.sertifikat', ['student_id' => $student->id]));
        $sertifikat->assertOk();
        $sertifikat->assertDontSee('<script>alert(1)</script>', false);

        $logbook = $this->actingAs($pembimbing)->get(route('pembimbing.export.logbook', $student->id));
        $logbook->assertOk();
        $logbook->assertDontSee('<script>alert(1)</script>', false);
    }

    public function test_pembimbing_cannot_submit_grades_directly(): void
    {
        $pembimbing = User::factory()->create(['role' => 'pembimbing', 'status' => 'approved']);
        $student = User::factory()->create(['role' => 'siswa', 'status' => 'approved']);

        $response = $this->actingAs($pembimbing)->post("/dashboard/pembimbing/nilai/{$student->id}", [
            'nilai_laporan' => 95,
        ]);

        $response->assertNotFound();
    }
}
