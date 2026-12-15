<?php
namespace controller;

use qbcms\Core\Controller;

/**
 * 前台标签控制器
 * URL: /tag/           (标签云)
 *      /tag/标签名/     (标签下文章列表)
 *      /index.php?c=Tag&a=cloud        (标签云回退)
 *      /index.php?c=Tag&a=list&name=xxx (标签列表回退)
 */
class TagController extends Controller
{
    /**
     * 标签云页面
     */
    public function cloud() {
        $catModel = $this->model('Category');
        $navCats = $catModel->getChildren(0);

        $tagModel = $this->model('Tag');
        $tags = $tagModel->getAll('count DESC, id DESC', 200);

        // 计算字体大小（基于 count 值映射到 12px-32px）
        $maxCount = 0;
        foreach ($tags as $t) {
            if ((int)$t['count'] > $maxCount) {
                $maxCount = (int)$t['count'];
            }
        }

        $tagCloudHtml = '';
        if (!empty($tags)) {
            foreach ($tags as $t) {
                $cnt = (int)$t['count'];
                if ($maxCount > 0) {
                    $fontSize = 12 + round(($cnt / $maxCount) * 20); // 12px - 32px
                } else {
                    $fontSize = 12;
                }
                $color = $cnt > 0 ? '#4A6CF7' : '#999';
                $tagCloudHtml .= '<a href="' . tag_url($t['name']) . '" '
                    . 'class="tag-cloud-item" '
                    . 'style="font-size:' . $fontSize . 'px;color:' . $color . ';" '
                    . 'title="' . e($t['name']) . '(' . $cnt . '篇)">'
                    . e($t['name'])
                    . '</a>';
            }
        } else {
            $tagCloudHtml = '<p style="text-align:center;color:#999;padding:40px 0;">暂无标签</p>';
        }

        $breadcrumb = '<a href="/">首页</a> &raquo; <span>标签云</span>';
        $schemaItems = [
            ['name' => '首页', 'url' => '/'],
            ['name' => '标签云', 'url' => tag_cloud_url()],
        ];

        // 封面、SEO 与模板统一取自「标签云页设置」（单个标签的模板仍在标签编辑页）
        $tcImage  = trim((string)site_config('tag_cloud_image', ''));
        $tcTitle  = trim((string)site_config('tag_cloud_seo_title', ''));
        $tcDesc   = trim((string)site_config('tag_cloud_seo_description', ''));
        $tcKeys   = trim((string)site_config('tag_cloud_seo_keywords', ''));
        $tcSite   = (string)site_config('site_name', '本站');
        $tcName   = '标签云';
        $tplName  = trim((string)site_config('tag_cloud_template', ''));
        if ($tplName === '') { $tplName = 'tag_cloud'; }

        $tcHero = '';
        if ($tcImage !== '') {
            $tcHero = '<div style="position:relative;max-height:320px;overflow:hidden;">'
                . '<img src="' . e($tcImage) . '" alt="' . e($tcName) . '" style="display:block;width:100%;max-height:320px;object-fit:cover;">'
                . '<div style="position:absolute;inset:0;display:flex;flex-direction:column;align-items:center;justify-content:center;padding:0 20px;text-align:center;background:rgba(0,0,0,.35);">'
                . '<h1 style="margin:0 0 8px;font-size:28px;color:#fff;">' . e($tcName) . '</h1>'
                . ($tcDesc !== '' ? '<p style="margin:0;font-size:14px;color:#fff;opacity:.9;">' . e($tcDesc) . '</p>' : '')
                . '</div></div>';
        }
        $tcMeta = '<title>' . e($tcTitle !== '' ? $tcTitle : $tcName . ' - ' . $tcSite) . '</title>'
            . "\n" . '<meta name="keywords" content="' . e($tcKeys) . '">'
            . "\n" . '<meta name="description" content="' . e($tcDesc) . '">';

        $this->display($tplName, [
            'tag_cloud'        => $tagCloudHtml,
            'breadcrumb'       => $breadcrumb,
            'breadcrumb_schema'=> breadcrumb_schema($schemaItems),
            'navCats'          => $navCats,
            'tag_cloud_hero'   => $tcHero,
            'page_meta'        => $tcMeta,
        ]);
    }

