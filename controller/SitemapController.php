<?php
namespace controller;

use qbcms\Core\Controller;
use qbcms\Core\Sitemap;

/**
 * Sitemap 控制器
 *
 * 动态输出站点地图 XML。与静态生成产出的 /sitemap.xml 同源：
 * URL 采集与 XML 构造统一在 qbcms\Core\Sitemap，避免两处口径漂移。
 *
 * URL: /?c=Sitemap 或 /index.php?c=Sitemap
 * 支持按类型过滤: /?c=Sitemap&type=articles
 * 类型: all(默认), pages, categories, articles, topics, contents
 *
 * 说明：静态生成流程会把同一份数据写成站点根目录下的 sitemap.xml 真实文件，
 * 由 Web 服务器直接返回（抓取不需要执行 PHP）；本入口适合尚未生成该文件的场景。
 */
class SitemapController extends Controller
{
    /**
     * 输出 sitemap XML
     */
    public function index() {
        $type    = input('type', 'all', 'get');
        $allowed = ['all', 'pages', 'categories', 'articles', 'topics', 'contents', 'models', 'model', 'content'];
        if (!in_array($type, $allowed, true)) {
            $type = 'all';
        }

        try {
            $urls = Sitemap::collect($type === 'all' ? [] : [$type]);
        } catch (\Throwable $e) {
            // 采集失败不返回 500：降级为只输出站点首页，宁可少收录也不要给出不可访问的地址
            $urls = [[
                'loc'        => Sitemap::baseUrl() . '/',
                'lastmod'    => date('Y-m-d'),
                'changefreq' => 'daily',
                'priority'   => '1.0',
            ]];
        }

        header('Content-Type: application/xml; charset=UTF-8');
        header('Cache-Control: no-cache, must-revalidate');
        echo Sitemap::buildXml($urls);
    }
}
