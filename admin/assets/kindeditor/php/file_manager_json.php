<?php
/**
 * KindEditor PHP - 文件管理器
 *
 * 适配 qbcms：将文件根目录指向项目 uploads 目录
 */

// 恢复 KindEditor 原始代码期望的当前工作目录（解决 Web 服务器 DocumentRoot 与脚本目录不一致导致的相对路径失败）
chdir(__DIR__);

// 标记为框架内合法入口（与 upload_json.php 保持一致）
define('IN_QBCMS', true);

// 抑制弃用警告，避免破坏 JSON 输出
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

require_once 'JSON.php';

// 项目根目录（PHP 脚本位于 admin/assets/kindeditor/php/，向上四级到达项目根）
$php_path = dirname(__FILE__) . '/';
$project_root = realpath($php_path . '../../../..') . '/';

// 加载框架入口，读取站点「上传文件类型」配置
require_once $project_root . 'config.php';
require_once $project_root . 'app/Core/Helper.php';

// ===== 鉴权（与 upload_json.php 保持一致：管理员优先，会员已登录亦可） =====
// 本端点会把 uploads/ 下所有文件名（会员头像、投稿配图、后台临时文件等）返回给调用方，
// 属于未授权信息泄露面，故与上传端点一样必须先校验登录态，匿名直连一律拒绝。
// 管理员额外要求「上传管理」权限（超管以 * 通配）；权限尚未载入会话时按登录态放行，避免误伤。
ensure_session();

$isAdmin  = !empty($_SESSION['admin_id']);
$isMember = function_exists('member_is_logged_in') && member_is_logged_in();
if ($isAdmin) {
    $adminPerms = isset($_SESSION['admin_permissions']) ? $_SESSION['admin_permissions'] : null;
    if (is_array($adminPerms) && !in_array('*', $adminPerms, true) && !in_array('upload_manage', $adminPerms, true)) {
        $isAdmin = false;
    }
}

if (!$isAdmin && !$isMember) {
    // KindEditor 文件管理器要求 JSON 响应：给出明确错误标识与空文件列表，不泄露任何文件信息
    if (!headers_sent()) {
        http_response_code(403);
        header('Content-type: application/json; charset=UTF-8');
    }
    echo json_encode(array(
        'error'            => 1,
        'message'          => '请先登录管理员账号或会员账号',
        'moveup_dir_path'  => '',
        'current_dir_path' => '',
        'current_url'      => '',
        'total_count'      => 0,
        'file_list'        => array(),
    ));
    exit;
}

// ===== 可见性范围（scope）与库根（P0：文件库按场景限定可见范围）=====
// scope：content（默认，内容配图）| album | member | avatar | all（浏览全部，需上传管理权限）
// album：可选，相册 ID（scope=album 时用于限定具体相册语境）
// 会员（非管理员）不按 scope 取值：库根直接重映射到 member/{会员ID}/，只能看到本人上传。
// 说明：$isAdmin 已在上方按「上传管理」权限收窄（未持有该权限的管理员不计为管理员）。
$scopeParam = isset($_GET['scope']) ? strtolower(trim((string)$_GET['scope'])) : '';
$albumParam = isset($_GET['album']) ? (int)$_GET['album'] : 0;

$ctx = \qbcms\Core\UploadLibrary::context(array(
	'admin_id'          => $isAdmin ? (int)$_SESSION['admin_id'] : 0,
	'admin_permissions' => isset($_SESSION['admin_permissions']) ? $_SESSION['admin_permissions'] : null,
	'member_id'         => $isMember ? (int)$_SESSION['member_id'] : 0,
), $scopeParam === '' ? \qbcms\Core\UploadLibrary::SCOPE_CONTENT : $scopeParam, $albumParam);

//根目录路径，指向项目 uploads 目录（会员视角重映射到本人目录 member/{会员ID}/）
$memberRoot = \qbcms\Core\UploadLibrary::memberRoot($ctx);
$root_path = $project_root . 'uploads/' . ($memberRoot !== '' ? $memberRoot . '/' : '');
//根目录URL（项目根目录即站点根目录）
$root_url = '/uploads/' . ($memberRoot !== '' ? $memberRoot . '/' : '');

