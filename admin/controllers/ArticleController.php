<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * 文章管理控制器
 * 文章 CRUD，集成 KindEditor 编辑器
 */
class ArticleController extends Controller
{
public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * SEC-03：写操作要求精确的 article 权限
     *
     * 入口层 checkAdminPermission() 允许 article_audit 等子权限进入本控制器，
     * 但删除、批量操作、新建、编辑必须持有 article 本身，避免子权限越权改写内容。
     */
    private function requireWritePerm() {
        if (!$this->hasPermission('article')) {
            redirect(admin_url('Dashboard'));
        }
    }

    /**
     * 文章列表（分页 + 栏目筛选）
     */
    public function index() {
        $articleModel = $this->model('Article');
        $categoryModel = $this->model('Category');
        $likeModel = $this->model('ArticleLike');
        $favModel = $this->model('ArticleFavorite');

$page = (int)input('page', 1, 'get');
        $cid  = (int)input('cid', 0, 'get');
        $keyword = input('keyword', '', 'get');
        // 专题筛选：专题管理页「专题文章」链接带 topic_id 进入，只看该专题下的文章
        $topicId = (int)input('topic_id', 0, 'get');

        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('article'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('article');
        }

$result = $articleModel->getListWithCategory($page, $pageSize, $cid, $keyword, $topicId);

        // 批量获取点赞数、收藏数
        $articleIds = array_column($result['list'], 'id');
        $likeCounts = [];
        $favCounts = [];
        if (!empty($articleIds)) {
            $likeCounts = $likeModel->getLikeCountsByArticleIds($articleIds);
            $favCounts = $favModel->getFavoriteCountsByArticleIds($articleIds);
        }
        foreach ($result['list'] as &$row) {
            $aid = (int)$row['id'];
            $row['like_count'] = $likeCounts[$aid] ?? 0;
            $row['favorite_count'] = $favCounts[$aid] ?? 0;
        }
        unset($row);

// 后台维护口径：导航隐藏（is_visible=0）的栏目仍需可选中；前台仅导航不显示，内容照常可访问
        $tree = $categoryModel->getTreeByModel('article', 0, 0, false);

        // 当前筛选的专题（专题管理页跳转而来时用于页面提示与重置）
        $currentTopic = null;
        if ($topicId > 0) {
            $currentTopic = $this->model('Topic')->findById($topicId);
            if (!$currentTopic) {
                $topicId = 0;
            }
        }

        $this->adminDisplay('article_index', [
            'list'        => $result['list'],
            'total'       => $result['total'],
            'totalPages'  => $result['totalPages'],
            'page'        => $result['page'],
            'pageSize'    => $result['pageSize'],
            'cid'         => $cid,
            'keyword'     => $keyword,
            'topicId'     => $topicId,
            'currentTopic' => $currentTopic,
            'tree'        => $tree,
            'admin'       => $this->getAdmin(),
        ]);
    }

    /**
     * 发表文章
     */
public function create() {
        $this->requireWritePerm();
        $categoryModel = $this->model('Category');

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->store(0);
        }

        // 后台维护口径：导航隐藏（is_visible=0）的栏目仍需可选中；前台仅导航不显示，内容照常可访问
        $tree = $categoryModel->getTreeByModel('article', 0, 0, false);
        $cid = (int)input('cid', 0, 'get');

        $topicModel = $this->model('Topic');
        $topics = $topicModel->getActiveList();

        $admin = $this->getAdmin();
        $defaultArticle = [
            'author' => $admin['username'] ?? '',
            'source' => '本站',
        ];

        $this->adminDisplay('article_form', [
            'action'    => 'create',
            'article'   => $defaultArticle,
            'tree'      => $tree,
            'cid'       => $cid,
            'topics'    => $topics,
            'tagNames'  => '',
            'admin'     => $admin,
        ]);
    }

    /**
     * 编辑文章
     */
public function edit() {
        $this->requireWritePerm();
        $articleModel = $this->model('Article');
        $categoryModel = $this->model('Category');
        $id = (int)input('id', 0, 'get');

        if ($id <= 0) {
            redirect(admin_url('Article'));
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $this->store($id);
        }

        $article = $articleModel->findById($id);
        if (!$article) {
            redirect(admin_url('Article'));
        }

        // 后台维护口径：导航隐藏（is_visible=0）的栏目仍需可选中；前台仅导航不显示，内容照常可访问
        $tree = $categoryModel->getTreeByModel('article', 0, 0, false);

        $topicModel = $this->model('Topic');
        $topics = $topicModel->getActiveList();

        $articleTagModel = $this->model('ArticleTag');
        $tagNames = $articleTagModel->getTagNamesByArticle($id);

        $this->adminDisplay('article_form', [
            'action'    => 'edit',
            'article'   => $article,
            'tree'      => $tree,
            'cid'       => (int)$article['category_id'],
            'topics'    => $topics,
            'tagNames'  => implode(', ', $tagNames),
            'admin'     => $this->getAdmin(),
        ]);
    }

    /**
     * 批量删除文章
     */
