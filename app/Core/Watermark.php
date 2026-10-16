<?php
namespace qbcms\Core;

/**
 * 图片水印处理类
 * 支持文字水印和图片水印，九宫格位置，透明度调节
 * 依赖PHP GD扩展
 */
class Watermark
{
    /** @var array 配置 */
    private $config = [];

    /**
     * 从网站设置加载水印配置
     */
    public static function fromSettings()
    {
        $settings = site_config();
        $instance = new self();
        $instance->config = [
            'enabled'       => ($settings['watermark_enabled'] ?? '0') === '1',
            'type'          => $settings['watermark_type'] ?? 'text', // text | image
            'text'          => $settings['watermark_text'] ?? '',
            'font'          => $settings['watermark_font'] ?? '',
            'color'         => $settings['watermark_color'] ?? '#FFFFFF',
            'size'          => (int)($settings['watermark_size'] ?? 16),
            'opacity'       => (int)($settings['watermark_opacity'] ?? 50), // 0-100
            'position'      => (int)($settings['watermark_position'] ?? 9), // 1-9 九宫格
            'margin'        => (int)($settings['watermark_margin'] ?? 10),
            'image'         => $settings['watermark_image'] ?? '',
            'angle'         => (int)($settings['watermark_angle'] ?? 0),
            'min_width'     => (int)($settings['watermark_min_width'] ?? 200),
            'min_height'    => (int)($settings['watermark_min_height'] ?? 100),
        ];
        return $instance;
    }

    /**
     * 对指定图片路径添加水印
     * @param string $sourcePath 原图绝对路径
     * @param string|null $targetPath 目标路径（null则覆盖原图）
     * @return bool
     */
    public function apply($sourcePath, $targetPath = null)
    {
        if (!$this->config['enabled']) {
            return true;
        }

        if (!file_exists($sourcePath)) {
            return false;
        }

        if ($targetPath === null) {
            $targetPath = $sourcePath;
        }

        // 获取图片信息
        $info = getimagesize($sourcePath);
        if (!$info) {
            return false;
        }

        $srcWidth  = $info[0];
        $srcHeight = $info[1];
        $mime      = $info['mime'];

        // 只处理图片类型
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif'])) {
            return false;
        }

        // 创建源图资源
        $srcImg = $this->createImageFrom($sourcePath, $mime);
        if (!$srcImg) {
            return false;
        }

        // 如果图片小于配置的最小尺寸，不加水印
        $minW = $this->config['min_width'];
        $minH = $this->config['min_height'];
        if ($srcWidth < $minW || $srcHeight < $minH) {
            imagedestroy($srcImg);
            return true;
        }

        // 根据水印类型处理
        if ($this->config['type'] === 'image' && !empty($this->config['image'])) {
            $this->applyImageWatermark($srcImg, $srcWidth, $srcHeight);
        } else {
            $this->applyTextWatermark($srcImg, $srcWidth, $srcHeight);
        }

        // 保存图片
        $result = $this->saveImage($srcImg, $targetPath, $mime);
        imagedestroy($srcImg);

