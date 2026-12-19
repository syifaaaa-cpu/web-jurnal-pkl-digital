<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\Setting;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Password;
use Illuminate\Support\Facades\DB;

/**
 * Controller AdminController menangani seluruh fungsi Administrator Pusat (Pokja Hubin):
 * verifikasi persetujuan akun baru (approval gate), plotting kelompok magang ke industri mitra,
 * manajemen kuota DUDIKA, ekspor laporan rekapitulasi, cetak sertifikat dinas, dan pengaturan sistem.
 */
class AdminController extends Controller
{
    /**
     * Menampilkan dashboard utama Administrator Pokja Hubin.
     * Mengagregasi data ringkasan kartu, deteksi siswa berisiko (luar radius GPS),
     * tabel pencarian pengguna dengan pagination, dan daftar permohonan akun pending.
     */
    public function index(Request $request): View
    {
        // --- LANGKAH 1: Agregasi Statistik Peran Pengguna ---
        $countAdmin = User::where('role', 'admin')->count();
        $countGuru = User::where('role', 'pembimbing')->count();
        $countSiswa = User::where('role', 'siswa')->count();
        $countMentor = User::where('role', 'mentor')->count();
        $totalAkun = User::count();

        // --- LANGKAH 2: Evaluasi Kapasitas Kuota Penempatan DUDIKA ---
        $totalSiswaTerplotting = User::where('role', 'siswa')->whereNotNull('tempat_dudi')->count();
        $totalSemuaSiswa = $countSiswa;

        $kuotaSetting = Setting::get('kuota_dudi', 150);
        $kapasitasMaksimal = (int) $kuotaSetting;

        // --- LANGKAH 3: Deteksi Dini Siswa "Perlu Perhatian" ---
        // Mencari siswa yang pernah absen "Diluar Radius DUDI" atau belum memiliki tempat magang
        $siswaBermasalahIds = Attendance::where('status', 'like', '%Luar Radius%')
            ->distinct()
            ->pluck('user_id');

        $siswaPerhatian = User::where('role', 'siswa')
            ->where(function ($q) use ($siswaBermasalahIds): void {
                $q->whereNull('tempat_dudi')
                    ->orWhereIn('id', $siswaBermasalahIds);
            })->get();
        $countSiswaPerhatian = $siswaPerhatian->count();

        // --- LANGKAH 4: Status Kelulusan PKL Berdasarkan Timeline Sekolah ---
        $tanggalSelesaiPkl = Setting::get('tanggal_selesai', session('pk_tanggal_selesai', '2026-12-09'));
        $isPeriodeSelesai = Carbon::now()->startOfDay()->gte(Carbon::parse($tanggalSelesaiPkl)->startOfDay());
        $siswaLulus = $isPeriodeSelesai ? $totalSiswaTerplotting : 0;

        // --- LANGKAH 5: Query Tabel Pengguna dengan Pencarian & Filter Peran ---
        $query = User::query();

        if ($request->filled('search')) {
            $search = (string) $request->search;
            $query->where(function ($q) use ($search): void {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%");
            });
        }

        if ($request->filled('role') && in_array($request->role, ['admin', 'pembimbing', 'siswa', 'mentor'], true)) {
            $query->where('role', $request->role);
        }

        // Ambil data dengan paginasi 5 item per halaman
        $users = $query->paginate(5)->withQueryString();

        // --- LANGKAH 6: Data Akun Baru yang Menunggu Persetujuan Admin (Pending) ---
        $pendingUsers = User::where('status', 'pending')->orderBy('created_at', 'desc')->get();
        $pendingUsersCount = $pendingUsers->count();

        // Data pendukung tab plotting
        $siswas = User::where('role', 'siswa')->where('status', 'approved')->get();
        $mentors = User::where('role', 'mentor')->where('status', 'approved')->get();
        $groups = User::where('role', 'siswa')
            ->whereNotNull('tempat_dudi')
            ->select('tempat_dudi', 'mentor_id')
            ->distinct()
            ->get();

        return view('dashboards.admin', compact(
            'siswas',
            'mentors',
            'groups',
            'users',
            'countAdmin',
            'countGuru',
            'countSiswa',
            'countMentor',
            'totalAkun',
            'totalSiswaTerplotting',
            'kapasitasMaksimal',
            'siswaPerhatian',
            'countSiswaPerhatian',
            'siswaLulus',
            'totalSemuaSiswa',
            'pendingUsers',
            'pendingUsersCount'
        ));
    }

