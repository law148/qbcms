<?php
namespace qbcms\Core;

use qbcms\Core\View;
use qbcms\Core\Database;
use qbcms\Core\ModelRegistry;
use qbcms\Core\DynamicModel;

/**
 * HTML 静态页面生成器
 *
 * 触发式生成：文章 / 栏目 / 单页 / 专题 / 留言板 / 自定义模型内容变更时自动调用，
 * 将动态页面渲染为静态 HTML 文件。
 * 复用现有模板引擎 View，通过 ob_start() 捕获输出后写入 static/html/ 目录。
 *
 * 产物根目录：STATIC_PATH . '/html'（即 static/html/），与 static/ 下的
 * 公共资源（common/、vendor/、member/）隔离，便于单独清理与升级保护。
 *
 * 目录映射（左侧为静态文件，右侧为对应的规范访问地址）：
 *   首页        static/html/index.html                 ← /
 *   栏目页      static/html/list/{id}.html             ← /list/{id}
 *               static/html/list/{id}_p{page}.html    ← /list/{id}?page={page}
 *               static/html/{alias}/index.html        ← /{alias}/（article 类栏目且别名合法时）
 *               static/html/{alias}/page-{page}.html  ← /{alias}/?page={page}
 *   文章页      static/html/article/{id}.html          ← /article/{id}
 *   单页        static/html/page/{alias}.html          ← /page/{alias}.html
 *   专题列表    static/html/topic/index.html           ← /topic/
 *   专题详情    static/html/topic/{alias}.html         ← /topic/{alias}/
 *               static/html/topic/{id}.html           ← /topic/{id}（无别名时）
 *   留言板      static/html/guestbook.html             ← /guestbook.html
 *   自定义模型  static/html{模型基址}/index.html        ← {模型基址}/
 *               static/html{模型基址}/page-{n}.html    ← {模型基址}/page-{n}/
 *               static/html{模型基址}/{id}.html        ← {模型基址}/{id}.html
 *               （仅对 url 基址不以 /content/ 开头的自定义模型生成）
 *
 * 动态数据（浏览量/评论数/点赞数）通过前端 AJAX 注入，静态页仅保留骨架。
 *
 * 统一入口见 self::trigger()：后台控制器在内容变更后调用一次即可，
 * 内部自行判断开关（html_static_enable + html_static_auto）并按类型分派。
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
        // STATIC_PATH 为可选常量（早期安装的站点 config.php 可能未定义，且 config.php 属
        // 受保护文件、升级不会覆盖）：缺失时按引擎约定回退到站点根下的 static/，
        // 与 Controller 的静态产物根口径保持一致，避免 PHP 8 下「Undefined constant」致命错误。
        $staticRoot = (defined('STATIC_PATH') && STATIC_PATH !== '')
            ? STATIC_PATH
            : dirname(__DIR__, 2) . '/static';
        $this->baseDir = rtrim($staticRoot, '/\\') . '/html';
        $this->theme   = site_config('template', 'default');
        $this->view    = new View();
        $this->db      = Database::getInstance();
    }

    /* ================================================================
     * 统一触发入口
     * ================================================================ */

    /**
     * 静态化统一分派入口（供后台各控制器在内容变更后调用）
     *
     * 内部先判断开关：未同时开启「静态生成」与「自动更新」时直接返回空结果，
     * 不产生任何文件副作用；各类目标均以 try/catch 包裹，避免影响主流程。
     *
     * @param string $type   目标类型：article|category|page|topic|guestbook|model
     * @param mixed  $key    目标键：
     *                       article          -> int（记录 ID）
     *                       category         -> int（记录 ID）或
     *                                           ['id'=>int,'alias'=>string,'old_alias'=>string]
     *                                           （删除需带 alias 定位旧文件；编辑改名需带 old_alias 清理旧目录）
     *                       page/topic       -> int 或 ['id'=>int,'alias'=>string]
     *                                           （删除时记录已出库，需带 alias 定位旧文件）
     *                       model            -> ['name'=>string,'id'=>int]
     * @param string $action 动作：publish|edit|delete|draft
     * @return array ['ok' => int, 'fail' => int, 'errors' => []]
     */
    public static function trigger($type, $key = null, $action = 'publish')
    {
        $empty = ['ok' => 0, 'fail' => 0, 'errors' => []];

        // 失效联动：内容变更即使静态生成关闭，也必须让页面输出/轮播/标签缓存失效，
        // 否则前台会在缓存 TTL（轮播最长 1 小时）内继续命中旧数据。
        // 此处调用 Controller 的静态方法，不实例化 Controller（其构造器会跑 session/CSRF/安全头）。
        try {
            \qbcms\Core\Controller::clearCacheDomains(['page']);
        } catch (\Throwable $e) {
            // 缓存失效失败不应影响主流程
        }

        // 站点地图联动：内容变更后重写站点根目录下的 sitemap.xml。
        // 与「静态生成 / 自动更新」两个开关无关 —— 站点地图是全站 URL 清单，
        // HTML 静态化关闭时 /sitemap.xml 仍需保持最新；失败不影响保存主流程。
        try {
            Sitemap::refresh();
        } catch (\Throwable $e) {
            // 站点地图刷新失败不应影响主流程
        }

        if (!html_static_auto_enabled()) {
            return $empty;
        }

        try {
            $sh = new self();
            switch ((string)$type) {
                case 'article':
                    // 数组形式：['id'=>int, 'category_id'=>int, 'old_category_id'=>int]
                    // 记录被删除/换栏目后仍需定位旧产物时，由调用方透传栏目上下文
                    if (is_array($key)) {
                        $ctx = [];
                        if (array_key_exists('category_id', $key)) {
                            $ctx['category_id'] = (int)$key['category_id'];
                        }
                        if (array_key_exists('old_category_id', $key)) {
                            $ctx['old_category_id'] = (int)$key['old_category_id'];
                        }
                        return $sh->refreshArticle((int)($key['id'] ?? 0), (string)$action, $ctx);
                    }
                    return $sh->refreshArticle((int)$key, (string)$action);
                case 'category':
                    // 栏目变更按动作分派：
                    //   delete → 清除栏目自身静态文件（旧别名目录一并清理）+ 刷新首页；
                    //   publish/edit → 重新生成该栏目，旧别名变更时清除旧别名目录。
                    return $sh->refreshCategory($key, (string)$action);
                case 'page':
                    return $sh->refreshPage($key, (string)$action);
                case 'topic':
                    return $sh->refreshTopic($key, (string)$action);
                case 'guestbook':
                    return $sh->refreshGuestbook((string)$action);
                case 'model':
                    return $sh->refreshModel($key, (string)$action);
            }
        } catch (\Throwable $e) {
            return ['ok' => 0, 'fail' => 1, 'errors' => [$e->getMessage()]];
        }

        return $empty;
    }

    /* ================================================================
     * 公共 API：一键/批量/清理
     * ================================================================ */

    /**
     * 一键全站重建（后台手动触发）
     *
     * 覆盖：首页 + 栏目页 + 文章页 + 单页 + 专题列表/详情 + 留言板 + 自定义模型列表/详情
     * @return array ['ok' => int, 'fail' => int, 'errors' => []]
     */
    public function rebuildAll()
    {
        if (!html_static_enabled()) {
            return ['ok' => 0, 'fail' => 0, 'errors' => ['静态生成已关闭（或当前为完全动态模式）']];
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
            $this->mergeResult($result, $this->generateCategory($cat['id']));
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

        // 5. 专题列表 + 专题详情
        if ($this->generateTopicList()) {
            $result['ok']++;
        } else {
            $result['fail']++;
            $result['errors'][] = '专题列表生成失败';
        }
        $topics = $this->db->fetchAll(
            "SELECT id FROM " . $this->db->table('topics') . " WHERE status = 1"
        );
        foreach ($topics as $t) {
            if ($this->generateTopic($t['id'])) {
                $result['ok']++;
            } else {
                $result['fail']++;
                $result['errors'][] = "专题 {$t['id']} 生成失败";
            }
        }

        // 6. 留言板
        if ($this->generateGuestbook()) {
            $result['ok']++;
        } else {
            $result['fail']++;
            $result['errors'][] = '留言板生成失败';
        }

        // 7. 自定义模型（列表各分页 + 记录详情）
        foreach ($this->staticModels() as $name => $entry) {
            $this->mergeResult($result, $this->generateModelList($name));

            $model = $entry['model'];
            $where = $model->hasColumn('status') ? 'status = 1' : '1=1';
            $rows  = $model->findAll($where, [], 'id ASC', 0, 0);
            foreach ($rows as $row) {
                if ($this->generateModelDetail($name, (int)$row['id'])) {
                    $result['ok']++;
                } else {
                    $result['fail']++;
                    $result['errors'][] = "模型 {$name} #{$row['id']} 生成失败";
                }
            }
        }

        // 8. 站点地图与 robots.txt（站点根目录下的真实文件，/sitemap.xml 直接可访问）
        try {
            $sitemap = Sitemap::write();
            if (!empty($sitemap['ok'])) {
                $result['ok']++;
            } else {
                $result['fail']++;
                $result['errors'][] = '站点地图生成失败'
                    . (!empty($sitemap['errors']) ? ': ' . implode('; ', $sitemap['errors']) : '');
            }
        } catch (\Throwable $e) {
            $result['fail']++;
            $result['errors'][] = '站点地图生成失败: ' . $e->getMessage();
        }

        return $result;
    }

    /**
     * 清理全部静态文件
     */
    public function clearAll()
    {
        // 仅清理静态产物目录（static/html/ 下的全部内容），保留 static/html/ 目录本身，
        // 不触碰 static/ 的公共资源（common/、vendor/、member/）。
        // 采用整体清空而非枚举固定目录：可覆盖栏目别名目录、模型基址目录以及
        // 栏目改名/模型改基址后遗留的旧目录，避免残留静态文件继续被重写规则命中。
        if (is_dir($this->baseDir)) {
            foreach (array_diff(scandir($this->baseDir), ['.', '..']) as $entry) {
                $path = $this->baseDir . '/' . $entry;
                is_dir($path) ? $this->rmdirRecursive($path) : @unlink($path);
            }
        }

        return true;
    }

    /**
     * 清理旧版文章产物目录 static/html/article/
     *
     * 1.9.0 起文章产物改落所属栏目别名目录（{alias}/{id}.html）。旧目录里的副本不会再被更新，
     * 但按「文件存在即重写」的规则仍会被 /article/{id} 命中，形成一套不更新的重复内容，
     * 且其 canonical 自指旧地址。升级后执行一次即可。
     *
     * 仍以 article/{id}.html 为产物的文章（所属栏目无可承载别名）保留，避免误删这些站点
     * 唯一的静态副本；无对应记录的历史残留文件一并清掉。
     *
     * @return array ['removed'=>int,'kept'=>int]
     */
    public function clearLegacyArticleDir()
    {
        $dir     = $this->baseDir . '/article';
        $removed = 0;
        $kept    = 0;
        if (!is_dir($dir)) {
            return ['removed' => 0, 'kept' => 0];
        }

        $rows = $this->db->fetchAll(
            'SELECT id, category_id FROM ' . $this->db->table('articles')
        );
        $aliasByCat = [];
        $known      = [];
        foreach ($rows as $row) {
            $aid = (int)$row['id'];
            $cid = (int)$row['category_id'];
            $known[$aid] = true;
            if (!isset($aliasByCat[$cid])) {
                $aliasByCat[$cid] = $cid > 0 ? $this->articleCategoryAlias($cid) : '';
            }
            if ($aliasByCat[$cid] === '') {
                $kept++;
                continue;
            }
            $file = $dir . '/' . $aid . '.html';
            if (is_file($file)) {
                @unlink($file);
                $removed++;
            }
        }

        // 无对应文章记录的历史残留（文章已删但旧静态页还在，重写规则仍会命中）
        foreach (glob($dir . '/*.html') ?: [] as $file) {
            if (!preg_match('/^(\d+)\.html$/', basename($file), $m)) {
                continue;
            }
            if (!isset($known[(int)$m[1]])) {
                @unlink($file);
                $removed++;
            }
        }

        // 目录已空则一并移除，避免留一个空目录被误认为仍有产物
        if (count(glob($dir . '/*') ?: []) === 0) {
            @rmdir($dir);
        }

        return ['removed' => $removed, 'kept' => $kept];
    }

    /**
     * 按栏目增量更新（栏目新增/编辑/删除时调用）
     *
     * @param int|array $key    栏目 ID（int）；或 ['id'=>int,'alias'=>string,'old_alias'=>string]
     *                          （删除时记录已出库，需带别名定位旧文件；编辑时用 old_alias 清理改名前的目录）
     * @param string    $action publish|edit|delete；为空按 publish 处理
     * @return array ['ok' => int, 'fail' => int, 'errors' => []]
     */
    public function refreshCategory($key = 0, $action = 'publish')
    {
        if (!html_static_auto_enabled()) {
            return ['ok' => 0, 'fail' => 0, 'errors' => []];
        }

        $action = (string)$action === '' ? 'publish' : (string)$action;
        $catId    = is_array($key) ? (int)($key['id'] ?? 0) : (int)$key;
        $alias    = is_array($key) ? trim((string)($key['alias'] ?? '')) : '';
        $oldAlias = is_array($key) ? trim((string)($key['old_alias'] ?? '')) : '';

        $result = ['ok' => 0, 'fail' => 0, 'errors' => []];

        // 删除：栏目自身静态文件（含旧别名目录）一并清除，并刷新首页；
        // 不重新生成任何栏目页（记录已出库，重新生成必然失败）。
        if ($action === 'delete') {
            $this->deleteCategoryFile($catId, $alias);
            if ($this->generateHome()) {
                $result['ok']++;
            } else {
                $result['fail']++;
                $result['errors'][] = '首页刷新失败';
            }
            return $result;
        }

        if ($catId > 0) {
            $catRow = $this->db->fetch(
                'SELECT id, alias, status, is_visible FROM ' . $this->db->table('categories') . ' WHERE id = ?',
                [$catId]
            );
            if (!$catRow
                || (isset($catRow['status']) && (int)$catRow['status'] !== 1)
                || (array_key_exists('is_visible', $catRow) && (int)$catRow['is_visible'] !== 1)) {
                // 隐藏/停用栏目不再生成静态页，并清掉历史产物
                $this->deleteCategoryFile($catId, $alias !== '' ? $alias : (string)($catRow['alias'] ?? ''));
                if ($this->generateHome()) {
                    $result['ok']++;
                } else {
                    $result['fail']++;
                    $result['errors'][] = '首页刷新失败';
                }
                return $result;
            }
            $r = $this->generateCategory($catId);
            $result['ok']   += $r['ok'];
            $result['fail'] += $r['fail'];
            $result['errors'] = array_merge($result['errors'], $r['errors']);
        } else {
            $cats = $this->db->fetchAll(
                "SELECT id FROM " . $this->db->table('categories') . " WHERE status = 1 AND (is_visible IS NULL OR is_visible = 1)"
            );
            foreach ($cats as $cat) {
                $r = $this->generateCategory($cat['id']);
                $result['ok']   += $r['ok'];
                $result['fail'] += $r['fail'];
                $result['errors'] = array_merge($result['errors'], $r['errors']);
            }
        }

        // 别名变更：旧别名目录不再对外，整体清除，避免残留旧静态页被重写规则继续命中。
        // 文章产物落在栏目别名目录里，目录一删该栏目文章全部失效，需在新目录下重建（带上限）。
        if ($oldAlias !== '' && $oldAlias !== $alias) {
            $this->deleteCategoryFile(0, $oldAlias);
            if ($catId > 0) {
                $r = $this->regenerateCategoryArticles($catId);
                $result['ok']   += $r['ok'];
                $result['fail'] += $r['fail'];
                $result['errors'] = array_merge($result['errors'], $r['errors']);
            }
        }

        // 首页通常引用栏目最新内容，栏目变更后一并刷新
        if ($this->generateHome()) {
            $result['ok']++;
        } else {
            $result['fail']++;
            $result['errors'][] = '首页刷新失败';
        }

        return $result;
    }

    /**
     * 删除栏目静态文件（legacy ID 文件 + 别名目录）
     *
     * @param int    $catId 栏目 ID（>0 时清理 /list/{id}.html 与 /list/{id}_p*.html）
     * @param string $alias 栏目别名（清理 {alias}/ 目录；为空或不可承载时跳过）
     * @return int 清理的条目数
     */
    public function deleteCategoryFile($catId, $alias = '')
    {
        $catId   = (int)$catId;
        $removed = 0;

        if ($catId > 0) {
            $dir = $this->baseDir . '/list';
            $legacy = $dir . '/' . $catId . '.html';
            if (is_file($legacy)) {
                @unlink($legacy);
                $removed++;
            }
            foreach (glob($dir . '/' . $catId . '_p*.html') ?: [] as $file) {
                if (preg_match('/^' . $catId . '_p\d+\.html$/', basename($file))) {
                    @unlink($file);
                    $removed++;
                }
            }
        }

        // 别名目录整体清除（防路径穿越；不误删自定义模型基址目录）
        $alias = trim((string)$alias);
        if ($alias !== '' && $this->aliasDirRemovable($alias)) {
            $dir = $this->baseDir . '/' . $alias;
            if (is_dir($dir)) {
                $this->rmdirRecursive($dir);
                $removed++;
            }
        }

        return $removed;
    }

    /**
     * 判断栏目别名是否可作为独立静态目录清理（合法目录名且不与自定义模型静态基址同名）
     * @param string $alias
     * @return bool
     */
    private function aliasDirRemovable($alias)
    {
        if (!preg_match('/^[A-Za-z0-9_-]+$/', (string)$alias)) {
            return false;
        }
        foreach ($this->staticModels() as $entry) {
            $base = isset($entry['base']) ? trim((string)$entry['base'], '/') : '';
            if ($base !== '' && strcasecmp($base, $alias) === 0) {
                return false;
            }
        }
        return true;
    }

    /**
     * 按文章增量更新（文章发布/编辑/删除/换栏目时调用）
     *
     * 文章产物落在所属栏目别名目录（{alias}/{id}.html），因此「旧栏目」信息必须在
     * 记录被改掉或删除之前由调用方取得并透传，否则旧目录里的旧文件会残留成
     * 可访问的重复内容。
     *
     * @param int    $articleId 文章 ID
     * @param string $action     publish|edit|delete|draft
     * @param array  $context    可选上下文：
     *                           ['category_id' => int]     文章当前（删除时=删除前）所属栏目
     *                           ['old_category_id' => int] 换栏目前的旧栏目
     */
    public function refreshArticle($articleId, $action = 'publish', $context = [])
    {
        $articleId = (int)$articleId;
        $context   = is_array($context) ? $context : [];

        if (!html_static_auto_enabled()) {
            return ['ok' => 0, 'fail' => 0, 'errors' => []];
        }

        // 所属栏目：删除后记录已出库，调用方须把删除前的 category_id 传入 context；
        // 未传入时才回库查询（发布/编辑场景记录仍在）。
        if (array_key_exists('category_id', $context)) {
            $catId = (int)$context['category_id'];
        } else {
            $article = $this->db->fetch(
                "SELECT category_id FROM " . $this->db->table('articles') . " WHERE id = ?",
                [$articleId]
            );
            $catId = $article ? (int)$article['category_id'] : 0;
        }
        $alias = $this->articleCategoryAlias($catId);

        // 换栏目：旧栏目目录里的旧文件必须清掉（否则旧 URL 仍能打开同一篇，形成重复内容）
        $oldCatId = isset($context['old_category_id']) ? (int)$context['old_category_id'] : 0;
        $oldAlias = $oldCatId > 0 ? $this->articleCategoryAlias($oldCatId) : '';
        if ($oldCatId > 0 && $oldCatId !== $catId) {
            $this->deleteArticleFile($articleId, $oldAlias);
        }

        if ($action === 'delete' || $action === 'draft') {
            // 删除或转为草稿：移除文章静态文件（草稿不对外），并刷新所属栏目页与首页
            $this->deleteArticleFile($articleId, $alias);
            $refreshCat = $catId > 0 ? $catId : $oldCatId;
            if ($refreshCat > 0) {
                return $this->generateCategory($refreshCat);
            }
            return ['ok' => 0, 'fail' => 0, 'errors' => []];
        }

        // publish / edit：生成该文章 + 刷新所属栏目 + 刷新首页
        $ok = $this->generateArticle($articleId);
        // 切到别名目录后，旧 article/{id}.html 不得残留（否则旧地址继续输出旧页面）
        if ($alias !== '') {
            $legacy = $this->baseDir . '/article/' . $articleId . '.html';
            if (is_file($legacy)) {
                @unlink($legacy);
            }
        }
        // 换栏目：源栏目分页/总数也会变，一并刷新（避免旧栏目页仍列着已迁走的文章）
        if ($oldCatId > 0 && $oldCatId !== $catId) {
            $this->generateCategory($oldCatId);
        }
        $r   = $catId > 0 ? $this->generateCategory($catId) : ['ok' => 0, 'fail' => 0, 'errors' => []];
        $ok2 = $this->generateHome();

        $totalOk  = ($ok ? 1 : 0) + $r['ok'] + ($ok2 ? 1 : 0);
        $totalFail = ($ok ? 0 : 1) + $r['fail'] + ($ok2 ? 0 : 1);
        $errors = array_merge($ok ? [] : ["文章 {$articleId} 生成失败"], $r['errors'], $ok2 ? [] : ['首页刷新失败']);
        return ['ok' => $totalOk, 'fail' => $totalFail, 'errors' => $errors];
    }

    /**
     * 按单页增量更新（单页新增/编辑/删除时调用）
     *
     * @param mixed  $key    int（记录 ID）或 ['id'=>int,'alias'=>string]
     * @param string $action publish|edit|delete|draft
     * @return array ['ok' => int, 'fail' => int, 'errors' => []]
     */
    public function refreshPage($key, $action = 'publish')
    {
        if (!html_static_auto_enabled()) {
            return ['ok' => 0, 'fail' => 0, 'errors' => []];
        }

        $id    = is_array($key) ? (int)($key['id'] ?? 0) : (int)$key;
        $alias = is_array($key) ? (string)($key['alias'] ?? '') : '';
        $result = ['ok' => 0, 'fail' => 0, 'errors' => []];

        if ($action === 'delete' || $action === 'draft') {
            // 记录可能已出库，优先用传入别名定位旧文件；无别名时按 ID 反查
            if ($alias === '' && $id > 0) {
                $alias = (string)$this->db->fetchColumn(
                    "SELECT alias FROM " . $this->db->table('pages') . " WHERE id = ?",
                    [$id]
                );
            }
            $this->removePageFile($alias);
        } else {
            if ($id <= 0) {
                return $result;
            }
            if ($this->generatePage($id)) {
                $result['ok']++;
            } else {
                $result['fail']++;
                $result['errors'][] = "单页 {$id} 生成失败";
            }
        }

        // 单页出现在导航中，需同步刷新首页
        if ($this->generateHome()) {
            $result['ok']++;
        } else {
            $result['fail']++;
            $result['errors'][] = '首页刷新失败';
        }

        return $result;
    }

    /**
     * 按专题增量更新（专题新增/编辑/删除时调用）
     *
     * @param mixed  $key    int（记录 ID）或 ['id'=>int,'alias'=>string]
     * @param string $action publish|edit|delete|draft
     * @return array ['ok' => int, 'fail' => int, 'errors' => []]
     */
    public function refreshTopic($key, $action = 'publish')
    {
        if (!html_static_auto_enabled()) {
            return ['ok' => 0, 'fail' => 0, 'errors' => []];
        }

        $id    = is_array($key) ? (int)($key['id'] ?? 0) : (int)$key;
        $alias = is_array($key) ? (string)($key['alias'] ?? '') : '';
        $result = ['ok' => 0, 'fail' => 0, 'errors' => []];

        if ($action === 'delete' || $action === 'draft') {
            if ($alias === '' && $id > 0) {
                $alias = (string)$this->db->fetchColumn(
                    "SELECT alias FROM " . $this->db->table('topics') . " WHERE id = ?",
                    [$id]
                );
            }
            $this->deleteTopicFile($id, $alias);
        } else {
            if ($id <= 0) {
                return $result;
            }
            if ($this->generateTopic($id)) {
                $result['ok']++;
            } else {
                $result['fail']++;
                $result['errors'][] = "专题 {$id} 生成失败";
            }
        }

        // 专题列表始终刷新（条目数量/排序随变更而变）
        if ($this->generateTopicList()) {
            $result['ok']++;
        } else {
            $result['fail']++;
            $result['errors'][] = '专题列表刷新失败';
        }

        return $result;
    }

    /**
     * 留言板增量更新（留言审核/回复/删除时调用）
     * @param string $action publish|edit|delete|draft
     * @return array ['ok' => int, 'fail' => int, 'errors' => []]
     */
    public function refreshGuestbook($action = 'publish')
    {
        if (!html_static_auto_enabled()) {
            return ['ok' => 0, 'fail' => 0, 'errors' => []];
        }
        if ($this->generateGuestbook()) {
            return ['ok' => 1, 'fail' => 0, 'errors' => []];
        }
        return ['ok' => 0, 'fail' => 1, 'errors' => ['留言板生成失败']];
    }

    /**
     * 自定义模型内容增量更新（内容新增/编辑/删除时调用）
     *
     * @param mixed  $key    ['name'=>string,'id'=>int]，亦兼容纯 name 字符串
     * @param string $action publish|edit|delete|draft
     * @return array ['ok' => int, 'fail' => int, 'errors' => []]
     */
    public function refreshModel($key, $action = 'publish')
    {
        if (!html_static_auto_enabled()) {
            return ['ok' => 0, 'fail' => 0, 'errors' => []];
        }

        $name = '';
        $id   = 0;
        if (is_array($key)) {
            $name = strtolower(trim((string)($key['name'] ?? '')));
            $id   = (int)($key['id'] ?? 0);
        } else {
            $name = strtolower(trim((string)$key));
        }
        $result = ['ok' => 0, 'fail' => 0, 'errors' => []];
        if ($name === '' || $this->modelEntry($name) === null) {
            return $result;
        }

        if ($action === 'delete' || $action === 'draft') {
            $this->deleteModelFile($name, $id);
        } else {
            if ($id <= 0) {
                return $result;
            }
            if ($this->generateModelDetail($name, $id)) {
                $result['ok']++;
            } else {
                $result['fail']++;
                $result['errors'][] = "模型 {$name} #{$id} 生成失败";
            }
        }

        // 列表页始终刷新（条目数量/排序随变更而变）
        $this->mergeResult($result, $this->generateModelList($name));

        return $result;
    }

    /**
     * 按模型全量重建详情静态页（能力开关或主体维度变更后调用）
     *
     * 现有 refreshModel() 在传入 id 小于等于 0 时直接返回，只重建单条详情与模型列表页，
     * 不会批量重建该模型的历史详情；因此关闭「允许评论」或调整评论主体维度后，
     * 已生成的 .html 仍会残留旧评论区。本方法遍历该模型全部已发布记录逐条重建，
     * 再刷新其列表页，把刷新粒度补齐到「按模型全量」。
     *
     * 与 refreshModel() 同样受 html_static_enable / html_static_auto 双重开关约束，
     * 未开启静态化时直接返回空结果（规则内置，避免后续开启静态化时漏刷）。
     *
     * @param string $name 模型标识
     * @return array ['ok' => int, 'fail' => int, 'errors' => []]
     */
    public function refreshModelAll($name)
    {
        $result = ['ok' => 0, 'fail' => 0, 'errors' => []];
        if (!html_static_auto_enabled()) {
            return $result;
        }

        $name  = strtolower(trim((string)$name));
        $entry = ($name === '') ? null : $this->modelEntry($name);
        if ($entry === null) {
            return $result;
        }

        $model = $entry['model'];
        $where = $model->hasColumn('status') ? 'status = 1' : '1=1';
        $rows  = $model->findAll($where, [], 'id ASC');
        if (is_array($rows)) {
            foreach ($rows as $row) {
                $id = (int)($row['id'] ?? 0);
                if ($id <= 0) {
                    continue;
                }
                if ($this->generateModelDetail($name, $id)) {
                    $result['ok']++;
                } else {
                    $result['fail']++;
                    $result['errors'][] = "模型 {$name} #{$id} 生成失败";
                }
            }
        }

        $this->mergeResult($result, $this->generateModelList($name));

        return $result;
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
            "SELECT * FROM " . $this->db->table('categories') . " WHERE id = ? AND status = 1"
                . " AND (is_visible IS NULL OR is_visible = 1)",
            [$catId]
        );
        if (!$cat) {
            $result['errors'][] = "栏目 {$catId} 不存在或已禁用";
            return $result;
        }

        // 转向栏目（外链/文件/邮件/站内跳转）不生成静态页，避免产出重复内容
        if (function_exists('category_link_target') && category_link_target($cat) !== '') {
            return $result;
        }

        // 1. 计算该栏目下文章总数，决定分页数
        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM " . $this->db->table('articles') . " WHERE category_id = ? AND status = 1",
            [$catId]
        );
        $pageSize = max(1, (int)site_config('list_page_size', 15));
        $totalPages = max(1, (int)ceil($total / $pageSize));

        // 2. 取栏目规范访问别名（不可承载时为空串）
        $alias = $this->categoryAlias($cat);

        // 3. 逐页生成：legacy 形式 + 别名形式各一份
        for ($page = 1; $page <= $totalPages; $page++) {
            // 3.1 legacy：/list/{id}、/list/{id}?page={page}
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

            // 3.2 别名：/{alias}/、/{alias}/?page={page}
            //     使 /{alias}/?page=N 可由重写规则命中 static/html/{alias}/page-N.html
            if ($alias !== '') {
                $aFile = $page === 1
                    ? $this->baseDir . '/' . $alias . '/index.html'
                    : $this->baseDir . '/' . $alias . '/page-' . $page . '.html';

                $aUri = $page === 1
                    ? '/' . $alias . '/'
                    : '/' . $alias . '/?page=' . $page;

                if ($this->captureToFile($aUri, 'List', 'index', ['id' => $catId, 'page' => $page], $aFile)) {
                    $result['ok']++;
                } else {
                    $result['fail']++;
                    $result['errors'][] = "栏目 {$catId} 别名页 第 {$page} 页生成失败";
                }
            }
        }

        // 4. 清理多余的历史分页文件（如果文章减少导致总页数下降）
        $this->cleanupExtraPages($catId, $totalPages, $alias);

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
        // 必须一并取 category_id：产物路径由所属栏目别名决定（{alias}/{id}.html）
        $exists = $this->db->fetch(
            "SELECT status, category_id FROM " . $this->db->table('articles') . " WHERE id = ?",
            [$articleId]
        );
        if (!$exists || (int)$exists['status'] !== 1) {
            return false;
        }
        // 产物落在栏目别名目录：/{栏目别名}/{id}.html，与前台规范地址一致；
        // 栏目无可承载别名（空/非法/与模型基址同名）时回退 article/{id}.html，保持旧站行为
        $catId = (int)($exists['category_id'] ?? 0);
        $alias = $this->articleCategoryAlias($catId);
        if ($alias !== '') {
            $file = $this->baseDir . '/' . $alias . '/' . $articleId . '.html';
            return $this->captureToFile('/' . $alias . '/' . $articleId . '.html', 'Article', 'index', ['id' => $articleId], $file);
        }
        $file = $this->baseDir . '/article/' . $articleId . '.html';
        return $this->captureToFile('/article/' . $articleId, 'Article', 'index', ['id' => $articleId], $file);
    }

    /**
     * 删除单篇文章静态文件（别名目录与旧 article 目录一并清理）
     * @param int    $articleId
     * @param string $alias 文章所属栏目别名（为空时只清旧目录）
     */
    public function deleteArticleFile($articleId, $alias = '')
    {
        @unlink($this->baseDir . '/article/' . $articleId . '.html');
        $alias = trim((string)$alias);
        if ($alias !== '' && preg_match('/^[A-Za-z0-9_-]+$/', $alias)) {
            @unlink($this->baseDir . '/' . $alias . '/' . $articleId . '.html');
        }
    }

    /**
     * 按栏目重建文章静态页（栏目改名后旧别名目录被整目录删除，文章产物需在新目录下重建）
     *
     * 单次重建有上限：改名发生在后台保存请求里，大栏目一次全量重建会顶到请求超时。
     * 超出上限的文章在补齐前由动态渲染兜底（URL 不变，只是慢），可稍后一键生成。
     *
     * @param int $catId 栏目 ID
     * @param int $limit 单次最多重建篇数
     * @return array ['ok'=>int,'fail'=>int,'errors'=>[]]
     */
    private function regenerateCategoryArticles($catId, $limit = 300)
    {
        $result = ['ok' => 0, 'fail' => 0, 'errors' => []];
        $catId  = (int)$catId;
        $limit  = max(1, (int)$limit);
        if ($catId <= 0) {
            return $result;
        }

        $rows = $this->db->fetchAll(
            'SELECT id FROM ' . $this->db->table('articles') . ' WHERE category_id = ? AND status = 1 ORDER BY id ASC',
            [$catId]
        );
        $total = count($rows);
        foreach (array_slice($rows, 0, $limit) as $row) {
            $aid = (int)$row['id'];
            if ($this->generateArticle($aid)) {
                $result['ok']++;
            } else {
                $result['fail']++;
                $result['errors'][] = "文章 {$aid} 生成失败";
            }
        }
        if ($total > $limit) {
            $result['errors'][] = "栏目 {$catId} 共有 {$total} 篇文章，本次仅重建前 {$limit} 篇，其余请用「静态 HTML 管理 → 一键生成」补齐";
        }

        return $result;
    }

    /**
     * 取文章所属栏目的可承载别名（不可承载返回空串）
     * @param int $catId
     * @return string
     */
    private function articleCategoryAlias($catId)
    {
        if ($catId <= 0) {
            return '';
        }
        $cat = $this->db->fetch(
            'SELECT * FROM ' . $this->db->table('categories') . ' WHERE id = ?',
            [$catId]
        );
        return $cat ? $this->categoryAlias($cat) : '';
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
        // 规范访问地址为 /page/{alias}.html，与 page_url() 输出保持一致
        return $this->captureToFile('/page/' . $alias . '.html', 'Page', 'show', ['alias' => $alias], $file);
    }

    /**
     * 生成专题列表静态文件
     * @return bool
     */
    public function generateTopicList()
    {
        return $this->captureToFile('/topic/', 'Topic', 'index', [], $this->baseDir . '/topic/index.html');
    }

    /**
     * 生成单个专题详情静态文件
     * @param int $topicId 专题 ID
     * @return bool
     */
    public function generateTopic($topicId)
    {
        $topicId = (int)$topicId;
        if ($topicId <= 0) {
            return false;
        }
        $row = $this->db->fetch(
            "SELECT id, alias FROM " . $this->db->table('topics') . " WHERE id = ? AND status = 1",
            [$topicId]
        );
        if (!$row) {
            return false;
        }
        $alias = isset($row['alias']) ? (string)$row['alias'] : '';
        // 防御：别名不应包含路径分隔符或目录跳转
        $alias = str_replace(['/', '\\', '..'], '', $alias);

        if ($alias !== '') {
            // 规范地址 /topic/{alias}/，与 topic_url() 输出保持一致
            return $this->captureToFile(
                '/topic/' . $alias . '/',
                'Topic',
                'show',
                ['alias' => $alias],
                $this->baseDir . '/topic/' . $alias . '.html'
            );
        }
        // 无别名：回退到 /topic/{id}
        return $this->captureToFile(
            '/topic/' . $topicId,
            'Topic',
            'show',
            ['id' => $topicId],
            $this->baseDir . '/topic/' . $topicId . '.html'
        );
    }

    /**
     * 删除单条专题静态文件（别名文件与 ID 文件各尝试一次）
     * @param int    $topicId
     * @param string $alias
     */
    public function deleteTopicFile($topicId, $alias = '')
    {
        $this->removeTopicFile((int)$topicId, (string)$alias);
    }

    /**
     * 生成留言板静态文件
     * @return bool
     */
    public function generateGuestbook()
    {
        // 全部分类均「仅登录会员可留言」时不做静态化：表单显隐必须按访客会话判断，
        // 静态骨架无法同时还原游客与会员两种视图，故清理既有产物并回落动态渲染。
        // 返回 true 表示已按策略处理，避免上层误判为失败。
        if ($this->guestbookFormMemberOnly()) {
            @unlink($this->baseDir . '/guestbook.html');
            return true;
        }
        return $this->captureToFile('/guestbook.html', 'Guestbook', 'index', [], $this->baseDir . '/guestbook.html');
    }

    /**
     * 留言板是否处于「全部分类均仅登录会员可留言」
     *
     * 旧库未补 member_only 列时按「非受限」处理，行为与改造前一致。
     * @return bool
     */
    private function guestbookFormMemberOnly()
    {
        try {
            $rows = $this->db->fetchAll(
                'SELECT member_only FROM ' . $this->db->table('guestbook_category') . ' WHERE status = 1'
            );
        } catch (\Throwable $e) {
            return false;
        }
        if (empty($rows)) {
            return false;
        }
        foreach ($rows as $row) {
            if (empty($row['member_only'])) {
                return false;
            }
        }
        return true;
    }

    /**
     * 生成自定义模型的列表静态文件（含所有分页）
     * @param string $name 模型标识
     * @return array ['ok' => int, 'fail' => int, 'errors' => []]
     */
    public function generateModelList($name)
    {
        $result = ['ok' => 0, 'fail' => 0, 'errors' => []];
        $entry = $this->modelEntry($name);
        if ($entry === null) {
            return $result;
        }

        $model   = $entry['model'];
        $base    = $entry['base']; // 形如 /product
        $perPage = $this->modelPerPage($entry['def']);

        $where = $model->hasColumn('status') ? 'status = 1' : '1=1';
        $total = (int)$model->count($where, []);
        $totalPages = max(1, (int)ceil($total / $perPage));

        for ($page = 1; $page <= $totalPages; $page++) {
            if ($page === 1) {
                $file = $this->baseDir . $base . '/index.html';
                $uri  = $base . '/';
                $params = ['name' => $entry['name']];
            } else {
                $file = $this->baseDir . $base . '/page-' . $page . '.html';
                $uri  = $base . '/page-' . $page . '/';
                $params = ['name' => $entry['name'], 'page' => $page];
            }

            if ($this->captureToFile($uri, 'Content', 'index', $params, $file)) {
                $result['ok']++;
            } else {
                $result['fail']++;
                $result['errors'][] = "模型 {$entry['name']} 第 {$page} 页生成失败";
            }
        }

        $this->cleanupExtraModelPages($entry['name'], $totalPages);

        return $result;
    }

    /**
     * 生成自定义模型单条记录的详情静态文件
     * @param string $name 模型标识
     * @param int    $id   记录 ID
     * @return bool
     */
    public function generateModelDetail($name, $id)
    {
        $id = (int)$id;
        if ($id <= 0) {
            return false;
        }
        $entry = $this->modelEntry($name);
        if ($entry === null) {
            return false;
        }

        $model = $entry['model'];
        $row = $model->find($id);
        if (!is_array($row)) {
            return false;
        }

        // 该记录的所属栏目处于「受限启用」状态时，详情页不做静态化：
        // 逐字段与人群受限必须按访客会话渲染，静态文件无法用同一份骨架还原多种视图；
        // 故清理既有产物并回落动态渲染（列表页仍照常静态化：列表不含受限正文）。
        if ($this->modelDetailStaticBlocked($entry, $row)) {
            $this->deleteModelFile($name, $id);
            return true;
        }
        // 仅已发布记录生成静态页；草稿/隐藏不渲染（避免触发前台 404 exit）
        if ($model->hasColumn('status') && isset($row['status']) && (int)$row['status'] !== 1) {
            return false;
        }
        return $this->captureToFile(
            $entry['base'] . '/' . $id . '.html',
            'Content',
            'show',
            ['name' => $entry['name'], 'id' => $id],
            $this->baseDir . $entry['base'] . '/' . $id . '.html'
        );
    }

    /**
     * 删除自定义模型单条记录的详情静态文件
     * @param string $name
     * @param int    $id
     */
    public function deleteModelFile($name, $id)
    {
        $entry = $this->modelEntry($name);
        if ($entry === null) {
            return;
        }
        $id = (int)$id;
        if ($id <= 0) {
            return;
        }
        @unlink($this->baseDir . $entry['base'] . '/' . $id . '.html');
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

        // 防御性注册：本方法在后台进程内渲染前台模板，必须确保内容模型标签已注册，
        // 否则 View 会把未注册块标签的标签体原样输出（模型栏目静态页只剩 [field:all]）。
        if (class_exists('\\qbcms\\Core\\DynamicContentTag')) {
            \qbcms\Core\DynamicContentTag::register();
        }
        // 市场标签同理：静态生成「市场」栏目时须已注册，否则标签体被原样输出
        if (class_exists('\\qbcms\\Core\\MarketTag')) {
            \qbcms\Core\MarketTag::register();
        }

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
            // ob_get_clean 在未开启缓冲时返回 false，需兜底
            $buffered = ob_get_clean();
            $html = $buffered === false ? '' : $buffered;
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
     * 自定义模型清单（仅启用、非系统内置、url 基址可独立承载者）
     *
     * 返回结构：name => ['name'=>string, 'def'=>array, 'model'=>DynamicModel, 'base'=>'/product']
     *
     * 排除规则：
     *  - 系统内置模型（article/page/topic）走各自的专用生成方法；
     *  - url_mode=category 的模型由栏目别名承载，不生成独立静态目录；
     *  - url 基址以 /content/ 开头（模型不可用/停用）者退化为动态，不生成。
     *
     * @return array
     */
    private function staticModels()
    {
        static $cache = null;
        if ($cache !== null) {
            return $cache;
        }
        $out = [];
        try {
            $registry = ModelRegistry::instance();
            foreach ($registry->all(true) as $name => $def) {
                if (!empty($def['is_system'])) {
                    continue;
                }
                $opts = (isset($def['options']) && is_array($def['options'])) ? $def['options'] : [];
                $mode = isset($opts['url_mode']) ? strtolower(trim((string)$opts['url_mode'])) : 'prefix';
                if ($mode === 'category') {
                    continue;
                }
                try {
                    $model = DynamicModel::of($name, $registry);
                } catch (\Throwable $e) {
                    continue;
                }
                if (!$model->hasColumn('id')) {
                    continue;
                }
                $base = model_url_base($name);
                if (!is_string($base) || $base === '' || strpos($base, '/content/') === 0) {
                    continue;
                }
                $base = rtrim($base, '/');
                if ($base === '') {
                    continue;
                }
                $out[$name] = [
                    'name'  => (string)$name,
                    'def'   => $def,
                    'model' => $model,
                    'base'  => $base,
                ];
            }
        } catch (\Throwable $e) {
            // 注册表异常时降级为空清单，避免影响其它生成流程
        }
        $cache = $out;
        return $cache;
    }

    /**
     * 单个自定义模型条目
     * @param string $name
     * @return array|null
     */
    /**
     * 该记录的详情页是否禁止静态化（按所属栏目的受限字段策略判定）
     *
     * 判定与前台渲染同口径：栏目「仅会员可读」开关（categoryReadLimited）与受限字段策略
     * （categoryRestrictEnabled）任一要求按访客会话区分内容时，静态文件无法用同一份骨架还原多种视图，
     * 故阻断详情静态化并回落动态渲染。
     * 栏目策略为 off 且未开启会员可读时不阻断；on 时阻断；inherit 时看模型是否声明受限字段。
     * 模型无栏目归属列时按「无栏目」处理（等价于 inherit）。
     *
     * @param array $entry modelEntry() 的返回值
     * @param array $row   待生成的内容记录
     * @return bool
     */
    private function modelDetailStaticBlocked(array $entry, array $row = [])
    {
        $def      = (isset($entry['def']) && is_array($entry['def'])) ? $entry['def'] : [];
        $options  = (isset($def['options']) && is_array($def['options'])) ? $def['options'] : [];
        $model    = isset($entry['model']) ? $entry['model'] : null;
        $category = null;
        if ($model !== null && method_exists($model, 'hasColumn') && $model->hasColumn('category_id')) {
            $category = ContentCapabilities::categoryRow((int)($row['category_id'] ?? 0));
        }
        // categoryReadLimited(null) 恒为 false，故无栏目归属时仍按模型声明（inherit）判定，与既有口径一致
        return ContentCapabilities::categoryRestrictEnabled($category, $options)
            || ContentCapabilities::categoryReadLimited($category);
    }

    private function modelEntry($name)
    {
        $name = strtolower(trim((string)$name));
        if ($name === '') {
            return null;
        }
        $all = $this->staticModels();
        return isset($all[$name]) ? $all[$name] : null;
    }

    /**
     * 模型列表每页条数（与 ContentController::PER_PAGE 口径一致：options.per_page 优先，否则 20）
     * @param array $def
     * @return int
     */
    private function modelPerPage($def)
    {
        $perPage = 20;
        if (!empty($def['options']['per_page'])) {
            $val = (int)$def['options']['per_page'];
            if ($val >= 1 && $val <= 100) {
                $perPage = $val;
            }
        }
        return $perPage;
    }

    /**
     * 合并生成结果为累计计数
     */
    private function mergeResult(array &$result, array $r)
    {
        if (!isset($r['ok'])) {
            return;
        }
        $result['ok']   += (int)$r['ok'];
        $result['fail'] += (int)($r['fail'] ?? 0);
        if (!empty($r['errors'])) {
            $result['errors'] = array_merge($result['errors'], $r['errors']);
        }
    }

    /**
     * 删除单页静态文件（按别名）
     * @param string $alias
     */
    private function removePageFile($alias)
    {
        $alias = trim((string)$alias);
        if ($alias === '') {
            return;
        }
        $alias = str_replace(['/', '\\', '..'], '', $alias);
        @unlink($this->baseDir . '/page/' . $alias . '.html');
    }

    /**
     * 删除专题静态文件（别名文件与 ID 文件各尝试一次）
     * @param int    $topicId
     * @param string $alias
     */
    private function removeTopicFile($topicId, $alias = '')
    {
        $alias = trim((string)$alias);
        if ($alias !== '') {
            $alias = str_replace(['/', '\\', '..'], '', $alias);
            @unlink($this->baseDir . '/topic/' . $alias . '.html');
        }
        if ((int)$topicId > 0) {
            @unlink($this->baseDir . '/topic/' . (int)$topicId . '.html');
        }
    }

    /**
     * 栏目规范访问别名（可承载 /{alias}/ 静态目录时返回别名，否则返回空串）
     *
     * 排除规则：
     *  - 别名空或含 [A-Za-z0-9_-] 之外的字符（防路径穿越与非法目录名）；
     *  - 栏目绑定非 article 的自定义模型：其规范地址由模型基址承载，不生成别名目录；
     *  - 别名与自定义模型静态基址（如 /product、/job）同名：避免互相覆盖。
     *
     * @param array $cat categories 表整行
     * @return string
     */
    private function categoryAlias($cat)
    {
        $alias = isset($cat['alias']) ? trim((string)$cat['alias']) : '';
        if ($alias === '' || !preg_match('/^[A-Za-z0-9_-]+$/', $alias)) {
            return '';
        }
        $model = isset($cat['model']) ? trim((string)$cat['model']) : '';
        // 文章栏目与友链栏目可按别名生成静态目录（友链是入口型展示页，同样落在 /{别名}/index.html）；
        // 单页/专题/留言仍走各自固定地址，不在此生成别名目录
        if ($model !== '' && $model !== 'article' && $model !== 'link') {
            return '';
        }
        foreach ($this->staticModels() as $entry) {
            $base = isset($entry['base']) ? trim((string)$entry['base'], '/') : '';
            if ($base !== '' && strcasecmp($base, $alias) === 0) {
                return '';
            }
        }
        return $alias;
    }

    /**
     * 清理栏目多余的分页文件（legacy list/{id}_p{n}.html 与别名 {alias}/page-{n}.html）
     * @param int    $catId
     * @param int    $keepPages
     * @param string $alias 栏目别名（为空则跳过别名目录清理）
     */
    private function cleanupExtraPages($catId, $keepPages, $alias = '')
    {
        $dir = $this->baseDir . '/list';
        if (is_dir($dir)) {
            $pattern = $dir . '/' . $catId . '_p*.html';
            foreach (glob($pattern) ?: [] as $file) {
                if (preg_match('/_p(\d+)\.html$/', basename($file), $m)) {
                    if ((int)$m[1] > $keepPages) {
                        @unlink($file);
                    }
                }
            }
        }

        // 别名目录下的历史分页同样按 keepPages 收敛
        $alias = trim((string)$alias);
        if ($alias === '' || !is_dir($this->baseDir . '/' . $alias)) {
            return;
        }
        foreach (glob($this->baseDir . '/' . $alias . '/page-*.html') ?: [] as $file) {
            if (preg_match('/page-(\d+)\.html$/', basename($file), $m)) {
                if ((int)$m[1] > (int)$keepPages) {
                    @unlink($file);
                }
            }
        }
    }

    /**
     * 清理自定义模型多余的分页文件（page-{n}.html）
     */
    private function cleanupExtraModelPages($name, $keepPages)
    {
        $entry = $this->modelEntry($name);
        if ($entry === null) {
            return;
        }
        $dir = $this->baseDir . $entry['base'];
        if (!is_dir($dir)) {
            return;
        }
        foreach (glob($dir . '/page-*.html') ?: [] as $file) {
            if (preg_match('/page-(\d+)\.html$/', basename($file), $m)) {
                if ((int)$m[1] > (int)$keepPages) {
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