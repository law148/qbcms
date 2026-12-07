<?php
/**
 * 媒体/图片统一入口辅助（阶段1：图片逻辑走统一入口）
 *
 * 由 MediaPicker 派生后台表单所需的上传/浏览端点，取代各视图中硬编码的
 * 'assets/kindeditor/php/upload_json.php' 字符串，避免端点散落、与编辑器
 * 插件化后的统一入口脱节。
 *
 * 端点保持"后台相对路径"形态（如 assets/kindeditor/php/upload_json.php），
 * 兼容 ADMIN_DIR 自定义（如 rdgl）与子目录部署，不引入站点根绝对路径。
 */

if (!class_exists(\qbcms\Core\MediaPicker::class)) {
    $__mpCore = dirname(__DIR__, 2) . '/app/Core/MediaPicker.php';
    if (is_file($__mpCore)) {
        require_once $__mpCore;
    }
    unset($__mpCore);
}

if (!function_exists('media_admin_rel_url')) {
    /**
     * 将站点根绝对端点转换为"后台相对路径"，保持既有相对 URL 语义。
     * @param string      $url
     * @param string|null $adminDir 后台目录名；为 null 时取常量 ADMIN_DIR（自定义值如 rdgl 亦可正确剥离）
     * @return string
     */
    function media_admin_rel_url($url, $adminDir = null) {
        $url = (string)$url;
        if ($adminDir === null || $adminDir === '') {
            $adminDir = defined('ADMIN_DIR') ? ADMIN_DIR : 'admin';
        }
        $prefix = '/' . $adminDir . '/';
        if (strpos($url, $prefix) === 0) {
            return substr($url, strlen($prefix));
        }
        // 非站点根绝对路径（如插件自定义相对端点）：仅去掉首个斜杠保持相对
        if (isset($url[0]) && $url[0] === '/') {
            return ltrim($url, '/');
        }
        return $url;
    }
}

if (!function_exists('media_upload_url')) {
    /**
     * 统一图片上传端点（后台相对路径）
     *
     * @param string    $subdir    子目录（如 'image'），空串为默认
     * @param bool|null $watermark true/false 时显式附带 watermark 参数；null 不附带
     * @return string
     */
    function media_upload_url($subdir = '', $watermark = null) {
        $endpoint = '';
        if (class_exists(\qbcms\Core\MediaPicker::class)) {
            $endpoint = \qbcms\Core\MediaPicker::endpointForEditor('kindeditor');
        }
        if ($endpoint === '') {
            $adminDir = defined('ADMIN_DIR') ? ADMIN_DIR : 'admin';
            $endpoint = '/' . $adminDir . '/assets/kindeditor/php/upload_json.php';
        }
        $path = explode('?', $endpoint, 2)[0];
        $path = media_admin_rel_url($path);

        $qs = [];
        if ($subdir !== '' && $subdir !== null) {
            $qs[] = 'subdir=' . rawurlencode((string)$subdir);
        }
        if ($watermark !== null) {
            $qs[] = 'watermark=' . ($watermark ? '1' : '0');
        }
        return $path . ($qs ? '?' . implode('&', $qs) : '');
    }
}

if (!function_exists('media_browse_url')) {
    /**
     * 统一文件浏览端点（KindEditor 文件库，后台相对路径）
     * @return string
     */
    function media_browse_url() {
        $endpoint = '';
        if (class_exists(\qbcms\Core\MediaPicker::class)) {
            $endpoint = \qbcms\Core\MediaPicker::browseEndpointForEditor('kindeditor');
        }
        if ($endpoint === '') {
            $adminDir = defined('ADMIN_DIR') ? ADMIN_DIR : 'admin';
            $endpoint = '/' . $adminDir . '/assets/kindeditor/php/file_manager_json.php';
        }
        return media_admin_rel_url($endpoint);
    }
}