// ===== 缩略图端点（P1）：网格只加载缩略图，避免整页拉原图 =====
// 端点 URL 由本文件相对文档根推导，兼容 ADMIN_DIR 自定义与子目录部署；
// 可见性口径随 scope / album 一并带上，缩略图端点会再次校验。
$docRoot   = isset($_SERVER['DOCUMENT_ROOT']) ? str_replace('\\', '/', rtrim((string)$_SERVER['DOCUMENT_ROOT'], '/')) : '';
$selfFile  = str_replace('\\', '/', __FILE__);
$thumbPath = ($docRoot !== '' && strpos($selfFile, $docRoot) === 0) ? substr($selfFile, strlen($docRoot)) : $selfFile;
$thumbBase = '/' . ltrim(str_replace('file_manager_json.php', 'thumb.php', $thumbPath), '/');
$thumbWidth = \qbcms\Core\Thumbnail::DEFAULT_WIDTH;
$thumbSupported = \qbcms\Core\Thumbnail::supported();
$thumbScopeQs = '&scope=' . rawurlencode($ctx['scope']) . ($albumParam > 0 ? '&album=' . (int)$albumParam : '');
$thumbUrlOf = function ($fullRel) use ($thumbBase, $thumbWidth, $thumbScopeQs) {
	return $thumbBase . '?src=' . rawurlencode($fullRel) . '&w=' . $thumbWidth . $thumbScopeQs;
};

// 如果目录不存在则创建
if (!file_exists($root_path)) {
    mkdir($root_path, 0755, true);
}

//图片扩展名（与站点「上传文件类型」配置联动，仅图片类显示缩略图）
$fileTypes = upload_allowed_types();
$ext_arr = $fileTypes['image'] ?? array('gif', 'jpg', 'jpeg', 'png', 'bmp');

//目录名（KindEditor 内部使用，但 qbcms 上传目录不按类型分，直接浏览 uploads/ 根目录）
$dir_name = empty($_GET['dir']) ? '' : trim($_GET['dir']);
if (!in_array($dir_name, array('', 'image', 'album', 'flash', 'media', 'file'))) {
	echo "Invalid Directory name.";
	exit;
}
// 不再按 dir_name 创建子目录，统一浏览 uploads/ 全部内容

