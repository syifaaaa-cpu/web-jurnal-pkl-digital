<?php

namespace App\Http\Controllers;

use App\Models\Logbook;
use App\Models\User;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Controller PembimbingController menangani fungsionalitas Guru Pembimbing Sekolah:
 * monitoring siswa bimbingan di industri mitra, evaluasi nilai naskah laporan PKL,
 * kalkulasi bobot kelulusan gabungan (60% DUDI + 40% Sekolah), dan ekspor rekapitulasi.
 */
class PembimbingController extends Controller
{
    /**
     * Menampilkan dashboard utama untuk Guru Pembimbing Sekolah.
     */
    public function index(Request $request): View
    {
        $user = Auth::user();

        // --- LANGKAH 1: Ambil Seluruh Siswa yang Sudah Memiliki Penempatan DUDIKA ---
        $allSiswa = User::where('role', 'siswa')->whereNotNull('tempat_dudi')->get();

        // --- LANGKAH 2: Hitung Statistik Ringkasan Kartu Atas ---
        $totalSiswaBinaan = $allSiswa->count();

        // Ambil daftar DUDIKA unik beserta mentor_id langsung dari koleksi $allSiswa (tanpa N+1 query)
        $mentorByDudi = $allSiswa->whereNotNull('mentor_id')->pluck('mentor_id', 'tempat_dudi');
        $dudis = $allSiswa
            ->unique('tempat_dudi')
            ->values()
            ->map(function (User $item) use ($mentorByDudi): object {
                return (object) [
                    'tempat_dudi' => $item->tempat_dudi,
                    'mentor_id' => $mentorByDudi->get($item->tempat_dudi),
                ];
            });

        $totalInstansi = $dudis->count();

        // Hitung jumlah siswa yang logbook-nya sudah diverifikasi oleh mentor
        $siswaDinilaiCount = Logbook::where('status', 'Approved')
            ->distinct('user_id')
            ->count('user_id');

        // Pengelompokan siswa berdasarkan industri mitra untuk tab penempatan
        $dudiGroups = $allSiswa->groupBy('tempat_dudi');

        // --- LANGKAH 3: Filter Siswa Berdasarkan DUDI Terpilih (Tab Penilaian) ---
        $selectedDudi = $request->input('dudi', $dudis->first()->tempat_dudi ?? null);
        $siswasBimbingan = collect();
        if ($selectedDudi) {
            $siswasBimbingan = User::where('role', 'siswa')
                ->where('tempat_dudi', $selectedDudi)
                ->with('grade')
                ->get();
        }

        // --- LANGKAH 4: Filter Siswa untuk Tab Monitoring ---
        $selectedMonitoringDudi = $request->input('monitoring_dudi', $dudis->first()->tempat_dudi ?? null);
        $siswasMonitoring = collect();
        if ($selectedMonitoringDudi) {
            $siswasMonitoring = User::where('role', 'siswa')
                ->where('tempat_dudi', $selectedMonitoringDudi)
                ->withCount([
                    'attendances as hadir_count' => function ($q) {
                        $q->where(function ($sub) {
                            $sub->where('status', 'like', '%Hadir%')
                                ->orWhere('status', 'like', '%Diluar%');
                        });
                    },
                    'attendances as izin_count' => function ($q) {
                        $q->where('status', 'like', '%Izin%');
                    },
                    'attendances as sakit_count' => function ($q) {
                        $q->where('status', 'like', '%Sakit%');
                    },
                    'attendances as diluar_radius_count' => function ($q) {
                        $q->where('status', 'like', '%Diluar%');
                    },
                ])
                ->with(['logbooks' => function ($q) {
                    $q->latest('created_at');
                }])
                ->get();
        }

        return view('dashboards.pembimbing', compact(
            'user',
            'totalSiswaBinaan',
            'totalInstansi',
            'siswaDinilaiCount',
            'dudis',
            'dudiGroups',
            'selectedDudi',
            'siswasBimbingan',
            'selectedMonitoringDudi',
            'siswasMonitoring'
        ));
    }

    /**
     * Mengunduh seluruh riwayat logbook siswa dalam format dokumen Word/HTML terstruktur.
     */
    public function exportLogbook(int|string $studentId): Response
    {
        $siswa = User::where('id', (int) $studentId)->where('role', 'siswa')->firstOrFail();
        $logbooks = Logbook::where('user_id', $siswa->id)->orderBy('created_at', 'desc')->get();

        return response()->view('exports.logbook-siswa', compact('siswa', 'logbooks'), 200, [
            'Content-Type' => 'application/msword',
            'Content-Disposition' => 'attachment; filename="Logbook_'.str_replace(' ', '_', $siswa->name).'.doc"',
        ]);
    }

    /**
     * Mengunduh rekapitulasi nilai keseluruhan siswa binaan format CSV dengan proteksi CSV Injection.
     */
    public function exportExcel(): StreamedResponse
    {
        $siswas = User::where('role', 'siswa')
            ->whereNotNull('tempat_dudi')
            ->with('grade')
            ->get();
        $filename = 'Rekap_Nilai_Keseluruhan_PKL_'.date('Y-m-d').'.csv';

        $headers = [
            'Content-type' => 'text/csv',
            'Content-Disposition' => "attachment; filename=$filename",
            'Pragma' => 'no-cache',
            'Cache-Control' => 'must-revalidate, post-check=0, pre-check=0',
            'Expires' => '0',
        ];

        $callback = function () use ($siswas): void {
            $file = fopen('php://output', 'w');
            fputcsv($file, ['No', 'Nama Siswa', 'Tempat DUDI', 'Nilai DUDI', 'Nilai Akhir', 'Predikat']);

            $no = 1;
            foreach ($siswas as $siswa) {
                $grade = $siswa->grade;

                fputcsv($file, [
                    $no++,
                    $this->sanitizeCsvField($siswa->name),
                    $this->sanitizeCsvField($siswa->tempat_dudi ?? '-'),
                    $this->sanitizeCsvField($grade->nilai_dudi ?? 'Belum Dinilai'),
                    $this->sanitizeCsvField($grade->nilai_akhir ?? '-'),
                    $this->sanitizeCsvField($grade->predikat ?? '-'),
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Netralisir potensi serangan CSV Formula Injection (DDE).
     * Jika diawali '=', '+', '-', '@', '\t', '\r', sistem menambahkan kutip tunggal di depannya.
     */
    private function sanitizeCsvField(mixed $value): string
    {
        $str = (string) ($value ?? '');
        if (in_array(substr($str, 0, 1), ['=', '+', '-', '@', "\t", "\r"], true)) {
            return "'".$str;
        }

        return $str;
    }

    /**
     * Memperbarui informasi profil pribadi Guru Pembimbing Sekolah.
     */
    public function updateProfile(Request $request): RedirectResponse
    {
        $user = Auth::user();

        $request->validate([
            'name' => 'required|string|max:255',
            'nip' => 'nullable|string|max:50',
            'phone' => 'nullable|string|max:20',
        ]);

        $user->name = $request->input('name');
        $user->nip = $request->input('nip');
        $user->phone = $request->input('phone');
        $user->save();

        return back()->with('success', 'Profil Guru Pembimbing berhasil diperbarui!');
    }
}
