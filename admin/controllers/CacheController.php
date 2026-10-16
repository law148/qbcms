<?php
namespace adminc;

use qbcms\Core\Controller;

/**
 * 缓存管理控制器
 *
 * 功能：
 * - index:  缓存文件列表页（显示 tpl/ 下 .html 缓存，含大小、时间统计）
 * - clear:  清除全部模板缓存（Ajax/POST）
 */
class CacheController extends Controller
{
    /** 模板缓存目录 */
    private $cacheDir;

    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
        $this->cacheDir = CACHE_PATH . '/tpl';
    }

    /**
     * 缓存文件列表页
     */
    public function index() {
        if (!$this->hasPermission('cache')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $files = [];
        $totalSize = 0;
        $totalCount = 0;

        if (is_dir($this->cacheDir)) {
            $raw = glob($this->cacheDir . '/*.html');
            if ($raw) {
                foreach ($raw as $f) {
                    if (!is_file($f)) continue;
                    $size = filesize($f);
                    $files[] = [
                        'name' => basename($f),
                        'path' => $f,
                        'size' => $this->formatSize($size),
                        'size_raw' => $size,
                        'mtime' => date('Y-m-d H:i:s', filemtime($f)),
                    ];
                    $totalSize += $size;
                    $totalCount++;
                }
            }
        }

        // 按修改时间倒序
        usort($files, function ($a, $b) {
            return filemtime($b['path']) - filemtime($a['path']);
        });

        $this->adminDisplay('cache_index', [
            'files'      => $files,
            'totalCount' => $totalCount,
            'totalSize'  => $this->formatSize($totalSize),
            'cacheDir'   => $this->cacheDir,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 清除全部模板缓存（POST / Ajax）
     */
public function clear() {
        if (!$this->hasPermission('cache')) {
            $this->json(['success' => false, 'message' => '无权限执行缓存清理']);
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            $this->json(['success' => false, 'message' => '非法请求']);
            return;
        }

        $cleared = $this->clearTplCache();
        $this->json([
            'success' => true,
            'message' => '模板缓存已清除',
            'cleared' => $cleared,
        ]);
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