// 递归平铺模式（recursive=1）：供后台「文件库」弹窗使用。
// 站点上传按 subdir + 日期嵌套落盘（uploads/YYYY/MM/DD/ 等），顶层 uploads/ 不含图片，
// 仅列顶层会出现「文件库暂无图片」。此处一次性递归列举全部子目录中的图片，
// filename 取相对 uploads/ 的路径，前端据此拼接即可直接访问。
// KindEditor 编辑器自带的「文件空间」不传该参数，行为不受影响。
if (!empty($_GET['recursive'])) {
	$base_real = realpath($root_path);
	// 列举（P1）：走 LibraryCache（TTL 短时复用 + 目录 mtime 指纹失效），避免每次打开都全量遍历
	$raw_list = ($base_real && is_dir($base_real))
		? \qbcms\Core\LibraryCache::enumerate($base_real, 'lib|' . $base_real . '|' . implode(',', $ext_arr), $ext_arr)
		: array();

	$file_list = array();
	foreach ($raw_list as $row) {
		$file_list[] = array(
			'is_dir'   => false,
			'has_file' => false,
			'filesize' => $row['filesize'],
			'is_photo' => true,
			'filetype' => strtolower(pathinfo($row['filename'], PATHINFO_EXTENSION)),
			'filename' => $row['filename'],
			'datetime' => date('Y-m-d H:i:s', $row['mtime']),
			'mtime'    => (int)$row['mtime'],
		);
	}
	// 可见性过滤（P0）：按场景与归属剔除不可见文件（先过滤再排序/分页，避免有效项被挤掉）
	$file_list = array_values(array_filter($file_list, function ($item) use ($ctx, $memberRoot) {
		// 会员库根已重映射到 member/{ID}/，此处补回前缀后再按 uploads/ 相对路径判定
		$rel = ($memberRoot !== '' ? $memberRoot . '/' : '') . $item['filename'];
		return \qbcms\Core\UploadLibrary::isVisible($rel, $ctx);
	}));

	// 筛选（P1）：目录前缀 / 最近 N 天 / 文件名关键字
	$qFilter    = isset($_GET['q']) ? trim((string)$_GET['q']) : '';
	$prefixSel  = isset($_GET['prefix']) ? trim(str_replace('\\', '/', (string)$_GET['prefix']), '/') : '';
	$daysFilter = isset($_GET['days']) ? (int)$_GET['days'] : 0;
	$minTime    = $daysFilter > 0 ? (time() - $daysFilter * 86400) : 0;
	if ($qFilter !== '' || $prefixSel !== '' || $minTime > 0) {
		$file_list = array_values(array_filter($file_list, function ($item) use ($qFilter, $prefixSel, $minTime) {
			if ($prefixSel !== '' && strpos($item['filename'], $prefixSel . '/') !== 0) {
				return false;
			}
			if ($minTime > 0 && (int)$item['mtime'] < $minTime) {
				return false;
			}
			if ($qFilter !== '' && stripos($item['filename'], $qFilter) === false) {
				return false;
			}
			return true;
		}));
	}

	// 排序（P1）：time（默认，最新在前）/ name / size，order=asc|desc
	$sortKey = isset($_GET['sort']) ? strtolower(trim((string)$_GET['sort'])) : 'time';
	$sortDesc = (isset($_GET['order']) ? strtolower(trim((string)$_GET['order'])) : 'desc') !== 'asc';
	usort($file_list, function ($a, $b) use ($sortKey, $sortDesc) {
		if ($sortKey === 'name') {
			$cmp = strcmp($a['filename'], $b['filename']);
		} elseif ($sortKey === 'size') {
			$cmp = ($a['filesize'] < $b['filesize']) ? -1 : (($a['filesize'] > $b['filesize']) ? 1 : 0);
		} else {
			$cmp = ($a['mtime'] < $b['mtime']) ? -1 : (($a['mtime'] > $b['mtime']) ? 1 : 0);
		}
		if ($cmp === 0) {
			$cmp = strcmp($a['filename'], $b['filename']);
		}
		return $sortDesc ? -$cmp : $cmp;
	});

	// 分页（P1）：每页固定条数 + 「加载更多」，不再一次性返回上限 1000 条
	$totalCount = count($file_list);
	$pageSize = isset($_GET['page_size']) ? (int)$_GET['page_size'] : 60;
	if ($pageSize < 12) {
		$pageSize = 12;
	}
	if ($pageSize > 200) {
		$pageSize = 200;
	}
	$pageNo = isset($_GET['page']) ? (int)$_GET['page'] : 1;
	if ($pageNo < 1) {
		$pageNo = 1;
	}
	$offset = ($pageNo - 1) * $pageSize;
	$pageItems = array_slice($file_list, $offset, $pageSize);

	// 附缩略图地址（P1）：网格只加载缩略图
	foreach ($pageItems as $k => $item) {
		$full = ($memberRoot !== '' ? $memberRoot . '/' : '') . $item['filename'];
		$pageItems[$k]['thumb'] = $thumbUrlOf($full);
		unset($pageItems[$k]['mtime']);
	}

	$result = array();
	$result['moveup_dir_path'] = '';
	$result['current_dir_path'] = '';
	$result['current_url'] = $root_url;
	$result['total_count'] = $totalCount;
	$result['page'] = $pageNo;
	$result['page_size'] = $pageSize;
	$result['has_more'] = ($offset + count($pageItems)) < $totalCount;
	$result['file_list'] = $pageItems;
	$result['thumb_support'] = $thumbSupported;

	header('Content-type: application/json; charset=UTF-8');
	echo json_encode($result);
	exit;
}

//根据path参数，设置各路径和URL
if (empty($_GET['path'])) {
	$current_path = realpath($root_path) . '/';
	$current_url = $root_url;
	$current_dir_path = '';
	$moveup_dir_path = '';
} else {
	$current_path = realpath($root_path) . '/' . $_GET['path'];
	$current_url = $root_url . $_GET['path'];
	$current_dir_path = $_GET['path'];
	$moveup_dir_path = preg_replace('/(.*?)[^\/]+\/$/', '$1', $current_dir_path);
}

