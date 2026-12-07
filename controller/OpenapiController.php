<?php
/**
 * 对外接口控制器（核心）
 *
 * 入口：index.php?c=Openapi&a={action}
 *
 * 与既有 controller/ApiController.php 的区别（两者互不影响，ApiController 行为未改）：
 *   - ApiController 是站点前端内部的免鉴权 JSON 端点（供主题模板/XHR 使用）；
 *   - OpenapiController 是**对第三方开放**的统一接口入口，每个动作都必须先通过
 *     ApiGateway 的 app_key + 时间戳 + HMAC-SHA256 签名鉴权与按 app+IP 的限流。
 *
 * 重要实现约定：
 *   - 本类**不继承** qbcms\Core\Controller。基类构造函数会对非 GET 请求执行 csrf_guard()，
 *     而对外接口的调用方是第三方系统、不可能持有后台会话 CSRF token，
 *     故这里自行输出安全响应头，用 ApiGateway 承担全部鉴权责任。
 *   - 类名必须是 OpenapiController：核心 Router 对控制器名执行 ucfirst(strtolower())。
 *
 * @package controller
 */
namespace controller;

use qbcms\Core\Api\ApiGateway;

class OpenapiController
{
    /** 接口可返回的最大分页条数 */
    const MAX_PAGE_SIZE = 50;

    /** @var ApiGateway */
    private $gateway;

    public function __construct()
    {
        $this->gateway = new ApiGateway();
        header('X-Frame-Options: SAMEORIGIN');
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: strict-origin-when-cross-origin');
        header('Cache-Control: no-store');
    }

    // ================================================================
    // 动作
    // ================================================================

    /**
     * 连通性检查（仅要求通过鉴权，不需要 scope）
     * GET index.php?c=Openapi&a=ping
     */
    public function ping()
    {
        $app = $this->gateway->guard();
        $this->gateway->ok([
            'server_time' => time(),
            'version'     => defined('QBCMS_VERSION') ? QBCMS_VERSION : '',
            'app_name'    => (string)($app['name'] ?? ''),
            'scopes'      => $this->scopeList($app),
        ]);
    }

    /**
     * 文章列表（scope content.read）
     * GET index.php?c=Openapi&a=articles&page=1&page_size=10&category_id=&keyword=
     */
    public function articles()
    {
        $this->gateway->guard('content.read');

        $page     = max(1, (int)input('page', 1, 'get'));
        $pageSize = (int)input('page_size', 10, 'get');
        $pageSize = $pageSize <= 0 ? 10 : min($pageSize, self::MAX_PAGE_SIZE);
        $categoryId = (int)input('category_id', 0, 'get');
        $keyword    = trim((string)input('keyword', '', 'get'));

        $where  = ['a.status = 1'];
        $params = [];
        if ($categoryId > 0) {
            $where[] = 'a.category_id = ?';
            $params[] = $categoryId;
        }
        if ($keyword !== '') {
            $where[] = '(a.title LIKE ? OR a.keywords LIKE ?)';
            $params[] = '%' . $keyword . '%';
            $params[] = '%' . $keyword . '%';
        }
        $whereSql = implode(' AND ', $where);

        $db    = $this->gateway->db();
        $table = $db->table('articles');
        $total = (int)$db->fetchColumn("SELECT COUNT(*) FROM {$table} a WHERE {$whereSql}", $params);

        $offset = ($page - 1) * $pageSize;
        $rows   = $db->fetchAll(
            "SELECT a.id, a.category_id, a.title, a.subtitle, a.description, a.thumb, a.author, a.source,"
            . " a.hits, a.is_top, a.is_recommend, a.is_hot, a.publish_time, a.update_time"
            . " FROM {$table} a WHERE {$whereSql} ORDER BY a.is_top DESC, a.id DESC LIMIT {$pageSize} OFFSET {$offset}",
            $params
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = $this->mapArticle($row, false);
        }

        $this->gateway->ok($items, [
            'page'      => $page,
            'page_size' => $pageSize,
            'total'     => $total,
            'pages'     => $pageSize > 0 ? (int)ceil($total / $pageSize) : 0,
        ]);
    }