public function batchDelete() {
        $this->requireWritePerm();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Article'));
        }

        $idsStr = input('ids', '', 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect(admin_url('Article') . '&error=' . urlencode('未选择任何文章'));
        }

        $articleModel = $this->model('Article');
        $recycleModel = $this->model('Recycle');
        $articleTagModel = $this->model('ArticleTag');
        $admin = $this->getAdmin();
        $count = 0;

        foreach ($ids as $id) {
            $article = $articleModel->findById($id);
            if ($article) {
                $recycleModel->recycle('article', $article, $admin['id'], $admin['username']);
                hook('article.before_delete', $id, $article);
                $articleTagModel->deleteByArticle($id);
                $articleModel->deleteById($id);
                hook('article.after_delete', $id, $article);
Log::record('article', 'delete', $id, $article['title'] ?? '');
                $count++;

                if (html_static_auto_enabled()) {
                    $sh = new \qbcms\Core\StaticHtml();
                    // 记录已删除，栏目必须在出库前透传，否则别名目录里的旧产物清不掉
                    $sh->refreshArticle($id, 'delete', ['category_id' => (int)($article['category_id'] ?? 0)]);
                }
            }
        }

        // 文章变化会影响首页/栏目页模板缓存，必须同步清除
        $this->clearTplCache();

        redirect(admin_url('Article') . '&deleted=' . $count);
    }

    /**
     * 批量修改文章状态
     */
public function batchStatus() {
        $this->requireWritePerm();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Article'));
        }

        $idsStr = input('ids', '', 'post');
        $status = (int)input('status', 1, 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect(admin_url('Article') . '&error=' . urlencode('未选择任何文章'));
        }

        $articleModel = $this->model('Article');
        foreach ($ids as $id) {
            $articleModel->updateById($id, ['status' => $status]);
            Log::record('article', 'status', $id, '状态改为 ' . $status);

            if (html_static_auto_enabled()) {
                $sh = new \qbcms\Core\StaticHtml();
                $sh->refreshArticle($id, $status == 1 ? 'publish' : 'draft');
            }
        }

// 状态变化会影响首页/栏目页模板缓存，必须同步清除
        $this->clearTplCache();

        redirect(admin_url('Article') . '&saved=' . count($ids));
    }

    /**
     * 切换单篇文章的显示状态（1 ↔ 0）
     *
     * 供列表「状态」列的一体化按钮使用：按钮文字即当前状态，点击即切换。
     * 写权限、日志、静态刷新与批量 batchStatus() 同一套口径，只改一条；
     * 回跳时保留列表当前的栏目 / 专题 / 关键词 / 页码筛选。
     */
    public function articleStatus() {
        $this->requireWritePerm();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Article'));
        }

        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            $id = (int)input('id', 0, 'get');
        }

        // 回跳参数：仅保留有效筛选，避免把空条件拼进地址
        $back = [];
        $cid     = (int)input('cid', 0, 'post');
        $topicId = (int)input('topic_id', 0, 'post');
        $keyword = trim((string)input('keyword', '', 'post'));
        $page    = (int)input('page', 1, 'post');
        if ($cid > 0) { $back['cid'] = $cid; }
        if ($topicId > 0) { $back['topic_id'] = $topicId; }
        if ($keyword !== '') { $back['keyword'] = $keyword; }
        if ($page > 1) { $back['page'] = $page; }
        $backUrl = admin_url('Article', 'index', $back);

        $articleModel = $this->model('Article');
        $article = $id > 0 ? $articleModel->findById($id, 'id,status') : null;
        if (!$article) {
            redirect($backUrl . '&error=' . urlencode('文章不存在'));
        }

        $newStatus = ((int)$article['status'] === 1) ? 0 : 1;
        $articleModel->updateById($id, ['status' => $newStatus]);
        Log::record('article', 'status', $id, '状态改为 ' . $newStatus);

        if (html_static_auto_enabled()) {
            $sh = new \qbcms\Core\StaticHtml();
            $sh->refreshArticle($id, $newStatus == 1 ? 'publish' : 'draft');
        }

        // 状态变化会影响首页/栏目页模板缓存，必须同步清除
        $this->clearTplCache();

        redirect($backUrl . '&saved=1');
    }

    /**
     * 批量设置/取消文章置顶或推荐
     * 通过 flag 指定字段（is_top / is_recommend），value 0=取消 1=设置
     */