//排序形式，name or size or type
$order = empty($_GET['order']) ? 'name' : strtolower($_GET['order']);

//不允许使用..移动到上一级目录
if (preg_match('/\.\./', $current_path)) {
	echo 'Access is not allowed.';
	exit;
}
//最后一个字符不是/
if (!preg_match('/\/$/', $current_path)) {
	echo 'Parameter is not valid.';
	exit;
}

//目录不存在或不是目录
if (!file_exists($current_path) || !is_dir($current_path)) {
	// 返回空目录而非报错，避免页面卡死
	$result = array();
	$result['moveup_dir_path'] = '';
	$result['current_dir_path'] = '';
	$result['current_url'] = $root_url;
	$result['total_count'] = 0;
	$result['file_list'] = array();
	$result['thumb_support'] = $thumbSupported;

	header('Content-type: application/json; charset=UTF-8');
	echo json_encode($result);
	exit;
}

//遍历目录取得文件信息
$file_list = array();
if ($handle = opendir($current_path)) {
	$i = 0;
	while (false !== ($filename = readdir($handle))) {
		if ($filename[0] == '.') continue;  // PHP 8 兼容：用 [] 替代 {}
		$file = $current_path . $filename;
		if (is_dir($file)) {
			$file_list[$i]['is_dir'] = true;
			$file_list[$i]['has_file'] = (count(scandir($file)) > 2);
			$file_list[$i]['filesize'] = 0;
			$file_list[$i]['is_photo'] = false;
			$file_list[$i]['filetype'] = '';
		} else {
			$file_list[$i]['is_dir'] = false;
			$file_list[$i]['has_file'] = false;
			$file_list[$i]['filesize'] = filesize($file);
			$file_list[$i]['dir_path'] = '';
			$file_ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
			$file_list[$i]['is_photo'] = in_array($file_ext, $ext_arr);
			$file_list[$i]['filetype'] = $file_ext;
		}
		$file_list[$i]['filename'] = $filename;
		$file_list[$i]['datetime'] = date('Y-m-d H:i:s', filemtime($file));
		$i++;
	}
	closedir($handle);
}

//可见性过滤（P0）：目录项与文件项分别按「相对 uploads/ 的完整路径」判定
$relBase = trim((string)$current_dir_path, '/');
$relRoot = ($memberRoot !== '' ? $memberRoot . '/' : '');
foreach ($file_list as $key => $entry) {
	$rel = $relRoot . ($relBase !== '' ? $relBase . '/' : '') . $entry['filename'] . ($entry['is_dir'] ? '/' : '');
	$visible = $entry['is_dir']
		? \qbcms\Core\UploadLibrary::isDirVisible($rel, $ctx)
		: \qbcms\Core\UploadLibrary::isVisible($rel, $ctx);
	if (!$visible) {
		unset($file_list[$key]);
		continue;
	}
	if (empty($entry['is_dir'])) {
		// 附缩略图地址（P1）：仅图片文件
		$file_list[$key]['thumb'] = $thumbUrlOf($rel);
	}
}
$file_list = array_values($file_list);

//排序
function cmp_func($a, $b) {
	global $order;
	if ($a['is_dir'] && !$b['is_dir']) {
		return -1;
	} else if (!$a['is_dir'] && $b['is_dir']) {
		return 1;
	} else {
		if ($order == 'size') {
			if ($a['filesize'] > $b['filesize']) {
				return 1;
			} else if ($a['filesize'] < $b['filesize']) {
				return -1;
			} else {
				return 0;
			}
		} else if ($order == 'type') {
			return strcmp($a['filetype'], $b['filetype']);
		} else {
			return strcmp($a['filename'], $b['filename']);
		}
	}
}
usort($file_list, 'cmp_func');

$result = array();
$result['moveup_dir_path'] = $moveup_dir_path;
$result['current_dir_path'] = $current_dir_path;
$result['current_url'] = $current_url;
$result['total_count'] = count($file_list);
$result['file_list'] = $file_list;
$result['thumb_support'] = $thumbSupported;

//输出JSON字符串
header('Content-type: application/json; charset=UTF-8');
echo json_encode($result);