    /**
     * Menyimpan plotting penempatan kelompok siswa ke industri mitra, mentor, dan koordinat GPS.
     */
    public function storePlotting(Request $request): RedirectResponse
    {
        // --- LANGKAH 1: Validasi Masukan Plotting & Koordinat GPS Kantor DUDI ---
        $request->validate([
            'student_ids' => 'required|array',
            'student_ids.*' => 'exists:users,id',
            'tempat_dudi' => 'required|string|max:255',
            'mentor_id' => ['required', Rule::exists('users', 'id')->where('role', 'mentor')],
            'dudi_lat' => 'nullable|numeric|between:-90,90',
            'dudi_lng' => 'nullable|numeric|between:-180,180',
        ]);

        $updateData = [
            'tempat_dudi' => $request->tempat_dudi,
            'mentor_id' => (int) $request->mentor_id,
        ];

        if ($request->filled('dudi_lat') && $request->filled('dudi_lng')) {
            $updateData['dudi_lat'] = (float) $request->dudi_lat;
            $updateData['dudi_lng'] = (float) $request->dudi_lng;
        }

        // --- LANGKAH 2: Perbarui Seluruh Siswa Terpilih Secara Masal ---
        User::whereIn('id', $request->student_ids)->where('role', 'siswa')->update($updateData);

        return back()->with('success', 'Plotting kelompok siswa dan titik lokasi DUDI berhasil disimpan!');
    }

    // =========================================================================
    // MODUL MANAJEMEN AKUN & GERBANG APPROVAL
    // =========================================================================