public function batchFlag() {
        $this->requireWritePerm();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Article'));
        }

        $idsStr = input('ids', '', 'post');
        $flag   = input('flag', '', 'post');
        $value  = (int)input('value', 0, 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect(admin_url('Article') . '&error=' . urlencode('未选择任何文章'));
        }

        // 字段白名单
        if (!in_array($flag, ['is_top', 'is_recommend'], true)) {
            redirect(admin_url('Article') . '&error=' . urlencode('无效的操作类型'));
        }
        $value = $value ? 1 : 0;

        $articleModel = $this->model('Article');
        $flagLabel = $flag === 'is_top' ? '置顶' : '推荐';
        foreach ($ids as $id) {
            $article = $articleModel->findById($id, 'id,title,type');
            if (!$article) continue;

            // 同步 type 兼容字段（1=置顶位，2=推荐位）：只改当前 flag 对应位，保留另一属性位
            $currentType = (int)$article['type'];
            if ($flag === 'is_top') {
                $type = $value ? ($currentType | 1) : ($currentType & ~1);
            } else {
                $type = $value ? ($currentType | 2) : ($currentType & ~2);
            }

            $articleModel->updateById($id, [$flag => $value, 'type' => $type]);
            Log::record('article', 'flag', $id, ($value ? '设置' : '取消') . $flagLabel);

            if (html_static_auto_enabled()) {
                $sh = new \qbcms\Core\StaticHtml();
                $sh->refreshArticle($id, 'edit');
            }
        }

        // 属性变化会影响首页/栏目页模板缓存，必须同步清除
        $this->clearTplCache();

        redirect(admin_url('Article') . '&saved=' . count($ids));
    }

/**
     * 批量移动文章到指定栏目
     * 用于把同一栏目下的部分或全部文章一次性迁移到另一文章栏目，避免逐条编辑
     */
    public function batchMove() {
        $this->requireWritePerm();
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Article'));
        }

        $idsStr    = input('ids', '', 'post');
        $targetCid = (int)input('target_cid', 0, 'post');
        $ids = array_filter(array_map('intval', explode(',', $idsStr)));
        if (empty($ids)) {
            redirect(admin_url('Article') . '&error=' . urlencode('未选择任何文章'));
        }
        if ($targetCid <= 0) {
            redirect(admin_url('Article') . '&error=' . urlencode('请选择目标栏目'));
        }

        // 目标栏目校验：必须存在且为文章类型栏目（与单篇编辑的归属校验口径一致）
        $catRow = $this->model('Category')->findById($targetCid);
        if (!$catRow || strtolower((string)($catRow['model'] ?? 'article')) !== 'article') {
            redirect(admin_url('Article') . '&error=' . urlencode('所选目标栏目不是文章类型栏目'));
        }

        $articleModel = $this->model('Article');
        $targetName = (string)($catRow['name'] ?? ('#' . $targetCid));
        $staticAuto = html_static_auto_enabled();
        $moved = 0;
        $skipped = 0;

        foreach ($ids as $id) {
            $article = $articleModel->findById($id, 'id,title,category_id');
            // 文章不存在或已在目标栏目：跳过，不计入移动数
            if (!$article || (int)$article['category_id'] === $targetCid) {
                $skipped++;
                continue;
            }

            $articleModel->updateById($id, [
                'category_id' => $targetCid,
                'update_time' => time(),
            ]);
            Log::record('article', 'move', $id, '移动到栏目「' . $targetName . '」');

            if ($staticAuto) {
                $sh = new \qbcms\Core\StaticHtml();
                // 换栏目：旧栏目已由 updateById 覆盖，须把旧归属透传，清掉旧别名目录里的旧文件
                $sh->refreshArticle($id, 'edit', [
                    'category_id'     => $targetCid,
                    'old_category_id' => (int)($article['category_id'] ?? 0),
                ]);
            }
            $moved++;
        }

        // 栏目归属变化会影响原栏目页、目标栏目页与首页模板缓存，必须同步清除
        $this->clearTplCache();

        $url = admin_url('Article') . '&moved=' . $moved . $this->hiddenCategoryWarn($catRow);
        if ($skipped > 0) {
            $url .= '&skipped=' . $skipped;
        }
        redirect($url);
    }

    /**
     * 删除文章（先存入回收站再删除）
     */
    public function delete() {
        $this->requireWritePerm();
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Article'));
        }
        $articleModel = $this->model('Article');
        $id = (int)input('id', 0, 'post');

        if ($id <= 0) {
            redirect(admin_url('Article'));
        }

        // 先保存到回收站
        $article = $articleModel->findById($id);
        if ($article) {
            $recycleModel = $this->model('Recycle');
            $admin = $this->getAdmin();
            $recycleModel->recycle('article', $article, $admin['id'], $admin['username']);
        }

        // Action：删除前通知插件（插件可拦截或记录）
        hook('article.before_delete', $id, $article);

        // 清除文章的标签关联（不删除标签本身）
        $articleTagModel = $this->model('ArticleTag');
        $articleTagModel->deleteByArticle($id);

        $articleModel->deleteById($id);
        Log::record('article', 'delete', $id, $article['title'] ?? '');

        // Action：删除完成后通知插件
        hook('article.after_delete', $id, $article);

