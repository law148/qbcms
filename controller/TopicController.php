<?php
namespace controller;

use qbcms\Core\Controller;

/**
 * 前台专题控制器
 * URL: /topic/          (专题列表)
 *      /topic/alias/   (专题详情，推荐)
 *      /index.php?c=Topic&a=show&id=1 (专题详情，回退)
 */
class TopicController extends Controller
{
    /**
     * 专题列表页
     */
    public function index() {
        $catModel = $this->model('Category');
        $navCats = $catModel->getChildren(0);

        $breadcrumb = '<a href="/">首页</a> &raquo; <span>专题</span>';
        $schemaItems = [
            ['name' => '首页', 'url' => '/'],
            ['name' => '专题', 'url' => topic_list_url()],
        ];

        // 封面、SEO 与模板统一取自「专题列表页设置」（单个专题仍用该专题自己的封面与模板）
        $tpImage  = trim((string)site_config('topic_list_image', ''));
        $tpTitle  = trim((string)site_config('topic_list_seo_title', ''));
        $tpDesc   = trim((string)site_config('topic_list_seo_description', ''));
        $tpKeys   = trim((string)site_config('topic_list_seo_keywords', ''));
        $tpSite   = (string)site_config('site_name', '本站');
        $tpName   = '专题';
        $tplName  = trim((string)site_config('topic_list_template', ''));
        if ($tplName === '') { $tplName = 'topic_list'; }

        $tpHero = '';
        if ($tpImage !== '') {
            $tpHero = '<div style="position:relative;max-height:320px;overflow:hidden;">'
                . '<img src="' . e($tpImage) . '" alt="' . e($tpName) . '" style="display:block;width:100%;max-height:320px;object-fit:cover;">'
                . '<div style="position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:0 20px;text-align:center;background:rgba(0,0,0,.35);">'
                . '<h1 style="margin:0 0 8px;font-size:28px;color:#fff;">' . e($tpName) . '</h1>'
                . ($tpDesc !== '' ? '<p style="margin:0;font-size:14px;color:#fff;opacity:.9;">' . e($tpDesc) . '</p>' : '')
                . '</div></div>';
        }
        $tpMeta = '<title>' . e($tpTitle !== '' ? $tpTitle : $tpName . ' - ' . $tpSite) . '</title>'
            . "\n" . '<meta name="keywords" content="' . e($tpKeys) . '">'
            . "\n" . '<meta name="description" content="' . e($tpDesc) . '">';

        $this->display($tplName, [
            'breadcrumb' => $breadcrumb,
            'breadcrumb_schema' => breadcrumb_schema($schemaItems),
            'navCats' => $navCats,
            'topic_list_hero' => $tpHero,
            'page_meta' => $tpMeta,
        ]);
    }

    /**
     * 专题详情页（展示该专题下的文章列表）
     */
    public function show() {
        $id = (int)input('id', 0, 'get');
        $alias = input('alias', '', 'get');

        $topicModel = $this->model('Topic');

        // 优先用别名查找
        if ($id <= 0 && !empty($alias)) {
            $topic = $topicModel->find('alias = ? AND status = 1', [$alias]);
            if ($topic) {
                $id = (int)$topic['id'];
            }
        }

        if ($id <= 0) {
            redirect(topic_list_url());
        }

        $topic = $topicModel->findById($id);

        if (!$topic || $topic['status'] != 1) {
            $this->show404();
        }

        $catModel = $this->model('Category');
        $navCats = $catModel->getChildren(0);

        $breadcrumb = '<a href="/">首页</a> &raquo; '
                    . '<a href="' . topic_list_url() . '">专题</a> &raquo; '
                    . '<span>' . e($topic['title']) . '</span>';
        $schemaItems = [
            ['name' => '首页', 'url' => '/'],
            ['name' => '专题', 'url' => topic_list_url()],
            ['name' => $topic['title'], 'url' => topic_url($topic['id'])],
        ];

        // 预渲染专题头部图片（模板引擎不支持 if 判断）
        $topicBanner = '';
        if (!empty($topic['image'])) {
            $topicBanner = '<img src="' . e($topic['image']) . '" alt="' . e($topic['title']) . '">';
        }

        // 确定模板（支持后台指定模板）
        $template = !empty($topic['template']) ? $topic['template'] : 'topic';

        $this->display($template, [
            'topic' => $topic,
            'topic_banner' => $topicBanner,
            'breadcrumb' => $breadcrumb,
            'breadcrumb_schema' => breadcrumb_schema($schemaItems),
        ]);
    }
}
