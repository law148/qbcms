<?php
namespace adminc;

use qbcms\Core\Controller;

/**
 * 上传文件管理控制器
 *
 * 功能：
 * - index:   上传文件列表页（递归列出 uploads/ 下允许类型文件）
 * - delete:  删除指定上传文件（POST，带二次确认）
 *
* 安全约束：
     * 1. 只允许操作 uploads/ 目录内文件
     * 2. 禁止删除 web.config / .htaccess 等安全敏感文件
     * 3. 只允许操作站点配置的 upload_allowed_types 允许类型（图片兜底）
     * 4. 路径注入防护：realpath 校验 + 前缀匹配
     */
class UploadController extends Controller
{
    private $uploadDir;
    private $allowedExt = [];

    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
        $root = dirname(__DIR__, 2);
        $this->uploadDir = $this->normalizePath($root . '/uploads');
        // 从站点配置读取允许类型（含图片兜底，见 upload_allowed_types()）
        $this->allowedExt = upload_allowed_exts();
    }

    /**
     * 上传文件列表页（支持列表/图标两种视图）
     */
    public function index() {
        if (!$this->hasPermission('upload_manage')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        // 当前浏览的子目录（相对 uploads/）
        $subdir = input('dir', '', 'get');
        $subdir = $this->sanitizeSubdir($subdir);
        $currentDir = $this->uploadDir . ($subdir ? '/' . $subdir : '');

        // 获取当前目录内容
        $items = $this->scanUploadDirGrouped($currentDir, $subdir);

        // 计算统计信息（递归整个 uploads）
        $allFiles = $this->scanUploadDir($this->uploadDir);
        $totalCount = count($allFiles);
        $totalSize = 0;
        foreach ($allFiles as $f) { $totalSize += $f['size_raw']; }

        // 面包屑路径
        $breadcrumbs = [];
        if ($subdir) {
            $parts = explode('/', $subdir);
            $accum = '';
            foreach ($parts as $part) {
                $accum = $accum ? $accum . '/' . $part : $part;
                $breadcrumbs[] = ['name' => $part, 'path' => $accum];
            }
        }

$this->adminDisplay('upload_index', [
            'files'       => $items['files'],
            'folders'     => $items['folders'],
            'totalCount'  => $totalCount,
            'totalSize'   => $this->formatSize($totalSize),
            'uploadDir'   => 'uploads',
            'currentDir'  => $subdir,
            'breadcrumbs' => $breadcrumbs,
            'allowedTypes'=> upload_allowed_types(),
            'admin'       => $this->getAdmin(),
        ]);
    }

    /**
     * 删除上传文件（POST / Ajax）
     */
    public function delete() {
                if (!$this->hasPermission('upload_manage')) {
            $this->json(['success' => false, 'message' => '无权限执行删除操作']);
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['success' => false, 'message' => '非法请求']);
            return;
        }

        $filePath = input('file', '', 'post');
        $resolved = $this->resolveUploadPath($filePath);

        if ($resolved === false) {
            $this->json(['success' => false, 'message' => '文件路径非法或不在允许范围内']);
            return;
        }

        if (!file_exists($resolved)) {
            $this->json(['success' => false, 'message' => '文件不存在']);
            return;
        }

        if (!unlink($resolved)) {
            $this->json(['success' => false, 'message' => '删除失败，请检查文件权限']);
            return;
        }

        $this->json(['success' => true, 'message' => '删除成功']);
    }

    /* ==================== 私有方法 ==================== */

    /**
     * 统一路径分隔符为当前系统风格
     */
    private function normalizePath($path) {
        return str_replace('/', DIRECTORY_SEPARATOR, $path);
    }

    /**
     * 递归扫描 uploads/ 目录，仅返回图片类型文件
     */
    private function scanUploadDir($dir) {
        $files = [];
        if (!is_dir($dir)) return $files;

        $dh = opendir($dir);
        if (!$dh) return $files;

        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $dir . '/' . $entry;

            if (is_dir($path)) {
                $sub = $this->scanUploadDir($path);
                $files = array_merge($files, $sub);
            } else if (is_file($path)) {
                $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
                // 跳过安全标杠文件和非图片文件
                if (!$this->isAllowedFile($entry, $ext)) continue;

                $size = filesize($path);
                $files[] = [
                    'name'       => $entry,
                    'path'       => $path,
                    'relative'   => str_replace($this->uploadDir . DIRECTORY_SEPARATOR, '', $path),
                    'size'       => $this->formatSize($size),
                    'size_raw'   => $size,
                    'mtime'      => date('Y-m-d H:i:s', filemtime($path)),
                    'mtime_raw'  => filemtime($path),
                    'extension'  => $ext,
                ];
            }
        }
        closedir($dh);
        return $files;
    }

    /**
     * 扫描当前目录，按文件和文件夹分组（用于图标视图）
     */
    private function scanUploadDirGrouped($dir, $relativeDir = '') {
        $folders = [];
        $files = [];
        if (!is_dir($dir)) return ['folders' => $folders, 'files' => $files];

        $dh = opendir($dir);
        if (!$dh) return ['folders' => $folders, 'files' => $files];

        while (($entry = readdir($dh)) !== false) {
            if ($entry === '.' || $entry === '..') continue;
            $path = $dir . '/' . $entry;
            $relPath = $relativeDir ? $relativeDir . '/' . $entry : $entry;

            if (is_dir($path)) {
                $folders[] = [
                    'name'     => $entry,
                    'path'     => $path,
                    'relative' => $relPath,
                ];
            } else if (is_file($path)) {
                $ext = strtolower(pathinfo($entry, PATHINFO_EXTENSION));
                if (!$this->isAllowedFile($entry, $ext)) continue;

                $size = filesize($path);
                $files[] = [
                    'name'       => $entry,
                    'path'       => $path,
                    'relative'   => $relPath,
                    'size'       => $this->formatSize($size),
                    'size_raw'   => $size,
                    'mtime'      => date('Y-m-d H:i:s', filemtime($path)),
                    'mtime_raw'  => filemtime($path),
                    'extension'  => $ext,
                ];
            }
        }
        closedir($dh);
        return ['folders' => $folders, 'files' => $files];
    }

    /**
     * 校验并清理子目录路径参数
     */
    private function sanitizeSubdir($subdir) {
        if (empty($subdir)) return '';
        $subdir = str_replace('\\', '/', $subdir);
        // 禁止路径注入
        if (strpos($subdir, '..') !== false) return '';
        // 去除 uploads/ 前缀（兼容）
        if (strpos($subdir, 'uploads/') === 0) {
            $subdir = substr($subdir, strlen('uploads/'));
        }
        return trim($subdir, '/');
    }

    /**
     * 判断文件是否允许管理（图片类型 + 非安全标杠文件）
     */
    private function isAllowedFile($filename, $ext) {
        // 禁止的安全文件
        $blockedNames = ['web.config', '.htaccess', 'index.php', 'index.html'];
        if (in_array(strtolower($filename), $blockedNames)) return false;
        if (substr($filename, 0, 1) === '.') return false; // 隐藏文件
        if (in_array($ext, $this->allowedExt)) return true;
        return false;
    }

    /**
     * 解析并校验上传文件路径
     * @return string|false 合法绝对路径或 false
     */
    private function resolveUploadPath($relative) {
        if (empty($relative)) return false;
        // 防路径注入
        $relative = str_replace('\\', '/', $relative);
        if (strpos($relative, '..') !== false) return false;

        // 兼容前端传入的 uploads/ 前缀（uploadDir 本身已是 uploads 绝对路径）
        $prefix = 'uploads/';
        if (strpos($relative, $prefix) === 0) {
            $relative = substr($relative, strlen($prefix));
        }

        $path = realpath($this->uploadDir . '/' . $relative);
        if ($path === false) return false;

$realUploadDir = realpath($this->uploadDir);
        if ($realUploadDir === false) return false;
        // L5 修复：严格前缀匹配（含分隔符），防止 /uploads2 类同名目录绕过
        if ($path !== $realUploadDir && strpos($path, $realUploadDir . DIRECTORY_SEPARATOR) !== 0) return false;

        if (!is_file($path)) return false;

        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $filename = basename($path);
        if (!$this->isAllowedFile($filename, $ext)) return false;

        return $path;
    }

    /**
     * 格式化文件大小
     */
    private function formatSize($bytes) {
        if ($bytes < 1024) return $bytes . ' B';
        if ($bytes < 1048576) return round($bytes / 1024, 2) . ' KB';
        if ($bytes < 1073741824) return round($bytes / 1048576, 2) . ' MB';
        return round($bytes / 1073741824, 2) . ' GB';
    }
}
