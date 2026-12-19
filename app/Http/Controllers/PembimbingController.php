<?php

namespace App\Http\Controllers;

use App\Models\Grade;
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
 * monitoring siswa bimbingan di industri mitra, evaluasi nilai uji sidang,
 * kalkulasi bobot kelulusan (70% Industri + 30% Uji Sidang), dan ekspor rekapitulasi.
 */
class PembimbingController extends Controller
{
    /**
     * Menampilkan dashboard utama untuk Guru Pembimbing Sekolah.
     */
    public function index(Request $request): View
    {
        $user = Auth::user();

        // --- LANGKAH 1: Ambil Seluruh Siswa & Siswa yang Sudah Memiliki Penempatan DUDIKA ---
        $allSiswa = User::where('role', 'siswa')->get();
        $siswaBerDudi = $allSiswa->whereNotNull('tempat_dudi')->where('tempat_dudi', '!=', '')->values();

        // --- LANGKAH 2: Hitung Statistik Ringkasan Kartu Atas ---
        $totalSiswaBinaan = $siswaBerDudi->count();

        $mentorByDudi = $siswaBerDudi->whereNotNull('mentor_id')->pluck('mentor_id', 'tempat_dudi');
        $dudis = $siswaBerDudi
            ->unique('tempat_dudi')
            ->sortBy('tempat_dudi')
            ->values()
            ->map(function (User $item) use ($mentorByDudi): object {
                return (object) [
                    'tempat_dudi' => $item->tempat_dudi,
                    'mentor_id' => $mentorByDudi->get($item->tempat_dudi),
                ];
            });

        $totalInstansi = $dudis->count();

        $siswaDinilaiCount = Logbook::where('status', 'Approved')
            ->distinct('user_id')
            ->count('user_id');

        $dudiGroups = $siswaBerDudi->groupBy('tempat_dudi');

      // --- LANGKAH 3: Filter Bertingkat Jurusan, Kelas & DUDI (Tab Penilaian) ---
        $selectedJurusan = trim((string) $request->input('jurusan', ''));
        $selectedKelas = trim((string) $request->input('kelas', ''));
        $selectedDudi = trim((string) $request->input('dudi', ''));

        $jurusanAliases = [
            'PPLG' => ['pplg', 'rpl', 'tplg'],
            'Akuntansi' => ['akuntansi', 'akutansi', 'akl', 'ak'],
            'Teknik Otomotif' => ['teknik otomotif', 'otomotif', 'tkr', 'tbsm', 'to'],
            'Desain Komunikasi Visual' => ['desain komunikasi visual', 'dkv', 'mm'],
        ];

        $daftarJurusan = collect(array_keys($jurusanAliases));

        $daftarKelas = $allSiswa
            ->filter(function (User $s) use ($selectedJurusan, $jurusanAliases) {
                if ($selectedJurusan === '') {
                    return true;
                }
                $deptLower = mb_strtolower(trim((string) $s->departemen));
                $aliases = $jurusanAliases[$selectedJurusan] ?? [mb_strtolower($selectedJurusan)];

                return in_array($deptLower, $aliases, true) || str_contains($deptLower, mb_strtolower($selectedJurusan));
            })
            ->pluck('kelas')
            ->filter(fn ($v) => !empty(trim((string) $v)))
            ->map(fn (string $kls) => preg_replace('/\s+/', ' ', trim($kls)))
            ->unique()
            ->sort()
            ->values();

        $daftarDudi = $allSiswa
            ->pluck('tempat_dudi')
            ->filter(fn ($v) => !empty(trim((string) $v)))
            ->map(fn (string $d) => preg_replace('/\s+/', ' ', trim($d)))
            ->unique()
            ->sort()
            ->values();

        $adaFilterAktif = ($selectedJurusan !== '') || ($selectedKelas !== '') || ($selectedDudi !== '');

        $siswasBimbingan = collect();
        if ($adaFilterAktif) {
            $siswasBimbingan = User::where('role', 'siswa')
                ->when($selectedJurusan !== '', function ($q) use ($selectedJurusan, $jurusanAliases) {
                    $aliases = $jurusanAliases[$selectedJurusan] ?? [mb_strtolower($selectedJurusan)];
                    $q->where(function ($sub) use ($aliases, $selectedJurusan) {
                        foreach ($aliases as $alias) {
                            $sub->orWhereRaw('LOWER(TRIM(departemen)) = ?', [$alias]);
                        }
                        $sub->orWhereRaw('LOWER(TRIM(departemen)) LIKE ?', ['%' . mb_strtolower($selectedJurusan) . '%']);
                    });
                })
                ->when($selectedKelas !== '', function ($q) use ($selectedKelas) {
                    $q->whereRaw('LOWER(TRIM(kelas)) = ?', [mb_strtolower($selectedKelas)]);
                })
                ->when($selectedDudi !== '', function ($q) use ($selectedDudi) {
                    $q->whereRaw('LOWER(TRIM(tempat_dudi)) = ?', [mb_strtolower($selectedDudi)]);
                })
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
            'daftarJurusan',
            'daftarKelas',
            'daftarDudi',
            'selectedJurusan',
            'selectedKelas',
            'selectedDudi',
            'adaFilterAktif',
            'siswasBimbingan',
            'selectedMonitoringDudi',
            'siswasMonitoring'
        ));
    }

    /**
     * Menyimpan 4 aspek penilaian uji sidang, menghitung rata-rata nilai sidang,
     * serta menghitung nilai akhir (70% Nilai DUDI + 30% Nilai Uji Sidang) dan predikat.
     */
    public function simpanNilaiSidang(Request $request): RedirectResponse
    {
        $validated = $request->validate([
            'student_id' => 'required|exists:users,id',
            'sidang_presentasi' => 'required|numeric|min:0|max:100',
            'sidang_materi' => 'required|numeric|min:0|max:100',
            'sidang_laporan' => 'required|numeric|min:0|max:100',
            'sidang_tanyajawab' => 'required|numeric|min:0|max:100',
            'catatan_sidang' => 'nullable|string',
        ]);

        $nilaiSidang = round((
            $validated['sidang_presentasi'] +
            $validated['sidang_materi'] +
            $validated['sidang_laporan'] +
            $validated['sidang_tanyajawab']
        ) / 4, 2);

        $grade = Grade::firstOrNew(['student_id' => $validated['student_id']]);
        $grade->sidang_presentasi = $validated['sidang_presentasi'];
        $grade->sidang_materi = $validated['sidang_materi'];
        $grade->sidang_laporan = $validated['sidang_laporan'];
        $grade->sidang_tanyajawab = $validated['sidang_tanyajawab'];
        $grade->nilai_sidang = $nilaiSidang;
        $grade->catatan_sidang = $validated['catatan_sidang'] ?? null;

        $nilaiDudi = $grade->nilai_dudi ?? 0;
        $hasil = Grade::calculateFinalAndPredicate($nilaiDudi, $nilaiSidang);

        $grade->nilai_akhir = $hasil['nilai_akhir'];
        $grade->predikat = $hasil['predikat'];
        $grade->save();

        return redirect()->back()->with('success', 'Nilai uji sidang berhasil disimpan!');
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
            fputcsv($file, [
                'No',
                'Nama Siswa',
                'Tempat DUDI',
                'Nilai DUDI (70%)',
                'Nilai Uji Sidang (30%)',
                'Nilai Akhir',
                'Predikat',
            ]);

            $no = 1;
            foreach ($siswas as $siswa) {
                $grade = $siswa->grade;

                fputcsv($file, [
                    $no++,
                    $this->sanitizeCsvField($siswa->name),
                    $this->sanitizeCsvField($siswa->tempat_dudi ?? '-'),
                    $this->sanitizeCsvField($grade?->nilai_dudi ?? 'Belum Dinilai'),
                    $this->sanitizeCsvField($grade?->nilai_sidang ?? 'Belum Sidang'),
                    $this->sanitizeCsvField($grade?->nilai_akhir ?? '-'),
                    $this->sanitizeCsvField($grade?->predikat ?? '-'),
                ]);
            }

            fclose($file);
        };

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Netralisir potensi serangan CSV Formula Injection (DDE).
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
