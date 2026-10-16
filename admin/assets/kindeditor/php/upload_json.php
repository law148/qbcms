<?php
/**
 * KindEditor PHP - 文件上传
 *
 * 适配 qbcms：上传到项目 uploads/ 目录，按 年/月 子目录组织
 */

// 恢复 KindEditor 原始代码期望的当前工作目录（解决 Web 服务器 DocumentRoot 与脚本目录不一致导致的相对路径失败）
chdir(__DIR__);

// 标记为框架内合法入口（config.php 双保险验证）
define('IN_QBCMS', true);

// 抑制弃用警告和运行时通知，避免破坏 JSON 输出
error_reporting(E_ALL & ~E_DEPRECATED & ~E_NOTICE);
ini_set('display_errors', '0');

// 开启输出缓冲：防止中间过程（如被包含文件、PHP 扩展）意外输出污染 JSON 响应
ob_start();

require_once 'JSON.php';

// 项目根目录（PHP 脚本位于 admin/assets/kindeditor/php/，向上四级到达项目根）
$php_path = dirname(__FILE__) . '/';
$project_root = realpath($php_path . '../../../..') . '/';

// ===== CSRF 防护：独立脚本不过 Controller，需手动校验。
// KindEditor 的 iframe 上传不携带 CSRF token，故增加后台 session 兜底：
// 若管理员已登录（$_SESSION['admin_id'] 存在），允许上传；否则仍要求 token。
require_once $project_root . 'config.php';
require_once $project_root . 'app/Core/Helper.php';

// 加载会员认证辅助函数（用于兼容会员端上传）
$authHelper = $project_root . 'app/Core/Helper/Auth.php';
if (file_exists($authHelper)) {
    require_once $authHelper;
}

ensure_session();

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

// 文件保存目录路径，指向项目 uploads 目录
// 支持通过 GET 参数 subdir 指定子目录，用于分类存放系统图片（logo/轮播图/栏目图/专题图/单页图等）
// 文章图片使用默认路径（无 subdir 参数），保持 uploads/年/月/ 结构不变
$subdir = '';
if (!empty($_GET['subdir'])) {
    $s = preg_replace('/[^a-zA-Z0-9_-]/', '', $_GET['subdir']);
    if ($s !== '') {
        $subdir = $s . '/';
    }
}

$save_path = $project_root . 'uploads/' . $subdir;
$save_url = '/uploads/' . $subdir;
//定义允许上传的文件扩展名
// 与后台「上传文件类型」配置联动：仅允许预置安全池中被勾选的类型
$uploadTypes = upload_allowed_types();
$imageExts   = $uploadTypes['image'] ?? [];
$videoExts   = $uploadTypes['video'] ?? [];
$audioExts   = $uploadTypes['audio'] ?? [];
$docExts     = $uploadTypes['doc'] ?? [];
$zipExts     = $uploadTypes['archive'] ?? [];
$ext_arr = array(
    'image' => $imageExts,
    // 安全池不含 Flash 可执行内容（swf/flv）；media 分类合并音视频允许类型
    'flash' => array_merge($videoExts, $audioExts),
    'media' => array_merge($videoExts, $audioExts),
    // M3 修复：从白名单移除 htm/html，防止上传同源 HTML 页面造成 XSS/会话劫持跳板
    'file'  => array_merge($imageExts, $videoExts, $audioExts, $docExts, $zipExts),
);
//最大文件大小
$max_size = 1000000;

//确保 uploads 目录存在
if (!file_exists($save_path)) {
	mkdir($save_path, 0755, true);
}

$save_path = realpath($save_path) . '/';

//PHP上传失败
if (!empty($_FILES['imgFile']['error'])) {
	switch($_FILES['imgFile']['error']){
		case '1':
			$error = '超过php.ini允许的大小。';
			break;
		case '2':
			$error = '超过表单允许的大小。';
			break;
		case '3':
			$error = '图片只有部分被上传。';
			break;
		case '4':
			$error = '请选择图片。';
			break;
		case '6':
			$error = '找不到临时目录。';
			break;
		case '7':
			$error = '写文件到硬盘出错。';
			break;
		case '8':
			$error = 'File upload stopped by extension。';
			break;
		case '999':
		default:
			$error = '未知错误。';
	}
	alert($error);
}

