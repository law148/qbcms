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
