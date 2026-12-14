<?php

namespace App\Services;

use App\Models\User;

/**
 * Service terpusat untuk kalkulasi jarak GPS (Haversine) dan evaluasi geofence presensi PKL.
 */
class GeolocationService
{
    /**
     * Menghitung jarak great-circle antara dua koordinat GPS dalam satuan meter.
     */
    public function calculateDistanceMeters(float $fromLat, float $fromLng, float $toLat, float $toLng): int
    {
        $earthRadius = (int) config('geofencing.earth_radius_meters', 6371000);

        $dLat = deg2rad($toLat - $fromLat);
        $dLon = deg2rad($toLng - $fromLng);

        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($fromLat)) * cos(deg2rad($toLat))
            * sin($dLon / 2) * sin($dLon / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return (int) round($earthRadius * $c);
    }

    /**
     * Mengambil titik koordinat kantor DUDI resmi milik siswa dengan fallback konfigurasi.
     *
     * @return array{lat: float, lng: float, location_name: string}
     */
    public function resolveDudiCoordinates(User $user): array
    {
        return [
            'lat' => (float) ($user->dudi_lat ?? config('geofencing.fallback_lat', -6.4025)),
            'lng' => (float) ($user->dudi_lng ?? config('geofencing.fallback_lng', 106.8186)),
            'location_name' => (string) ($user->tempat_dudi ?? 'Lokasi DUDI Belum Ditentukan'),
        ];
    }

    /**
     * Mengevaluasi apakah posisi GPS siswa berada di dalam radius geofence DUDI.
     *
     * @return array{
     *     distance_meters: int,
     *     is_within_radius: bool,
     *     radius_meters: int,
     *     status: string,
     *     note: string,
     *     location_name: string
     * }
     */
    public function evaluateAttendanceLocation(
        User $user,
        float $studentLat,
        float $studentLng,
        ?int $radiusMeters = null
    ): array {
        $dudi = $this->resolveDudiCoordinates($user);
        $maxRadius = $radiusMeters ?? (int) config('geofencing.default_radius_meters', 150);

        $distance = $this->calculateDistanceMeters(
            $dudi['lat'],
            $dudi['lng'],
            $studentLat,
            $studentLng
        );

        $isWithinRadius = $distance <= $maxRadius;
        $formattedDistance = $distance >= 1000
            ? number_format($distance / 1000, 1, ',', '.').' km'
            : $distance.' meter';

        if ($isWithinRadius) {
            $status = 'Hadir';
            $note = "Dalam radius valid ({$formattedDistance}).";
        } else {
            $status = 'Diluar Radius DUDI';
            $note = "Jarak Anda terlalu jauh dari DUDI ({$formattedDistance}).";
        }

        return [
            'distance_meters' => $distance,
            'is_within_radius' => $isWithinRadius,
            'radius_meters' => $maxRadius,
            'status' => $status,
            'note' => $note,
            'location_name' => $dudi['location_name'],
        ];
    }
}
