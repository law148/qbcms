<?php
namespace qbcms\Core;

use qbcms\Core\View;
use qbcms\Core\Database;

/**
 * HTML 静态页面生成器
 *
 * 触发式生成：文章/栏目变更时自动调用，将动态页面渲染为静态 HTML 文件。
 * 复用现有模板引擎 View，通过 ob_start() 捕获输出后写入 static/ 目录。
 *
 * 目录映射：
 *   首页      → static/index.html
 *   栏目页    → static/list/{id}.html、static/list/{id}_p{page}.html
 *   文章页    → static/article/{id}.html
 *   单页      → static/page/{id}.html
 *
 * 动态数据（浏览量/评论数/点赞数）通过前端 AJAX 注入，静态页仅保留骨架。
 */
class StaticHtml
{
    /** @var string 静态文件根目录 */
    private $baseDir;

    /** @var string 当前主题名 */
    private $theme;

    /** @var View 视图实例 */
    private $view;

    /** @var Database 数据库实例 */
    private $db;

    /**
     * 构造器
     */
    public function __construct()
    {
        $this->baseDir = rtrim(STATIC_PATH, '/\\');
        $this->theme   = site_config('template', 'default');
        $this->view    = new View();
        $this->db      = Database::getInstance();
    }

    /* ================================================================
     * 公共 API：一键/批量/清理
     * ================================================================ */

    /**
     * 一键全站重建（后台手动触发）
     * @return array ['ok' => int, 'fail' => int, 'errors' => []]
     */
    public function rebuildAll()
    {
        if (!site_config('html_static_enable', '0')) {
            return ['ok' => 0, 'fail' => 0, 'errors' => ['静态生成已关闭']];
        }
        $result = ['ok' => 0, 'fail' => 0, 'errors' => []];

        // 1. 首页
        if ($this->generateHome()) {
            $result['ok']++;
        } else {
            $result['fail']++;
            $result['errors'][] = '首页生成失败';
        }

        // 2. 所有栏目页（含分页）
        $cats = $this->db->fetchAll("SELECT id FROM " . $this->db->table('categories') . " WHERE status = 1");
        foreach ($cats as $cat) {
            $r = $this->generateCategory($cat['id']);
            $result['ok']   += $r['ok'];
            $result['fail'] += $r['fail'];
            $result['errors'] = array_merge($result['errors'], $r['errors']);
        }

        // 3. 所有已发布文章
        $articles = $this->db->fetchAll(
            "SELECT id FROM " . $this->db->table('articles') . " WHERE status = 1"
        );
        foreach ($articles as $a) {
            if ($this->generateArticle($a['id'])) {
                $result['ok']++;
            } else {
                $result['fail']++;
                $result['errors'][] = "文章 {$a['id']} 生成失败";
            }
        }

        // 4. 所有单页
        $pages = $this->db->fetchAll(
            "SELECT id FROM " . $this->db->table('pages') . " WHERE status = 1"
        );
        foreach ($pages as $p) {
            if ($this->generatePage($p['id'])) {
                $result['ok']++;
            } else {
                $result['fail']++;
                $result['errors'][] = "单页 {$p['id']} 生成失败";
            }
        }

        return $result;
    }

    /**
     * 清理全部静态文件
     */
    public function clearAll()
    {
        $dirs = ['article', 'list', 'page', 'tag', 'sitemap'];
        foreach ($dirs as $dir) {
            $path = $this->baseDir . '/' . $dir;
            if (is_dir($path)) {
                $this->rmdirRecursive($path);
            }
        }
        @unlink($this->baseDir . '/index.html');
        return true;
    }

    /**
     * 按栏目增量更新（栏目配置变更时调用）
     * @param int $catId 栏目 ID，0 表示全部栏目
     */
    public function refreshCategory($catId = 0)
    {
        if (!site_config('html_static_enable', '0') || !site_config('html_static_auto', '0')) {
            return ['ok' => 0, 'fail' => 0, 'errors' => []];
        }
        $result = ['ok' => 0, 'fail' => 0, 'errors' => []];

        if ($catId > 0) {
            $r = $this->generateCategory($catId);
            $result['ok']   += $r['ok'];
            $result['fail'] += $r['fail'];
            $result['errors'] = array_merge($result['errors'], $r['errors']);
        } else {
            $cats = $this->db->fetchAll(
                "SELECT id FROM " . $this->db->table('categories') . " WHERE status = 1"
            );
            foreach ($cats as $cat) {
                $r = $this->generateCategory($cat['id']);
                $result['ok']   += $r['ok'];
                $result['fail'] += $r['fail'];
                $result['errors'] = array_merge($result['errors'], $r['errors']);
            }
        }
        return $result;
    }

