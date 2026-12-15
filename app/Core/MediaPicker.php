<?php
/**
 * MediaPicker - 统一媒体（图片/文件）上传与选择入口（阶段1）
 *
 * 职责：
 *   1. 收敛原本散落在 admin/assets/kindeditor/php/upload_json.php 与 UEditor 后端端点
 *      （现由插件自带：app/plugins/editor-ueditor/php/controller.php）的上传核心逻辑
 *      （校验 + 落盘 + 响应），使二者共用同一实现，能力保持一致；
 *   2. 统一输出三种编辑器可识别的响应格式：
 *        kindeditor : {"error":0,"url":"..."} / {"error":1,"message":"..."}
 *        tinymce    : {"location":"..."}      / {"error":"..."}
 *        ueditor    : {"state":"SUCCESS","url":...,"title":...,"original":...,"type":...,"size":...}
 *                     / {"state":"..."}
 *   3. 提供编辑器 id -> 上传端点/响应格式的映射，以及后台表单"图片选择"前端助手。
 *
 * 安全与兼容边界：
 *   - 允许的文件类型来自 upload_allowed_types()（与后台"上传文件类型"配置联动，
 *     与预置安全类型池求交集），配置缺失时兜底为图片类；
 *   - 保留扩展名白名单 + magic bytes 文件头二次校验，拒绝扩展名伪造；
 *   - Web 环境下仅接受真正的 HTTP 上传文件（is_uploaded_file），
 *     CLI 或显式 allow_local_move 时可用本地文件（仅用于自动化自测）；
 *   - 不写日志、不落明文密钥；本类仅做校验与落盘。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class MediaPicker
{
    /** 默认最大文件大小（字节，1 MB），可由「网站设置」覆盖 */
    const DEFAULT_MAX_SIZE = 1048576;

    /** 附件类默认上限（字节，10 MB）：文档、压缩包、音视频等非图片附件 */
    const DEFAULT_ATTACHMENT_MAX_SIZE = 10485760;

    /** 默认图片最大边长（像素；0 = 不缩放） */
    const DEFAULT_MAX_EDGE = 2000;

    /** 默认图片编码质量（1–100；JPEG 有效，PNG 为无损格式不使用该值） */
    const DEFAULT_QUALITY = 82;

    /**
     * 图片源文件接受上限（字节）
     *
     * 图片启用自动压缩后，源文件允许比「单文件上限」大得多——先接收再压缩，
     * 最终以压缩结果校验「单文件上限」；超过本值则直接拒绝，避免超大文件拖垮内存。
     */
    const IMAGE_SOURCE_MAX = 26214400;

    /**
     * 参与「等比缩放 + 重编码」的图片扩展名
     *
     * GIF / WebP 可能包含动画帧，而 GD 只能读取首帧，重编码会破坏动画，故不处理。
     */
    const COMPRESSIBLE_EXTS = ['jpg', 'jpeg', 'png', 'bmp'];

    /** 默认允许图片扩展名（配置不可用时的兜底） */
    const DEFAULT_IMAGE_EXTS = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'];

    /** 目录类型 => 允许扩展名来源分类（与改造前 $ext_arr 结构一致） */
    const DIR_SOURCES = [
        'image' => ['image'],
        'flash' => ['video', 'audio'],
        'media' => ['video', 'audio'],
        'file'  => ['image', 'video', 'audio', 'doc', 'archive'],
    ];

    // ================================================================
    // 一、路径与配置
    // ================================================================

    /**
     * Web 根目录绝对路径（web/ 内）
     * @return string
     */
    public static function rootPath()
    {
        if (defined('ROOT_PATH')) {
            return rtrim(str_replace('\\', '/', ROOT_PATH), '/');
        }
        // 本类位于 app/Core/，向上两级即 web 根
        return str_replace('\\', '/', dirname(dirname(__DIR__)));
    }

    /**
     * 上传目录绝对路径（自动补 subdir 与末尾斜杠）
     * @param string $subdir 已净化的子目录名（不含斜杠）
     * @return string
     */
    public static function uploadDir($subdir = '')
    {
        $path = self::rootPath() . '/uploads/';
        if ($subdir !== '') {
            $path .= $subdir . '/';
        }
        return $path;
    }

    /**
     * 上传 URL 前缀（相对站点根，自动补 subdir 与末尾斜杠）
     * @param string $subdir
     * @return string
     */
    public static function uploadUrlBase($subdir = '')
    {
        $url = '/uploads/';
        if ($subdir !== '') {
            $url .= $subdir . '/';
        }
        return $url;
    }

    /**
     * 净化 subdir 参数（与改造前一致：仅保留字母/数字/下划线/连字符）
     * @param string $raw
     * @return string
     */
    public static function sanitizeSubdir($raw)
    {
        $s = preg_replace('/[^a-zA-Z0-9_-]/', '', (string)$raw);
        return $s === null ? '' : $s;
    }

    /**
     * 净化「归属前缀」（可含一级或多级，如 member/12）
     *
     * 仅保留字母/数字/下划线/连字符组成的目录段，用 '/' 连接；非法段丢弃。
     * 与 sanitizeSubdir 的区别：允许 '/' 作为层级分隔（归属前缀需要多级）。
     *
     * @param string $raw
     * @return string 形如 'member/12'；无有效段时返回 ''
     */
    public static function sanitizeOwner($raw)
    {
        $raw = (string)$raw;
        if ($raw === '') {
            return '';
        }
        $parts = [];
        foreach (explode('/', $raw) as $seg) {
            $seg = preg_replace('/[^a-zA-Z0-9_-]/', '', $seg);
            if ($seg !== null && $seg !== '') {
                $parts[] = $seg;
            }
        }
        return implode('/', $parts);
    }

    /**
     * 当前请求的上传归属前缀
     *
     * Web 请求按登录角色判定：管理员上传保持站点级目录（返回 ''），
     * 会员上传统一落到 member/{会员ID} 命名空间（返回 'member/12' 之类），
     * 便于后续按归属做「会员仅见本人文件」的可见性过滤。
     *
     * 归属判定直接取会话：进入 store() 之前，上传端点（
     * admin/assets/kindeditor/php/upload_json.php、app/plugins/editor-ueditor/php/action_upload.php）
     * 已先行完成「管理员 / 会员登录态」校验，未通过者不会走到落盘。
     * CLI（自动化自测）不按会话判定，恒为 ''，保持既有测试行为不变。
     *
     * @return string
     */
    public static function currentOwnerPrefix()
    {
        if (PHP_SAPI === 'cli') {
            return '';
        }
        if (!empty($_SESSION['admin_id'])) {
            return '';
        }
        $mid = isset($_SESSION['member_id']) ? (int)$_SESSION['member_id'] : 0;
        return $mid > 0 ? ('member/' . $mid) : '';
    }

    /**
     * 按上传场景给出归属前缀
     *
     * scope=member（会员场景，如会员中心投稿编辑器）时，始终按当前登录会员归属
     *（member/{会员ID}）——即便同一会话另有管理员身份（同一浏览器既登录后台又登录会员），
     * 也不落到站点级目录；其余场景沿用当前的「管理员优先」判定。
     *
     * @param string $scope
     * @return string
     */
    public static function ownerForScope($scope)
    {
        $scope = strtolower(trim((string)$scope));
        if ($scope === UploadLibrary::SCOPE_MEMBER) {
            $mid = isset($_SESSION['member_id']) ? (int)$_SESSION['member_id'] : 0;
            return $mid > 0 ? ('member/' . $mid) : '';
        }
        return self::currentOwnerPrefix();
    }

    /**
     * 当前允许的上传类型（分类 => 扩展名数组）
     * @return array
     */
    public static function allowedTypes()
    {
        if (function_exists('upload_allowed_types')) {
            try {
                $types = upload_allowed_types();
                if (is_array($types) && !empty($types)) {
                    return $types;
                }
            } catch (\Throwable $e) {
                // 降级到默认
            }
        }
        return ['image' => self::DEFAULT_IMAGE_EXTS];
    }

    /**
     * 目录类型 => 允许扩展名（与改造前 upload_json.php 的 $ext_arr 等价）
     * @return array
     */
    public static function extensionMap()
    {
        $types = self::allowedTypes();
        $pick = function ($key) use ($types) {
            return isset($types[$key]) && is_array($types[$key]) ? array_values($types[$key]) : [];
        };

        $out = [];
        foreach (self::DIR_SOURCES as $dir => $sources) {
            $exts = [];
            foreach ($sources as $src) {
                $exts = array_merge($exts, $pick($src));
            }
            $out[$dir] = array_values(array_unique($exts));
        }
        // 兜底：图片类至少保留默认池，避免配置异常导致编辑器无法传图
        if (empty($out['image'])) {
            $out['image'] = self::DEFAULT_IMAGE_EXTS;
        }
        return $out;
    }

    /**
     * 读取站点设置（设置不可用时回落默认值）
     * @param string $key
     * @param mixed  $default
     * @return mixed
     */
    private static function conf($key, $default)
    {
        if (!function_exists('site_config')) {
            return $default;
        }
        try {
            $value = site_config($key, $default);
        } catch (\Throwable $e) {
            return $default;
        }
        return ($value === '' || $value === null) ? $default : $value;
    }

    /**
     * 环境是否支持图片处理（GD 可用）
     * @return bool
     */
    public static function gdAvailable()
    {
        return extension_loaded('gd') && function_exists('imagecreatetruecolor');
    }

    /**
     * 最大上传大小（字节；0 = 不限制）
     *
     * 图片：先接收（上限 IMAGE_SOURCE_MAX）→ 自动压缩 → 以本值校验压缩结果；
     * 其它类型：直接以本值校验源文件。
     *
     * @return int
     */
    public static function maxSize()
    {
        $value = (int)self::conf('upload_max_size', self::DEFAULT_MAX_SIZE);
        return $value < 0 ? 0 : $value;
    }

    /**
     * 附件类上传大小上限（字节；0 = 不限制）
     *
     * 只作用于非图片目录（file / media / flash）与不参与压缩的附件；
     * 图片仍以 maxSize() 为准，两者互不影响。
     *
     * @return int
     */
    public static function attachmentMaxSize()
    {
        $value = (int)self::conf('upload_attachment_max_size', self::DEFAULT_ATTACHMENT_MAX_SIZE);
        return $value < 0 ? 0 : $value;
    }

    /**
     * 图片最大边长（像素；0 = 不缩放）
     * @return int
     */
    public static function maxEdge()
    {
        $value = (int)self::conf('upload_image_max_edge', self::DEFAULT_MAX_EDGE);
        if ($value < 0) {
            $value = 0;
        }
        return $value > 20000 ? 20000 : $value;
    }

    /**
     * 图片编码质量（1–100）
     * @return int
     */
    public static function imageQuality()
    {
        $value = (int)self::conf('upload_image_quality', self::DEFAULT_QUALITY);
        if ($value < 1) {
            $value = 1;
        }
        return $value > 100 ? 100 : $value;
    }

    /**
     * 该扩展名是否参与「缩放 + 重编码」（GD 可用且格式可安全重编码）
     * @param string $ext
     * @return bool
     */
    public static function canCompress($ext)
    {
        return self::gdAvailable()
            && in_array(strtolower((string)$ext), self::COMPRESSIBLE_EXTS, true);
    }

    /**
     * 前端「单张图片容量上限」提示值与客户端校验值
     *
     * 取三者最小：图片源文件上限（IMAGE_SOURCE_MAX）、PHP upload_max_filesize、post_max_size，
     * 避免前端放行服务端必然拒收的文件；无 GD（不做压缩）时直接取单文件上限。
     *
     * @return string 形如 '25MB'
     */
    public static function clientImageSizeLimit()
    {
        $limit = self::gdAvailable() ? self::IMAGE_SOURCE_MAX : self::maxSize();
        if ($limit <= 0) {
            $limit = self::IMAGE_SOURCE_MAX;
        }
        foreach (['upload_max_filesize', 'post_max_size'] as $key) {
            $ini = self::iniBytes((string)ini_get($key));
            if ($ini > 0 && $ini < $limit) {
                $limit = $ini;
            }
        }
        return self::formatBytes($limit);
    }

    /**
     * 把 php.ini 的尺寸写法（如 8M、512K）换算为字节
     * @param string $value
     * @return int 无法解析时返回 0
     */
    private static function iniBytes($value)
    {
        $value = trim((string)$value);
        if ($value === '') {
            return 0;
        }
        $unit = strtolower(substr($value, -1));
        $num  = (float)$value;
        switch ($unit) {
            case 'g':
                return (int)$num * 1073741824;
            case 'm':
                return (int)$num * 1048576;
            case 'k':
                return (int)$num * 1024;
            default:
                return (int)$num;
        }
    }

    /**
     * 字节数转人类可读（用于提示文案）
     * @param int $bytes
     * @return string
     */
    private static function formatBytes($bytes)
    {
        $bytes = (int)$bytes;
        if ($bytes >= 1048576) {
            return round($bytes / 1048576, 1) . 'MB';
        }
        if ($bytes >= 1024) {
            return (int)round($bytes / 1024) . 'KB';
        }
        return $bytes . 'B';
    }

    // ================================================================
    // 二、上传核心
    // ================================================================

    /**
     * 校验并落盘一个上传文件（统一入口）
     *
     * @param array $file $_FILES 单条记录：['name','tmp_name','size','error']
     * @param array $opts 选项：
     *   - subdir           : 子目录名（如 'image'/'album'，空 = uploads/年/月/日/）
     *   - dir              : 校验目录类型 image|flash|media|file（默认 image）
     *   - max_size         : 覆盖大小上限
     *   - watermark        : false 时跳过图片水印（默认按需加水印）
     *   - allow_local_move : 允许移动本地文件（自测用；Web 环境默认 false）
     *   - owner            : 归属前缀（如 'member/12'）；缺省按当前登录角色自动判定
     *                        （管理员 ''、会员 'member/{会员ID}'），使上传目录带会员 ID
     * @return array ['ok'=>bool,'error'=>string,'url'=>string,'path'=>string,'name'=>string,'original'=>string,'size'=>int,'type'=>string]
     */
    public static function store(array $file, array $opts = [])
    {
        $res = [
            'ok'         => false,
            'error'      => '',
            'url'        => '',
            'path'       => '',
            'name'       => '',
            'original'   => '',
            'size'       => 0,
            'type'       => '',
            'compressed' => false,
            'note'       => '',
        ];

        // 1) PHP 上传错误码
        $err = isset($file['error']) ? (int)$file['error'] : UPLOAD_ERR_NO_FILE;
        if ($err !== UPLOAD_ERR_OK) {
            $res['error'] = self::uploadErrorMessage($err);
            return $res;
        }

        $original = isset($file['name']) ? (string)$file['name'] : '';
        $tmp      = isset($file['tmp_name']) ? (string)$file['tmp_name'] : '';
        $size     = isset($file['size']) ? (int)$file['size'] : 0;
        $res['original'] = $original;

        if ($original === '' || $tmp === '') {
            $res['error'] = '请选择文件。';
            return $res;
        }

        // 2) 目录类型与扩展名
        $dirName = (isset($opts['dir']) && $opts['dir'] !== '') ? (string)$opts['dir'] : 'image';
        $extMap  = self::extensionMap();
        if (empty($extMap[$dirName])) {
            $res['error'] = '目录名不正确。';
            return $res;
        }

        $ext = strtolower(trim((string)pathinfo($original, PATHINFO_EXTENSION)));
        if ($ext === '' || !in_array($ext, $extMap[$dirName], true)) {
            $res['error'] = "上传文件扩展名是不允许的扩展名。\n只允许" . implode(',', $extMap[$dirName]) . "格式。";
            return $res;
        }
        $res['type'] = '.' . $ext;

        // 3) 大小：图片按「图片单文件上限」，附件按「附件单文件上限」；
        //    图片先接收（源文件上限 IMAGE_SOURCE_MAX）再压缩，压缩结果在步骤 9 再校验；
        //    调用方显式传 max_size（如编辑器自身配置）时与站点上限取较小值，避免两套配置互相放大。
        $isImageDir   = ($dirName === 'image');
        $willCompress = $isImageDir && self::canCompress($ext);
        $siteLimit    = $isImageDir ? self::maxSize() : self::attachmentMaxSize();
        $callerLimit  = isset($opts['max_size']) ? (int)$opts['max_size'] : 0;
        if ($callerLimit > 0 && $siteLimit > 0) {
            $maxSize = min($callerLimit, $siteLimit);
        } elseif ($callerLimit > 0) {
            $maxSize = $callerLimit;
        } else {
            $maxSize = $siteLimit;
        }
        // 图片先接收再压缩：调用方显式给了更小上限时，源文件也要按该上限拦，
        // 否则编辑器限制会被站点上限覆盖，超限图片照样入库。
        $sourceLimit = $willCompress ? self::IMAGE_SOURCE_MAX : $maxSize;
        if ($willCompress && $callerLimit > 0) {
            $sourceLimit = min(self::IMAGE_SOURCE_MAX, $callerLimit);
        }
        if ($sourceLimit > 0 && $size > $sourceLimit) {
            $limitText = $maxSize > 0 ? '（上限 ' . self::formatBytes($maxSize) . '）' : '';
            $res['error'] = ($isImageDir ? '图片' : '附件') . '大小超过限制' . $limitText . '。';
            return $res;
        }

        // 4) 来源合法性：Web 仅接受 HTTP 上传文件
        $allowLocal = (PHP_SAPI === 'cli') || !empty($opts['allow_local_move']);
        $isUploaded = function_exists('is_uploaded_file') && @is_uploaded_file($tmp);
        if (!$isUploaded && !($allowLocal && is_file($tmp))) {
            $res['error'] = '上传失败。';
            return $res;
        }

        // 5) 目标目录（叠加归属前缀：会员上传统一落到 uploads/member/{会员ID}/ 命名空间）
        $subdir   = self::sanitizeSubdir(isset($opts['subdir']) ? $opts['subdir'] : '');
        $owner    = array_key_exists('owner', $opts)
            ? self::sanitizeOwner($opts['owner'])
            : self::currentOwnerPrefix();
        $relBase  = trim(($owner !== '' ? $owner . '/' : '') . $subdir, '/');
        $savePath = self::uploadDir($relBase);
        $saveUrl  = self::uploadUrlBase($relBase);
        if (!is_dir($savePath)) {
            @mkdir($savePath, 0755, true);
        }
        if (!is_dir($savePath)) {
            $res['error'] = '上传目录不存在。';
            return $res;
        }
        if (!is_writable($savePath)) {
            $res['error'] = '上传目录没有写权限。';
            return $res;
        }

        // 6) magic bytes 二次校验（防扩展名伪造）
        if (!self::verifyMagicBytes($tmp, $ext)) {
            $res['error'] = '上传文件内容与扩展名不匹配，可能已被篡改。';
            return $res;
        }

        // 7) 年/月/日 分级：subdir=image（系统形象图）例外，保持改造前行为
        if ($subdir !== 'image') {
            $savePath .= date('Y') . '/' . date('m') . '/' . date('d') . '/';
            $saveUrl  .= date('Y') . '/' . date('m') . '/' . date('d') . '/';
            if (!is_dir($savePath)) {
                @mkdir($savePath, 0755, true);
            }
        }

        $name   = date('YmdHis') . '_' . mt_rand(10000, 99999) . '.' . $ext;
        $target = $savePath . $name;

        $moved = false;
        if ($isUploaded) {
            $moved = @move_uploaded_file($tmp, $target);
        }
        if (!$moved && $allowLocal) {
            $moved = @rename($tmp, $target);
            if (!$moved) {
                $moved = @copy($tmp, $target);
            }
            if ($moved && $tmp !== $target && self::isTempFile($tmp)) {
                @unlink($tmp);
            }
        }
        if (!$moved || !is_file($target)) {
            $res['error'] = '上传文件失败。';
            return $res;
        }

        // 8) 图片水印（按需；失败不影响上传）
        $skipWatermark = array_key_exists('watermark', $opts) && $opts['watermark'] === false;
        if ($isImageDir && !$skipWatermark) {
            self::applyWatermark($target);
        }

        // 9) 图片自动压缩（按站点设置等比缩放 + 重编码）
        //    顺序为先水印、后压缩：水印自身按高质量重存，若顺序颠倒会把压缩成果「吐」回去。
        if ($isImageDir) {
            if ($willCompress) {
                $cmp = self::compressImage($target, $ext);
                $res['compressed'] = !empty($cmp['applied']);
                if (!empty($cmp['note'])) {
                    $res['note'] = (string)$cmp['note'];
                }
                // 压缩结果按站点「单文件上限」校验（不使用调用方传入的 max_size，
                // 以保证编辑器端点、会员中心等各上传入口口径一致）
                // 压缩结果按「站点上限与调用方上限的较小值」校验，保持两处口径一致
                $finalLimit = $maxSize;
                if ($finalLimit > 0 && is_file($target) && (int)filesize($target) > $finalLimit) {
                    @unlink($target);
                    $res['error'] = '图片压缩后仍超过大小限制（上限 ' . self::formatBytes($finalLimit) . '，可在「网站设置 → 图片单文件上限」调整），请换更小的图片。';
                    return $res;
                }
            } elseif (!self::gdAvailable()) {
                $res['note'] = '服务器未启用 GD 扩展，图片按原样保存（未压缩）。';
            }
        }

        $res['ok']    = true;
        $res['url']   = $saveUrl . $name;
        $res['path']  = $target;
        $res['name']  = $name;
        $res['size']  = is_file($target) ? (int)filesize($target) : $size;
        return $res;
    }

    /**
     * 上传目录类型推断：按扩展名给出 image|flash|media|file
     * @param string $ext
     * @return string
     */
    public static function dirForExt($ext)
    {
        $ext = strtolower(ltrim((string)$ext, '.'));
        $map = self::extensionMap();
        foreach (['image', 'media', 'file'] as $dir) {
            if (in_array($ext, $map[$dir] ?? [], true)) {
                return $dir;
            }
        }
        return 'file';
    }

    // ================================================================
    // 三、响应格式（兼容三种编辑器）
    // ================================================================

    /**
     * 生成编辑器可识别的响应体
     *
     * @param array  $result store() 的返回值
     * @param string $format kindeditor|tinymce|ueditor
     * @return string JSON 字符串
     */
    public static function payload(array $result, $format = 'kindeditor')
    {
        $ok = !empty($result['ok']);
        switch ($format) {
            case 'tinymce':
                $data = $ok
                    ? ['location' => (string)$result['url']]
                    : ['error' => (string)($result['error'] ?? '上传失败')];
                break;

            case 'ueditor':
                $data = $ok
                    ? [
                        'state'    => 'SUCCESS',
                        'url'      => (string)$result['url'],
                        'title'    => (string)$result['name'],
                        'original' => (string)$result['original'],
                        'type'     => (string)$result['type'],
                        'size'     => (int)$result['size'],
                    ]
                    : ['state' => (string)($result['error'] ?? '上传失败')];
                break;

            case 'kindeditor':
            default:
                $data = $ok
                    ? ['error' => 0, 'url' => (string)$result['url']]
                    : ['error' => 1, 'message' => (string)($result['error'] ?? '上传失败')];
                break;
        }

        // 附加提示（如「未启用 GD，图片未压缩」）；编辑器会忽略未知字段，不影响既有解析
        if ($ok && !empty($result['note'])) {
            $data['note'] = (string)$result['note'];
        }
        // 是否实际发生压缩（供前端/排障观察）
        if ($ok) {
            $data['compressed'] = !empty($result['compressed']);
        }
        return json_encode($data);
    }

    /**
     * 输出响应（含 header），随后由调用方决定是否 exit
     * @param array  $result
     * @param string $format
     * @param string $callback 非空时包裹为 JSONP（UEditor 兼容）
     * @return string 已输出的 JSON 字符串
     */
    public static function respond(array $result, $format = 'kindeditor', $callback = '')
    {
        $json = self::payload($result, $format);
        if (!headers_sent()) {
            header('Content-type: text/html; charset=UTF-8');
        }
        if ($callback !== '' && preg_match('/^[\w_]+$/', $callback)) {
            echo htmlspecialchars($callback) . '(' . $json . ')';
        } else {
            echo $json;
        }
        return $json;
    }

    /**
     * 编辑器 id 对应的响应格式
     * @param string $editorId
     * @return string
     */
    public static function formatForEditor($editorId)
    {
        switch ($editorId) {
            case 'tinymce':
                return 'tinymce';
            case 'ueditor':
                return 'ueditor';
            case 'kindeditor':
            default:
                return 'kindeditor';
        }
    }

    /**
     * 编辑器 id 对应的上传端点（相对站点根）
     * @param string $editorId
     * @return string
     */
    public static function endpointForEditor($editorId)
    {
        $adminDir = defined('ADMIN_DIR') ? ADMIN_DIR : 'admin';
        if ($editorId === 'ueditor') {
            // UEditor 协议需要 action=config 与 upfile 字段名，无法复用 KindEditor 端点；
            // 该端点随 editor-ueditor 插件自带（插件未安装时不提供 UEditor 选项）。
            return '/app/plugins/editor-ueditor/php/controller.php';
        }
        $format = self::formatForEditor($editorId);
        return '/' . $adminDir . '/assets/kindeditor/php/upload_json.php?format=' . $format;
    }

    /**
     * 编辑器 id 对应的文件浏览端点（KindEditor 专用，其余编辑器不支持）
     * @param string $editorId
     * @return string
     */
    public static function browseEndpointForEditor($editorId)
    {
        $adminDir = defined('ADMIN_DIR') ? ADMIN_DIR : 'admin';
        if ($editorId === 'kindeditor') {
            return '/' . $adminDir . '/assets/kindeditor/php/file_manager_json.php';
        }
        return '';
    }

    // ================================================================
    // 四、后台表单前端助手（图片选择/预览）
    // ================================================================

    /**
     * 图片选择按钮 + 预览的 HTML（配合 pickerJS 使用）
     *
     * 统一后台表单的图片上传 / 文件库选择入口，替代各视图直接调用编辑器弹窗。
     * 上传端点默认取统一端点（KindEditor 协议），并转为“后台相对路径”，
     * 以兼容 ADMIN_DIR 自定义与子目录部署。
     *
     * @param string $inputId   目标 input（存放图片 URL）的 DOM id；批量回调模式可为空串
     * @param array  $opts
     *   - subdir          上传子目录（默认空；'image' 表示系统形象图，不附加日期目录）
     *   - preview_id      预览元素 id（默认 {$inputId}_preview；为 IMG 时写 src，否则写 innerHTML）
     *   - button_text     上传按钮文案（默认“选择图片”）
     *   - button_class    上传按钮 class（默认“btn btn-sm”）
     *   - accept          文件选择 accept（默认“image/*”）
     *   - input_selector  覆盖目标 input 的选择器（默认按 id 查找）
     *   - endpoint        覆盖上传端点（默认统一端点；给定则按原样使用）
     *   - watermark       null 不附带 watermark 参数（沿用端点默认，保持改造前行为）；
     *                     true 附带 watermark=1；false 附带 watermark=0
     *   - with_browse     是否渲染“从文件库选择”按钮（默认 false）
     *   - browse_text     “从文件库选择”按钮文案（默认“从文件库选择”）
     *   - browse_endpoint 覆盖浏览端点
     *   - browse_dir      浏览端点 dir 参数（默认空）
     *   - browse_scope    浏览范围场景（默认 content 内容配图；album/member/avatar 见 UploadLibrary）
     *   - browse_album    相册 ID（scope=album 时用于限定具体相册语境，默认 0 不限定）
     *   - clear_text      非空时渲染清除按钮（默认空，不渲染）
     *   - clear_class     清除按钮 class（默认“btn btn-sm”）
     *   - placeholder     清空 / 无图时预览区回填的 HTML（默认空串）
     *   - multiple        是否多选（多选按顺序上传，完成后回调 callback）
     *   - callback        多选完成后调用的全局函数名，入参为 URL 数组
     * @return string
     */
    public static function pickerMarkup($inputId, array $opts = [])
    {
        $inputId     = (string)$inputId;
        $subdir      = self::sanitizeSubdir($opts['subdir'] ?? '');
        $previewId   = (string)($opts['preview_id'] ?? ($inputId . '_preview'));
        $buttonText  = (string)($opts['button_text'] ?? '选择图片');
        $buttonCls   = (string)($opts['button_class'] ?? 'btn btn-sm');
        $accept      = (string)($opts['accept'] ?? 'image/*');
        $withBrowse  = !empty($opts['with_browse']);
        $browseText  = (string)($opts['browse_text'] ?? '从文件库选择');
        $clearText   = (string)($opts['clear_text'] ?? '');
        $clearCls    = (string)($opts['clear_class'] ?? 'btn btn-sm');
        $placeholder = (string)($opts['placeholder'] ?? '');
        $multiple    = !empty($opts['multiple']);
        $callback    = isset($opts['callback'])
            ? preg_replace('/[^A-Za-z0-9_$.]/', '', (string)$opts['callback'])
            : '';
        $inputSel    = (string)($opts['input_selector'] ?? '');
        $watermark   = array_key_exists('watermark', $opts) ? $opts['watermark'] : null;

        // 上传端点：默认统一端点 -> 后台相对路径；子目录与 watermark 通过查询串传递
        $endpoint = isset($opts['endpoint']) ? (string)$opts['endpoint'] : '';
        if ($endpoint === '') {
            $endpoint = self::adminRelUrl(self::endpointForEditor('kindeditor'));
            $query = [];
            if ($subdir !== '') {
                $query[] = 'subdir=' . rawurlencode($subdir);
            }
            if ($watermark !== null) {
                $query[] = 'watermark=' . ($watermark ? '1' : '0');
            }
            if (!empty($query)) {
                $endpoint .= (strpos($endpoint, '?') === false ? '?' : '&') . implode('&', $query);
            }
        }

        // 浏览端点：仅 with_browse 时生成
        $browseEndpoint = '';
        if ($withBrowse) {
            $browseEndpoint = isset($opts['browse_endpoint']) ? (string)$opts['browse_endpoint'] : '';
            if ($browseEndpoint === '') {
                $browseEndpoint = self::adminRelUrl(self::browseEndpointForEditor('kindeditor'));
            }
            $browseDir = isset($opts['browse_dir']) ? self::sanitizeSubdir($opts['browse_dir']) : '';
            if ($browseDir !== '' && strpos($browseEndpoint, 'dir=') === false) {
                $browseEndpoint .= (strpos($browseEndpoint, '?') === false ? '?' : '&') . 'dir=' . rawurlencode($browseDir);
            }
        }

        // 浏览范围（P0）：场景 scope（默认内容范围）+ 可选相册 ID；「浏览全部」仅对持有
        // 「上传管理」权限的管理员开放——前端据此展示入口，端点会再校验一次，二者口径一致。
        $browseScope = UploadLibrary::SCOPE_CONTENT;
        $browseAlbum = 0;
        $browseAll   = false;
        if ($withBrowse) {
            $scopeOpt = isset($opts['browse_scope']) ? strtolower(trim((string)$opts['browse_scope'])) : '';
            if ($scopeOpt !== '' && in_array($scopeOpt, UploadLibrary::SCOPES, true)) {
                $browseScope = $scopeOpt;
            }
            $browseAlbum = isset($opts['browse_album']) ? (int)$opts['browse_album'] : 0;
            $browseAll   = UploadLibrary::canBrowseAll(isset($_SESSION) && is_array($_SESSION) ? $_SESSION : []);
        }

        $esc = function ($value) {
            return htmlspecialchars((string)$value, ENT_QUOTES);
        };

        $html  = '<span class="media-picker"'
               . ' data-input="' . $esc($inputId) . '"'
               . ' data-input-selector="' . $esc($inputSel) . '"'
               . ' data-endpoint="' . $esc($endpoint) . '"'
               . ' data-browse="' . $esc($browseEndpoint) . '"'
               . ($withBrowse ? ' data-browse-scope="' . $esc($browseScope) . '" data-browse-album="' . ($browseAlbum > 0 ? (int)$browseAlbum : '') . '" data-browse-all="' . ($browseAll ? '1' : '0') . '"' : '')
               . ' data-accept="' . $esc($accept) . '"'
               . ' data-preview="' . $esc($previewId) . '"'
               . ' data-multiple="' . ($multiple ? '1' : '0') . '"'
               . ' data-callback="' . $esc($callback) . '"'
               . ' data-placeholder="' . $esc($placeholder) . '">' . "\n";
        $html .= '  <button type="button" class="' . $esc($buttonCls) . ' media-picker-btn">' . $esc($buttonText) . '</button>' . "\n";
        if ($withBrowse) {
            $html .= '  <button type="button" class="' . $esc($buttonCls) . ' media-picker-browse-btn">' . $esc($browseText) . '</button>' . "\n";
        }
        if ($clearText !== '') {
            $html .= '  <button type="button" class="' . $esc($clearCls) . ' media-picker-clear-btn">' . $esc($clearText) . '</button>' . "\n";
        }
        $html .= '  <input type="file" class="media-picker-file" style="display:none" accept="' . $esc($accept) . '"'
               . ($multiple ? ' multiple' : '') . '>' . "\n";
        $html .= '</span>' . "\n";
        return $html;
    }

    /**
     * 将站点根绝对端点转换为“后台相对路径”（兼容 ADMIN_DIR 自定义与子目录部署）
     *
     * @param string $url 站点根绝对端点（如 /admin/assets/kindeditor/php/upload_json.php?format=kindeditor）
     * @return string
     */
    public static function adminRelUrl($url)
    {
        $url = (string)$url;
        if ($url === '') {
            return '';
        }
        $adminDir = defined('ADMIN_DIR') ? (string)ADMIN_DIR : 'admin';
        if ($adminDir !== '') {
            $prefix = '/' . $adminDir . '/';
            if (strpos($url, $prefix) === 0) {
                return substr($url, strlen($prefix));
            }
        }
        if (isset($url[0]) && $url[0] === '/') {
            return ltrim($url, '/');
        }
        return $url;
    }

    /**
     * 图片选择前端助手 JS（原生，无第三方依赖）
     *
     * 支持三种用法（由 pickerMarkup 生成的 data-* 属性驱动）：
     *   1. 单文件上传：点击按钮 -> 选择本地图片 -> 上传 -> 写入目标 input 并刷新预览；
     *   2. 文件库选择：点击“从文件库选择” -> 读取统一浏览端点 -> 点选图片回填；
     *   3. 多文件批量：data-multiple=1 时按顺序逐张上传，完成后回调 data-callback 指定的全局函数。
     *
     * @return string 不含 <script> 标签的 JS
     */
    public static function pickerJS()
    {
        $js = <<<'JS'
(function () {
    if (window.__mediaPickerBound) { return; }
    window.__mediaPickerBound = true;

    function attr(box, name) { return box.getAttribute(name) || ''; }

    function injectStyle() {
        if (document.getElementById('__mediaPickerStyle')) { return; }
        var css = ''
            + '.media-picker-overlay{position:fixed;left:0;top:0;right:0;bottom:0;background:rgba(0,0,0,.5);z-index:99999;display:flex;align-items:center;justify-content:center;}'
            + '.media-picker-modal{background:#fff;border-radius:6px;width:720px;max-width:92vw;max-height:84vh;display:flex;flex-direction:column;overflow:hidden;box-shadow:0 8px 32px rgba(0,0,0,.24);}'
            + '.media-picker-modal-hd{display:flex;justify-content:space-between;align-items:center;padding:12px 16px;border-bottom:1px solid #eee;font-size:14px;font-weight:600;}'
            + '.media-picker-modal-bd{padding:12px 16px;overflow:auto;flex:1;}'
            + '.media-picker-close{color:#999;text-decoration:none;font-size:20px;line-height:1;}'
            + '.media-picker-grid{display:grid;grid-template-columns:repeat(auto-fill,minmax(112px,1fr));gap:10px;}'
            + '.media-picker-item{border:2px solid transparent;border-radius:4px;cursor:pointer;background:#f7f7fa;padding:4px;text-align:center;}'
            + '.media-picker-item.is-active{border-color:#4A6CF7;background:#eef2ff;}'
            + '.media-picker-item img{width:100%;height:84px;object-fit:cover;display:block;border-radius:2px;}'
            + '.media-picker-item span{display:block;font-size:11px;color:#888;margin-top:4px;word-break:break-all;}'
            + '.media-picker-modal-ft{display:flex;justify-content:flex-end;gap:8px;padding:10px 16px;border-top:1px solid #eee;}'
            + '.media-picker-loading,.media-picker-empty{color:#999;font-size:13px;padding:24px 0;text-align:center;}'
            + '.media-picker-hint{color:#b9791b;background:#fff8e6;border:1px solid #f0e0b0;border-radius:4px;padding:6px 10px;font-size:12px;margin-bottom:10px;}'
            + '.media-picker-filterbar{display:flex;align-items:center;gap:8px;flex-wrap:wrap;margin-bottom:10px;}'
            + '.media-picker-filterbar .media-picker-q{flex:1;min-width:140px;padding:5px 8px;border:1px solid #ddd;border-radius:4px;font-size:12px;}'
            + '.media-picker-filterbar select{padding:5px 6px;border:1px solid #ddd;border-radius:4px;font-size:12px;background:#fff;}'
            + '.media-picker-pager{display:flex;align-items:center;justify-content:space-between;gap:10px;margin-top:12px;font-size:12px;color:#888;}'
            + '.media-picker-more{font-size:12px;}'
            + '.media-picker-more[disabled]{opacity:.6;cursor:default;}'
            + '.media-picker-pathbar{display:flex;align-items:center;flex-wrap:wrap;gap:8px;margin-bottom:10px;font-size:12px;}'
            + '.media-picker-mode-link{color:#4A6CF7;text-decoration:none;}'
            + '.media-picker-mode-link.is-on{color:#333;font-weight:600;cursor:default;}'
            + '.media-picker-mode-sep{color:#ddd;}'
            + '.media-picker-crumb{color:#888;}'
            + '.media-picker-up{color:#4A6CF7;text-decoration:none;}'
            + '.media-picker-item.is-dir{background:#fff8e6;}'
            + '.media-picker-folder{height:84px;line-height:84px;font-size:44px;text-align:center;}';
        var style = document.createElement('style');
        style.id = '__mediaPickerStyle';
        style.appendChild(document.createTextNode(css));
        document.head.appendChild(style);
    }

    function setValue(box, url) {
        var selector = attr(box, 'data-input-selector');
        var input = selector ? document.querySelector(selector) : document.getElementById(attr(box, 'data-input'));
        if (input) { input.value = (url == null) ? '' : url; }
        var preview = document.getElementById(attr(box, 'data-preview'));
        if (!preview) { return; }
        if (preview.tagName === 'IMG') {
            preview.src = url || '';
            preview.style.display = url ? '' : 'none';
        } else if (url) {
            preview.innerHTML = '<img src="' + url + '" alt="">';
        } else {
            preview.innerHTML = attr(box, 'data-placeholder');
        }
    }

    function uploadOne(box, file, done) {
        var settled = false;
        function finish(error, url) {
            if (settled) { return; }
            settled = true;
            done(error, url);
        }
        var fd = new FormData();
        fd.append('imgFile', file);
        var xhr = new XMLHttpRequest();
        xhr.open('POST', attr(box, 'data-endpoint'), true);
        xhr.onload = function () {
            var json;
            try { json = JSON.parse(xhr.responseText); }
            catch (e) { finish('上传失败：响应不是合法 JSON', ''); return; }
            if (json && json.error) { finish(String(json.message || json.error || '上传失败'), ''); return; }
            var url = (json && (json.url || json.location)) || '';
            if (!url) { finish('上传失败：未返回文件地址', ''); return; }
            finish('', url);
        };
        xhr.onerror = function () { finish('上传失败：网络错误', ''); };
        xhr.send(fd);
    }

    function deliver(box, urls) {
        if (attr(box, 'data-multiple') === '1') {
            var callback = attr(box, 'data-callback');
            if (callback && typeof window[callback] === 'function') { window[callback](urls); }
            return;
        }
        setValue(box, urls.length ? urls[0] : '');
    }

    function handleFiles(box, files) {
        var list = [];
        for (var i = 0; i < files.length; i++) { list.push(files[i]); }
        if (attr(box, 'data-multiple') !== '1') { list = list.slice(0, 1); }
        if (!list.length) { return; }
        var button = box.querySelector('.media-picker-btn');
        if (button) { button.disabled = true; }
        var urls = [];
        var index = 0;
        function next() {
            if (index >= list.length) {
                if (button) { button.disabled = false; }
                deliver(box, urls);
                return;
            }
            uploadOne(box, list[index++], function (error, url) {
                if (error) { alert(error); } else { urls.push(url); }
                next();
            });
        }
        next();
    }

    function openBrowse(box) {
        var endpoint = attr(box, 'data-browse');
        if (!endpoint) { return; }
        injectStyle();
        var overlay = document.createElement('div');
        overlay.className = 'media-picker-overlay';
        overlay.innerHTML = '<div class="media-picker-modal">'
            + '<div class="media-picker-modal-hd"><span>选择图片</span><a href="javascript:;" class="media-picker-close">&times;</a></div>'
            + '<div class="media-picker-modal-bd"><div class="media-picker-loading">加载中…</div></div>'
            + '<div class="media-picker-modal-ft"><button type="button" class="btn media-picker-cancel">取消</button>'
            + '<button type="button" class="btn btn-primary media-picker-ok">确定</button></div>'
            + '</div>';
        document.body.appendChild(overlay);

        function close() {
            if (overlay.parentNode) { overlay.parentNode.removeChild(overlay); }
        }

        overlay.querySelector('.media-picker-close').onclick = close;
        overlay.querySelector('.media-picker-cancel').onclick = close;
        overlay.addEventListener('click', function (e) { if (e.target === overlay) { close(); } });

        var body = overlay.querySelector('.media-picker-modal-bd');
        var picked = [];
        var multiple = attr(box, 'data-multiple') === '1';
        var okButton = overlay.querySelector('.media-picker-ok');
        var viewMode = 'flat';
        var viewAll = false;
        var currentDir = '';
        var scope = attr(box, 'data-browse-scope') || 'content';
        var scopeAlbum = attr(box, 'data-browse-album');
        var canBrowseAll = attr(box, 'data-browse-all') === '1';
        var scopeLabels = { content: '内容图片', album: '相册图片', member: '我的上传', avatar: '头像', all: '浏览全部' };
        // 分页与筛选（P1）
        var page = 1;
        var pageSize = 60;
        var shownCount = 0;
        var pageTotal = 0;
        var qFilter = '';
        var daysFilter = '';
        var sortKey = 'time';
        var gridEl = null;

        function syncOk() {
            okButton.textContent = picked.length > 1 ? ('确定（' + picked.length + '）') : '确定';
        }

        function toggle(element, url) {
            if (multiple) {
                var position = picked.indexOf(url);
                if (position >= 0) { picked.splice(position, 1); element.classList.remove('is-active'); }
                else { picked.push(url); element.classList.add('is-active'); }
                syncOk();
                return;
            }
            picked = [url];
            setValue(box, url);
            close();
        }

        okButton.onclick = function () {
            if (!picked.length) { alert('请先选择图片'); return; }
            deliver(box, picked);
            close();
        };

        function browseUrl(recursive, path, useAll) {
            var sep = endpoint.indexOf('?') < 0 ? '?' : '&';
            var url = endpoint + sep + 'scope=' + encodeURIComponent(useAll ? 'all' : scope);
            if (scopeAlbum) { url += '&album=' + encodeURIComponent(scopeAlbum); }
            if (recursive || useAll) { return url + '&recursive=1'; }
            var clean = String(path || '').replace(/^\/+|\/+$/g, '');
            if (!clean) { return url; }
            var parts = clean.split('/');
            var encoded = [];
            for (var i = 0; i < parts.length; i++) { encoded.push(encodeURIComponent(parts[i])); }
            return url + '&path=' + encoded.join('/') + '/';
        }

        function scopeName() { return viewAll ? '浏览全部' : (scopeLabels[scope] || '当前范围'); }

        // 平铺模式的请求 URL（含分页与筛选，P1）
        function flatUrl(pageNo) {
            var sep = endpoint.indexOf('?') < 0 ? '?' : '&';
            var url = endpoint + sep + 'scope=' + encodeURIComponent(viewAll ? 'all' : scope);
            if (scopeAlbum) { url += '&album=' + encodeURIComponent(scopeAlbum); }
            url += '&recursive=1&page=' + pageNo + '&page_size=' + pageSize + '&sort=' + encodeURIComponent(sortKey);
            if (qFilter) { url += '&q=' + encodeURIComponent(qFilter); }
            if (daysFilter) { url += '&days=' + encodeURIComponent(daysFilter); }
            return url;
        }

        function renderToolbar() {
            var bar = document.createElement('div');
            bar.className = 'media-picker-pathbar';

            var flatLink = document.createElement('a');
            flatLink.href = 'javascript:;';
            flatLink.className = 'media-picker-mode-link' + (viewMode === 'flat' && !viewAll ? ' is-on' : '');
            flatLink.textContent = scopeLabels[scope] || '内容图片';
            flatLink.onclick = function () {
                if (viewMode !== 'flat' || viewAll) { viewMode = 'flat'; viewAll = false; currentDir = ''; load(); }
            };
            bar.appendChild(flatLink);

            var sep = document.createElement('span');
            sep.className = 'media-picker-mode-sep';
            sep.textContent = '|';
            bar.appendChild(sep);

            var dirLink = document.createElement('a');
            dirLink.href = 'javascript:;';
            dirLink.className = 'media-picker-mode-link' + (viewMode === 'dir' ? ' is-on' : '');
            dirLink.textContent = '目录浏览';
            dirLink.onclick = function () {
                if (viewMode !== 'dir') { viewMode = 'dir'; viewAll = false; currentDir = ''; load(); }
            };
            bar.appendChild(dirLink);

            // 「浏览全部」：仅持有「上传管理」权限的管理员可见（端点会再校验一次）
            if (canBrowseAll) {
                var sep2 = document.createElement('span');
                sep2.className = 'media-picker-mode-sep';
                sep2.textContent = '|';
                bar.appendChild(sep2);

                var allLink = document.createElement('a');
                allLink.href = 'javascript:;';
                allLink.className = 'media-picker-mode-link' + (viewMode === 'flat' && viewAll ? ' is-on' : '');
                allLink.textContent = '浏览全部';
                allLink.title = '查看全部上传内容（含会员上传与私密相册图片）';
                allLink.onclick = function () {
                    if (viewMode !== 'flat' || !viewAll) { viewMode = 'flat'; viewAll = true; currentDir = ''; load(); }
                };
                bar.appendChild(allLink);
            }

            if (viewMode === 'dir') {
                var crumb = document.createElement('span');
                crumb.className = 'media-picker-crumb';
                crumb.textContent = '位置：/uploads/' + currentDir;
                bar.appendChild(crumb);

                if (currentDir) {
                    var up = document.createElement('a');
                    up.href = 'javascript:;';
                    up.className = 'media-picker-up';
                    up.textContent = '← 上一级';
                    up.onclick = function () {
                        var parts = currentDir.replace(/\/+$/g, '').split('/');
                        parts.pop();
                        currentDir = parts.length ? (parts.join('/') + '/') : '';
                        load();
                    };
                    bar.appendChild(up);
                }
            }

            body.appendChild(bar);
        }

        function renderEmpty(message) {
            var empty = document.createElement('div');
            empty.className = 'media-picker-empty';
            empty.textContent = message;
            body.appendChild(empty);
        }

        function renderHint(message) {
            var hint = document.createElement('div');
            hint.className = 'media-picker-hint';
            hint.textContent = message;
            body.appendChild(hint);
        }

        function photoTile(base, file) {
            var element = document.createElement('div');
            element.className = 'media-picker-item';
            var url = base + file.filename;
            var img = document.createElement('img');
            img.src = file.thumb || url; // P1：优先加载服务端缩略图，无缩略图时回退原图
            img.alt = '';
            element.appendChild(img);
            var label = document.createElement('span');
            label.textContent = file.filename;
            element.appendChild(label);
            element.onclick = function () { toggle(element, url); };
            return element;
        }

        function folderTile(dirName) {
            var element = document.createElement('div');
            element.className = 'media-picker-item is-dir';
            var icon = document.createElement('div');
            icon.className = 'media-picker-folder';
            icon.textContent = '\uD83D\uDCC1';
            element.appendChild(icon);
            var label = document.createElement('span');
            label.textContent = dirName;
            element.appendChild(label);
            element.onclick = function () { currentDir = currentDir + dirName + '/'; load(); };
            return element;
        }

        function render(json) {
            var base = json.current_url || '/uploads/';
            if (base.charAt(base.length - 1) !== '/') { base += '/'; }
            var files = json.file_list || [];
            page = json.page || 1;
            shownCount = files.length;
            pageTotal = (typeof json.total_count === 'number') ? json.total_count : shownCount;

            body.innerHTML = '';
            renderToolbar();
            renderFilters();
            if (json.thumb_support === false) {
                renderHint('服务器未启用 GD，缩略图以原图显示；开启 GD 扩展可显著加快加载。');
            }

            gridEl = document.createElement('div');
            gridEl.className = 'media-picker-grid';
            appendTiles(files, base);

            if (!gridEl.childNodes.length) {
                renderEmpty(viewMode === 'dir' ? '该目录暂无图片' : (scopeName() + '暂无图片'));
                return;
            }
            body.appendChild(gridEl);
            if (viewMode === 'flat') { renderPager(!!json.has_more); }
        }

        function appendTiles(files, base) {
            for (var i = 0; i < files.length; i++) {
                var file = files[i];
                if (file.is_dir) {
                    if (viewMode === 'dir') { gridEl.appendChild(folderTile(file.filename)); }
                    continue;
                }
                if (!file.is_photo) { continue; }
                gridEl.appendChild(photoTile(base, file));
            }
        }

        // 「加载更多」：把下一页追加到已有网格，并刷新计数（P1 懒加载）
        function appendFlat(json) {
            var base = json.current_url || '/uploads/';
            if (base.charAt(base.length - 1) !== '/') { base += '/'; }
            page = json.page || (page + 1);
            var files = json.file_list || [];
            shownCount += files.length;
            pageTotal = (typeof json.total_count === 'number') ? json.total_count : shownCount;

            var existing = body.querySelector('.media-picker-grid');
            if (existing) { gridEl = existing; }
            if (!gridEl) {
                gridEl = document.createElement('div');
                gridEl.className = 'media-picker-grid';
                body.appendChild(gridEl);
            }
            appendTiles(files, base);

            var pager = body.querySelector('.media-picker-pager');
            if (pager && pager.parentNode) { pager.parentNode.removeChild(pager); }
            renderPager(!!json.has_more);
        }

        function renderPager(hasMore) {
            var pager = document.createElement('div');
            pager.className = 'media-picker-pager';
            var info = document.createElement('span');
            info.className = 'media-picker-count';
            info.textContent = '已显示 ' + shownCount + ' / ' + pageTotal;
            pager.appendChild(info);
            if (hasMore) {
                var more = document.createElement('button');
                more.type = 'button';
                more.className = 'btn media-picker-more';
                more.textContent = '加载更多';
                more.onclick = function () {
                    more.disabled = true;
                    more.textContent = '加载中…';
                    load(true);
                };
                pager.appendChild(more);
            }
            body.appendChild(pager);
        }

        // 平铺模式的筛选条：关键字 / 时间范围 / 排序（P1）
        function renderFilters() {
            if (viewMode !== 'flat') { return; }
            var bar = document.createElement('div');
            bar.className = 'media-picker-filterbar';

            var input = document.createElement('input');
            input.type = 'text';
            input.className = 'media-picker-q';
            input.placeholder = '搜索文件名';
            input.value = qFilter;
            var timer = null;
            input.oninput = function () {
                if (timer) { clearTimeout(timer); }
                timer = setTimeout(function () { qFilter = input.value; load(false); }, 300);
            };
            bar.appendChild(input);

            var days = document.createElement('select');
            days.className = 'media-picker-days';
            var dayOpts = [['', '全部时间'], ['7', '最近 7 天'], ['30', '最近 30 天'], ['90', '最近 90 天']];
            for (var i = 0; i < dayOpts.length; i++) {
                var o = document.createElement('option');
                o.value = dayOpts[i][0];
                o.textContent = dayOpts[i][1];
                if (String(daysFilter) === dayOpts[i][0]) { o.selected = true; }
                days.appendChild(o);
            }
            days.onchange = function () { daysFilter = days.value; load(false); };
            bar.appendChild(days);

            var sortSel = document.createElement('select');
            sortSel.className = 'media-picker-sort';
            var sortOpts = [['time', '最新优先'], ['name', '按名称'], ['size', '按大小']];
            for (var j = 0; j < sortOpts.length; j++) {
                var s = document.createElement('option');
                s.value = sortOpts[j][0];
                s.textContent = sortOpts[j][1];
                if (sortKey === sortOpts[j][0]) { s.selected = true; }
                sortSel.appendChild(s);
            }
            sortSel.onchange = function () { sortKey = sortSel.value; load(false); };
            bar.appendChild(sortSel);

            body.appendChild(bar);
        }

        function renderError(message) {
            body.innerHTML = '';
            renderToolbar();
            renderEmpty(message);
        }

        function load(more) {
            if (!more) { body.innerHTML = '<div class="media-picker-loading">加载中…</div>'; }
            var url = (viewMode === 'flat') ? flatUrl(more ? (page + 1) : 1) : browseUrl(false, currentDir, false);
            var xhr = new XMLHttpRequest();
            xhr.open('GET', url, true);
            xhr.onload = function () {
                var json;
                try { json = JSON.parse(xhr.responseText); }
                catch (e) { renderError('文件库响应异常'); return; }
                if (!json || json.error) {
                    renderError((json && json.message) ? json.message : '无法读取文件库');
                    return;
                }
                if (more && viewMode === 'flat') { appendFlat(json); } else { render(json); }
            };
            xhr.onerror = function () { renderError('无法连接文件库'); };
            xhr.send();
        }

        load();
    }

    function bind(box) {
        if (!box || box.__bound) { return; }
        box.__bound = true;
        var button = box.querySelector('.media-picker-btn');
        var file = box.querySelector('.media-picker-file');
        var browse = box.querySelector('.media-picker-browse-btn');
        var clear = box.querySelector('.media-picker-clear-btn');
        if (button && file) { button.addEventListener('click', function () { file.click(); }); }
        if (file) {
            file.addEventListener('change', function () {
                handleFiles(box, file.files);
                file.value = '';
            });
        }
        if (browse) { browse.addEventListener('click', function () { openBrowse(box); }); }
        if (clear) { clear.addEventListener('click', function () { setValue(box, ''); }); }
    }

    function boot() {
        var boxes = document.querySelectorAll('.media-picker');
        for (var i = 0; i < boxes.length; i++) { bind(boxes[i]); }
    }

    // 供动态插入选择器的场景（如轮播表单 JS 新增行、插件面板）在插入后重新绑定；
    // bind() 以 box.__bound 去重，幂等，可安全重复调用。
    window.qbcmsMediaPickerRefresh = boot;

    if (document.readyState === 'loading') { document.addEventListener('DOMContentLoaded', boot); } else { boot(); }
})();
JS;
        return $js;
    }

    // ================================================================
    // 五、辅助
    // ================================================================

    /**
     * 文件头 magic bytes 校验（与改造前 upload_json.php 的规则一致）
     * @param string $filePath
     * @param string $ext
     * @return bool
     */
    public static function verifyMagicBytes($filePath, $ext)
    {
        if (!is_file($filePath) || !is_readable($filePath)) {
            return false;
        }
        $handle = @fopen($filePath, 'rb');
        if (!$handle) {
            return false;
        }
        $header = fread($handle, 16);
        fclose($handle);
        if ($header === false || strlen($header) < 2) {
            return false;
        }

        $signatures = self::magicSignatures();
        $ext = strtolower((string)$ext);
        if (!isset($signatures[$ext])) {
            // 未在签名表中的扩展名：保守放行
            return true;
        }
        return preg_match($signatures[$ext], $header) === 1;
    }

    /**
     * magic bytes 签名表（扩展名 => 正则）
     *
     * 说明：改造前 upload_json.php 的 gif 签名为 '/^GIF[89]a/'，无法匹配
     * 合法文件头 'GIF87a'/'GIF89a'（[89] 后仍需 'a'，实际第二版本字符被吞），
     * 会导致正常 GIF 上传被误拒；此处修正为 '/^GIF8[79]a/'。
     *
     * @return array
     */
    public static function magicSignatures()
    {
        return [
            'gif'  => '/^GIF8[79]a/',
            'jpg'  => '/^\xFF\xD8\xFF/',
            'jpeg' => '/^\xFF\xD8\xFF/',
            'png'  => '/^\x89PNG\r\n\x1a\n/',
            'bmp'  => '/^BM/',
            'webp' => '/^RIFF.{4}WEBP/',
            'zip'  => '/^PK\x03\x04/',
            'rar'  => '/^Rar!/',
            'gz'   => '/^\x1f\x8b/',
            'bz2'  => '/^BZ/h',
            'pdf'  => '/^%PDF/',
            'doc'  => '/^\xD0\xCF\x11\xE0/',
            'docx' => '/^PK\x03\x04/',
            'xls'  => '/^\xD0\xCF\x11\xE0/',
            'xlsx' => '/^PK\x03\x04/',
            'ppt'  => '/^\xD0\xCF\x11\xE0/',
            'pptx' => '/^PK\x03\x04/',
            'mp3'  => '/^\xFF[\xE0-\xFF][\x00-\xFF]/',
            'mp4'  => '/^....ftyp/',
            'wav'  => '/^RIFF.{4}WAVE/',
            'wmv'  => '/^\x30\x26\xB2\x75\x8E\x66\xCF\x11/',
            'avi'  => '/^RIFF.{4}AVI /',
            'flv'  => '/^FLV/',
            'swf'  => '/^(F|C|Z)WS/',
            'webm' => '/^\x1A\x45\xDF\xA3/',
            'mkv'  => '/^\x1A\x45\xDF\xA3/',
            'mov'  => '/^....ftyp/',
            'ogg'  => '/^OggS/',
            'mid'  => '/^MThd/',
            '7z'   => '/^7z\xBC\xAF\x27\x1C/',
        ];
    }

    /**
     * PHP 上传错误码 -> 中文提示（与改造前一致）
     * @param int $code
     * @return string
     */
    public static function uploadErrorMessage($code)
    {
        switch ((int)$code) {
            case UPLOAD_ERR_INI_SIZE:
                return '超过php.ini允许的大小。';
            case UPLOAD_ERR_FORM_SIZE:
                return '超过表单允许的大小。';
            case UPLOAD_ERR_PARTIAL:
                return '图片只有部分被上传。';
            case UPLOAD_ERR_NO_FILE:
                return '请选择图片。';
            case UPLOAD_ERR_NO_TMP_DIR:
                return '找不到临时目录。';
            case UPLOAD_ERR_CANT_WRITE:
                return '写文件到硬盘出错。';
            case UPLOAD_ERR_EXTENSION:
                return 'File upload stopped by extension。';
            default:
                return '未知错误。';
        }
    }

    /**
     * 判断是否位于系统临时目录（仅对临时文件执行删除）
     * @param string $path
     * @return bool
     */
    private static function isTempFile($path)
    {
        $tmp = sys_get_temp_dir();
        if ($tmp === '') {
            return false;
        }
        $real = realpath($path);
        $realTmp = realpath($tmp);
        if ($real === false || $realTmp === false) {
            return false;
        }
        return strpos(str_replace('\\', '/', $real), str_replace('\\', '/', $realTmp)) === 0;
    }

    /**
     * 按站点设置对已落盘的图片做等比缩放与重新编码（原地覆盖）
     *
     * 规则：
     *   - 无 GD：不处理（调用方会附加「未启用 GD」提示）；
     *   - JPEG：按配置质量重编码；PNG：无损重编码（最高压缩级别）；BMP：压缩型 BMP；
     *   - GIF 与 WebP：可能含动画帧，GD 只能读首帧，重编码会破坏动画，故不处理；
     *   - 仅当「长边超过配置上限」时缩放（等比缩至上限）；
     *   - 未缩放且重编码结果反而更大时，保留原文件，不放大体积。
     *
     * @param string $path 已落盘文件绝对路径
     * @param string $ext  扩展名
     * @return array ['applied'=>bool,'before'=>int,'after'=>int,'width'=>int,'height'=>int,'note'=>string]
     */
    public static function compressImage($path, $ext)
    {
        $out = ['applied' => false, 'before' => 0, 'after' => 0, 'width' => 0, 'height' => 0, 'note' => ''];
        if (!is_file($path)) {
            return $out;
        }
        $out['before'] = (int)filesize($path);

        if (!self::gdAvailable()) {
            $out['note'] = '服务器未启用 GD 扩展，图片按原样保存（未压缩）。';
            return $out;
        }
        $ext = strtolower((string)$ext);
        if (!in_array($ext, self::COMPRESSIBLE_EXTS, true)) {
            return $out;
        }

        $info = @getimagesize($path);
        if (!$info || (int)$info[0] <= 0 || (int)$info[1] <= 0) {
            return $out;
        }
        $srcW = (int)$info[0];
        $srcH = (int)$info[1];

        $edge    = self::maxEdge();
        $quality = self::imageQuality();
        $dstW = $srcW;
        $dstH = $srcH;
        if ($edge > 0 && max($srcW, $srcH) > $edge) {
            $ratio = $edge / max($srcW, $srcH);
            $dstW = max(1, (int)round($srcW * $ratio));
            $dstH = max(1, (int)round($srcH * $ratio));
        }

        $srcImg = self::imageCreateFrom($path, $ext);
        if (!$srcImg) {
            return $out;
        }

        $dstImg = $srcImg;
        if ($dstW !== $srcW || $dstH !== $srcH) {
            $dstImg = imagecreatetruecolor($dstW, $dstH);
            $white  = imagecolorallocate($dstImg, 255, 255, 255);
            imagefilledrectangle($dstImg, 0, 0, $dstW, $dstH, $white);
            imagecopyresampled($dstImg, $srcImg, 0, 0, 0, 0, $dstW, $dstH, $srcW, $srcH);
        }

        // 先编码到临时文件，比较体积后再决定是否替换（避免未缩放时反而变大）
        $tmpOut = dirname($path) . '/.' . basename($path) . '.cmp';
        $saved  = self::imageSave($dstImg, $tmpOut, $ext, $quality);

        if ($dstImg !== $srcImg) {
            imagedestroy($dstImg);
        }
        imagedestroy($srcImg);

        if (!$saved || !is_file($tmpOut) || (int)filesize($tmpOut) <= 0) {
            @unlink($tmpOut);
            return $out;
        }

        $newSize = (int)filesize($tmpOut);
        $resized = ($dstW !== $srcW || $dstH !== $srcH);
        if (!$resized && $newSize >= $out['before']) {
            @unlink($tmpOut);
            return $out;
        }

        $replaced = @rename($tmpOut, $path);
        if (!$replaced) {
            $replaced = @copy($tmpOut, $path);
            @unlink($tmpOut);
        }
        if (!$replaced) {
            @unlink($tmpOut);
            return $out;
        }

        clearstatcache(true, $path);
        $out['applied'] = true;
        $out['after']   = (int)filesize($path);
        $out['width']   = $dstW;
        $out['height']  = $dstH;
        return $out;
    }

    /**
     * 创建 GD 图像资源（按扩展名）
     * @param string $path
     * @param string $ext
     * @return resource|\GdImage|false
     */
    private static function imageCreateFrom($path, $ext)
    {
        switch (strtolower((string)$ext)) {
            case 'jpg':
            case 'jpeg':
                return @imagecreatefromjpeg($path);
            case 'png':
                $img = @imagecreatefrompng($path);
                if ($img) {
                    imagealphablending($img, true);
                    imagesavealpha($img, true);
                }
                return $img;
            case 'bmp':
                return function_exists('imagecreatefrombmp') ? @imagecreatefrombmp($path) : false;
            default:
                return false;
        }
    }

    /**
     * 保存 GD 图像（覆盖目标文件）
     * @param resource|\GdImage $img
     * @param string            $path
     * @param string            $ext
     * @param int               $quality
     * @return bool
     */
    private static function imageSave($img, $path, $ext, $quality)
    {
        switch (strtolower((string)$ext)) {
            case 'jpg':
            case 'jpeg':
                return (bool)@imagejpeg($img, $path, $quality);
            case 'png':
                // PNG 为无损格式：忽略质量，按最高压缩级别重编码
                return (bool)@imagepng($img, $path, 9);
            case 'bmp':
                return function_exists('imagebmp') ? (bool)@imagebmp($img, $path, true) : false;
            default:
                return false;
        }
    }

    /**
     * 应用图片水印（类缺失或异常时静默跳过）
     * @param string $filePath
     */
    private static function applyWatermark($filePath)
    {
        if (!extension_loaded('gd')) {
            return;
        }
        try {
            if (!class_exists('\\qbcms\\Core\\Watermark')) {
                return;
            }
            $watermark = Watermark::fromSettings();
            if (is_object($watermark) && method_exists($watermark, 'apply')) {
                $watermark->apply($filePath);
            }
        } catch (\Throwable $e) {
            // 水印失败不影响上传
        }
    }
}