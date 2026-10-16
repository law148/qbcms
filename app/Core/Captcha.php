<?php
namespace qbcms\Core;

/**
 * 图片验证码生成器
 *
 * 依赖 GD 扩展，支持数字+字母组合验证码。
 * 若 GD 不可用则使用安全降级（纯文本验证码模式）。
 */
class Captcha
{
    /**
     * 默认配置
     */
    protected static $defaults = [
        'length'   => 4,
        'width'    => 120,
        'height'   => 40,
        'fontSize' => 18,
        'expire'   => 300, // 验证码有效期（秒）
    ];

    /**
     * 生成验证码图片并直接输出
     *
     * @param string $name session 中的键名，区分不同场景
     * @param array  $config 可选配置
     */
    public static function generate($name = 'captcha', $config = [])
    {
        $cfg = array_merge(self::$defaults, $config);

        // GD 不可用时的降级方案：返回 JSON 文本提示
        if (!extension_loaded('gd')) {
            header('Content-Type: application/json; charset=utf-8');
            echo json_encode(['error' => 'GD extension not available']);
            exit;
        }

        $code = self::randomCode($cfg['length']);
        self::store($name, $code, $cfg['expire']);

        $im = imagecreatetruecolor($cfg['width'], $cfg['height']);

        // 背景色
        $bgColor = imagecolorallocate($im, 245, 247, 250);
        imagefill($im, 0, 0, $bgColor);

        // 干扰线
        for ($i = 0; $i < 5; $i++) {
            $lineColor = imagecolorallocate($im, mt_rand(180, 220), mt_rand(180, 220), mt_rand(180, 220));
            imageline($im, mt_rand(0, $cfg['width']), mt_rand(0, $cfg['height']), mt_rand(0, $cfg['width']), mt_rand(0, $cfg['height']), $lineColor);
        }

        // 干扰点
        for ($i = 0; $i < 30; $i++) {
            $dotColor = imagecolorallocate($im, mt_rand(160, 210), mt_rand(160, 210), mt_rand(160, 210));
            imagesetpixel($im, mt_rand(0, $cfg['width']), mt_rand(0, $cfg['height']), $dotColor);
        }

        // 字符
        $textColor = imagecolorallocate($im, 51, 51, 51);
        $xStep = (int) (($cfg['width'] - 20) / $cfg['length']);
        for ($i = 0; $i < $cfg['length']; $i++) {
            $char = substr($code, $i, 1);
            $x = 10 + $i * $xStep + mt_rand(-3, 3);
            $y = (int) ($cfg['height'] / 2 + $cfg['fontSize'] / 2 - 2) + mt_rand(-3, 3);
            imagestring($im, 5, $x, $y - 10, $char, $textColor);
        }

        // 边框
        $borderColor = imagecolorallocate($im, 200, 200, 200);
        imagerectangle($im, 0, 0, $cfg['width'] - 1, $cfg['height'] - 1, $borderColor);

        header('Content-Type: image/png');
        header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');
        header('Pragma: no-cache');
        imagepng($im);
        imagedestroy($im);
        exit;
    }

    /**
     * 验证用户输入的验证码
     *
     * @param string $input  用户输入
     * @param string $name   session 键名
     * @param bool   $clear  验证通过后是否清除
     * @return bool
     */
    public static function verify($input, $name = 'captcha', $clear = true)
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }

        $key = '_captcha_' . $name;
        if (empty($_SESSION[$key])) {
            return false;
        }

        $stored = $_SESSION[$key];

        // 过期检查
        if (time() > $stored['expire']) {
            unset($_SESSION[$key]);
            return false;
        }

        $valid = strcasecmp($input, $stored['code']) === 0;

        // L2 修复：验证失败累计 3 次即作废并销毁验证码，防止同一张图被反复爆破
        if (!$valid) {
            $fail = (int)($stored['fail'] ?? 0) + 1;
            if ($fail >= 3) {
                unset($_SESSION[$key]);
            } else {
                $stored['fail'] = $fail;
                $_SESSION[$key] = $stored;
            }
            return false;
        }

        if ($valid && $clear) {
            unset($_SESSION[$key]);
        }

        return $valid;
    }

    /**
     * 检查验证码开关是否开启
     *
     * @param string $module 模块名，如 login, comment, guestbook
     * @return bool
     */
    public static function isEnabled($module = 'login')
    {
        $setting = site_config('captcha_' . $module);
        return $setting === '1' || $setting === 1 || $setting === true;
    }

    /**
     * 将验证码存入 session
     *
     * @param string $name   session 键名
     * @param string $code   验证码内容
     * @param int    $expire 有效期（秒）
     */
    protected static function store($name, $code, $expire)
    {
        if (session_status() === PHP_SESSION_NONE) {
            session_start();
        }
        $_SESSION['_captcha_' . $name] = [
            'code'   => $code,
            'expire' => time() + $expire,
        ];
    }

    /**
     * 生成随机验证码字符串
     *
     * @param int $length 长度
     * @return string
     */
    protected static function randomCode($length)
    {
        $chars = '23456789ABCDEFGHJKLMNPQRSTUVWXYZ';
        $code = '';
        $max = strlen($chars) - 1;
        for ($i = 0; $i < $length; $i++) {
            // L2 修复：改用 CSPRNG，避免 mt_rand 弱随机
            $code .= $chars[random_int(0, $max)];
        }
        return $code;
    }
}
