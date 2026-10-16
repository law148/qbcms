<?php
namespace controller;

use qbcms\Core\Controller;

/**
 * Sitemap 控制器
 * 动态生成 sitemap.xml，包含首页、栏目页、文章页、专题页、留言板
 * URL: /?c=Sitemap 或 /index.php?c=Sitemap
 *
 * 支持按类型过滤: /?c=Sitemap&type=articles
 * 类型: all(默认), categories, articles, topics, pages
 */
class SitemapController extends Controller
{
    /**
     * 生成 sitemap XML
     */
    public function index() {
        $type = input('type', 'all', 'get');
        $allowedTypes = ['all', 'categories', 'articles', 'topics', 'pages'];
        if (!in_array($type, $allowedTypes)) {
            $type = 'all';
        }

        $baseUrl = base_url();
        $urls = [];

        // ===== 静态页面 =====
        if ($type === 'all' || $type === 'pages') {
            $urls[] = [
                'loc'        => $baseUrl . '/',
                'lastmod'    => date('Y-m-d'),
                'changefreq' => 'daily',
                'priority'   => '1.0',
            ];
            $urls[] = [
                'loc'        => $baseUrl . '/guestbook.html',
                'lastmod'    => date('Y-m-d'),
                'changefreq' => 'weekly',
                'priority'   => '0.6',
            ];
            $urls[] = [
                'loc'        => $baseUrl . topic_list_url(),
                'lastmod'    => date('Y-m-d'),
                'changefreq' => 'weekly',
                'priority'   => '0.6',
            ];
        }

        // ===== 栏目页 =====
        if ($type === 'all' || $type === 'categories') {
            $catTable = $this->db->table('categories');
            $categories = $this->db->fetchAll(
                "SELECT id, name, alias, create_time FROM {$catTable} WHERE status = 1 ORDER BY id ASC"
            );
            foreach ($categories as $cat) {
                $urls[] = [
                    'loc'        => $baseUrl . list_url($cat),
                    'lastmod'    => $this->formatDate($cat['create_time'] ?? ''),
                    'changefreq' => 'daily',
                    'priority'   => '0.8',
                ];
            }
        }

        // ===== 文章页 =====
        if ($type === 'all' || $type === 'articles') {
            $artTable = $this->db->table('articles');
            $articles = $this->db->fetchAll(
                "SELECT id, create_time, update_time FROM {$artTable} WHERE status = 1 ORDER BY id DESC"
            );
            foreach ($articles as $art) {
                $lastmod = !empty($art['update_time']) ? $art['update_time'] : ($art['create_time'] ?? '');
                $urls[] = [
                    'loc'        => $baseUrl . article_url($art['id']),
                    'lastmod'    => $this->formatDate($lastmod),
                    'changefreq' => 'monthly',
                    'priority'   => '0.7',
                ];
            }
        }

        // ===== 专题页 =====
        if ($type === 'all' || $type === 'topics') {
            $topicTable = $this->db->table('topics');
            $topics = $this->db->fetchAll(
                "SELECT id, create_time, update_time, alias FROM {$topicTable} WHERE status = 1 ORDER BY id ASC"
            );
            foreach ($topics as $topic) {
                $lastmod = !empty($topic['update_time']) ? $topic['update_time'] : ($topic['create_time'] ?? '');
                $urls[] = [
                    'loc'        => $baseUrl . topic_url($topic),
                    'lastmod'    => $this->formatDate($lastmod),
                    'changefreq' => 'weekly',
                    'priority'   => '0.6',
                ];
            }
        }

        // ===== 输出 XML =====
        $xml = $this->buildXml($urls);

        header('Content-Type: application/xml; charset=UTF-8');
        header('Cache-Control: no-cache, must-revalidate');
        echo $xml;
    }

    /**
     * 将时间戳或日期字符串格式化为 W3C 日期 (YYYY-MM-DD)
     * @param mixed $time Unix 时间戳或日期字符串
     * @return string
     */
    private function formatDate($time) {
        if (empty($time)) {
            return date('Y-m-d');
        }
        // 纯数字 -> 当作 Unix 时间戳
        if (is_numeric($time)) {
            return date('Y-m-d', (int)$time);
        }
        // 尝试解析日期字符串
        $ts = strtotime($time);
        return $ts ? date('Y-m-d', $ts) : date('Y-m-d');
    }

    /**
     * 构建 sitemap XML
     * @param array $urls URL 列表
     * @return string XML
     */
    private function buildXml($urls) {
        $xml = '<?xml version="1.0" encoding="UTF-8"?>' . "\n";
        $xml .= '<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9">' . "\n";

        foreach ($urls as $url) {
            $xml .= "  <url>\n";
            $xml .= "    <loc>" . $this->xmlEscape($url['loc']) . "</loc>\n";
            $xml .= "    <lastmod>" . $url['lastmod'] . "</lastmod>\n";
            $xml .= "    <changefreq>" . $url['changefreq'] . "</changefreq>\n";
            $xml .= "    <priority>" . $url['priority'] . "</priority>\n";
            $xml .= "  </url>\n";
        }

        $xml .= '</urlset>' . "\n";
        return $xml;
    }

    /**
     * XML 转义
     * @param string $str
     * @return string
     */
    private function xmlEscape($str) {
        return htmlspecialchars($str, ENT_QUOTES, 'UTF-8');
    }
}
