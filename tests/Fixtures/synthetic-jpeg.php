<?php

function syntheticEventJpeg(int $width, int $height, string $kind = 'overview'): string
{
    $image = imagecreatetruecolor($width, $height);
    $background = imagecolorallocate($image, 34, 86, 155);
    $road = imagecolorallocate($image, 48, 48, 52);
    $mark = imagecolorallocate($image, 230, 235, 239);
    $red = imagecolorallocate($image, 220, 36, 44);
    $w = $width - 1;
    $h = $height - 1;
    imagefill($image, 0, 0, $kind === 'target' ? $red : $background);
    if ($kind === 'overview') {
        imagefilledrectangle($image, 0, (int) ($h * .72), $w, $h, $road);
        imagefilledrectangle($image, 0, (int) ($h * .91), $w, (int) ($h * .94), $mark);
        imagefilledrectangle($image, (int) ($w * .25), (int) ($h * .25), (int) ($w * .75), (int) ($h * .75), $red);
    }

    ob_start();
    imagejpeg($image, null, 92);

    return ob_get_clean();
}
