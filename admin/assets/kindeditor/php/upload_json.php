<?php
/**
 * KindEditor / TinyMCE 统一文件上传端点（阶段1）
 *
 * 适配 qbcms：上传核心（类型白名单、大小、magic bytes、目录分级、落盘、响应格式）
 * 已收敛到 qbcms\Core\MediaPicker，本文件仅保留入口职责：
 *   1. 框架内合法入口标记与运行环境准备；
 *   2. 管理员 / 会员鉴权与 CSRF 防护（逻辑与改造前保持一致）；
 *   3. 参数解析（dir / subdir / watermark / format）并把上传交给统一入口；
 *   4. 按 format 输出 KindEditor / TinyMCE 兼容响应。
 *
 * 支持参数：
 *   ?dir=image|flash|media|file   校验目录类型（默认 image）
 *   ?subdir=xxx                   子目录（image 存 uploads/image/，其余 uploads/<subdir>/年/月/日/）
 *   ?watermark=0                  关闭图片水印
 *   ?format=kindeditor|tinymce    响应格式（默认 kindeditor）
 */

// 恢复代码期望的当前工作目录（解决 Web 服务器 DocumentRoot 与脚本目录不一致导致的相对路径失败）
chdir(__DIR__);

// 标记为框架内合法入口（config.php 双保险验证）
define('IN_QBCMS', true);

// 抑制弃用警告和运行时通知，避免破坏 JSON 输出
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
ini_set('display_errors', '0');

// 开启输出缓冲：防止中间过程（如被包含文件、PHP 扩展）意外输出污染 JSON 响应
ob_start();

// 项目根目录（PHP 脚本位于 admin/assets/kindeditor/php/，向上四级到达项目根）
$php_path = dirname(__FILE__) . '/';
$project_root = realpath($php_path . '../../../..') . '/';

require_once $project_root . 'config.php';
require_once $project_root . 'app/Core/Helper.php';

// 加载会员认证辅助函数（用于兼容会员端上传）
$authHelper = $project_root . 'app/Core/Helper/Auth.php';
if (file_exists($authHelper)) {
    require_once $authHelper;
}

ensure_session();

/**
 * 早期失败响应：按 format 输出兼容 JSON 并退出
 * @param string $msg
 */
function alert($msg)
{
    $format = isset($_GET['format']) ? $_GET['format'] : 'kindeditor';
    if (!headers_sent()) {
        header('Content-type: text/html; charset=UTF-8');
    }
    // 清掉任何可能的前置输出，确保 JSON 响应纯净
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if ($format === 'tinymce') {
        echo json_encode(array('error' => $msg));
    } else {
        echo json_encode(array('error' => 1, 'message' => $msg));
    }
    exit;
}

// 兼容管理员与会员端鉴权：管理员优先，会员已登录亦可
$isAdmin = !empty($_SESSION['admin_id']);
$isMember = function_exists('member_is_logged_in') && member_is_logged_in();
if (!$isAdmin && !$isMember) {
    alert('请先登录管理员账号或会员账号');
}

// CSRF 防护：KindEditor 的 iframe 上传不携带 X-CSRF-Token 头，
// 通过 Referer 校验 + token 参数双重兜底，防止跨站文件上传攻击。
$referer = isset($_SERVER['HTTP_REFERER']) ? $_SERVER['HTTP_REFERER'] : '';
$host = isset($_SERVER['HTTP_HOST']) ? $_SERVER['HTTP_HOST'] : '';
$csrfToken = isset($_GET['csrf_token']) ? $_GET['csrf_token'] : (isset($_POST['csrf_token']) ? $_POST['csrf_token'] : '');
$sessToken = isset($_SESSION['csrf_token']) ? $_SESSION['csrf_token'] : '';

$sameOrigin = false;
if ($referer && $host) {
    $refererHost = parse_url($referer, PHP_URL_HOST);
    $hostClean   = parse_url('http://' . $host, PHP_URL_HOST);
    if ($refererHost && (strcasecmp($refererHost, $hostClean) === 0)) {
        $sameOrigin = true;
    }
}

if (!$sameOrigin && !($csrfToken && $sessToken && hash_equals($sessToken, $csrfToken))) {
    alert('非法请求来源，上传被拒绝。');
}

// 参数解析
$format = isset($_GET['format']) ? (string)$_GET['format'] : 'kindeditor';
$dir    = isset($_GET['dir']) ? trim((string)$_GET['dir']) : 'image';
if ($dir === '') {
    $dir = 'image';
}
$subdir = isset($_GET['subdir']) ? (string)$_GET['subdir'] : '';
// watermark=0 关闭水印（后台表单选择图片时使用），其余情况按需加水印
$watermark = !(isset($_GET['watermark']) && (string)$_GET['watermark'] === '0');

$file = isset($_FILES['imgFile']) ? $_FILES['imgFile'] : array();

// 上传场景（scope）：会员中心等会员场景显式传 scope=member，确保落盘归属会员本人
//（同一浏览器既登录后台又登录会员时也按会员场景归属，不落到站点级目录）
$scopeHint = isset($_GET['scope']) ? strtolower(trim((string)$_GET['scope'])) : '';

$result = \qbcms\Core\MediaPicker::store($file, array(
    'dir'       => $dir,
    'subdir'    => $subdir,
    'watermark' => $watermark,
    'owner'     => \qbcms\Core\MediaPicker::ownerForScope($scopeHint),
));

// 清空缓冲，输出纯净 JSON
while (ob_get_level() > 0) {
    ob_end_clean();
}
\qbcms\Core\MediaPicker::respond($result, $format);
exit;