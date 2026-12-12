<?php

foreach (['imagecreatefromjpeg', 'imagecreatefromstring', 'imagecreatetruecolor', 'imagecopyresampled', 'imagecrop', 'imagejpeg', 'imagettftext'] as $function) {
    if (! function_exists($function)) {
        throw new RuntimeException("GD function unavailable: {$function}");
    }
}

$font = '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf';
$image = imagecreatefromjpeg(__DIR__ . '/scene.jpg');
if ($image === false || ! is_readable($font) || imagettfbbox(16, 0, $font, 'Общая сцена') === false) {
    throw new RuntimeException('GD JPEG or Cyrillic font is unavailable.');
}

ob_start();
imagejpeg($image);
$jpeg = ob_get_clean();
if (! is_string($jpeg) || imagecreatefromstring($jpeg) === false) {
    throw new RuntimeException('GD JPEG roundtrip failed.');
}

echo "GD JPEG roundtrip and Cyrillic font passed.\n";
