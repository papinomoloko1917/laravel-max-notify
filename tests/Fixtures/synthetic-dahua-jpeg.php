<?php

function syntheticIpcGap(): string
{
    static $fixture;
    if (isset($fixture)) {
        return $fixture;
    }

    $image = imagecreatetruecolor(2688, 1520);
    imagefilledrectangle($image, 10, 12, 780, 1300, 0x1166CC);
    ob_start();
    imagejpeg($image, null, 75);
    $bytes = ob_get_clean();

    // Retain GD's two quantization tables and scan, omit its optional comment.
    $tables = '';
    for ($p = 2; $p + 4 < strlen($bytes); $p += 2 + $length) {
        $length = unpack('n', $bytes, $p + 2)[1];
        if ($bytes[$p + 1] === "\xc0") {
            break;
        }
        if ($bytes[$p + 1] === "\xdb") {
            $tables .= substr($bytes, $p, 2 + $length);
        }
    }

    $fixture = hex2bin('ffd8ffe000104a46494600010200000100010000') . $tables
        . "\xff\xfe\x0f\xfe" . str_pad("Synthetic\xff\xd9\xff\xfe", 4092, "\0")
        . str_repeat("\0", 608) . "\xff\xfe\x00\xfe" . str_repeat('T', 252)
        . substr($bytes, $p);

    return $fixture;
}
