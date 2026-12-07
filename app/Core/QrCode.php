<?php
/**
 * QrCode - 纯 PHP 二维码生成（字节模式 / 纠错等级 M / 版本 1-10）
 *
 * 用途：微信 Native 与支付宝当面付都只返回一串支付链接，PC 站必须自己把链接画成二维码。
 * 本站不依赖第三方 SDK / 外部图片服务，因此内置一个够用的编码器：
 *   - 只实现 Byte 模式与纠错等级 M（支付链接多为 100~250 字节，v1-v10 足够）；
 *   - 输出 SVG（矢量、体积小、可直接内嵌），不依赖 GD；
 *   - 容量不足时返回空串，由调用方降级为「复制链接」。
 *
 * 参考：ISO/IEC 18004 与 Nayuki QR Code generator 的算法结构。
 *
 * @package qbcms\Core
 */

namespace qbcms\Core;

class QrCode
{
    /** 各版本（纠错 M）数据码字数 */
    private static $capacity = [
        1 => 16, 2 => 28, 3 => 44, 4 => 64, 5 => 86,
        6 => 108, 7 => 124, 8 => 154, 9 => 182, 10 => 216,
    ];

    /** 各版本每块纠错码字数（M） */
    private static $ecPerBlock = [
        1 => 10, 2 => 16, 3 => 26, 4 => 18, 5 => 24,
        6 => 16, 7 => 18, 8 => 22, 9 => 22, 10 => 26,
    ];

    /** 各版本分块数（M） */
    private static $blocks = [
        1 => 1, 2 => 1, 3 => 1, 4 => 2, 5 => 2,
        6 => 4, 7 => 4, 8 => 4, 9 => 5, 10 => 5,
    ];

    /** 各版本对齐图形中心坐标 */
    private static $align = [
        1 => [], 2 => [6, 18], 3 => [6, 22], 4 => [6, 26], 5 => [6, 30],
        6 => [6, 34], 7 => [6, 22, 38], 8 => [6, 24, 42], 9 => [6, 26, 46], 10 => [6, 28, 50],
    ];

    /** GF(256) 指数/对数表 */
    private static $gfExp = [];
    private static $gfLog = [];
    private static $gfReady = false;