// 静态 HTML 更新
        if (html_static_auto_enabled()) {
            $sh = new \qbcms\Core\StaticHtml();
            // 记录已删除，栏目必须在出库前透传，否则别名目录里的旧产物清不掉
            $sh->refreshArticle($id, 'delete', ['category_id' => (int)($article['category_id'] ?? 0)]);
        }

        // 文章变化会影响首页/栏目页模板缓存，必须同步清除
        $this->clearTplCache();

        redirect(admin_url('Article') . '&deleted=1');
    }

/**
     * 保存到「导航隐藏」栏目时的提示后缀（只提示，不阻断保存）
     *
     * 隐藏（is_visible=0）只表示该栏目不进前台导航；栏目页、内容详情、搜索与
     * 标签调用照常可用，仅导航与栏目列表中不出现，故这里只做轻提示。
     *
     * @param array|false $catRow 栏目记录
     * @return string 形如 `&warn=xxx`；无需提示时为空串
     */
    private function hiddenCategoryWarn($catRow) {
        if (!is_array($catRow) || !isset($catRow['is_visible']) || (int)$catRow['is_visible'] === 1) {
            return '';
        }
        $name = (string)($catRow['name'] ?? '');
        return '&warn=' . urlencode('所属栏目「' . $name . '」当前为导航隐藏状态：内容前台仍可访问，但不会出现在栏目导航中。');
    }

    /**
     * 保存文章数据
     * @param int $id 0=新建, >0=更新
     */
    private function store($id) {
        $title       = input('title', '', 'post');
        $subtitle    = input('subtitle', '', 'post');
        $categoryId  = (int)input('category_id', 0, 'post');
        $author      = input('author', '', 'post');
        $source      = input('source', '', 'post');
        $keywords    = input('keywords', '', 'post');
        $seoTitle    = input('seo_title', '', 'post');
        $description = input('description', '', 'post');
        $content     = clean_html(input('content', '', 'post'));
        $thumb       = input('thumb', '', 'post');
        $sortOrder   = (int)input('sort_order', 0, 'post');
        $status      = (int)input('status', 1, 'post');
        $type        = (int)input('type', 0, 'post');
        $isTop       = (int)input('is_top', 0, 'post');
        $isRecommend = (int)input('is_recommend', 0, 'post');
        $topicId     = (int)input('topic_id', 0, 'post');
        $memberOnly  = (int)input('member_only', 0, 'post');
        $publishTimeStr = input('publish_time', '', 'post');
        $tagsInput   = input('tags', '', 'post');

        // 置顶/推荐以独立字段为准，兼容旧 type 属性并位运算合并（1=置顶，2=推荐）
        $isTop = $isTop ? 1 : 0;
        $isRecommend = $isRecommend ? 1 : 0;
        $type = ($isTop ? 1 : 0) | ($isRecommend ? 2 : 0);

        // 发布时间：用户可填写格式为 YYYY-MM-DD HH:MM:SS，留空则使用当前时间
        if (!empty($publishTimeStr)) {
            $publishTime = strtotime($publishTimeStr);
            if ($publishTime === false || $publishTime < 0) {
                $publishTime = time();
            }
        } else {
            $publishTime = time();
        }

// 缩略图留空时，自动从正文中提取第一张图片
        if (empty($thumb) && !empty($content)) {
            if (preg_match('/<img[^>]+\bsrc=["\']([^"\']+)["\'][^>]*>/i', $content, $matches)) {
                $thumb = $matches[1];
            }
        }

        // 内容安全：敏感词过滤（后台文章标题/摘要/关键词/来源/正文，记录操作管理员）
        $admin = $this->getAdmin();
        $filterUser = ['id' => $admin['id'], 'name' => $admin['username']];
        $title       = filter_sensitive_words($title,       'admin', $filterUser);
        $subtitle    = filter_sensitive_words($subtitle,    'admin', $filterUser);
        $description = filter_sensitive_words($description, 'admin', $filterUser);
        $keywords    = filter_sensitive_words($keywords,    'admin', $filterUser);
        $source      = filter_sensitive_words($source,      'admin', $filterUser);
        $author      = filter_sensitive_words($author,      'admin', $filterUser);
        $content     = filter_sensitive_words($content,     'admin', $filterUser);

        if (empty($title)) {
            $err = urlencode('文章标题不能为空');
            $url = $id > 0 ? admin_url('Article', 'edit', ['id' => $id]) : admin_url('Article', 'create');
            redirect($url . '&error=' . $err);
        }
        if ($categoryId <= 0) {
            $err = urlencode('请选择栏目');
            $url = $id > 0 ? admin_url('Article', 'edit', ['id' => $id]) : admin_url('Article', 'create');
            redirect($url . '&error=' . $err);
        }
        // 栏目归属校验：文章只能挂到 model=article 的栏目，跨模型提交一律拒绝
        $catRow = $this->model('Category')->findById($categoryId);
        if (!$catRow || strtolower((string)($catRow['model'] ?? 'article')) !== 'article') {
            $err = urlencode('所选栏目不是文章类型栏目');
            $url = $id > 0 ? admin_url('Article', 'edit', ['id' => $id]) : admin_url('Article', 'create');
            redirect($url . '&error=' . $err);
        }

        $data = [
            'title'        => $title,
            'subtitle'     => $subtitle,
            'category_id'  => $categoryId,
            'author'       => $author,
            'source'       => $source,
            'keywords'     => $keywords,
            'seo_title'    => $seoTitle,
            'description'  => $description,
            'content'      => $content,
            'thumb'        => $thumb,
            'sort_order'   => $sortOrder,
            'status'       => $status,
            'type'         => $type,
            'is_top'       => $isTop,
            'is_recommend' => $isRecommend,
            'topic_id'     => $topicId,
            'member_only'  => $memberOnly,
            'publish_time' => $publishTime,
        ];

        // Normalize tags: Chinese commas to English, split, trim, filter
        $tagsInput = str_replace(['，', '、'], ',', $tagsInput);
        $tagNames = array_filter(array_map('trim', explode(',', $tagsInput)));

if ($id > 0) {
            // 换栏目场景：先取原归属，静态刷新据此清理旧栏目别名目录里的旧文件
            $beforeRow     = $this->model('Article')->findById($id, 'id,category_id');
            $oldCategoryId = $beforeRow ? (int)$beforeRow['category_id'] : 0;

            // Filter：编辑前允许插件修改数据
            $data = apply_filter('article.before_edit', $data, $id);

            $data['update_time'] = time();
            $articleModel = $this->model('Article');
            $articleModel->updateById($id, $data);
            // Sync tags
            $articleTagModel = $this->model('ArticleTag');
            $articleTagModel->setTagsForArticle($id, $tagNames);
            Log::record('article', 'edit', $id, $title);

            // Action：编辑完成后通知插件
            hook('article.after_edit', $id, $data);

// 静态 HTML 更新
            if (html_static_auto_enabled()) {
                $sh = new \qbcms\Core\StaticHtml();
                $sh->refreshArticle($id, 'edit', [
                    'category_id'     => $categoryId,
                    'old_category_id' => $oldCategoryId,
                ]);
            }

            // 文章变化会影响首页/栏目页模板缓存，必须同步清除
            $this->clearTplCache();

            redirect(admin_url('Article') . '&saved=1' . $this->hiddenCategoryWarn($catRow));
        } else {
            // Filter：创建前允许插件修改数据
            $data = apply_filter('article.before_create', $data);

            $data['create_time'] = time();
            $data['update_time'] = time();
            $data['hits'] = 0;
            $articleModel = $this->model('Article');
            $newId = $articleModel->insert($data);
            // Sync tags
            $articleTagModel = $this->model('ArticleTag');
            $articleTagModel->setTagsForArticle($newId, $tagNames);
            Log::record('article', 'add', $newId, $title);

            // Action：创建完成后通知插件
            hook('article.after_create', $newId, $data);

            // 静态 HTML 更新（新建文章同样需要生成文章页、栏目页与首页）
            if (html_static_auto_enabled()) {
                $sh = new \qbcms\Core\StaticHtml();
                $sh->refreshArticle($newId, 'publish');
            }

            // 文章变化会影响首页/栏目页模板缓存，必须同步清除
            $this->clearTplCache();

            redirect(admin_url('Article') . '&saved=1' . $this->hiddenCategoryWarn($catRow));
        }
    }
}