//有上传文件时
if (empty($_FILES) === false) {
	//原文件名
	$file_name = $_FILES['imgFile']['name'];
	//服务器上临时文件名
	$tmp_name = $_FILES['imgFile']['tmp_name'];
	//文件大小
	$file_size = $_FILES['imgFile']['size'];
	//检查文件名
	if (!$file_name) {
		alert("请选择文件。");
	}
	//检查目录
	if (@is_dir($save_path) === false) {
		alert("上传目录不存在。");
	}
	//检查目录写权限
	if (@is_writable($save_path) === false) {
		alert("上传目录没有写权限。");
	}
	//检查是否已上传
	if (@is_uploaded_file($tmp_name) === false) {
		alert("上传失败。");
	}
	//检查文件大小
	if ($file_size > $max_size) {
		alert("上传文件大小超过限制。");
	}
	//检查目录名
	$dir_name = empty($_GET['dir']) ? 'image' : trim($_GET['dir']);
	if (empty($ext_arr[$dir_name])) {
		alert("目录名不正确。");
	}
	//获得文件扩展名
	$temp_arr = explode(".", $file_name);
	$file_ext = array_pop($temp_arr);
	$file_ext = trim($file_ext);
	$file_ext = strtolower($file_ext);
	//检查扩展名
	if (in_array($file_ext, $ext_arr[$dir_name]) === false) {
		alert("上传文件扩展名是不允许的扩展名。\n只允许" . implode(",", $ext_arr[$dir_name]) . "格式。");
	}
	// M5 修复：文件头 magic bytes 二次校验，防止扩展名伪造
	if (!verify_magic_bytes($tmp_name, $file_ext)) {
		alert("上传文件内容与扩展名不匹配，可能已被篡改。");
	}
	// 系统形象图（subdir=image）直接存 image 根目录，不按年/月分级（文件名含时间戳，便于识别上传时间）
	// 文章正文插图（无 subdir 及其他类型）保持 uploads/年/月/ 结构不变
	if ($subdir !== 'image/') {
		$year = date("Y");
		$day = date("d");
		$month = date("m");
		$save_path .= $year . "/" . $month . "/" . $day . "/";
		$save_url .= $year . "/" . $month . "/" . $day . "/";
	}
	if (!file_exists($save_path)) {
		mkdir($save_path, 0755, true);
	}
	//新文件名
	$new_file_name = date("YmdHis") . '_' . rand(10000, 99999) . '.' . $file_ext;
	//移动文件
	$file_path = $save_path . $new_file_name;
	if (move_uploaded_file($tmp_name, $file_path) === false) {
		alert("上传文件失败。");
	}
	// Windows 下 chmod() 不可用；PHP 8.5 已移除该函数，@ 抑制无效
	// @chmod($file_path, 0644);
	$file_url = $save_url . $new_file_name;

	// 对图片添加水印（如果启用了水印功能，且未显式要求跳过）
	$skipWatermark = (isset($_GET['watermark']) && $_GET['watermark'] === '0')
		|| (isset($_POST['watermark']) && $_POST['watermark'] === '0');

	if ($dir_name === 'image' && extension_loaded('gd') && !$skipWatermark) {
		$projectRoot = realpath($php_path . '../../../..') . '/';
		// 加载配置以获取路径常量
		$configFile = $projectRoot . 'config.php';
		if (file_exists($configFile)) {
			require_once $configFile;
		}
		// 加载辅助函数（包含 site_config()）
		$helperFile = $projectRoot . 'app/Core/Helper.php';
		if (file_exists($helperFile)) {
			require_once $helperFile;
		}
		// 预加载 Database 类（Watermark.fromSettings 内部依赖）
		$dbClass = $projectRoot . 'app/Core/Database.php';
		if (file_exists($dbClass)) {
			require_once $dbClass;
		}
		// 加载水印类
		$watermarkClass = $projectRoot . 'app/Core/Watermark.php';
		if (file_exists($watermarkClass)) {
			require_once $watermarkClass;
			try {
				$watermark = \qbcms\Core\Watermark::fromSettings();
				$watermark->apply($file_path);
        } catch (\Throwable $e) {
            // 水印处理失败不影响上传，记录日志便于排查
            error_log('[Upload Watermark] Failed: ' . $e->getMessage() . ' | File: ' . $file_path);
        }
		}
	}

	// 根据编辑器类型返回不同格式
	$format = isset($_GET['format']) ? $_GET['format'] : 'kindeditor';
	header('Content-type: text/html; charset=UTF-8');
	// 清掉任何可能的前置输出，确保 JSON 响应纯净
	ob_end_clean();
	switch ($format) {
		case 'tinymce':
			echo json_encode(array('location' => $file_url));
			break;
		case 'kindeditor':
		default:
			echo json_encode(array('error' => 0, 'url' => $file_url));
			break;
	}
	exit;
}

