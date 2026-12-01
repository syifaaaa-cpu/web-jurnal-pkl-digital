<?php

return [
    'earth_radius_meters' => 6371000,
    'default_radius_meters' => (int) env('GEOFENCE_RADIUS_METERS', 150),
    'fallback_lat' => (float) env('GEOFENCE_FALLBACK_LAT', -6.4025),
    'fallback_lng' => (float) env('GEOFENCE_FALLBACK_LNG', 106.8186),
    'gps_timeout_ms' => 10000,
    'gps_max_age_ms' => 0,
];
