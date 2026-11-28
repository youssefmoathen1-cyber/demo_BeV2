<?php
class QRGenerator
{
    public static function generate($data, $filename = null)
    {
        $size = 200;
        $margin = 4;
        $img = imagecreatetruecolor($size, $size);
        
        $white = imagecolorallocate($img, 255, 255, 255);
        $black = imagecolorallocate($img, 0, 0, 0);
        imagefill($img, 0, 0, $white);
        
        $qrData = self::encodeData($data);
        $moduleCount = count($qrData);
        $moduleSize = floor(($size - 2 * $margin) / $moduleCount);
        
        for ($row = 0; $row < $moduleCount; $row++) {
            for ($col = 0; $col < $moduleCount; $col++) {
                $color = $qrData[$row][$col] ? $black : $white;
                imagefilledrectangle(
                    $img,
                    $margin + $col * $moduleSize,
                    $margin + $row * $moduleSize,
                    $margin + ($col + 1) * $moduleSize - 1,
                    $margin + ($row + 1) * $moduleSize - 1,
                    $color
                );
            }
        }
        
        if ($filename) {
            $path = UPLOAD_DIR . 'qr_' . $filename . '.png';
            imagepng($img, $path);
            imagedestroy($img);
            return 'uploads/qr_' . $filename . '.png';
        }
        
        ob_start();
        imagepng($img);
        $imageData = ob_get_clean();
        imagedestroy($img);
        return 'data:image/png;base64,' . base64_encode($imageData);
    }
    
    public static function generateReportQR($reportId, $hash)
    {
        $url = APP_URL . 'index.php?url=reports/verify&hash=' . $hash;
        return self::generate($url, 'report_' . $reportId);
    }
    
    private static function encodeData($data)
    {
        $binary = '';
        for ($i = 0; $i < strlen($data); $i++) {
            $binary .= str_pad(decbin(ord($data[$i])), 8, '0', STR_PAD_LEFT);
        }
        
        $size = 21;
        $matrix = array_fill(0, $size, array_fill(0, $size, false));
        
        for ($i = 0; $i < 7; $i++) {
            for ($j = 0; $j < 7; $j++) {
                $edge = ($i == 0 || $i == 6 || $j == 0 || $j == 6);
                $inner = ($i >= 2 && $i <= 4 && $j >= 2 && $j <= 4);
                $matrix[$i][$j] = $edge || $inner;
                $matrix[$i][$size - 1 - $j] = $edge || $inner;
                $matrix[$size - 1 - $i][$j] = $edge || $inner;
            }
        }
        
        $len = strlen($binary);
        $idx = 0;
        for ($row = 0; $row < $size && $idx < $len * 2; $row++) {
            for ($col = 8; $col < $size && $idx < $len * 2; $col++) {
                if ($matrix[$row][$col] === false && !($row >= $size - 8 && $col >= $size - 8)) {
                    $bit = ($idx < $len) ? ($binary[$idx] === '1') : (($idx % 3) === 0);
                    $matrix[$row][$col] = $bit;
                    $idx++;
                }
            }
        }
        
        return $matrix;
    }
}