        return $result;
    }

    /**
     * 从文件创建图片资源
     */
    private function createImageFrom($path, $mime)
    {
        switch ($mime) {
            case 'image/jpeg':
                return @imagecreatefromjpeg($path);
            case 'image/png':
                $img = @imagecreatefrompng($path);
                if ($img) {
                    // 保持PNG透明度
                    imagealphablending($img, true);
                    imagesavealpha($img, true);
                }
                return $img;
            case 'image/gif':
                return @imagecreatefromgif($path);
            default:
                return false;
        }
    }

    /**
     * 保存图片
     */
    private function saveImage($img, $path, $mime)
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        switch ($mime) {
            case 'image/jpeg':
                return imagejpeg($img, $path, 95);
            case 'image/png':
                return imagepng($img, $path, 6);
            case 'image/gif':
                return imagegif($img, $path);
            default:
                return false;
        }
    }

    /**
     * 应用文字水印
     */
    private function applyTextWatermark($srcImg, $srcWidth, $srcHeight)
    {
        $text = $this->config['text'];
        if (empty($text)) {
            return;
        }

        $size      = $this->config['size'];
        $color     = $this->config['color'];
        $opacity   = $this->config['opacity'];
        $position  = $this->config['position'];
        $margin    = $this->config['margin'];
        $angle     = $this->config['angle'];

        // 解析颜色
        $rgb = $this->hexToRgb($color);
        $alpha = (int)(127 * (100 - $opacity) / 100);
        $colorId = imagecolorallocatealpha($srcImg, $rgb['r'], $rgb['g'], $rgb['b'], $alpha);

        // 确定字体
        $fontPath = $this->getFontPath();

        // 计算文字尺寸
        $fontPath = $this->getFontPath();
        if ($fontPath && function_exists('imagettfbbox')) {
            $bbox = @imagettfbbox($size, $angle, $fontPath, $text);
            if ($bbox === false) {
                // FreeType 不可用或字体无效，回退到 GD 内置字体
                $textWidth  = strlen($text) * imagefontwidth($size > 5 ? 5 : $size);
                $textHeight = imagefontheight($size > 5 ? 5 : $size);
            } else {
                $textWidth  = abs($bbox[4] - $bbox[0]);
                $textHeight = abs($bbox[5] - $bbox[1]);
            }
        } else {
            // 回退到GD内置字体
            $textWidth  = strlen($text) * imagefontwidth($size > 5 ? 5 : $size);
            $textHeight = imagefontheight($size > 5 ? 5 : $size);
        }

        // 计算位置
        $pos = $this->calculatePosition($srcWidth, $srcHeight, $textWidth, $textHeight, $position, $margin);

        // 绘制文字
        $drawn = false;
        if ($fontPath && function_exists('imagettftext')) {
            $drawn = @imagettftext($srcImg, $size, $angle, $pos['x'], $pos['y'], $colorId, $fontPath, $text);
        }
        if (!$drawn) {
            // 使用内置字体
            $fontSize = $size > 5 ? 5 : max(1, $size);
            imagestring($srcImg, $fontSize, $pos['x'], $pos['y'] - $textHeight, $text, $colorId);
        }
    }

    /**
     * 应用图片水印
     */
    private function applyImageWatermark($srcImg, $srcWidth, $srcHeight)
    {
        $watermarkPath = $this->config['image'];
        if (empty($watermarkPath)) {
            return;
        }

        // 支持相对路径转为绝对路径
        if (strpos($watermarkPath, 'http') === 0) {
            return; // 暂不支持远程URL
        }
        if ($watermarkPath[0] !== '/' && $watermarkPath[1] !== ':') {
            $watermarkPath = rtrim($_SERVER['DOCUMENT_ROOT'] ?? dirname(__DIR__, 3), '/') . '/' . ltrim($watermarkPath, '/');
        }

        if (!file_exists($watermarkPath)) {
            return;
        }

        $wInfo = getimagesize($watermarkPath);
        if (!$wInfo) {
            return;
        }

        $wMime = $wInfo['mime'];
        $wImg = $this->createImageFrom($watermarkPath, $wMime);
        if (!$wImg) {
            return;
        }

        $wWidth  = imagesx($wImg);
        $wHeight = imagesy($wImg);
        $opacity = $this->config['opacity'];
        $position = $this->config['position'];
        $margin = $this->config['margin'];

        // 如果水印比原图还大，按比例缩放
        if ($wWidth > $srcWidth * 0.5 || $wHeight > $srcHeight * 0.5) {
            $ratio = min(($srcWidth * 0.3) / $wWidth, ($srcHeight * 0.3) / $wHeight);
            $newW = (int)($wWidth * $ratio);
            $newH = (int)($wHeight * $ratio);

            $resized = imagecreatetruecolor($newW, $newH);
            if ($wMime === 'image/png') {
                imagealphablending($resized, false);
                imagesavealpha($resized, true);
                $transparent = imagecolorallocatealpha($resized, 0, 0, 0, 127);
                imagefill($resized, 0, 0, $transparent);
            }
            imagecopyresampled($resized, $wImg, 0, 0, 0, 0, $newW, $newH, $wWidth, $wHeight);
            imagedestroy($wImg);
            $wImg = $resized;
            $wWidth = $newW;
            $wHeight = $newH;
        }

        // 计算位置
        $pos = $this->calculatePosition($srcWidth, $srcHeight, $wWidth, $wHeight, $position, $margin);

        // 合并水印
        if ($wMime === 'image/png' && $opacity < 100) {
            // PNG使用alpha通道混合
            imagealphablending($srcImg, true);
            $this->imageCopyMergeAlpha($srcImg, $wImg, $pos['x'], $pos['y'], 0, 0, $wWidth, $wHeight, $opacity);
        } else {
            imagecopymerge($srcImg, $wImg, $pos['x'], $pos['y'], 0, 0, $wWidth, $wHeight, $opacity);
        }

        imagedestroy($wImg);
    }

    /**
     * 带透明度的图片复制（解决PNG透明问题）
     */
    private function imageCopyMergeAlpha($dst, $src, $dstX, $dstY, $srcX, $srcY, $srcW, $srcH, $opacity)
    {
        $opacity = max(0, min(100, $opacity));

        for ($y = 0; $y < $srcH; $y++) {
            for ($x = 0; $x < $srcW; $x++) {
                $sx = $srcX + $x;
                $sy = $srcY + $y;
                $dx = $dstX + $x;
                $dy = $dstY + $y;

                if ($sx < 0 || $sy < 0 || $dx < 0 || $dy < 0) {
                    continue;
                }

                $srcColor = imagecolorat($src, $sx, $sy);
                $srcR = ($srcColor >> 16) & 0xFF;
                $srcG = ($srcColor >> 8) & 0xFF;
                $srcB = $srcColor & 0xFF;
                $srcA = ($srcColor >> 24) & 0x7F;

                // 如果源像素完全透明，跳过
                if ($srcA == 127) {
                    continue;
                }

                // 计算实际透明度（结合原图alpha和设置的透明度）
                $actualOpacity = $opacity / 100;
                $actualAlpha = 127 - (int)((127 - $srcA) * $actualOpacity);

                $dstColor = imagecolorat($dst, $dx, $dy);
                $dstR = ($dstColor >> 16) & 0xFF;
                $dstG = ($dstColor >> 8) & 0xFF;
                $dstB = $dstColor & 0xFF;

                // 混合颜色
                $blend = (127 - $actualAlpha) / 127;
                $r = (int)($srcR * $blend + $dstR * (1 - $blend));
                $g = (int)($srcG * $blend + $dstG * (1 - $blend));
                $b = (int)($srcB * $blend + $dstB * (1 - $blend));

                $newColor = imagecolorallocate($dst, $r, $g, $b);
                imagesetpixel($dst, $dx, $dy, $newColor);
            }
        }
    }

    /**
     * 计算九宫格位置
     * 位置编号：
     * 1 2 3
     * 4 5 6
     * 7 8 9
     */
    private function calculatePosition($srcW, $srcH, $markW, $markH, $position, $margin)
    {
        $position = max(1, min(9, $position));

        $col = ($position - 1) % 3; // 0,1,2
        $row = (int)(($position - 1) / 3); // 0,1,2

        // X坐标：左=margin，中=居中，右=srcW-markW-margin
        if ($col === 0) {
            $x = $margin;
        } elseif ($col === 1) {
            $x = (int)(($srcW - $markW) / 2);
        } else {
            $x = $srcW - $markW - $margin;
        }

        // Y坐标：上=margin，中=居中，下=srcH-markH-margin
        if ($row === 0) {
            $y = $margin + $markH; // baseline adjustment for text
        } elseif ($row === 1) {
            $y = (int)(($srcH + $markH) / 2);
        } else {
            $y = $srcH - $margin;
        }

        // 对于文字，y是baseline，需要调整
        if ($this->config['type'] === 'text') {
            if ($row === 0) {
                $y = $margin + $markH;
            } elseif ($row === 1) {
                $y = (int)(($srcH + $markH) / 2);
            } else {
                $y = $srcH - $margin;
            }
        } else {
            // 图片水印y是左上角
            if ($row === 0) {
                $y = $margin;
            } elseif ($row === 1) {
                $y = (int)(($srcH - $markH) / 2);
            } else {
                $y = $srcH - $markH - $margin;
            }
        }

        return [
            'x' => max(0, $x),
            'y' => max(0, $y),
        ];
    }

    /**
     * 16进制颜色转RGB
     */
    private function hexToRgb($hex)
    {
        $hex = ltrim($hex, '#');
        if (strlen($hex) === 3) {
            $hex = $hex[0] . $hex[0] . $hex[1] . $hex[1] . $hex[2] . $hex[2];
        }
        return [
            'r' => (int)hexdec(substr($hex, 0, 2)),
            'g' => (int)hexdec(substr($hex, 2, 2)),
            'b' => (int)hexdec(substr($hex, 4, 2)),
        ];
    }

    /**
     * 获取字体路径
     * 优先使用用户配置的字体，其次查找系统字体
     */
    private function getFontPath()
    {
        $configFont = $this->config['font'];
        if (!empty($configFont) && file_exists($configFont)) {
            return $configFont;
        }

        // 查找项目字体目录
        $projectFontDir = dirname(__DIR__, 2) . '/assets/fonts/';
        if (is_dir($projectFontDir)) {
            $fonts = glob($projectFontDir . '*.ttf');
            if (!empty($fonts)) {
                return $fonts[0];
            }
            $fonts = glob($projectFontDir . '*.TTF');
            if (!empty($fonts)) {
                return $fonts[0];
            }
        }

        // 常见系统字体路径
        $systemFonts = [
            'C:/Windows/Fonts/simhei.ttf',
            'C:/Windows/Fonts/msyh.ttc',
            'C:/Windows/Fonts/simsun.ttc',
            '/usr/share/fonts/truetype/wqy/wqy-microhei.ttc',
            '/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf',
            '/System/Library/Fonts/PingFang.ttc',
        ];

        foreach ($systemFonts as $font) {
            if (file_exists($font)) {
                return $font;
            }
        }

        return null;
    }

    /**
     * 检查GD库是否可用
     */
    public static function isSupported()
    {
        return extension_loaded('gd') && function_exists('imagecreatefromjpeg');
    }

    /**
     * 检查是否可以使用TrueType字体
     */
    public static function isTtfSupported()
    {
        return function_exists('imagettftext') && function_exists('imagettfbbox');
    }
}