    /**
     * 按文章增量更新（文章发布/编辑/删除时调用）
     * @param int    $articleId 文章 ID
     * @param string $action     publish|edit|delete
     */
    public function refreshArticle($articleId, $action = 'publish')
    {
        if (!site_config('html_static_enable', '0') || !site_config('html_static_auto', '0')) {
            return ['ok' => 0, 'fail' => 0, 'errors' => []];
        }
        if ($action === 'delete' || $action === 'draft') {
            // 删除或转为草稿：移除文章静态文件（草稿不对外），并刷新所属栏目页与首页
            $this->deleteArticleFile($articleId);
            $article = $this->db->fetch(
                "SELECT category_id FROM " . $this->db->table('articles') . " WHERE id = ?",
                [$articleId]
            );
            if ($article) {
                return $this->generateCategory($article['category_id']);
            }
            return ['ok' => 0, 'fail' => 0, 'errors' => []];
        }

        // publish / edit：生成该文章 + 刷新所属栏目 + 刷新首页
        $ok  = $this->generateArticle($articleId);
        $article = $this->db->fetch(
            "SELECT category_id FROM " . $this->db->table('articles') . " WHERE id = ?",
            [$articleId]
        );
        $r   = $article ? $this->generateCategory($article['category_id']) : ['ok' => 0, 'fail' => 0, 'errors' => []];
        $ok2 = $this->generateHome();

        $totalOk  = ($ok ? 1 : 0) + $r['ok'] + ($ok2 ? 1 : 0);
        $totalFail = ($ok ? 0 : 1) + $r['fail'] + ($ok2 ? 0 : 1);
        $errors = array_merge($ok ? [] : ["文章 {$articleId} 生成失败"], $r['errors'], $ok2 ? [] : ['首页刷新失败']);
        return ['ok' => $totalOk, 'fail' => $totalFail, 'errors' => $errors];
    }

    /* ================================================================
     * 单页生成方法
     * ================================================================ */

    /**
     * 生成首页静态文件
     * @return bool
     */
    public function generateHome()
    {
        return $this->captureToFile('/', 'Home', 'index', [], $this->baseDir . '/index.html');
    }

    /**
     * 生成栏目页静态文件（含所有分页）
     * @param int $catId 栏目 ID
     * @return array ['ok' => int, 'fail' => int, 'errors' => []]
     */
    public function generateCategory($catId)
    {
        $result = ['ok' => 0, 'fail' => 0, 'errors' => []];

        $cat = $this->db->fetch(
            "SELECT * FROM " . $this->db->table('categories') . " WHERE id = ? AND status = 1",
            [$catId]
        );
        if (!$cat) {
            $result['errors'][] = "栏目 {$catId} 不存在或已禁用";
            return $result;
        }

        // 1. 计算该栏目下文章总数，决定分页数
        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM " . $this->db->table('articles') . " WHERE category_id = ? AND status = 1",
            [$catId]
        );
        $pageSize = max(1, (int)site_config('list_page_size', 15));
        $totalPages = max(1, (int)ceil($total / $pageSize));

        // 2. 逐页生成
        for ($page = 1; $page <= $totalPages; $page++) {
            $file = $page === 1
                ? $this->baseDir . '/list/' . $catId . '.html'
                : $this->baseDir . '/list/' . $catId . '_p' . $page . '.html';

            $uri = $page === 1
                ? '/list/' . $catId
                : '/list/' . $catId . '?page=' . $page;

            if ($this->captureToFile($uri, 'List', 'index', ['id' => $catId, 'page' => $page], $file)) {
                $result['ok']++;
            } else {
                $result['fail']++;
                $result['errors'][] = "栏目 {$catId} 第 {$page} 页生成失败";
            }
        }

        // 3. 清理多余的历史分页文件（如果文章减少导致总页数下降）
        $this->cleanupExtraPages($catId, $totalPages);

