<?php
/**
 * KindEditor PHP - 文件管理器
 *
 * 适配 qbcms：将文件根目录指向项目 uploads 目录
 */

// 恢复 KindEditor 原始代码期望的当前工作目录（解决 Web 服务器 DocumentRoot 与脚本目录不一致导致的相对路径失败）
chdir(__DIR__);

// 抑制弃用警告，避免破坏 JSON 输出
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);

require_once 'JSON.php';

// 项目根目录（PHP 脚本位于 admin/assets/kindeditor/php/，向上四级到达项目根）
$php_path = dirname(__FILE__) . '/';
$project_root = realpath($php_path . '../../../..') . '/';

// 加载框架入口，读取站点「上传文件类型」配置
require_once $project_root . 'config.php';
require_once $project_root . 'app/Core/Helper.php';

//根目录路径，指向项目 uploads 目录
$root_path = $project_root . 'uploads/';
//根目录URL（项目根目录即站点根目录）
$root_url = '/uploads/';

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

//输出JSON字符串
header('Content-type: application/json; charset=UTF-8');
echo json_encode($result);