    /**
     * Membuat akun baru secara manual oleh Admin (langsung berstatus approved).
     */
    public function storeUser(Request $request): RedirectResponse
    {
        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email',
            'role' => 'required|in:admin,pembimbing,siswa,mentor',
            'password' => ['required', 'string', Password::min(8)->letters()->mixedCase()->numbers()->symbols()],
            'nis' => 'nullable|string|max:50|unique:users,nis',
            'nisn' => 'nullable|string|size:10|unique:users,nisn',
            'departemen' => 'nullable|in:PPLG,AKL,TKR,TBSM,PH,DKV',
            'tempat_dudi' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:25',
        ]);

        User::create([
            'name' => $request->name,
            'email' => $request->email,
            'role' => $request->role,
            'status' => 'approved',
            'password' => Hash::make($request->password),
            'nis' => $request->nis,
            'nisn' => $request->nisn,
            'departemen' => $request->departemen,
            'tempat_dudi' => $request->tempat_dudi,
            'phone' => $request->phone,
        ]);

        return back()->with('success', 'Akun pengguna baru berhasil ditambahkan!');
    }

    /**
     * Menyetujui permohonan akun baru (Pending -> Approved) sehingga pengguna dapat login.
     */
    public function approveUser(int|string $id): RedirectResponse
    {
        $user = User::findOrFail((int) $id);
        $user->update(['status' => 'approved']);

        return back()->with('success', "Akun {$user->name} ({$user->role}) berhasil disetujui dan diaktifkan!");
    }

    /**
     * Menolak permohonan pendaftaran akun baru (Pending -> Rejected).
     */
    public function rejectUser(int|string $id): RedirectResponse
    {
        $user = User::findOrFail((int) $id);
        $user->update(['status' => 'rejected']);

        return back()->with('success', "Pendaftaran akun {$user->name} berhasil ditolak.");
    }

    /**
     * Memperbarui informasi akun pengguna oleh Administrator.
     */
    public function updateUser(Request $request, int|string $id): RedirectResponse
    {
        $userId = (int) $id;
        $user = User::findOrFail($userId);

        $request->validate([
            'name' => 'required|string|max:255',
            'email' => 'required|email|unique:users,email,'.$userId,
            'role' => 'required|in:admin,pembimbing,siswa,mentor',
            'nis' => 'nullable|string|max:50|unique:users,nis,'.$userId,
            'nisn' => 'nullable|string|size:10|unique:users,nisn,'.$userId,
            'departemen' => 'nullable|in:PPLG,AKL,TKR,TBSM,PH,DKV',
            'tempat_dudi' => 'nullable|string|max:255',
            'phone' => 'nullable|string|max:25',
        ]);

        $user->update([
            'name' => $request->name,
            'email' => $request->email,
            'role' => $request->role,
            'nis' => $request->nis ?? $user->nis,
            'nisn' => $request->nisn ?? $user->nisn,
            'departemen' => $request->departemen ?? $user->departemen,
            'tempat_dudi' => $request->tempat_dudi,
            'phone' => $request->phone ?? $user->phone,
        ]);

        if ($request->filled('password')) {
            $request->validate(['password' => ['string', Password::min(8)->letters()->mixedCase()->numbers()->symbols()]]);
            $user->update(['password' => Hash::make($request->password)]);
        }

        return back()->with('success', 'Data akun berhasil diperbarui!');
    }

    /**
     * Menghapus akun pengguna dari basis data.
     */
    public function destroyUser(int|string $id): RedirectResponse
    {
        $userId = (int) $id;
        if ($userId === (int) Auth::id()) {
            return back()->withErrors(['error' => 'Anda tidak dapat menghapus akun Anda sendiri saat sedang masuk.']);
        }

        $user = User::findOrFail($userId);
        $user->delete();

        return back()->with('success', 'Akun pengguna berhasil dihapus!');
    }

    // =========================================================================
    // MODUL EKSPOR LAPORAN & SERTIFIKAT RESMI DINAS
    // =========================================================================

    /**
     * Mengunduh rekapitulasi data presensi dan nilai PKL seluruh siswa format Excel.
     */
    public function exportLaporan(Request $request): Response
    {
        $siswas = User::where('role', 'siswa')
            ->with('grade')
            ->withCount([
                'attendances as total_hadir' => function ($q): void {
                    $q->where(function ($sub): void {
                        $sub->where('status', 'like', '%Hadir%')
                            ->orWhere('status', 'like', '%Diluar%');
                    });
                },
            ])
            ->get();

        $targetHari = 30;
        $rows = $siswas->map(function (User $siswa) use ($targetHari): array {
            $totalHadir = (int) $siswa->total_hadir;
            $persenKehadiran = min(round(($totalHadir / $targetHari) * 100), 100);
            $grade = $siswa->grade;

            if ($grade && $grade->nilai_akhir !== null) {
                $strNilai = "{$grade->nilai_akhir} ({$grade->predikat})";
            } elseif ($grade && $grade->nilai_dudi !== null) {
                $strNilai = "{$grade->nilai_dudi} (Nilai DUDI)";
            } else {
                $strNilai = 'Belum Dinilai';
            }

            return [
                'name' => $siswa->name,
                'email' => $siswa->email,
                'dudi' => $siswa->tempat_dudi ?? 'Belum Diplotting',
                'kehadiran' => "{$persenKehadiran}% ({$totalHadir} Hari)",
                'nilai' => $strNilai,
                'status' => $siswa->status === 'approved' ? 'Aktif' : ucfirst($siswa->status ?? 'Aktif'),
            ];
        });

        return response()->view('exports.laporan-pkl', compact('rows'), 200, [
            'Content-Type' => 'application/vnd.ms-excel',
            'Content-Disposition' => 'attachment; filename="Rekapitulasi_Absensi_Dan_Nilai_PKL.xls"',
        ]);
    }

    /**
     * Ekspor sertifikat penghargaan PKL resmi berstandar Dinas Pendidikan.
     * Dilengkapi Otorisasi Ketat: Siswa hanya boleh unduh miliknya; Mentor hanya bimbingannya; Admin semua.
     */
    public function exportSertifikat(Request $request): Response
    {
        $currentUser = Auth::user();

        if ($currentUser->role === 'siswa') {
            $requestedId = $request->query('student_id');
            if ($requestedId && (int) $requestedId !== (int) $currentUser->id) {
                abort(403, 'Anda tidak diizinkan mengunduh sertifikat siswa lain.');
            }
            $siswas = User::where('id', $currentUser->id)->where('role', 'siswa')->get();
        } elseif (in_array($currentUser->role, ['mentor', 'mentor_dudi'], true)) {
            $studentId = $request->query('student_id');
            $query = User::where('role', 'siswa')->where('mentor_id', $currentUser->id);
            if ($studentId && $studentId !== 'all') {
                $query->where('id', (int) $studentId);
            }
            $siswas = $query->get();
            if ($studentId && $studentId !== 'all' && $siswas->isEmpty()) {
                abort(403, 'Siswa tersebut bukan siswa bimbingan Anda.');
            }
        } else {
            $studentId = $request->query('student_id');
            $siswas = ($studentId && $studentId !== 'all')
                ? User::where('id', (int) $studentId)->where('role', 'siswa')->get()
                : User::where('role', 'siswa')->get();
        }

        return response()->view('exports.sertifikat-pkl', compact('siswas'), 200, [
            'Content-Type' => 'application/msword',
            'Content-Disposition' => 'attachment; filename="Sertifikat_Resmi_PKL.doc"',
        ]);
    }

    // =========================================================================
    // MODUL PENGATURAN SISTEM & TIMELINE
    // =========================================================================

    /**
     * Memperbarui jadwal timeline pelaksanaan PKL, kuota industri, dan kontrol akses sistem.
     */
    public function updateTimeline(Request $request): RedirectResponse
    {
        $request->validate([
            'tahun_ajaran' => 'required|string',
            'gelombang' => 'required|string',
            'tanggal_mulai' => 'required|date',
            'tanggal_selesai' => 'required|date',
            'status_lockdown' => 'required|in:buka,tutup',
            'kuota_dudi' => 'required|integer',
        ]);

        Setting::set('tahun_ajaran', $request->tahun_ajaran);
        Setting::set('gelombang', $request->gelombang);
        Setting::set('tanggal_mulai', $request->tanggal_mulai);
        Setting::set('tanggal_selesai', $request->tanggal_selesai);
        Setting::set('status_lockdown', $request->status_lockdown);
        Setting::set('kuota_dudi', (string) $request->kuota_dudi);

        session([
            'pk_tahun_ajaran' => $request->tahun_ajaran,
            'pk_gelombang' => $request->gelombang,
            'pk_tanggal_mulai' => $request->tanggal_mulai,
            'pk_tanggal_selesai' => $request->tanggal_selesai,
            'pk_status_lockdown' => $request->status_lockdown,
        ]);

        return back()->with('success', 'Jadwal pelaksanaan, kuota DUDI, dan kontrol akses berhasil diperbarui!');
    }

    /**
     * Memperbarui pengaturan identitas umum sekolah.
     */
    public function updateSettingUmum(Request $request): RedirectResponse
    {
        $request->validate([
            'nama_sekolah' => 'required|string|max:255',
            'alamat' => 'required|string',
            'email_resmi' => 'required|email',
            'telepon' => 'required|string|max:20',
        ]);

        Setting::set('nama_sekolah', $request->nama_sekolah);
        Setting::set('alamat_sekolah', $request->alamat);
        Setting::set('email_resmi', $request->email_resmi);
        Setting::set('telepon_resmi', $request->telepon);

        // Sinkronisasi alias untuk profil sekolah
        Setting::set('school_name', $request->nama_sekolah);
        Setting::set('school_address', $request->alamat);
        Setting::set('school_email', $request->email_resmi);
        Setting::set('school_phone', $request->telepon);

        return back()->with('success', 'Pengaturan Identitas Sekolah berhasil diperbarui!');
    }

    /**
     * Memperbarui pengaturan profil kontak dan media komunikasi sekolah.
     */
    public function updateSettingSekolah(Request $request): RedirectResponse
    {
        $request->validate([
            'nama_sekolah' => 'required|string|max:255',
            'alamat' => 'required|string',
            'email' => 'required|email',
            'telepon' => 'required|string|max:20',
            'whatsapp' => 'nullable|string|max:20',
            'website' => 'nullable|string|max:255',
        ]);

        Setting::set('school_name', $request->nama_sekolah);
        Setting::set('school_address', $request->alamat);
        Setting::set('school_email', $request->email);
        Setting::set('school_phone', $request->telepon);

        // Sinkronisasi alias untuk pengaturan umum
        Setting::set('nama_sekolah', $request->nama_sekolah);
        Setting::set('alamat_sekolah', $request->alamat);
        Setting::set('email_resmi', $request->email);
        Setting::set('telepon_resmi', $request->telepon);

        if ($request->filled('whatsapp')) {
            Setting::set('school_whatsapp', $request->whatsapp);
        }
        if ($request->filled('website')) {
            Setting::set('school_website', $request->website);
        }

        return back()->with('success', 'Identitas Sekolah berhasil diperbarui dan disimpan ke database!');
    }

    /**
     * Memperbarui parameter kebijakan keamanan sistem.
     */
    public function updateSettingKeamanan(Request $request): RedirectResponse
    {
        $allowed = [
            'two_factor_auth',
            'session_timeout',
            'ip_restriction',
            'auto_logout',
            'password_expiry',
            'geofence_strict',
        ];

        foreach ($request->only($allowed) as $key => $value) {
            Setting::set($key, (string) $value);
        }

        return back()->with('success', 'Pengaturan keamanan berhasil diperbarui!');
    }

    /**
     * Memperbarui kanal pengiriman notifikasi otomatis sistem.
     */
    public function updateSettingNotifikasi(Request $request): RedirectResponse
    {
        $allowed = [
            'notify_attendance',
            'notify_logbook',
            'notify_approval',
            'notify_grade',
            'channel_email',
            'channel_whatsapp',
        ];

        foreach ($request->only($allowed) as $key => $value) {
            Setting::set($key, (string) $value);
        }

        return back()->with('success', 'Pengaturan notifikasi berhasil diperbarui!');
    }
   public function importSiswa(Request $request): RedirectResponse
{
    $request->validate([
        'file_siswa' => 'required|file|mimes:csv,txt|max:5120',
    ]);

    $path = $request->file('file_siswa')->getRealPath();
    $handle = fopen($path, 'r');
    if ($handle === false) {
        return back()->withErrors(['error' => 'File import tidak dapat dibaca.']);
    }

    // Deteksi otomatis delimiter koma (,) atau titik koma (;)
    $sampleLine = fgets($handle);
    if ($sampleLine === false || trim($sampleLine) === '') {
        fclose($handle);
        return back()->withErrors(['error' => 'Header file import kosong atau tidak valid.']);
    }
    $delimiter = substr_count($sampleLine, ';') > substr_count($sampleLine, ',') ? ';' : ',';
    rewind($handle);

    $headerRow = fgetcsv($handle, 0, $delimiter);
    if (!$headerRow) {
        fclose($handle);
        return back()->withErrors(['error' => 'Header file import kosong atau tidak valid.']);
    }

    $headers = array_map(function ($col) {
        $clean = preg_replace('/^\xEF\xBB\xBF/', '', (string) $col);
        return strtolower(trim($clean));
    }, $headerRow);

    $diproses = 0;
    $dilewati = 0;

    DB::beginTransaction();
    try {
        while (($row = fgetcsv($handle, 0, $delimiter)) !== false) {
            if (count(array_filter($row, fn ($v) => trim((string) $v) !== '')) === 0) {
                continue;
            }

            $data = array_combine($headers, array_pad($row, count($headers), null));

            $nis = trim((string) ($data['nis'] ?? ''));
            $nama = trim((string) ($data['name'] ?? $data['nama'] ?? ''));
            $email = trim((string) ($data['email'] ?? ''));
            $rawDept = strtoupper(preg_replace('/\s+/', ' ', trim((string) ($data['departemen'] ?? $data['jurusan'] ?? ''))));
            $kelas = preg_replace('/\s+/', ' ', trim((string) ($data['kelas'] ?? $data['rombel'] ?? '')));
            $tempatDudi = preg_replace('/\s+/', ' ', trim((string) ($data['tempat_dudi'] ?? $data['dudi'] ?? '')));
            $nisn = trim((string) ($data['nisn'] ?? ''));

            if ($nis === '' || $nama === '') {
                $dilewati++;
                continue;
            }

            if ($email === '') {
                $email = $nis . '@siswa.smkn1depok.sch.id';
            }

            $deptValid = match ($rawDept) {
                'PPLG', 'RPL', 'TPLG' => 'PPLG',
                'AKL', 'AK', 'AKUNTANSI', 'AKUTANSI' => 'Akuntansi',
                'TKR', 'TBSM', 'TO', 'TEKNIK OTOMOTIF', 'OTOMOTIF' => 'Teknik Otomotif',
                'DKV', 'MM', 'DESAIN KOMUNIKASI VISUAL' => 'Desain Komunikasi Visual',
                '' => null,
                default => $rawDept,
            };

            User::updateOrCreate(
                ['nis' => $nis],
                [
                    'name' => $nama,
                    'email' => $email,
                    'nisn' => $nisn !== '' ? $nisn : null,
                    'role' => 'siswa',
                    'status' => 'approved',
                    'departemen' => $deptValid,
                    'kelas' => $kelas !== '' ? $kelas : null,
                    'tempat_dudi' => $tempatDudi !== '' ? $tempatDudi : null,
                    'password' => Hash::make($nis),
                ]
            );

            $diproses++;
        }

        fclose($handle);
        DB::commit();

        return back()->with('success', "Import data siswa selesai: {$diproses} data tersimpan/diperbarui, {$dilewati} baris dilewati.");
    } catch (\Throwable $e) {
        if (is_resource($handle)) {
            fclose($handle);
        }
        DB::rollBack();

        return back()->withErrors(['error' => 'Gagal memproses file import: ' . $e->getMessage()]);
    }
}
public function resetSiswa(Request $request): RedirectResponse
{
    $request->validate([
        'konfirmasi_hapus' => 'required|in:HAPUS',
    ], [
        'konfirmasi_hapus.in' => 'Ketik kata HAPUS dengan huruf kapital untuk mengonfirmasi penghapusan data siswa.',
    ]);

    DB::beginTransaction();
    try {
        $jumlahTerhapus = User::where('role', 'siswa')->delete();
        DB::commit();

        return back()->with('success', "Seluruh data siswa ({$jumlahTerhapus} akun) berhasil dihapus. Silakan import data angkatan baru.");
    } catch (\Throwable $e) {
        DB::rollBack();

        return back()->withErrors(['error' => 'Gagal menghapus data siswa: ' . $e->getMessage()]);
    }
}
}
