<?php
define('IN_QBCMS', true);

// 恢复 UEditor 原始代码期望的当前工作目录（解决 Web 服务器 DocumentRoot 与脚本目录不一致导致的相对路径失败）
chdir(__DIR__);

// UEditor PHP 后端鉴权：config 接口供前端初始化（只读），其余上传/列表/抓取需管理员登录
$php_path = dirname(__FILE__) . '/';
$project_root = realpath($php_path . '../../../..') . '/';
require_once $project_root . 'config.php';
require_once $project_root . 'app/Core/Helper.php';
ensure_session();

//header('Access-Control-Allow-Origin: http://www.baidu.com'); //设置http://www.baidu.com允许跨域访问
//header('Access-Control-Allow-Headers: X-Requested-With,X_Requested_With'); //设置允许的跨域header
date_default_timezone_set("Asia/chongqing");
// 生产模式：压制所有 PHP 输出，防止污染 JSON 响应；未捕获异常由 try/catch 兜底返回 JSON
error_reporting(0);
ini_set('display_errors', 0);
// 开启输出缓冲，作为双重保险确保响应纯净
ob_start();
header("Content-Type: text/html; charset=utf-8");

// ===== 全局异常捕获：UEditor 前端需要 JSON，任何未捕获异常都包装为 JSON 返回 =====
try {
    $configContent = @file_get_contents("config.json");
    if ($configContent === false) {
        throw new \Exception('配置文件 config.json 读取失败（CWD=' . getcwd() . '）');
    }
    $CONFIG = json_decode(preg_replace("/\/\*[\s\S]+?\*\//", "", $configContent), true);
    if (!is_array($CONFIG)) {
        throw new \Exception('config.json 解析失败：' . json_last_error_msg());
    }
    $action = $_GET['action'] ?? '';

    // 非 config 动作强制管理员鉴权（与 KindEditor upload_json.php 一致）
    if ($action !== 'config' && empty($_SESSION['admin_id'])) {
        echo json_encode(array('state' => '请先登录管理员账号'));
        exit;
    }

    // 依据站点配置(上传文件类型)动态覆盖 UEditor 白名单：
    // 管理员只可勾选预置安全类型池，此处与后台配置/上传管理/KindEditor 保持一致
    $uploadTypes = upload_allowed_types();
    $dotExt = function ($exts) {
        $out = [];
        foreach ($exts as $ext) {
            $out[] = '.' . ltrim($ext, '.');
        }
        return $out;
    };
    $imageExts  = $dotExt($uploadTypes['image'] ?? []);
    $videoExts  = $dotExt(array_merge($uploadTypes['video'] ?? [], $uploadTypes['audio'] ?? []));
    $allExts    = $dotExt(upload_allowed_exts());
    // 图片类兜底（配置异常时 site_config 已保证 image 存在）
    $CONFIG['imageAllowFiles']           = $imageExts;
    $CONFIG['catcherAllowFiles']         = $imageExts;
    $CONFIG['imageManagerAllowFiles']    = $imageExts;
    $CONFIG['videoAllowFiles']           = $videoExts;
    $CONFIG['fileAllowFiles']            = $allExts;
    $CONFIG['fileManagerAllowFiles']     = $allExts;

    switch ($action) {
        case 'config':
            $result =  json_encode($CONFIG);
            break;

        /* 上传图片 */
        case 'uploadimage':
        /* 上传涂鸦 */
        case 'uploadscrawl':
        /* 上传视频 */
        case 'uploadvideo':
        /* 上传文件 */
        case 'uploadfile':
            $result = include("action_upload.php");
            break;

        /* 列出图片 */
        case 'listimage':
            $result = include("action_list.php");
            break;
        /* 列出文件 */
        case 'listfile':
            $result = include("action_list.php");
            break;

        /* 抓取远程文件 */
        case 'catchimage':
            $result = include("action_crawler.php");
            break;

        default:
            $result = json_encode(array(
                'state'=> '请求地址出错'
            ));
            break;
    }

    /* 输出结果 */
    if (isset($_GET["callback"])) {
        if (preg_match("/^[\w_]+$/", $_GET["callback"])) {
            echo htmlspecialchars($_GET["callback"]) . '(' . $result . ')';
        } else {
            echo json_encode(array(
                'state'=> 'callback参数不合法'
            ));
        }
    } else {
        echo $result;
    }
} catch (\Throwable $e) {
    // 任何未捕获异常都返回 JSON，方便前端/开发者定位
    echo json_encode(array(
        'state' => 'SERVER_ERROR: ' . $e->getMessage() . ' in ' . $e->getFile() . ':' . $e->getLine()
    ));
}

