<?php
namespace controller;

use qbcms\Core\Controller;
use qbcms\Core\ModelRegistry;

/**
 * 前台列表页控制器
 * URL: /list-1.html 或 index.php?c=List&a=index&id=1
 */
class ListController extends Controller
{
    public function index() {
        $id = (int)input('id', 0, 'get');
        $alias = input('alias', '', 'get');

        $catModel = $this->model('Category');

        // 优先用别名查找
        if ($id <= 0 && !empty($alias)) {
            $cat = $catModel->find('alias = ? AND status = 1', [$alias]);
            if ($cat) {
                $id = (int)$cat['id'];
            }
        }

        if ($id <= 0) {
            redirect(url('Home'));
        }

        $category = $catModel->findById($id);

        if (!$category) {
            $this->show404();
        }
        if ((int)($category['status'] ?? 1) !== 1) {
            $this->show404();
        }
        if (array_key_exists('is_visible', $category) && (int)$category['is_visible'] !== 1) {
            $this->show404();
        }

        // 通用转向：配置了有效目标时直接 301，不再按模型渲染
        if (isset($category['link_type']) && strtolower(trim((string)$category['link_type'])) !== 'default') {
            $linkTarget = function_exists('category_link_target') ? category_link_target($category) : '';
            if ($linkTarget !== '') {
                header('Location: ' . $linkTarget, true, 301);
                exit;
            }
        }

        // 按栏目绑定的内容模型分派：
        // model 为空或 article 时保持原有文章列表逻辑（存量栏目零变化）；
        // 绑定到其它已注册且启用的模型时，交由动态内容模型控制器渲染该模型的列表。
        $catModelName = isset($category['model']) ? strtolower(trim((string)$category['model'])) : '';

        // 友链栏目：栏目只承载 /link/ 展示页，模板固定 link/list（不读栏目 template 字段），
        // 链接内容取自「友情链接」管理；栏目别名地址即展示页地址，不 301。
        if ($catModelName === 'link') {
            $linkCatModel = $this->model('Category');
            $linkCatName  = (string)($category['name'] ?? '友情链接');
            $linkTarget   = function_exists('category_url') ? category_url($category) : '/link/';
            // 封面图、SEO 与模板统一取自「友情链接页设置」（栏目只负责放哪、叫什么、开不开）
            $linkImage    = trim((string)site_config('link_image', ''));
            $linkDesc     = trim((string)site_config('link_seo_description', ''));
            $linkSeoTitle = trim((string)site_config('link_seo_title', ''));
            $linkKeywords = trim((string)site_config('link_seo_keywords', ''));
            $linkTplName  = trim((string)site_config('link_template', ''));
            if ($linkTplName === '') { $linkTplName = 'link/list'; }
            $linkSiteName = (string)site_config('site_name', '本站');
            $linkHero     = '';
            if ($linkImage !== '') {
                $linkHero = '<div style="position:relative;max-height:320px;overflow:hidden;">'
                    . '<img src="' . e($linkImage) . '" alt="' . e($linkCatName) . '" style="display:block;width:100%;max-height:320px;object-fit:cover;">'
                    . '<div style="position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:0 20px;text-align:center;background:rgba(0,0,0,.35);">'
                    . '<h1 style="margin:0 0 8px;font-size:28px;color:#fff;">' . e($linkCatName) . '</h1>'
                    . ($linkDesc !== '' ? '<p style="margin:0;font-size:14px;color:#fff;opacity:.9;">' . e($linkDesc) . '</p>' : '')
                    . '</div></div>';
            }
            $linkMeta = '<title>' . e($linkSeoTitle !== '' ? $linkSeoTitle : $linkCatName . ' - ' . $linkSiteName) . '</title>'
                . "\n" . '<meta name="keywords" content="' . e($linkKeywords) . '">'
                . "\n" . '<meta name="description" content="' . e($linkDesc) . '">';
            $this->display($linkTplName, [
                'category'          => $category,
                'navCats'           => $linkCatModel->getChildren(0),
                'breadcrumb'        => '<a href="/">首页</a> &raquo; <span>' . e($linkCatName) . '</span>',
                'breadcrumb_schema' => breadcrumb_schema([
                    ['name' => '首页', 'url' => '/'],
                    ['name' => $linkCatName, 'url' => $linkTarget],
                ]),
                'link_hero'         => $linkHero,
                'link_meta'         => $linkMeta,
            ]);
            return;
        }

        // 留言栏目：栏目只是入口，栏目地址 301 到留言本
        if ($catModelName === 'guestbook') {
            $gbTarget = function_exists('guestbook_url') ? guestbook_url() : '/guestbook.html';
            header('Location: ' . $gbTarget, true, 301);
            exit;
        }

        // 专题模型栏目：栏目只是专题入口，栏目地址 301 到专题地址（已关联→专题详情，未关联→专题列表）
        if ($catModelName === 'topic') {
            $topicTarget = function_exists('category_url') ? category_url($category) : '/topic/';
            header('Location: ' . $topicTarget, true, 301);
            exit;
        }

        // 单页模型栏目：栏目已绑定单页时，栏目别名地址直达这篇单页（不再走列表）
        if ($catModelName === 'page') {
            // 绑定了已有单页：栏目只是入口，直接 301 到该单页地址
            $boundPageId = isset($category['page_id']) ? (int)$category['page_id'] : 0;
            if ($boundPageId > 0) {
                $target = function_exists('page_url') ? page_url($boundPageId) : '/page/' . $boundPageId . '.html';
                header('Location: ' . $target, true, 301);
                exit;
            }
            try {
                $pageModel = $this->model('Page');
                $pageModel->ensureCategoryColumn();
                $boundPage = $pageModel->findByCategory((int)$category['id']);
            } catch (\Throwable $e) {
                $boundPage = null;
            }
            if (is_array($boundPage) && (int)($boundPage['status'] ?? 0) === 1) {
                $_GET['id'] = (int)$boundPage['id'];
                if (!empty($category['template'])) {
                    \controller\PageController::$templateOverride = (string)$category['template'];
                }
                (new \controller\PageController())->show();
                return;
            }
        }

        if ($catModelName !== '' && $catModelName !== 'article') {
            try {
                $registry = ModelRegistry::instance();
            } catch (\Throwable $e) {
                $registry = null;
            }
            if ($registry === null || !$registry->has($catModelName)) {
                $this->show404();
            }
            $def = $registry->get($catModelName);
            if (!is_array($def) || (int)$def['status'] !== 1) {
                $this->show404();
            }
            // 模型标识经 name 传入，与 /{url_prefix}/ 直达路由共用同一控制器入口
            $_GET['name'] = $catModelName;
            // 栏目作用域：列表只列归属本栏目的内容
            $_GET['category_id'] = (int)$category['id'];
            if (!empty($category['template'])) {
                ContentController::$templateOverride = (string)$category['template'];
            }
            (new ContentController())->index();
            return;
        }

        // 当前栏目文章总数（含子栏目，与本页 arclist cid="auto" 的统计口径一致）
        $catIds = array_merge([$id], array_map('intval', $catModel->getChildIds($id)));
        $catIds = array_values(array_unique($catIds));
        $placeholders = implode(',', array_fill(0, count($catIds), '?'));
        $countWhere = "status = 1 AND category_id IN ({$placeholders})";
        // 未登录用户不统计会员专属文章（与列表渲染的可见范围保持一致）
        if (!function_exists('member_is_logged_in') || !member_is_logged_in()) {
            $countWhere .= " AND member_only = 0";
        }
        $category['article_count'] = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM " . DB_PREFIX . "articles WHERE {$countWhere}",
            $catIds
        );

        // 获取面包屑（HTML + JSON-LD）
        $breadcrumb = $catModel->getBreadcrumb($id);
        $breadcrumbHtml = '<a href="/">首页</a> &raquo; ';
        $schemaItems = [['name' => '首页', 'url' => '/']];
        foreach ($breadcrumb as $cat) {
            $breadcrumbHtml .= '<a href="' . list_url($cat['id']) . '">' . e($cat['name']) . '</a>';
            $schemaItems[] = ['name' => $cat['name'], 'url' => list_url($cat['id'])];
            if ($cat['id'] != $id) {
                $breadcrumbHtml .= ' &raquo; ';
            }
        }

        // 获取导航栏目
        $navCats = $catModel->getChildren(0);

        // 确定模板
        $template = !empty($category['template']) ? $category['template'] : 'list';

        $this->display($template, [
            'category'            => $category,
            'breadcrumb'          => $breadcrumbHtml,
            'breadcrumb_schema'   => breadcrumb_schema($schemaItems),
            'navCats'             => $navCats,
        ]);
    }
}