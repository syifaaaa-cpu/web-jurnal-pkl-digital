<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\GeolocationService;
use Tests\TestCase;

class GeolocationServiceTest extends TestCase
{
    private GeolocationService $service;

    protected function setUp(): void
    {
        parent::setUp();
        $this->service = new GeolocationService;
    }

    public function test_identical_coordinates_return_zero_distance_and_hadir_status(): void
    {
        $user = new User([
            'tempat_dudi' => 'PT. Ciptadra Softindo',
            'dudi_lat' => -6.402484,
            'dudi_lng' => 106.794241,
        ]);

        $result = $this->service->evaluateAttendanceLocation($user, -6.402484, 106.794241);

        $this->assertSame(0, $result['distance_meters']);
        $this->assertTrue($result['is_within_radius']);
        $this->assertSame('Hadir', $result['status']);
        $this->assertStringContainsString('Dalam radius valid', $result['note']);
    }

    public function test_coordinates_within_150_meters_are_marked_hadir(): void
    {
        $user = new User([
            'tempat_dudi' => 'PT. Ciptadra Softindo',
            'dudi_lat' => -6.402484,
            'dudi_lng' => 106.794241,
        ]);

        // ~100 meter ke utara
        $result = $this->service->evaluateAttendanceLocation($user, -6.401585, 106.794241);

        $this->assertLessThanOrEqual(150, $result['distance_meters']);
        $this->assertTrue($result['is_within_radius']);
        $this->assertSame('Hadir', $result['status']);
    }

    public function test_coordinates_outside_150_meters_are_marked_diluar_radius(): void
    {
        $user = new User([
            'tempat_dudi' => 'PT. Ciptadra Softindo',
            'dudi_lat' => -6.402484,
            'dudi_lng' => 106.794241,
        ]);

        // ~500 meter ke utara
        $result = $this->service->evaluateAttendanceLocation($user, -6.397984, 106.794241);

        $this->assertGreaterThan(150, $result['distance_meters']);
        $this->assertFalse($result['is_within_radius']);
        $this->assertSame('Diluar Radius DUDI', $result['status']);
        $this->assertStringContainsString('terlalu jauh', $result['note']);
    }

    public function test_custom_radius_override_is_respected(): void
    {
        $user = new User([
            'tempat_dudi' => 'PT. Ciptadra Softindo',
            'dudi_lat' => -6.402484,
            'dudi_lng' => 106.794241,
        ]);

        // ~100 meter ke utara, namun radius diperketat menjadi 50 meter
        $result = $this->service->evaluateAttendanceLocation($user, -6.401585, 106.794241, 50);

        $this->assertSame(50, $result['radius_meters']);
        $this->assertFalse($result['is_within_radius']);
        $this->assertSame('Diluar Radius DUDI', $result['status']);
    }

    public function test_fallback_coordinates_are_used_when_user_dudi_coords_are_null(): void
    {
        $user = new User([
            'tempat_dudi' => null,
            'dudi_lat' => null,
            'dudi_lng' => null,
        ]);

        $coords = $this->service->resolveDudiCoordinates($user);

        $this->assertSame((float) config('geofencing.fallback_lat'), $coords['lat']);
        $this->assertSame((float) config('geofencing.fallback_lng'), $coords['lng']);
        $this->assertSame('Lokasi DUDI Belum Ditentukan', $coords['location_name']);
    }
}
