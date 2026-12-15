<?php
namespace adminc;

use qbcms\Core\Controller;

/**
 * 缓存管理控制器
 *
 * 功能：
 * - index:  缓存文件列表页（显示 tpl/ + slider/ + tag/ 缓存，含大小、时间统计）
 * - clear:  清除全部前台页面缓存（Ajax/POST）
 */
class CacheController extends Controller
{
    /** 缓存根目录 */
    private $cacheDir;

    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
        $this->cacheDir = CACHE_PATH;
    }

    /**
     * 缓存文件列表页
     */
    public function index() {
        if (!$this->hasPermission('cache')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

// 缓存口径统一走 Controller::getCacheStats()（域清单唯一来源）：
        // page = 页面输出/轮播/标签；meta = 模型注册表；static = 静态页面产物（仅概览）
        $pageMeta = self::getCacheStats(['page', 'meta'], 200, false);
        $static   = self::getCacheStats(['static'], 0, true);

        $files = [];
        foreach ($pageMeta['files'] as $f) {
            $files[] = [
                'name'     => $f['name'],
                'path'     => $f['path'],
                'domain'   => $f['domain'],
                'size'     => $this->formatSize($f['size']),
                'size_raw' => $f['size'],
                'mtime'    => date('Y-m-d H:i:s', $f['mtime']),
            ];
        }

        $staticSummary = isset($static['domains']['static'])
            ? $static['domains']['static']
            : ['label' => '静态页面产物', 'count' => 0, 'size' => '0 B', 'total' => 0];

        $this->adminDisplay('cache_index', [
            'files'         => $files,
            'totalCount'    => $pageMeta['count'],
            'totalSize'     => $pageMeta['size'],
            'domains'       => $pageMeta['domains'],
            'staticSummary' => $staticSummary,
            'cacheDir'      => $this->cacheDir,
            'admin'         => $this->getAdmin(),
        ]);
    }

/**
     * 清除前台缓存（POST / Ajax）
     *
     * 默认清除 page（页面输出/轮播/标签）+ meta（模型注册表）；
     * 传 include_static=1 时一并清空静态页面产物（会造成全站退回动态渲染，慎用）。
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

        $includeStatic = !empty($_POST['include_static']);

        $cleared = self::clearCacheDomains(['page', 'meta'], $includeStatic);
        $this->json([
            'success' => true,
            'message' => $includeStatic ? '缓存与静态产物已清除' : '缓存已清除',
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