    /**
     * 文章详情（scope content.read）
     * GET index.php?c=Openapi&a=article&id=1
     */
    public function article()
    {
        $this->gateway->guard('content.read');

        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            $this->gateway->fail(400, '缺少或非法的参数 id', 'bad_request');
        }

        $db    = $this->gateway->db();
        $table = $db->table('articles');
        $row   = $db->fetch("SELECT * FROM {$table} WHERE id = ? AND status = 1 LIMIT 1", [$id]);
        if (!$row) {
            $this->gateway->fail(404, '文章不存在或未发布', 'not_found');
        }

        $this->gateway->ok($this->mapArticle($row, true));
    }

    /**
     * 栏目列表（scope content.read）
     * GET index.php?c=Openapi&a=categories
     */
    public function categories()
    {
        $this->gateway->guard('content.read');

        $db    = $this->gateway->db();
        $table = $db->table('categories');
        $rows  = $db->fetchAll(
            "SELECT id, parent_id, name, alias, description, sort_order, model FROM {$table}"
            . " WHERE status = 1 ORDER BY sort_order ASC, id ASC"
        );

        $items = [];
        foreach ($rows as $row) {
            $items[] = [
                'id'          => (int)$row['id'],
                'parent_id'   => (int)$row['parent_id'],
                'name'        => (string)$row['name'],
                'alias'       => (string)$row['alias'],
                'description' => (string)($row['description'] ?? ''),
                'sort_order'  => (int)$row['sort_order'],
                'model'       => (string)($row['model'] ?? ''),
            ];
        }
        $this->gateway->ok($items);
    }

    /**
     * 站点统计（scope stats.read）
     * GET index.php?c=Openapi&a=counts
     */
    public function counts()
    {
        $this->gateway->guard('stats.read');

        $db = $this->gateway->db();
        $data = [
            'articles'   => (int)$db->fetchColumn('SELECT COUNT(*) FROM ' . $db->table('articles') . ' WHERE status = 1'),
            'categories' => (int)$db->fetchColumn('SELECT COUNT(*) FROM ' . $db->table('categories') . ' WHERE status = 1'),
        ];
        $this->gateway->ok($data);
    }

    // ================================================================
    // 内部工具
    // ================================================================

    /**
     * 文章行 → 对外字段（只暴露公开字段；列表不含正文）
     * @param array $row
     * @param bool  $withContent 是否附带正文
     * @return array
     */
    private function mapArticle(array $row, $withContent)
    {
        $item = [
            'id'           => (int)$row['id'],
            'category_id'  => (int)$row['category_id'],
            'title'        => (string)$row['title'],
            'subtitle'     => (string)($row['subtitle'] ?? ''),
            'description'  => (string)($row['description'] ?? ''),
            'thumb'        => (string)($row['thumb'] ?? ''),
            'author'       => (string)($row['author'] ?? ''),
            'source'       => (string)($row['source'] ?? ''),
            'hits'         => (int)$row['hits'],
            'is_top'       => (int)($row['is_top'] ?? 0),
            'is_recommend' => (int)($row['is_recommend'] ?? 0),
            'is_hot'       => (int)($row['is_hot'] ?? 0),
            'publish_time' => (int)($row['publish_time'] ?? 0),
            'update_time'  => (int)($row['update_time'] ?? 0),
        ];
        if ($withContent) {
            $item['keywords'] = (string)($row['keywords'] ?? '');
            $item['content']  = (string)($row['content'] ?? '');
        }
        return $item;
    }

    /**
     * 解析应用 scope 列表
     * @param array $app
     * @return array
     */
    private function scopeList(array $app)
    {
        $raw = isset($app['scope']) ? (string)$app['scope'] : '';
        if ($raw === '') {
            return ['*'];
        }
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            return array_values(array_filter(array_map('strval', $decoded), 'strlen'));
        }
        return array_values(array_filter(array_map('trim', explode(',', $raw)), 'strlen'));
    }
}