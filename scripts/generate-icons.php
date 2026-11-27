<?php

$source = imagecreatefromjpeg(__DIR__.'/../resources/app-icon.jpg');
$master = null;
if (! $source) {
    throw new RuntimeException('The application icon source could not be opened.');
}

try {
    $width = imagesx($source);
    $height = imagesy($source);
    $left = $width;
    $right = 0;
    $top = $height;
    $bottom = 0;
    for ($y = 0; $y < $height; $y++) {
        for ($x = 0; $x < $width; $x++) {
            $color = imagecolorat($source, $x, $y);
            if ((($color >> 16) & 255) > 200 && (($color >> 8) & 255) > 200 && ($color & 255) > 200) {
                $left = min($left, $x);
                $right = max($right, $x);
                $top = min($top, $y);
                $bottom = max($bottom, $y);
            }
        }
    }
    if ($left > $right || $top > $bottom) {
        throw new RuntimeException('The supplied icon has no recognizable white artwork.');
    }

    /** Keep generous padding around the complete mark, including its star. */
    $cropSize = min($width, $height, (int) ceil(max($right - $left + 1, $bottom - $top + 1) * 1.5));
    $cropX = max(0, min($width - $cropSize, (int) round(($left + $right - $cropSize) / 2)));
    $cropY = max(0, min($height - $cropSize, (int) round(($top + $bottom - $cropSize) / 2)));
    $masterSize = 1024;
    $master = imagecreatetruecolor($masterSize, $masterSize);
    imagealphablending($master, false);
    imagesavealpha($master, true);
    if (! imagecopyresampled($master, $source, 0, 0, $cropX, $cropY, $masterSize, $masterSize, $cropSize, $cropSize)) {
        throw new RuntimeException('The application icon could not be framed.');
    }
    $radius = 160;
    $transparent = imagecolorallocatealpha($master, 0, 0, 0, 127);
    for ($y = 0; $y < $radius; $y++) {
        for ($x = 0; $x < $radius; $x++) {
            if (($radius - $x) ** 2 + ($radius - $y) ** 2 > $radius ** 2) {
                foreach ([[$x, $y], [$masterSize - 1 - $x, $y], [$x, $masterSize - 1 - $y], [$masterSize - 1 - $x, $masterSize - 1 - $y]] as [$cornerX, $cornerY]) {
                    imagesetpixel($master, $cornerX, $cornerY, $transparent);
                }
            }
        }
    }
    foreach ([[22, 138, 18, [160, 178, 218]], [46, 114, 4, [59, 79, 117]]] as [$inset, $borderRadius, $thickness, $rgb]) {
        $color = imagecolorallocate($master, ...$rgb);
        $end = $masterSize - 1 - $inset;
        $innerStart = $inset + $thickness;
        $innerEnd = $end - $thickness;
        $innerRadius = $borderRadius - $thickness;
        for ($y = $inset; $y <= $end; $y++) {
            for ($x = $inset; $x <= $end; $x++) {
                $dx = max($inset + $borderRadius - $x, 0, $x - ($end - $borderRadius));
                $dy = max($inset + $borderRadius - $y, 0, $y - ($end - $borderRadius));
                $distanceSquared = $dx ** 2 + $dy ** 2;
                $insideOuter = $distanceSquared <= $borderRadius ** 2;
                $insideInner = $x >= $innerStart && $x <= $innerEnd && $y >= $innerStart && $y <= $innerEnd && $distanceSquared <= $innerRadius ** 2;
                if ($insideOuter && ! $insideInner) {
                    imagesetpixel($master, $x, $y, $color);
                }
            }
        }
    }
    $pngs = [];
    foreach ([16, 32, 48, 192, 256, 512] as $size) {
        $image = imagecreatetruecolor($size, $size);
        try {
            imagealphablending($image, false);
            imagesavealpha($image, true);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
            if (! imagecopyresampled($image, $master, 0, 0, 0, 0, $size, $size, $masterSize, $masterSize)) {
                throw new RuntimeException('The application icon could not be resized.');
            }
            ob_start();
            try {
                $encoded = imagepng($image, null, 9);
                $png = ob_get_contents();
            } finally {
                ob_end_clean();
            }
            if (! $encoded || ! is_string($png) || $png === '') {
                throw new RuntimeException('The application icon could not be encoded.');
            }
            $pngs[$size] = $png;
        } finally {
            imagedestroy($image);
        }
    }

    foreach ([192, 512] as $size) {
        file_put_contents(__DIR__.'/../public/icon-'.$size.'.png', $pngs[$size]);
    }
    file_put_contents(__DIR__.'/../public/favicon-32.png', $pngs[32]);
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 512 512"><image width="512" height="512" href="data:image/png;base64,'.base64_encode($pngs[512]).'"/></svg>';
    file_put_contents(__DIR__.'/../public/icon.svg', $svg."\n");

    $faviconSizes = [16, 32, 48, 256];
    $directory = pack('vvv', 0, 1, count($faviconSizes));
    $offset = 6 + count($faviconSizes) * 16;
    $data = '';
    foreach ($faviconSizes as $size) {
        $directory .= pack('CCCCvvVV', $size === 256 ? 0 : $size, $size === 256 ? 0 : $size, 0, 0, 1, 32, strlen($pngs[$size]), $offset);
        $data .= $pngs[$size];
        $offset += strlen($pngs[$size]);
    }
    file_put_contents(__DIR__.'/../public/favicon.ico', $directory.$data);
} finally {
    if ($master instanceof GdImage) {
        imagedestroy($master);
    }
    imagedestroy($source);
}
