<?php

namespace App\Http\Controllers;

use App\Models\Attendance;
use App\Models\Setting;
use App\Services\GeolocationService;
use Carbon\Carbon;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Controller AttendanceController menangani presensi digital siswa magang
 * berbasis geolokasi GPS dan verifikasi foto kamera realtime.
 */
class AttendanceController extends Controller
{
    private const int MAX_PHOTO_BYTES = 2 * 1024 * 1024;

    public function __construct(private readonly GeolocationService $geolocation) {}

    /**
     * Menyimpan data presensi masuk / pulang / izin / sakit siswa.
     */
    public function store(Request $request): RedirectResponse
    {
        if (Setting::get('status_lockdown', 'buka') === 'tutup') {
            return back()->withErrors([
                'error' => 'Periode PKL sedang ditutup oleh Admin Pokja Hubin.',
            ]);
        }

        $user = Auth::user();
        $timezone = config('app.timezone', 'Asia/Jakarta');
        $today = Carbon::now($timezone)->toDateString();
        $currentTime = Carbon::now($timezone)->format('H:i:s');

        return DB::transaction(function () use ($request, $user, $today, $currentTime): RedirectResponse {
            $attendance = Attendance::where('user_id', $user->id)
                ->where('tanggal', $today)
                ->lockForUpdate()
                ->first();
            $isCheckIn = $attendance === null;

            $rules = [
                'status' => 'required|in:Hadir,Izin,Sakit',
                'alasan' => 'nullable|string|max:255',
                'lat' => 'required_if:status,Hadir|nullable|numeric|between:-90,90',
                'lng' => 'required_if:status,Hadir|nullable|numeric|between:-180,180',
                'foto_realtime' => ($isCheckIn && $request->input('status') === 'Hadir')
                    ? 'required|string'
                    : 'nullable|string',
            ];

            $request->validate($rules, [
                'lat.required_if' => 'Koordinat garis lintang (latitude) wajib disertakan untuk presensi Hadir.',
                'lng.required_if' => 'Koordinat garis bujur (longitude) wajib disertakan untuk presensi Hadir.',
                'foto_realtime.required' => 'Foto kamera realtime wajib diambil untuk verifikasi kehadiran.',
            ]);

            if (! $isCheckIn) {
                if (empty($attendance->jam_pulang)) {
                    $attendance->update([
                        'jam_pulang' => $currentTime,
                    ]);

                    return redirect('/dashboard/siswa#attendance')->with('success', 'Presensi pulang berhasil dicatat!');
                }

                return redirect('/dashboard/siswa#attendance')->with('info', 'Anda sudah menyelesaikan presensi hari ini.');
            }

            $pilihanStatus = $request->status;
            $jarakKeterangan = '';
            $photoPath = null;
            $dudi = $this->geolocation->resolveDudiCoordinates($user);
            $lokasiDudi = $dudi['location_name'];

            if ($pilihanStatus === 'Hadir') {
                $photoPath = $this->storeRealtimePhoto(
                    (string) $request->input('foto_realtime'),
                    $user->id,
                    $today
                );

                $evaluation = $this->geolocation->evaluateAttendanceLocation(
                    $user,
                    (float) $request->lat,
                    (float) $request->lng
                );

                $pilihanStatus = $evaluation['status'];
                $jarakKeterangan = $evaluation['note'];
            } elseif ($pilihanStatus === 'Izin' || $pilihanStatus === 'Sakit') {
                $jarakKeterangan = 'Keterangan '.$pilihanStatus.($request->alasan ? ': '.$request->alasan : '');
            }

            Attendance::create([
                'user_id' => $user->id,
                'tanggal' => $today,
                'jam_masuk' => $currentTime,
                'jam_pulang' => ($pilihanStatus === 'Izin' || $pilihanStatus === 'Sakit') ? $currentTime : null,
                'status' => $pilihanStatus,
                'alasan' => $jarakKeterangan,
                'foto' => $photoPath,
                'lokasi' => $lokasiDudi,
            ]);

            return redirect('/dashboard/siswa#attendance')->with('success', 'Presensi berhasil dicatat!');
        });
    }

    /**
     * Menampilkan bukti foto presensi secara privat dengan otorisasi peran.
     */
    public function showPhoto(Attendance $attendance): StreamedResponse
    {
        $user = Auth::user();
        $isOwner = $attendance->user_id === $user->id;
        $isAssignedMentor = in_array($user->role, ['mentor', 'mentor_dudi'], true)
            && $attendance->user?->mentor_id === $user->id;
        $isStaff = in_array($user->role, ['pembimbing', 'admin'], true);

        if (! $isOwner && ! $isAssignedMentor && ! $isStaff) {
            abort(403, 'Anda tidak memiliki izin untuk melihat foto presensi ini.');
        }

        if (! $attendance->foto || ! Storage::disk('local')->exists($attendance->foto)) {
            abort(404, 'Foto presensi tidak ditemukan.');
        }

        return Storage::disk('local')->response($attendance->foto);
    }

    /**
     * Memvalidasi data URI gambar base64 dari kamera realtime dan menyimpannya ke disk privat.
     *
     * @throws ValidationException
     */
    private function storeRealtimePhoto(string $dataUri, int $userId, string $today): string
    {
        if (! preg_match('/^data:image\/(jpeg|png);base64,([A-Za-z0-9+\/=]+)$/', $dataUri, $matches)) {
            throw ValidationException::withMessages([
                'foto_realtime' => 'Format foto kamera realtime tidak valid.',
            ]);
        }

        $binary = base64_decode($matches[2], true);

        if ($binary === false || strlen($binary) === 0) {
            throw ValidationException::withMessages([
                'foto_realtime' => 'Data foto kamera tidak dapat dibaca.',
            ]);
        }

        if (strlen($binary) > self::MAX_PHOTO_BYTES) {
            throw ValidationException::withMessages([
                'foto_realtime' => 'Ukuran foto kamera melebihi batas maksimal 2 MB.',
            ]);
        }

        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $detectedMime = $finfo ? finfo_buffer($finfo, $binary) : false;
        if ($finfo) {
            finfo_close($finfo);
        }

        if (! in_array($detectedMime, ['image/jpeg', 'image/png'], true)) {
            throw ValidationException::withMessages([
                'foto_realtime' => 'Berkas yang dikirim bukan gambar JPEG/PNG yang valid.',
            ]);
        }

        $extension = $detectedMime === 'image/png' ? 'png' : 'jpg';
        $filename = $today.'_'.Str::random(16).'.'.$extension;
        $path = "attendance-photos/{$userId}/{$filename}";

        Storage::disk('local')->put($path, $binary);

        return $path;
    }
}