    /**
     * 标签下文章列表页（分页）
     */
    public function lists() {
        $name = input('name', '', 'get');
        // .htaccess RewriteRule 可能传入 URL 编码的标签名，需要解码
        if (!empty($name) && preg_match('/%[0-9A-Fa-f]{2}/', $name)) {
            $name = urldecode($name);
        }
        $id   = (int)input('id', 0, 'get');
        $page = (int)input('page', 1, 'get');
        if ($page < 1) $page = 1;

        $tagModel = $this->model('Tag');

        // 优先用名称查找，回退到 ID
        if ($id <= 0 && !empty($name)) {
            $tag = $tagModel->findByName($name);
        } elseif ($id > 0) {
            $tag = $tagModel->findById($id);
        } else {
            $tag = false;
        }

        if (!$tag) {
            $this->show404();
        }

        $pageSize = 15;
        $result = $tagModel->getArticles($tag['id'], $page, $pageSize);

        // 格式化文章列表数据
        $listHtml = '';
        if (!empty($result['list'])) {
            foreach ($result['list'] as $row) {
                $url = article_url($row['id']);
                $title = e($row['title']);
                $time = format_time($row['publish_time'] ?? $row['create_time'], 'Y-m-d');
                $desc = !empty($row['description']) ? e(mb_substr($row['description'], 0, 120)) : '';
                $thumb = '';
                if (!empty($row['thumb'])) {
                    $thumb = '<div class="article-thumb"><a href="' . $url . '"><img src="' . e($row['thumb']) . '" alt="' . $title . '" loading="lazy"></a></div>';
                }
                $listHtml .= '<article class="article-item">'
                    . $thumb
                    . '<div class="article-body">'
                    . '<h3><a href="' . $url . '">' . $title . '</a></h3>'
                    . '<div class="article-meta"><span>' . $time . '</span>'
                    . (!empty($row['category_name']) ? '<span class="cat">' . e($row['category_name']) . '</span>' : '')
                    . '</div>'
                    . ($desc ? '<p class="article-desc">' . $desc . '</p>' : '')
                    . '</div>'
                    . '</article>';
            }
        } else {
            $listHtml = '<p style="text-align:center;color:#999;padding:40px 0;">该标签下暂无文章</p>';
        }

        // 分页
        $pagination = $this->renderPagination($result['page'], $result['totalPages'], $tag['name']);

        $catModel = $this->model('Category');
        $navCats = $catModel->getChildren(0);

        $breadcrumb = '<a href="/">首页</a> &raquo; '
            . '<a href="' . tag_cloud_url() . '">标签云</a> &raquo; '
            . '<span>' . e($tag['name']) . '</span>';
        $schemaItems = [
            ['name' => '首页', 'url' => '/'],
            ['name' => '标签云', 'url' => tag_cloud_url()],
            ['name' => $tag['name'], 'url' => tag_url($tag['name'])],
        ];

        // 确定模板（支持后台指定模板）
        $template = !empty($tag['template']) ? $tag['template'] : 'tag_list';

        $this->display($template, [
            'tag'              => $tag,
            'list_html'        => $listHtml,
            'pagination'       => $pagination,
            'total'            => $result['total'],
            'breadcrumb'       => $breadcrumb,
            'breadcrumb_schema'=> breadcrumb_schema($schemaItems),
            'navCats'          => $navCats,
        ]);
    }

    /**
     * 渲染分页 HTML
     */
    private function renderPagination($page, $totalPages, $tagName) {
        if ($totalPages <= 1) return '';

        $html = '<div class="pagination">';
        $start = max(1, $page - 2);
        $end = min($totalPages, $page + 2);

        // 动态模式下 tag_url() 返回的地址已带查询串（?c=Tag&a=lists&name=xxx），
        // 直接再拼 '?page=' 会得到第二个问号，分页参数失效；这里按是否已有 ? 选择分隔符
        $tagBase  = tag_url($tagName);
        $pageGlue = strpos($tagBase, '?') === false ? '?' : '&';

        if ($start > 1) {
            $html .= '<a href="' . $tagBase . $pageGlue . 'page=1">1</a>';
            if ($start > 2) $html .= '<span>...</span>';
        }
        for ($i = $start; $i <= $end; $i++) {
            if ($i == $page) {
                $html .= '<span class="current">' . $i . '</span>';
            } else {
                $html .= '<a href="' . $tagBase . $pageGlue . 'page=' . $i . '">' . $i . '</a>';
            }
        }
        if ($end < $totalPages) {
            if ($end < $totalPages - 1) $html .= '<span>...</span>';
            $html .= '<a href="' . $tagBase . $pageGlue . 'page=' . $totalPages . '">' . $totalPages . '</a>';
        }
        $html .= '</div>';
        return $html;
    }
}
