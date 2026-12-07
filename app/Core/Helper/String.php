<?php
/**
 * String.php
 * 字符串/数组通用工具函数：截取、格式化、HTML转义、模板标签过滤、驼峰转换、模板扫描
 */

function truncate($text, $length = 100, $suffix = '...') {
    $text = strip_tags($text);
    $text = trim(preg_replace('/\s+/', ' ', $text));
    if (mb_strlen($text, 'UTF-8') <= $length) {
        return $text;
    }
    return mb_substr($text, 0, $length, 'UTF-8') . $suffix;
}

function format_time($timestamp, $format = 'Y-m-d H:i') {
    if (empty($timestamp)) return '';
    return date($format, $timestamp);
}

function e($string) {
    return htmlspecialchars($string, ENT_QUOTES, 'UTF-8');
}

/**
 * 管理员显示名统一由 app/Core/Helper/Admin.php 定义（全站唯一口径）。
 * 此处不再重复定义，避免与 v1.7.2 起的 Admin.php 出现函数重复声明。
 */

function strip_template_tags($string) {
    $string = preg_replace('/\{(qbcms:\w+|include:\w+|if\s+[^}]+|foreach\s+[^}]+|var:\w+)[^}]*\}/', '', $string);
    $string = preg_replace('/\{\/(qbcms:\w+|if|foreach)\}/', '', $string);
    $string = preg_replace('/\[field:\w+\]/', '', $string);
    return $string;
}

function snake_case($string) {
    return strtolower(preg_replace('/(?<!^)[A-Z]/', '_$0', $string));
}

function scan_template_files($dir) {
    $templates = [];
    if (!is_dir($dir)) {
        return $templates;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS)
    );
    $baseLen = strlen(rtrim($dir, '/\\')) + 1;
    foreach ($iterator as $file) {
        if (!$file->isFile()) continue;
        $ext = strtolower($file->getExtension());
        if ($ext !== 'html') continue;

        $relPath = str_replace(DIRECTORY_SEPARATOR, '/', substr($file->getPathname(), $baseLen));
        $name = substr($relPath, 0, -5);
        $base = basename($name);
        if ($base === 'header' || $base === 'footer') continue;
        $templates[] = $name;
    }
    sort($templates, SORT_STRING);
    return $templates;
}

/**
 * 按页面类型扫描模板候选（用于功能页面设置页的「模板选择」）
 *
 * 功能页面（专题列表 / 标签云 / 友链 / 留言本）只需要列表类模板，
 * 若把详情模板也列进下拉，用户可能选到 tab_list 之类不匹配的文件导致版式错乱。
 *
 * @param string $dir         主题目录
 * @param array  $allowBases  额外允许的模板基名（如 guestbook、link/list），不含 list 字样的特例在此声明
 * @return array [存值 => 显示名]
 */
function scan_list_templates($dir, array $allowBases = []) {
    $out = [];
    foreach (scan_template_files($dir) as $name) {
        $base = basename($name);
        if (stripos($base, 'list') !== false || in_array($name, $allowBases, true) || in_array($base, $allowBases, true)) {
            $out[$name] = $name;
        }
    }
    return $out;
}

/**
 * 取字符串的拼音首字母（用于栏目别名等 URL 友好标识）
 *
 * 基于 GB2312 编码区间判定声母首字母，覆盖常用与次常用汉字；
 * 非汉字字符保留字母/数字（转小写），其它符号忽略。
 *
 * @param string $text 原始文本（UTF-8）
 * @return string 小写首字母串
 */
if (!function_exists('pinyin_initials')) {
    function pinyin_initials($text) {
        $text = trim((string)$text);
        if ($text === '') {
            return '';
        }
        $gb = @iconv('UTF-8', 'GB2312//IGNORE', $text);
        if (!is_string($gb) || $gb === '') {
            $gb = @mb_convert_encoding($text, 'GB2312', 'UTF-8');
        }
        if (!is_string($gb) || $gb === '') {
            return '';
        }
        // 各声母在 GB2312 中的起始编码（按编码升序排列）
        $bounds = [
            'a' => 0xB0A1, 'b' => 0xB0C5, 'c' => 0xB2C1, 'd' => 0xB4EE, 'e' => 0xB6EA,
            'f' => 0xB7A2, 'g' => 0xB8C1, 'h' => 0xB9FE, 'j' => 0xBBF7, 'k' => 0xBFA6,
            'l' => 0xC0AC, 'm' => 0xC2E8, 'n' => 0xC4C3, 'o' => 0xC5B6, 'p' => 0xC5BE,
            'q' => 0xC6DA, 'r' => 0xC8BB, 's' => 0xC8F6, 't' => 0xCBFA, 'w' => 0xCDDA,
            'x' => 0xCEF4, 'y' => 0xD1B9, 'z' => 0xD4D1,
        ];
        $out = '';
        $len = strlen($gb);
        for ($i = 0; $i < $len; $i++) {
            $c1 = ord($gb[$i]);
            if ($c1 < 0x80) {
                if (ctype_alnum($gb[$i])) {
                    $out .= strtolower($gb[$i]);
                }
                continue;
            }
            if ($i + 1 >= $len) {
                break;
            }
            $code = ($c1 << 8) | ord($gb[$i + 1]);
            $i++;
            if ($code < 0xB0A1) {
                continue;
            }
            $hit = '';
            foreach ($bounds as $letter => $start) {
                if ($code >= $start) {
                    $hit = $letter;
                } else {
                    break;
                }
            }
            if ($hit !== '') {
                $out .= $hit;
            }
        }
        return $out;
    }
}
