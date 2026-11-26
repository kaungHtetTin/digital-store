<?php

foreach ([192, 512] as $size) {
    $image = imagecreatetruecolor($size, $size);
    imagesavealpha($image, true);
    $transparent = imagecolorallocatealpha($image, 0, 0, 0, 127);
    imagefill($image, 0, 0, $transparent);
    $blue = imagecolorallocate($image, 91, 80, 232);
    $white = imagecolorallocate($image, 255, 255, 255);
    $r = (int) ($size * .25);
    imagefilledrectangle($image, $r, 0, $size - $r, $size, $blue);
    imagefilledrectangle($image, 0, $r, $size, $size - $r, $blue);
    foreach ([[$r, $r], [$size - $r, $r], [$r, $size - $r], [$size - $r, $size - $r]] as [$x,$y]) {
        imagefilledellipse($image, $x, $y, $r * 2, $r * 2, $blue);
    }$coords = [17, 44, 17, 20, 24, 20, 40, 37, 40, 20, 47, 20, 47, 44, 40, 44, 24, 27, 24, 44];
    $points = array_map(fn ($v) => (int) round($v * $size / 64), $coords);
    imagefilledpolygon($image, $points, $white);
    imagepng($image, __DIR__.'/../public/icon-'.$size.'.png');
    imagedestroy($image);
}