        return $result;
    }

    /**
     * 生成单篇文章静态文件
     * @param int $articleId 文章 ID
     * @return bool
     */
    public function generateArticle($articleId)
    {
        // 仅已发布文章生成静态页；草稿/隐藏文章不渲染（避免触发前台 404 exit）
        $exists = $this->db->fetch(
            "SELECT status FROM " . $this->db->table('articles') . " WHERE id = ?",
            [$articleId]
        );
        if (!$exists || (int)$exists['status'] !== 1) {
            return false;
        }
        $file = $this->baseDir . '/article/' . $articleId . '.html';
        return $this->captureToFile('/article/' . $articleId, 'Article', 'index', ['id' => $articleId], $file);
    }

    /**
     * 删除单篇文章静态文件
     * @param int $articleId
     */
    public function deleteArticleFile($articleId)
    {
        @unlink($this->baseDir . '/article/' . $articleId . '.html');
    }

    /**
     * 生成单页静态文件
     * @param int $pageId 单页 ID
     * @return bool
     */
    public function generatePage($pageId)
    {
        $page = $this->db->fetch(
            "SELECT alias FROM " . $this->db->table('pages') . " WHERE id = ? AND status = 1",
            [$pageId]
        );
        if (!$page || empty($page['alias'])) {
            return false;
        }
        // 防御：别名不应包含路径分隔符或目录跳转
        $alias = str_replace(['/', '\\', '..'], '', $page['alias']);
        $file = $this->baseDir . '/page/' . $alias . '.html';
        // 规范访问地址带尾斜杠（/page/{alias}/），与 page_url() 输出保持一致
        return $this->captureToFile('/page/' . $alias . '/', 'Page', 'show', ['alias' => $alias], $file);
    }

    /* ================================================================
     * 内部核心：渲染捕获
     * ================================================================ */

    /**
     * 模拟请求环境，渲染控制器输出，写入静态文件
     *
     * @param string $uri       伪静态 URI（如 /article/123）
     * @param string $ctrlName  控制器名（如 Article）
     * @param string $action    Action 方法名（如 index）
     * @param array  $params    GET 参数
     * @param string $filePath  目标静态文件路径
     * @return bool
     */
    private function captureToFile($uri, $ctrlName, $action, $params, $filePath)
    {
        // 确保目标目录存在
        $dir = dirname($filePath);
        if (!is_dir($dir)) {
            @mkdir($dir, 0755, true);
        }

        // 备份原始环境
        $bakGet    = $_GET;
        $bakServer = $_SERVER;
        $bakUri    = $_SERVER['REQUEST_URI'] ?? '';
        $bakScript = $_SERVER['SCRIPT_NAME'] ?? '';

        // 模拟请求环境
        $_GET = array_merge(['c' => $ctrlName, 'a' => $action], $params);
        $_GET['_static_generate'] = 1; // 标记静态生成模式，模板据此隐藏动态区块
        // 路由参数不附加到 URI：伪静态路径已含路由信息，避免 canonical 带多余 query
        $_SERVER['REQUEST_URI']  = $uri;
        $_SERVER['SCRIPT_NAME']  = '/index.php';
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['HTTP_HOST']    = $_SERVER['HTTP_HOST'] ?? '127.0.0.1';
        $_SERVER['SERVER_NAME']  = $_SERVER['SERVER_NAME'] ?? '127.0.0.1';
        $_SERVER['REMOTE_ADDR']  = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';

        // 通过 View 直接渲染（不经过 Router，避免 HTTP 响应头干扰）
        $html = '';
        $error = null;
        try {
            ob_start();
            // 创建控制器实例并调用 action
            $ctrlClass = 'controller\\' . $ctrlName . 'Controller';
            if (!class_exists($ctrlClass)) {
                throw new \Exception("控制器 {$ctrlClass} 不存在");
            }
            $ctrl = new $ctrlClass();
            $method = $action;
            if (!method_exists($ctrl, $method)) {
                throw new \Exception("方法 {$ctrlClass}::{$method} 不存在");
            }
            $ctrl->$method();
            $html = ob_get_clean();
        } catch (\Throwable $e) {
            $html = ob_get_clean();
            $error = $e->getMessage();
        }

        // 恢复环境
        $_GET    = $bakGet;
        $_SERVER = $bakServer;
        $_SERVER['REQUEST_URI'] = $bakUri;
        $_SERVER['SCRIPT_NAME'] = $bakScript;

        // 写入文件
        if ($error === null && !empty($html)) {
            $written = file_put_contents($filePath, $html, LOCK_EX);
            return $written !== false;
        }

        return false;
    }

    /* ================================================================
     * 辅助方法
     * ================================================================ */

    /**
     * 清理栏目多余的分页文件
     */
    private function cleanupExtraPages($catId, $keepPages)
    {
        $dir = $this->baseDir . '/list';
        if (!is_dir($dir)) return;
        $pattern = $dir . '/' . $catId . '_p*.html';
        foreach (glob($pattern) ?: [] as $file) {
            if (preg_match('/_p(\d+)\.html$/', basename($file), $m)) {
                if ((int)$m[1] > $keepPages) {
                    @unlink($file);
                }
            }
        }
    }

    /**
     * 递归删除目录
     */
    private function rmdirRecursive($dir)
    {
        $files = array_diff(scandir($dir), ['.', '..']);
        foreach ($files as $file) {
            $path = $dir . '/' . $file;
            is_dir($path) ? $this->rmdirRecursive($path) : @unlink($path);
        }
        return @rmdir($dir);
    }
}