    /**
     * 生成 SVG 二维码
     *
     * @param string $text       内容（UTF-8）
     * @param int    $moduleSize 单个模块像素
     * @param int    $margin     静区模块数（标准 4）
     * @return string SVG；内容过长或为空时返回空串
     */
    public static function svg($text, $moduleSize = 6, $margin = 4)
    {
        $matrix = self::matrix($text);
        if ($matrix === null) {
            return '';
        }
        $n = count($matrix);
        $mod = max(1, (int)$moduleSize);
        $mar = max(0, (int)$margin);
        $dim = ($n + $mar * 2) * $mod;
        $path = [];
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if (!empty($matrix[$y][$x])) {
                    $path[] = 'M' . (($x + $mar) * $mod) . ',' . (($y + $mar) * $mod)
                        . 'h' . $mod . 'v' . $mod . 'h-' . $mod . 'z';
                }
            }
        }
        return '<svg xmlns="http://www.w3.org/2000/svg" width="' . $dim . '" height="' . $dim
            . '" viewBox="0 0 ' . $dim . ' ' . $dim . '" shape-rendering="crispEdges" role="img" aria-label="支付二维码">'
            . '<rect width="100%" height="100%" fill="#ffffff"/>'
            . '<path d="' . implode('', $path) . '" fill="#000000"/></svg>';
    }

    /**
     * 生成模块矩阵（true = 深色）
     *
     * @return array|null 二维数组；不支持的内容返回 null
     */
    public static function matrix($text)
    {
        $text = (string)$text;
        if ($text === '') {
            return null;
        }
        $bytes = array_values(unpack('C*', $text));
        $len = count($bytes);
        $version = 0;
        for ($v = 1; $v <= 10; $v++) {
            $lenBits = $v <= 9 ? 8 : 16;
            if (4 + $lenBits + $len * 8 <= self::$capacity[$v] * 8) {
                $version = $v;
                break;
            }
        }
        if ($version === 0) {
            return null;
        }

        $bits = [];
        self::appendBits($bits, 0x4, 4);                 // 字节模式
        self::appendBits($bits, $len, $version <= 9 ? 8 : 16);
        foreach ($bytes as $b) {
            self::appendBits($bits, $b, 8);
        }
        $capBits = self::$capacity[$version] * 8;
        for ($i = 0; $i < 4 && count($bits) < $capBits; $i++) {
            $bits[] = 0;
        }
        while (count($bits) % 8 !== 0) {
            $bits[] = 0;
        }
        $data = [];
        for ($i = 0, $n = count($bits); $i < $n; $i += 8) {
            $byte = 0;
            for ($j = 0; $j < 8; $j++) {
                $byte = ($byte << 1) | $bits[$i + $j];
            }
            $data[] = $byte;
        }
        $pad = [0xEC, 0x11];
        $k = 0;
        while (count($data) < self::$capacity[$version]) {
            $data[] = $pad[$k % 2];
            $k++;
        }

        // 分块 + 纠错 + 交错
        $blockCount = self::$blocks[$version];
        $ecLen = self::$ecPerBlock[$version];
        $totalData = count($data);
        $shortLen = intdiv($totalData, $blockCount);
        $longCount = $totalData % $blockCount;
        $dataBlocks = [];
        $ecBlocks = [];
        $pos = 0;
        for ($b = 0; $b < $blockCount; $b++) {
            $blen = $shortLen + ($b >= $blockCount - $longCount ? 1 : 0);
            $chunk = array_slice($data, $pos, $blen);
            $pos += $blen;
            $dataBlocks[] = $chunk;
            $ecBlocks[] = self::rsEncode($chunk, $ecLen);
        }
        $codewords = [];
        for ($i = 0; $i <= $shortLen; $i++) {
            foreach ($dataBlocks as $b) {
                if (isset($b[$i])) {
                    $codewords[] = $b[$i];
                }
            }
        }
        for ($i = 0; $i < $ecLen; $i++) {
            foreach ($ecBlocks as $b) {
                if (isset($b[$i])) {
                    $codewords[] = $b[$i];
                }
            }
        }

        // 试 8 种掩码，取罚分最低
        $best = null;
        $bestPenalty = PHP_INT_MAX;
        for ($mask = 0; $mask < 8; $mask++) {
            $m = self::renderMatrix($version, $codewords, $mask);
            $p = self::penalty($m);
            if ($p < $bestPenalty) {
                $bestPenalty = $p;
                $best = $m;
            }
        }
        return $best;
    }

    // ================================================================
    // 矩阵渲染
    // ================================================================

    /**
     * 按指定版本与掩码渲染矩阵
     */
    private static function renderMatrix($version, array $codewords, $mask)
    {
        $size = 17 + 4 * $version;
        $m = array_fill(0, $size, array_fill(0, $size, 0));
        $fn = array_fill(0, $size, array_fill(0, $size, false));

        $set = function ($x, $y, $dark) use (&$m, &$fn, $size) {
            if ($x < 0 || $y < 0 || $x >= $size || $y >= $size) {
                return;
            }
            $m[$y][$x] = $dark ? 1 : 0;
            $fn[$y][$x] = true;
        };

        // 定位图形 + 分隔符
        foreach ([[0, 0], [$size - 7, 0], [0, $size - 7]] as $p) {
            for ($dy = -1; $dy <= 7; $dy++) {
                for ($dx = -1; $dx <= 7; $dx++) {
                    $dist = max(abs($dx - 3), abs($dy - 3));
                    $set($p[0] + $dx, $p[1] + $dy, $dist === 3 || $dist <= 1);
                }
            }
        }

        // 对齐图形（排除与定位图形重叠的三个角）
        $align = self::$align[$version];
        $last = count($align) - 1;
        for ($i = 0; $i <= $last; $i++) {
            for ($j = 0; $j <= $last; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $last) || ($i === $last && $j === 0)) {
                    continue;
                }
                $cx = $align[$i];
                $cy = $align[$j];
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $set($cx + $dx, $cy + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }

        // 定时图形
        for ($i = 8; $i < $size - 8; $i++) {
            $set($i, 6, $i % 2 === 0);
            $set(6, $i, $i % 2 === 0);
        }

        // 预留格式信息区（x=8 / y=8 两条，跳过 (8,6)/(6,8)：这两个模块属于定时图形）
        for ($i = 0; $i <= 8; $i++) {
            if ($i === 6) {
                continue;
            }
            $set(8, $i, false);
            $set($i, 8, false);
        }
        for ($i = 0; $i < 8; $i++) {
            $set($size - 1 - $i, 8, false);
        }
        for ($i = 0; $i < 7; $i++) {
            $set(8, $size - 7 + $i, false);
        }

        // 预留版本信息区（v7+）
        if ($version >= 7) {
            for ($i = 0; $i < 18; $i++) {
                $a = $size - 11 + $i % 3;
                $b = intdiv($i, 3);
                $set($a, $b, false);
                $set($b, $a, false);
            }
        }

        // 数据放置：右下角起，两列一组之字形向上/向下
        $i = 0;
        $total = count($codewords) * 8;
        for ($right = $size - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $size; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $upward = (($right + 1) & 2) === 0;
                    $y = $upward ? $size - 1 - $vert : $vert;
                    if (!$fn[$y][$x] && $i < $total) {
                        $m[$y][$x] = ($codewords[$i >> 3] >> (7 - ($i & 7))) & 1;
                        $i++;
                    }
                }
            }
        }

        // 应用掩码（仅数据区）
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($fn[$y][$x]) {
                    continue;
                }
                if (self::maskBit($mask, $x, $y)) {
                    $m[$y][$x] ^= 1;
                }
            }
        }

        // 格式信息（纠错 M = 00）
        $data = (0 << 3) | $mask;
        $rem = $data;
        for ($k = 0; $k < 10; $k++) {
            $rem = ($rem << 1) ^ ((($rem >> 9) & 1) * 0x537);
        }
        $fmt = (($data << 10) | ($rem & 0x3FF)) ^ 0x5412;
        for ($k = 0; $k <= 5; $k++) {
            $m[$k][8] = ($fmt >> $k) & 1;
        }
        $m[7][8] = ($fmt >> 6) & 1;
        $m[8][8] = ($fmt >> 7) & 1;
        $m[8][7] = ($fmt >> 8) & 1;
        for ($k = 9; $k < 15; $k++) {
            $m[8][14 - $k] = ($fmt >> $k) & 1;
        }
        for ($k = 0; $k < 8; $k++) {
            $m[8][$size - 1 - $k] = ($fmt >> $k) & 1;
        }
        for ($k = 8; $k < 15; $k++) {
            $m[$size - 15 + $k][8] = ($fmt >> $k) & 1;
        }
        $m[$size - 8][8] = 1; // 固定深色模块

        // 版本信息（v7+）
        if ($version >= 7) {
            $rem = $version;
            for ($k = 0; $k < 12; $k++) {
                $rem = ($rem << 1) ^ ((($rem >> 11) & 1) * 0x1F25);
            }
            $ver = ($version << 12) | ($rem & 0xFFF);
            for ($k = 0; $k < 18; $k++) {
                $bit = ($ver >> $k) & 1;
                $a = $size - 11 + $k % 3;
                $b = intdiv($k, 3);
                $m[$b][$a] = $bit;
                $m[$a][$b] = $bit;
            }
        }

        return $m;
    }

    /**
     * 掩码条件
     */
    private static function maskBit($mask, $x, $y)
    {
        switch ($mask) {
            case 0: return (($x + $y) % 2) === 0;
            case 1: return ($y % 2) === 0;
            case 2: return ($x % 3) === 0;
            case 3: return (($x + $y) % 3) === 0;
            case 4: return ((intdiv($y, 2) + intdiv($x, 3)) % 2) === 0;
            case 5: return ((($x * $y) % 2) + (($x * $y) % 3)) === 0;
            case 6: return (((($x * $y) % 2) + (($x * $y) % 3)) % 2) === 0;
            case 7: return (((($x + $y) % 2) + (($x * $y) % 3)) % 2) === 0;
        }
        return false;
    }

    /**
     * 罚分（标准四条规则的近似实现，仅用于挑掩码）
     */
    private static function penalty(array $m)
    {
        $size = count($m);
        $p = 0;

        // 规则 1：连续同色 ≥5
        for ($y = 0; $y < $size; $y++) {
            $run = 1;
            for ($x = 1; $x < $size; $x++) {
                if ($m[$y][$x] === $m[$y][$x - 1]) {
                    $run++;
                } else {
                    if ($run >= 5) {
                        $p += 3 + $run - 5;
                    }
                    $run = 1;
                }
            }
            if ($run >= 5) {
                $p += 3 + $run - 5;
            }
        }
        for ($x = 0; $x < $size; $x++) {
            $run = 1;
            for ($y = 1; $y < $size; $y++) {
                if ($m[$y][$x] === $m[$y - 1][$x]) {
                    $run++;
                } else {
                    if ($run >= 5) {
                        $p += 3 + $run - 5;
                    }
                    $run = 1;
                }
            }
            if ($run >= 5) {
                $p += 3 + $run - 5;
            }
        }

        // 规则 2：2×2 同色块
        for ($y = 0; $y < $size - 1; $y++) {
            for ($x = 0; $x < $size - 1; $x++) {
                $v = $m[$y][$x];
                if ($v === $m[$y][$x + 1] && $v === $m[$y + 1][$x] && $v === $m[$y + 1][$x + 1]) {
                    $p += 3;
                }
            }
        }

        // 规则 3：1:1:3:1:1 且一侧有 4 个白模块
        $patternA = [1, 0, 1, 1, 1, 0, 1, 0, 0, 0, 0];
        $patternB = [0, 0, 0, 0, 1, 0, 1, 1, 1, 0, 1];
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x <= $size - 11; $x++) {
                $a = true;
                $b = true;
                for ($k = 0; $k < 11; $k++) {
                    if ($m[$y][$x + $k] !== $patternA[$k]) {
                        $a = false;
                    }
                    if ($m[$y][$x + $k] !== $patternB[$k]) {
                        $b = false;
                    }
                }
                if ($a) {
                    $p += 40;
                }
                if ($b) {
                    $p += 40;
                }
            }
        }
        for ($x = 0; $x < $size; $x++) {
            for ($y = 0; $y <= $size - 11; $y++) {
                $a = true;
                $b = true;
                for ($k = 0; $k < 11; $k++) {
                    if ($m[$y + $k][$x] !== $patternA[$k]) {
                        $a = false;
                    }
                    if ($m[$y + $k][$x] !== $patternB[$k]) {
                        $b = false;
                    }
                }
                if ($a) {
                    $p += 40;
                }
                if ($b) {
                    $p += 40;
                }
            }
        }

        // 规则 4：深色比例偏离 50%
        $dark = 0;
        for ($y = 0; $y < $size; $y++) {
            for ($x = 0; $x < $size; $x++) {
                if ($m[$y][$x]) {
                    $dark++;
                }
            }
        }
        $total = $size * $size;
        $k = (int)ceil(abs($dark * 20 - $total * 10) / $total) - 1;
        $p += max(0, $k) * 10;

        return $p;
    }

    // ================================================================
    // Reed-Solomon
    // ================================================================

    /**
     * 计算纠错码字
     */
    private static function rsEncode(array $data, $ecLen)
    {
        self::initGf();
        $gen = [1];
        for ($i = 0; $i < $ecLen; $i++) {
            $gen = self::polyMul($gen, [1, self::$gfExp[$i]]);
        }
        $res = array_fill(0, $ecLen, 0);
        foreach ($data as $byte) {
            $factor = $byte ^ $res[0];
            array_shift($res);
            $res[] = 0;
            for ($i = 0; $i < $ecLen; $i++) {
                $res[$i] ^= self::gfMul($gen[$i + 1], $factor);
            }
        }
        return $res;
    }

    private static function polyMul(array $a, array $b)
    {
        $out = array_fill(0, count($a) + count($b) - 1, 0);
        for ($i = 0; $i < count($a); $i++) {
            for ($j = 0; $j < count($b); $j++) {
                $out[$i + $j] ^= self::gfMul($a[$i], $b[$j]);
            }
        }
        return $out;
    }

    private static function gfMul($a, $b)
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }
        return self::$gfExp[(self::$gfLog[$a] + self::$gfLog[$b]) % 255];
    }

    private static function initGf()
    {
        if (self::$gfReady) {
            return;
        }
        self::$gfReady = true;
        $x = 1;
        for ($i = 0; $i < 255; $i++) {
            self::$gfExp[$i] = $x;
            self::$gfLog[$x] = $i;
            $x <<= 1;
            if ($x & 0x100) {
                $x ^= 0x11D;
            }
        }
    }

    /**
     * 追加定长比特
     */
    private static function appendBits(array &$bits, $value, $len)
    {
        for ($i = $len - 1; $i >= 0; $i--) {
            $bits[] = ($value >> $i) & 1;
        }
    }
}