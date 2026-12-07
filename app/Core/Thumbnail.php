<?php
/**
 * Thumbnail — 文件库缩略图生成与缓存（P1 性能）
 *
 * 目标：后台「从文件库选择」网格不再直接加载原图，改为加载服务端生成的缩略图，
 *       显著降低打开弹窗时的带宽与渲染开销；缩略图落 cache/thumbs/ 复用，命中即直出。
 *
 * 规则
 * ----
 * - 仅对图片扩展名生效（与 MediaPicker::magicSignatures 的图片类一致）；
 * - 有 GD（imagecreatetruecolor）时按等比缩放生成 JPEG 缩略图；无 GD 时**回退输出原图**，
 *   并由调用端点把 thumb_support=false 告知前端，在界面明确提示「缩略图以原图显示」；
 * - 缓存文件名 = md5(相对路径 | mtime | size | 目标宽度).jpg —— 源文件变更后 mtime/size 变化，
 *   自动生成新缓存（旧缓存自然失效，不返回过期图）；
 * - 缓存目录可由 CACHE_PATH 推导（默认 web/cache/thumbs），缩略图只经服务端端点输出，
 *   不依赖 cache/ 目录对 HTTP 可见。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

final class Thumbnail
{
    /** 缓存子目录（相对 CACHE_PATH） */
    const DIR = 'thumbs';

    /** 默认目标宽度（像素） */
    const DEFAULT_WIDTH = 160;

    /** 允许的目标宽度上限（防止被构造超大请求拖垮） */
    const MAX_WIDTH = 480;

    /** JPEG 输出质量 */
    const QUALITY = 82;

    /** 可作为缩略图源图的扩展名 */
    const IMAGE_EXTS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

    /**
     * 缓存目录绝对路径（含末尾无斜杠）
     * @return string
     */
    public static function cacheRoot()
    {
        $cache = defined('CACHE_PATH')
            ? (string)CACHE_PATH
            : (dirname(dirname(__DIR__)) . '/cache');
        return str_replace('\\', '/', rtrim($cache, '/')) . '/' . self::DIR;
    }

    /**
     * 环境是否支持生成缩略图（GD 可用）
     * @return bool
     */
    public static function supported()
    {
        return extension_loaded('gd') && function_exists('imagecreatetruecolor');
    }

    /**
     * 把请求宽度收敛到 [1, MAX_WIDTH]，非法/缺省取默认值
     * @param int $width
     * @return int
     */
    public static function clampWidth($width)
    {
        $width = (int)$width;
        if ($width <= 0) {
            return self::DEFAULT_WIDTH;
        }
        return $width > self::MAX_WIDTH ? self::MAX_WIDTH : $width;
    }

    /**
     * 解析一个缩略图请求
     *
     * @param string $srcRel uploads/ 相对路径（如 album/2026/11/04/a.jpg）
     * @param int    $width  目标宽度
     * @return array ['ok'=>bool,'error'=>string,'path'=>string,'mime'=>string,'fallback'=>bool]
     */
    public static function resolve($srcRel, $width = 0)
    {
        $res = ['ok' => false, 'error' => '', 'path' => '', 'mime' => '', 'fallback' => false];

        $srcRel = UploadLibrary::normalize($srcRel);
        if ($srcRel === '' || strpos($srcRel, '..') !== false) {
            $res['error'] = '参数不合法。';
            return $res;
        }

        $uploads = UploadLibrary::uploadRoot();
        $srcAbs = str_replace('\\', '/', $uploads . '/' . $srcRel);
        $real = realpath($srcAbs);
        $realUploads = realpath($uploads);
        if ($real === false || $realUploads === false || !is_file($real)) {
            $res['error'] = '文件不存在。';
            return $res;
        }
        $real = str_replace('\\', '/', $real);
        $realUploads = str_replace('\\', '/', rtrim($realUploads, '/'));
        if (strpos($real, $realUploads . '/') !== 0) {
            $res['error'] = '文件不在上传目录内。';
            return $res;
        }

        $ext = strtolower(pathinfo($real, PATHINFO_EXTENSION));
        if (!in_array($ext, self::IMAGE_EXTS, true)) {
            $res['error'] = '非图片文件。';
            return $res;
        }

        $width = self::clampWidth($width);

        if (self::supported()) {
            $thumb = self::ensure($srcRel, $real, $width);
            if ($thumb !== '') {
                $res['ok']       = true;
                $res['path']     = $thumb;
                $res['mime']     = 'image/jpeg';
                $res['fallback'] = false;
                return $res;
            }
        }

        // 无 GD（或生成失败）：回退输出原图
        $res['ok']       = true;
        $res['path']     = $real;
        $res['mime']     = self::mimeOf($ext);
        $res['fallback'] = true;
        return $res;
    }

    /**
     * 命中/生成缩略图缓存，返回缓存文件绝对路径（失败返回 ''）
     *
     * @param string $srcRel  uploads/ 相对路径（用于缓存键，保证不同来源可区分）
     * @param string $srcAbs  源图绝对路径（已校验）
     * @param int    $width
     * @return string
     */
    public static function ensure($srcRel, $srcAbs, $width)
    {
        if (!self::supported() || !is_file($srcAbs)) {
            return '';
        }
        $cacheDir = self::cacheRoot();
        $stamp = (string)@filemtime($srcAbs) . ':' . (string)@filesize($srcAbs);
        $name = md5($srcRel . '|' . $stamp . '|' . (int)$width) . '.jpg';
        $dst = $cacheDir . '/' . $name;

        if (is_file($dst) && @filesize($dst) > 0) {
            return $dst;
        }
        if (!is_dir($cacheDir) && !@mkdir($cacheDir, 0755, true) && !is_dir($cacheDir)) {
            return '';
        }
        return self::generate($srcAbs, $dst, $width) ? $dst : '';
    }

    /**
     * 生成缩略图（等比缩放，统一输出 JPEG）
     *
     * @param string $srcAbs
     * @param string $dstAbs
     * @param int    $width
     * @return bool
     */
    private static function generate($srcAbs, $dstAbs, $width)
    {
        $ext = strtolower(pathinfo($srcAbs, PATHINFO_EXTENSION));
        $src = self::createFrom($srcAbs, $ext);
        if (!$src) {
            return false;
        }

        $sw = imagesx($src);
        $sh = imagesy($src);
        if ($sw <= 0 || $sh <= 0) {
            imagedestroy($src);
            return false;
        }

        // 源图不宽于目标：直接按原尺寸输出（仍转 JPEG 以统一体积与格式）
        $tw = min($width, $sw);
        $th = (int)max(1, round($sh * ($tw / $sw)));

        $dst = imagecreatetruecolor($tw, $th);
        // PNG/GIF 透明区域以白色填充，避免缩略图出现黑块
        $white = imagecolorallocate($dst, 255, 255, 255);
        imagefilledrectangle($dst, 0, 0, $tw, $th, $white);
        imagecopyresampled($dst, $src, 0, 0, 0, 0, $tw, $th, $sw, $sh);

        $ok = @imagejpeg($dst, $dstAbs, self::QUALITY);
        imagedestroy($dst);
        imagedestroy($src);

        return $ok && is_file($dstAbs) && @filesize($dstAbs) > 0;
    }

    /**
     * 按扩展名创建 GD 图像资源
     * @param string $path
     * @param string $ext
     * @return resource|\GdImage|false
     */
    private static function createFrom($path, $ext)
    {
        switch ($ext) {
            case 'jpg':
            case 'jpeg':
                return function_exists('imagecreatefromjpeg') ? @imagecreatefromjpeg($path) : false;
            case 'png':
                return function_exists('imagecreatefrompng') ? @imagecreatefrompng($path) : false;
            case 'gif':
                return function_exists('imagecreatefromgif') ? @imagecreatefromgif($path) : false;
            case 'webp':
                return function_exists('imagecreatefromwebp') ? @imagecreatefromwebp($path) : false;
            case 'bmp':
                return function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($path) : false;
            default:
                return false;
        }
    }

    /**
     * 扩展名 -> MIME（原图回退时使用）
     * @param string $ext
     * @return string
     */
    private static function mimeOf($ext)
    {
        switch (strtolower((string)$ext)) {
            case 'png':
                return 'image/png';
            case 'gif':
                return 'image/gif';
            case 'webp':
                return 'image/webp';
            case 'bmp':
                return 'image/bmp';
            case 'jpg':
            case 'jpeg':
            default:
                return 'image/jpeg';
        }
    }
}