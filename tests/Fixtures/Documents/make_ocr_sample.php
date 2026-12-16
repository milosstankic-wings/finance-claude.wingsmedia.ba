<?php
// Generiše tests/Fixtures/Documents/ocr_sample.png (gd, ugrađeni font) za stvarni test tesseract adaptera.
$w = 1200;
$h = 300;
$img = imagecreatetruecolor($w, $h);
$white = imagecolorallocate($img, 255, 255, 255);
$black = imagecolorallocate($img, 0, 0, 0);
imagefilledrectangle($img, 0, 0, $w, $h, $white);
$text = 'FAKTURA 26-3000-000125 UKUPNO 1.234,56 KM';
// ugrađeni font 5 je 9x15 px; uvećavamo 4x radi čitljivosti za OCR
$tmp = imagecreatetruecolor(strlen($text) * 9 + 20, 30);
imagefilledrectangle($tmp, 0, 0, imagesx($tmp), 30, $white);
imagestring($tmp, 5, 10, 7, $text, $black);
imagecopyresized($img, $tmp, 40, 80, 0, 0, imagesx($tmp) * 3, 90, imagesx($tmp), 30);
imagepng($img, __DIR__.'/ocr_sample.png');
echo "ocr_sample.png\n";
