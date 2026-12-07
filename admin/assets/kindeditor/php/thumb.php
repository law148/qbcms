<?php
/**
 * 文件库缩略图端点（P1）
 *
 * 供后台「从文件库选择」网格加载缩略图，避免整页拉原图。
 * 复用与 file_manager_json.php 一致的鉴权与可见性口径：
 *   - 管理员需「上传管理」权限（超管以 * 通配）；会员已登录亦可；
 *   - 按 scope / album 参数套用 UploadLibrary 的可见性判定，越权一律拒绝；
 *   - 有 GD 时输出 cache/thumbs/ 中的缩略图，无 GD 时回退输出原图并置 X-Thumb-Fallback: 1。
 *
 * 参数：
 *   ?src=相对 uploads/ 的路径（如 album/2026/11/04/a.jpg）
 *   ?w=目标宽度（默认 160，上限 480）
 *   ?scope=content|album|member|avatar|all（默认 content）
 *   ?album=相册 ID（可选，scope=album 时限定语境）
 */

chdir(__DIR__);
define('IN_QBCMS', true);
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
ini_set('display_errors', '0');

$php_path = dirname(__FILE__) . '/';
$project_root = realpath($php_path . '../../../..') . '/';

require_once $project_root . 'config.php';
require_once $project_root . 'app/Core/Helper.php';
require_once $project_root . 'app/Core/UploadLibrary.php';
require_once $project_root . 'app/Core/Thumbnail.php';

ensure_session();

/**
 * 失败响应
 * @param int    $status
 * @param string $message
 */
function thumb_fail($status, $message)
{
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        http_response_code($status);
        header('Content-type: text/plain; charset=UTF-8');
        header('Cache-Control: no-store');
    }
    echo $message;
    exit;
}

// ===== 鉴权（与 file_manager_json.php 一致：管理员优先，会员已登录亦可）=====
$isAdmin  = !empty($_SESSION['admin_id']);
$isMember = function_exists('member_is_logged_in') && member_is_logged_in();
if ($isAdmin) {
    $adminPerms = isset($_SESSION['admin_permissions']) ? $_SESSION['admin_permissions'] : null;
    if (is_array($adminPerms) && !in_array('*', $adminPerms, true) && !in_array('upload_manage', $adminPerms, true)) {
        $isAdmin = false;
    }
}
if (!$isAdmin && !$isMember) {
    thumb_fail(403, '请先登录管理员账号或会员账号');
}

// ===== 可见性（与文件库同口径）=====
$scopeParam = isset($_GET['scope']) ? strtolower(trim((string)$_GET['scope'])) : '';
$albumParam = isset($_GET['album']) ? (int)$_GET['album'] : 0;
$ctx = \qbcms\Core\UploadLibrary::context(array(
    'admin_id'          => $isAdmin ? (int)$_SESSION['admin_id'] : 0,
    'admin_permissions' => isset($_SESSION['admin_permissions']) ? $_SESSION['admin_permissions'] : null,
    'member_id'         => $isMember ? (int)$_SESSION['member_id'] : 0,
), $scopeParam === '' ? \qbcms\Core\UploadLibrary::SCOPE_CONTENT : $scopeParam, $albumParam);

$src = isset($_GET['src']) ? (string)$_GET['src'] : '';
$src = \qbcms\Core\UploadLibrary::normalize($src);
if ($src === '' || strpos($src, '..') !== false) {
    thumb_fail(400, '参数不合法');
}
if (!\qbcms\Core\UploadLibrary::isVisible($src, $ctx)) {
    thumb_fail(403, '无权访问该文件');
}

$width = isset($_GET['w']) ? (int)$_GET['w'] : 0;
$res = \qbcms\Core\Thumbnail::resolve($src, $width);
if (empty($res['ok'])) {
    thumb_fail(404, $res['error'] !== '' ? $res['error'] : '缩略图不可用');
}

while (ob_get_level() > 0) {
    ob_end_clean();
}
if (!headers_sent()) {
    header('Content-type: ' . $res['mime']);
    header('Cache-Control: private, max-age=86400');
    header('X-Thumb-Fallback: ' . (empty($res['fallback']) ? '0' : '1'));
    header('Content-Length: ' . (string)@filesize($res['path']));
}
readfile($res['path']);
exit;