/**
 * 文件头 Magic Bytes 校验（M5 修复）
 * 通过读取文件头部字节与已知签名比对，防止扩展名伪造（如将 .php 改后缀为 .jpg）。
 * @param string $filePath 临时上传文件路径
 * @param string $ext       文件扩展名（小写）
 * @return bool
 */
function verify_magic_bytes($filePath, $ext) {
    if (!is_file($filePath) || !is_readable($filePath)) {
        return false;
    }
    $handle = fopen($filePath, 'rb');
    if (!$handle) {
        return false;
    }
    $header = fread($handle, 16);
    fclose($handle);
    if ($header === false || strlen($header) < 2) {
        return false;
    }

    // 文件类型签名映射（扩展名 => 头部特征字节模式或回调）
    $signatures = [
        // 图片类
        'gif'  => '/^GIF[89]a/',
        'jpg'  => '/^\xFF\xD8\xFF/',
        'jpeg' => '/^\xFF\xD8\xFF/',
        'png'  => '/^\x89PNG\r\n\x1a\n/',
        'bmp'  => '/^BM/',
        'webp' => '/^RIFF.{4}WEBP/',
        // 文档/压缩类
        'zip'  => '/^PK\x03\x04/',
        'rar'  => '/^Rar!/',
        'gz'   => '/^\x1f\x8b/',
        'bz2'  => '/^BZ/h',
        'pdf'  => '/^%PDF/',
        'doc'  => '/^\xD0\xCF\x11\xE0/',   // OLE2 (旧 Word/Excel/PPT)
        'docx' => '/^PK\x03\x04/',       // ZIP 包装（需二次校验内部 [Content_Types].xml）
        'xls'  => '/^\xD0\xCF\x11\xE0/',
        'xlsx' => '/^PK\x03\x04/',
        'ppt'  => '/^\xD0\xCF\x11\xE0/',
        'pptx' => '/^PK\x03\x04/',
        // 音视频类
        'mp3'  => '/^\xFF[\xE0-\xFF][\x00-\xFF]/', // MPEG audio sync
        'mp4'  => '/^....ftyp/',           // ISO Base Media File Format
        'wav'  => '/^RIFF.{4}WAVE/',
        'wmv'  => '/^\x30\x26\xB2\x75\x8E\x66\xCF\x11/', // ASF GUID
        'avi'  => '/^RIFF.{4}AVI /',
        'flv'  => '/^FLV/',
        'swf'  => '/^(F|C|Z)WS/',          // Flash/SWF (compressed/uncompressed/LZMA)
        'webm' => '/^\x1A\x45\xDF\xA3/',  // EBML (Matroska/WebM)
        'mkv'  => '/^\x1A\x45\xDF\xA3/',  // EBML (Matroska)
        'mov'  => '/^....ftyp/',          // QuickTime (ISO Base Media)
        'ogg'  => '/^OggS/',
        'mid'  => '/^MThd/',
        '7z'   => '/^7z\xBC\xAF\x27\x1C/',
        // 文本类：txt 已从白名单移除，不再处理
    ];

    $ext = strtolower($ext);

    // 未在签名表中的扩展名：保守放行（如用户自定义的新格式）
    if (!isset($signatures[$ext])) {
        return true;
    }

    $pattern = $signatures[$ext];
    if ($pattern === null) {
        // 无签名类型（如 txt），不拒绝
        return true;
    }

    return preg_match($pattern, $header) === 1;
}

function alert($msg) {
	$format = isset($_GET['format']) ? $_GET['format'] : 'kindeditor';
	header('Content-type: text/html; charset=UTF-8');
	// 清掉任何可能的前置输出，确保 JSON 响应纯净
	ob_end_clean();
	switch ($format) {
		case 'tinymce':
			echo json_encode(array('error' => $msg));
			break;
		case 'kindeditor':
		default:
			echo json_encode(array('error' => 1, 'message' => $msg));
			break;
	}
	exit;
}
