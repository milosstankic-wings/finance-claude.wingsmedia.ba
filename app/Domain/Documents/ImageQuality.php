<?php

namespace App\Domain\Documents;

/**
 * Upozorenja kvaliteta fotografije: mutnoća, odsječeni rubovi, odsjaj (codex 4.1).
 * Heuristike nad umanjenim uzorkom preko gd; vraćaju listu oznaka: blur, cut_edges, glare.
 */
class ImageQuality
{
    /** @return list<string> */
    public function analyze(string $path): array
    {
        $src = @imagecreatefromstring((string) @file_get_contents($path));
        if ($src === false) {
            return [];
        }
        $cfg = config('documents.quality', []);
        $maxSide = (int) ($cfg['sample_max_side'] ?? 400);
        $w = imagesx($src);
        $h = imagesy($src);
        $scale = min(1.0, $maxSide / max($w, $h));
        $sw = max(8, (int) round($w * $scale));
        $sh = max(8, (int) round($h * $scale));
        $img = imagecreatetruecolor($sw, $sh);
        imagecopyresampled($img, $src, 0, 0, 0, 0, $sw, $sh, $w, $h);
        imagedestroy($src);

        $gray = [];
        for ($y = 0; $y < $sh; $y++) {
            $row = [];
            for ($x = 0; $x < $sw; $x++) {
                $rgb = imagecolorat($img, $x, $y);
                $row[] = (int) round((0.299 * (($rgb >> 16) & 0xFF)) + (0.587 * (($rgb >> 8) & 0xFF)) + (0.114 * ($rgb & 0xFF)));
            }
            $gray[] = $row;
        }
        imagedestroy($img);

        $warnings = [];
        if ($this->laplacianVariance($gray, $sw, $sh) < (float) ($cfg['blur_variance_min'] ?? 60.0)) {
            $warnings[] = 'blur';
        }
        if ($this->edgeBrightRatio($gray, $sw, $sh) > (float) ($cfg['edge_bright_ratio'] ?? 0.85)) {
            $warnings[] = 'cut_edges';
        }
        if ($this->glareRatio($gray, $sw, $sh, (int) ($cfg['glare_threshold'] ?? 250)) > (float) ($cfg['glare_pixel_ratio'] ?? 0.06)) {
            $warnings[] = 'glare';
        }

        return $warnings;
    }

    /** @param  array<int, array<int, int>>  $g */
    private function laplacianVariance(array $g, int $w, int $h): float
    {
        $vals = [];
        for ($y = 1; $y < $h - 1; $y++) {
            for ($x = 1; $x < $w - 1; $x++) {
                $vals[] = 4 * $g[$y][$x] - $g[$y - 1][$x] - $g[$y + 1][$x] - $g[$y][$x - 1] - $g[$y][$x + 1];
            }
        }
        $n = count($vals);
        if ($n === 0) {
            return 0.0;
        }
        $mean = array_sum($vals) / $n;
        $var = 0.0;
        foreach ($vals as $v) {
            $var += ($v - $mean) ** 2;
        }

        return $var / $n;
    }

    /** Udio svijetlih piksela (papir) na ivicama slike: papir koji dodiruje ivicu je vjerovatno odsječen. */
    private function edgeBrightRatio(array $g, int $w, int $h): float
    {
        $bright = 0;
        $total = 0;
        $band = max(1, (int) round(min($w, $h) * 0.03));
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if ($y < $band || $y >= $h - $band || $x < $band || $x >= $w - $band) {
                    $total++;
                    if ($g[$y][$x] > 200) {
                        $bright++;
                    }
                }
            }
        }

        return $total === 0 ? 0.0 : $bright / $total;
    }

    private function glareRatio(array $g, int $w, int $h, int $threshold): float
    {
        $hot = 0;
        for ($y = 0; $y < $h; $y++) {
            for ($x = 0; $x < $w; $x++) {
                if ($g[$y][$x] >= $threshold) {
                    $hot++;
                }
            }
        }

        return $hot / max(1, $w * $h);
    }
}
