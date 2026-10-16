<?php
/**
 * Upload.php
 * 上传/文件处理辅助函数
 *
 * 提供全局统一的上传类型池与允许类型读取：
 * - upload_type_pool()       预置安全类型池（管理员只能勾选，不能自定义输入）
 * - upload_allowed_types()   读取站点配置的允许类型（分类 => 扩展名数组），已与安全池求交集
 * - upload_allowed_exts()    展平为一维扩展名数组
 */

/**
 * 预置安全上传类型池
 * 按分类组织；管理员只能从该池中勾选，禁止自定义输入。
 * 安全约束：不包含任何可执行/脚本类型（php/html/js/exe 等）。
 *
 * @return array [分类 => [扩展名, ...]]
 */
function upload_type_pool() {
    return [
        'image'   => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'],
        'video'   => ['mp4', 'webm', 'mov', 'mkv', 'avi'],
        'audio'   => ['mp3', 'wav', 'ogg', 'mid'],
        'doc'     => ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'pdf', 'txt'],
        'archive' => ['zip', 'rar', '7z'],
    ];
}

/**
 * 读取当前允许的上传文件类型
 * 来源：settings 表 upload_allowed_types（JSON：分类 => 扩展名数组）。
 * 返回结果与预置安全类型池求交集，杜绝配置被注入危险类型。
 * 配置缺失或非法时返回默认池（仅图片），保证存量站点的安全底线。
 *
 * @return array [分类 => [扩展名, ...]]
 */
function upload_allowed_types() {
    $pool = upload_type_pool();

    // 如果 site_config() 尚不可用（如独立安装脚本/外部脚本），尝试自动加载配置与助手
    if (!function_exists('site_config')) {
        $candidateRoots = [
            realpath(__DIR__ . '/../../..') . '/',
            realpath(__DIR__ . '/../../../../..') . '/',
        ];
        foreach ($candidateRoots as $root) {
            if (file_exists($root . 'config.php') && file_exists($root . 'app/Core/Helper.php')) {
                require_once $root . 'config.php';
                require_once $root . 'app/Core/Helper.php';
                break;
            }
        }
    }

    $raw = '';
    if (function_exists('site_config')) {
        try {
            $raw = site_config('upload_allowed_types', '');
        } catch (\Throwable $e) {
            // 数据库未就绪或类加载失败时静默降级
            $raw = '';
        }
    }

    if (is_string($raw) && $raw !== '') {
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $result = [];
            foreach ($pool as $category => $exts) {
                $selected = isset($decoded[$category]) && is_array($decoded[$category])
                    ? array_values(array_intersect($exts, array_map('strtolower', $decoded[$category])))
                    : [];
                if (!empty($selected)) {
                    $result[$category] = $selected;
                }
            }
            // 至少保留图片类，避免全关导致系统不可用（编辑器图片上传兜底）
            if (!isset($result['image'])) {
                $result['image'] = $pool['image'];
            }
            return $result;
        }
    }
    // 默认：仅允许图片
    return ['image' => $pool['image']];
}

/**
 * 展平允许类型为一维扩展名数组
 *
 * @return array ['jpg', 'png', ...]
 */
function upload_allowed_exts() {
    $flat = [];
    foreach (upload_allowed_types() as $exts) {
        $flat = array_merge($flat, $exts);
    }
    return array_values(array_unique($flat));
}