<?php

return [
    'retention_days' => (int) env('CAMERA_EVENT_IMAGE_RETENTION_DAYS', 30),
    'quarantine_retention_days' => (int) env('DAHUA_QUARANTINE_RETENTION_DAYS', 7),
    'max_input_bytes' => 10 * 1024 * 1024,
    'max_total_input_bytes' => 20 * 1024 * 1024,
    'max_width' => 8192,
    'max_height' => 8192,
    'max_pixels' => 20_000_000,
    'output_max_width' => 1600,
    'output_max_height' => 2400,
    'output_max_bytes' => 5 * 1024 * 1024,
    'jpeg_quality' => 85,
    'crop_padding_ratio' => 0.15,
    'memory_budget_bytes' => 192 * 1024 * 1024,
    'font' => '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
];
