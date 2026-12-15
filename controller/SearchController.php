<?php
namespace controller;

use qbcms\Core\Controller;

/**
 * 站内搜索控制器
 * 支持文章/作者/评论搜索，范围由后台配置控制
 */
class SearchController extends Controller
{
    /**
     * 搜索结果页
     * 参数：keyword=关键词, scope=范围(all/article/author/comment)
     */
    public function index() {
        $keyword = $this->getSearchKeyword();

        // 读取后台授权的搜索范围
        $siteCfg = site_config();
        $authorized = [];
        if (($siteCfg['search_article']   ?? '0') === '1') $authorized[] = 'article';
        if (($siteCfg['search_author']    ?? '0') === '1') $authorized[] = 'author';
        if (($siteCfg['search_comment']   ?? '0') === '1') $authorized[] = 'comment';
        if (($siteCfg['search_guestbook'] ?? '0') === '1') $authorized[] = 'guestbook';
        // 站点未显式配置时按开启处理（缺省行值为空串，不能只靠 ??）
        $searchModelOn = isset($siteCfg['search_model']) && $siteCfg['search_model'] !== ''
            ? (string)$siteCfg['search_model'] : '1';
        if ($searchModelOn === '1') $authorized[] = 'model';

        if (empty($authorized)) {
            // 后台关闭了所有搜索范围，不执行搜索
            $breadcrumb = '<a href="/">首页</a> &raquo; <span>搜索</span>';
            $schemaItems = [
                ['name' => '首页', 'url' => '/'],
                ['name' => '搜索', 'url' => url('Search')],
            ];
            $this->display('search_results', [
'keyword'      => $keyword,
                'scope'        => 'all',
                'authorized'   => [],
                'counts'        => [],
                'total'         => 0,
                'tabHtml'       => '',
                'resultHtml'    => '<div class="search-empty">搜索功能未开启，请联系管理员。</div>',
                'scopeOptions'  => '',
                'breadcrumb'        => $breadcrumb,
                'breadcrumb_schema' => breadcrumb_schema($schemaItems),
            ]);
            return;
        }

        $scope = $this->getSearchScope($authorized);

        $results = [];
        $counts  = [];
        $total   = 0;

        if (!empty($keyword)) {
            $like = '%' . $keyword . '%';

            // ===== 搜文章 =====
            if (in_array('article', $authorized)) {
                $artTable = $this->db->table('articles');
                $catTable = $this->db->table('categories');
                // 会员专属文章禁止出现在公开搜索结果中；搜索结果取 content 生成摘要，但所有结果均为公开文章
                $sql = "SELECT a.id, a.title, a.content, a.hits, a.create_time, c.name AS category_name
                        FROM {$artTable} a
                        LEFT JOIN {$catTable} c ON a.category_id = c.id
                        WHERE a.status = 1 AND a.member_only = 0 AND (a.title LIKE ? OR a.content LIKE ?)
                        ORDER BY a.id DESC
                        LIMIT 50";
                $results['article'] = $this->db->fetchAll($sql, [$like, $like]);
                $counts['article'] = count($results['article']);
                $total += $counts['article'];
            }

            // ===== 搜自定义模型内容（标题 / 摘要 / 正文） =====
            if (in_array('model', $authorized)) {
                $results['model'] = [];
                try {
                    $registry = \qbcms\Core\ModelRegistry::instance();
                    foreach ($registry->all(true) as $modelName => $modelDef) {
                        if (!empty($modelDef['is_system'])) {
                            continue;
                        }
                        $dm = \qbcms\Core\DynamicModel::of($modelName);
                        if (!$dm) {
                            continue;
                        }
                        $cols = $dm->allowedColumns();
                        $fields = $dm->fields();
                        $conds = [];
                        $params = [];
                        foreach ($fields as $fname => $fdef) {
                            if (!in_array($fname, $cols, true)) {
                                continue;
                            }
                            $type = isset($fdef['type']) ? $fdef['type'] : 'text';
                            if (in_array($type, ['text', 'textarea', 'editor', 'json'], true)) {
                                $conds[] = '`' . $fname . '` LIKE ?';
                                $params[] = $like;
                            }
                        }
                        if (empty($conds)) {
                            continue;
                        }
                        $where = '(' . implode(' OR ', $conds) . ')';
                        if (in_array('status', $cols, true)) {
                            $where .= ' AND status = 1';
                        }
if (in_array('category_id', $cols, true)) {
                            // 隐藏栏目内容照常可搜索，仅排除停用栏目
                            $where .= ' AND (category_id IS NULL OR category_id = 0 OR category_id IN ('
                                . 'SELECT id FROM ' . $this->db->table('categories')
                                . ' WHERE status = 1))';
                        }
                        $select = ['id', 'create_time'];
                        foreach (['title', 'description', 'content'] as $col) {
                            if (in_array($col, $cols, true)) {
                                $select[] = $col;
                            }
                        }
                        $sql = 'SELECT ' . implode(', ', $select) . ' FROM ' . $dm->fullTable()
                            . ' WHERE ' . $where . ' ORDER BY id DESC LIMIT 20';
                        $rows = $this->db->fetchAll($sql, $params);
                        foreach ($rows as $row) {
                            $row['model_name'] = $modelName;
                            $row['model_title'] = isset($modelDef['title']) ? (string)$modelDef['title'] : $modelName;
                            $results['model'][] = $row;
                        }
                    }
                    $counts['model'] = count($results['model']);
                    $total += $counts['model'];
                } catch (\Throwable $e) {
                    $results['model'] = [];
                    $counts['model'] = 0;
                }
            }

            // ===== 搜作者（会员） =====
            if (in_array('author', $authorized)) {
                $memTable = $this->db->table('members');
                // 搜索作者：排除隐私字段，仅返回公开信息
                $sql = "SELECT id, username, display_name, avatar, gender, reg_time
                        FROM {$memTable}
                        WHERE status = 1 AND (username LIKE ? OR display_name LIKE ?)
                        ORDER BY id DESC
                        LIMIT 50";
                $results['author'] = $this->db->fetchAll($sql, [$like, $like]);
                $counts['author'] = count($results['author']);
                $total += $counts['author'];
            }

            // ===== 搜评论 =====
            if (in_array('comment', $authorized)) {
                $cmtTable = $this->db->table('comments');
                $artTable = $this->db->table('articles');
                $memTable = $this->db->table('members');
                $sql = "SELECT c.id, c.content, c.create_time, c.author,
                               a.id AS article_id, a.title AS article_title,
                               m.username AS member_username, m.display_name AS member_display_name, m.avatar AS member_avatar
                        FROM {$cmtTable} c
                        LEFT JOIN {$artTable} a ON c.article_id = a.id
                        LEFT JOIN {$memTable} m ON c.member_id = m.id
                        WHERE c.status = 1 AND c.content LIKE ?
                        ORDER BY c.id DESC
                        LIMIT 50";
                $results['comment'] = $this->db->fetchAll($sql, [$like]);
                $counts['comment'] = count($results['comment']);
                $total += $counts['comment'];
            }

            // ===== 搜留言 =====
            if (in_array('guestbook', $authorized)) {
                $gbTable = $this->db->table('guestbook');
                // 搜留言：私密留言不出现在公开搜索结果中
                $sql = "SELECT id, author, content, create_time, status
                        FROM {$gbTable}
                        WHERE status = 1 AND is_private = 0 AND content LIKE ?
                        ORDER BY id DESC
                        LIMIT 50";
                $results['guestbook'] = $this->db->fetchAll($sql, [$like]);
                $counts['guestbook'] = count($results['guestbook']);
                $total += $counts['guestbook'];
            }
        }

        // 构建搜索范围下拉选项 HTML
        $scopeOptions = $this->buildScopeOptionsHtml($scope, $authorized);

        // 构建 Tab 标题 HTML
        $tabHtml = $this->buildTabsHtml($scope, $counts, $authorized, $keyword);

        // 构建标签匹配建议 HTML
        $tagMatchHtml = $this->buildTagMatchHtml($keyword);

        // 构建当前 scope 的结果列表 HTML
        $resultHtml = $this->buildResultHtml($scope, $results, $counts, $authorized, $keyword);

        $breadcrumb = '<a href="/">首页</a> &raquo; <span>搜索</span>';
        $schemaItems = [
            ['name' => '首页', 'url' => '/'],
            ['name' => '搜索', 'url' => url('Search')],
        ];

        $this->display('search_results', [
            'keyword'      => $keyword,
            'scope'        => $scope,
            'authorized'   => $authorized,
            'counts'       => $counts,
            'total'        => $total,
            'tabHtml'      => $tabHtml,
            'tagMatchHtml' => $tagMatchHtml,
            'resultHtml'   => $resultHtml,
            'scopeOptions' => $scopeOptions,
            'breadcrumb'        => $breadcrumb,
            'breadcrumb_schema' => breadcrumb_schema($schemaItems),
        ]);
    }

    /**
     * 构建搜索范围下拉选项 HTML
     */
    private function buildScopeOptionsHtml($currentScope, $authorized) {
        $options = [];

        if (count($authorized) > 1) {
            $selected = ($currentScope === 'all') ? 'selected' : '';
            $options[] = "<option value=\"all\" {$selected}>搜全部</option>";
        }

        $labels = [
            'article'   => '搜文章',
            'author'    => '搜作者',
            'comment'   => '搜评论',
'guestbook' => '搜留言',
            'model'     => '搜内容',
        ];

        foreach ($authorized as $type) {
            $selected = ($currentScope === $type) ? 'selected' : '';
            $label = $labels[$type] ?? $type;
            $options[] = "<option value=\"{$type}\" {$selected}>{$label}</option>";
        }

        return implode("\n", $options);
    }

    /**
     * 构建 Tab 导航 HTML
     */
    private function buildTabsHtml($activeScope, $counts, $authorized, $keyword) {
        $tabs = [];

        // "全部" Tab
        if (count($authorized) > 1) {
            $allCount = 0;
            foreach ($authorized as $t) $allCount += ($counts[$t] ?? 0);
            $active = $activeScope === 'all' ? 'active' : '';
            $tabs[] = "<a href=\"" . url('Search', 'index', ['scope' => 'all', 'keyword' => $keyword]) . "\" class=\"search-tab {$active}\">全部({$allCount})</a>";
        }

        $labels = [
            'article'   => '文章',
            'author'    => '作者',
            'comment'   => '评论',
            'guestbook' => '留言',
            'model'     => '内容',
        ];

        foreach ($authorized as $type) {
            $active = $activeScope === $type ? 'active' : '';
            $cnt = $counts[$type] ?? 0;
            $tabs[] = "<a href=\"" . url('Search', 'index', ['scope' => $type, 'keyword' => $keyword]) . "\" class=\"search-tab {$active}\">{$labels[$type]}({$cnt})</a>";
        }

        return implode("\n", $tabs);
    }

    /**
     * 构建标签匹配建议 HTML
     * 当搜索关键词匹配到标签名时，在结果顶部显示标签直达链接
     */
    private function buildTagMatchHtml($keyword) {
        if (empty($keyword)) return '';

        $like = '%' . $keyword . '%';
        $tagTable = $this->db->table('tags');
        $sql = "SELECT id, name, count FROM {$tagTable}
                WHERE name LIKE ?
                ORDER BY count DESC, id ASC
                LIMIT 5";
        $tags = $this->db->fetchAll($sql, [$like]);

        if (empty($tags)) return '';

        $links = [];
        foreach ($tags as $t) {
            $name = e($t['name']);
            $url = tag_url($t['name']);
            $cnt = (int)$t['count'];
            $links[] = "<a href=\"{$url}\" class=\"tag-match-link\">{$name}<span class=\"tag-match-count\">{$cnt}</span></a>";
        }

        $linksHtml = implode('', $links);
        return <<<HTML
<div class="search-tag-match">
    <span class="tag-match-label">相关标签：</span>
    <div class="tag-match-links">{$linksHtml}</div>
</div>
HTML;
    }

    /**
     * 构建结果列表 HTML
     */
    private function buildResultHtml($scope, $results, $counts, $authorized, $keyword) {
        if (empty($keyword)) {
            return '<div class="search-empty">请输入关键词开始搜索</div>';
        }

        $typesToShow = ($scope === 'all') ? $authorized : [$scope];
        $html = '';
        $hasResult = false;

        foreach ($typesToShow as $type) {
            $list = $results[$type] ?? [];
            if (empty($list)) continue;
            $hasResult = true;

            if ($type === 'article') {
                foreach ($list as $row) {
                    $title = $this->highlight($row['title'], $keyword);
                    $summary = $this->highlight($this->stripAndLimit($row['content'] ?? '', 120), $keyword);
                    $url = article_url($row['id']);
                    $catName = e($row['category_name'] ?? '未分类');
                    $time = !empty($row['create_time']) ? date('Y-m-d', $row['create_time']) : '';
                    $html .= <<<HTML
<div class="search-item">
    <h4 class="search-title"><a href="{$url}">{$title}</a></h4>
    <p class="search-summary">{$summary}</p>
    <div class="search-meta">
        <span class="search-tag">{$catName}</span>
        <span>{$time}</span>
        <span>浏览 {$row['hits']}</span>
    </div>
</div>
HTML;
                }
            } elseif ($type === 'author') {
                foreach ($list as $row) {
                    $name = $this->highlight($row['display_name'] ?: $row['username'], $keyword);
                    $avatar = e($row['avatar'] ?: $this->defaultAvatar($row['username']));
                    $gender = ($row['gender'] ?? '') === '男' ? '男' : (($row['gender'] ?? '') === '女' ? '女' : '');
                    $time = !empty($row['reg_time']) ? date('Y-m-d', $row['reg_time']) : '';
                    $safeUsername = e($row['username']);
                    $html .= <<<HTML
<div class="search-item search-author">
    <img src="{$avatar}" class="search-avatar" alt="">
    <div class="search-author-info">
        <h4 class="search-title">{$name}</h4>
        <p class="search-summary">用户名：{$safeUsername} {$gender}</p>
        <div class="search-meta"><span>注册时间 {$time}</span></div>
    </div>
</div>
HTML;
                }
            } elseif ($type === 'comment') {
                foreach ($list as $row) {
                    $content = $this->highlight($this->stripAndLimit($row['content'] ?? '', 120), $keyword);
                    $author = e($row['member_display_name'] ?: ($row['member_username'] ?: $row['author'] ?: '匿名'));
                    $artTitle = e($row['article_title'] ?? '未知文章');
                    $artUrl = article_url($row['article_id']);
                    $time = !empty($row['create_time']) ? date('Y-m-d H:i', $row['create_time']) : '';
                    $html .= <<<HTML
<div class="search-item">
    <p class="search-summary">{$content}</p>
    <div class="search-meta">
        <span>{$author}</span>
        <span>评：<a href="{$artUrl}">{$artTitle}</a></span>
        <span>{$time}</span>
    </div>
</div>
HTML;
                }
            } elseif ($type === 'model') {
                foreach ($list as $row) {
                    $title = $this->highlight((string)($row['title'] ?? ''), $keyword);
                    $summaryText = (string)($row['description'] ?? '');
                    if (trim($summaryText) === '') {
                        $summaryText = (string)($row['content'] ?? '');
                    }
                    $summary = $this->highlight($this->stripAndLimit($summaryText, 120), $keyword);
                    $url = content_url((string)$row['model_name'], (int)$row['id']);
                    $modelTitle = e($row['model_title'] ?? ($row['model_name'] ?? ''));
                    $time = !empty($row['create_time']) ? date('Y-m-d', (int)$row['create_time']) : '';
                    $html .= <<<HTML
<div class="search-item">
    <h4 class="search-title"><a href="{$url}">{$title}</a></h4>
    <p class="search-summary">{$summary}</p>
    <div class="search-meta">
        <span class="search-tag">{$modelTitle}</span>
        <span>{$time}</span>
    </div>
</div>
HTML;
                }
            } elseif ($type === 'guestbook') {
                foreach ($list as $row) {
                    $content = $this->highlight($this->stripAndLimit($row['content'] ?? '', 120), $keyword);
                    $author = e($row['author'] ?: '匿名');
                    $time = !empty($row['create_time']) ? date('Y-m-d H:i', $row['create_time']) : '';
                    $gbUrl = guestbook_url();
                    $html .= <<<HTML
<div class="search-item">
    <p class="search-summary">{$content}</p>
    <div class="search-meta">
        <span>留言：<a href="{$gbUrl}">{$author}</a></span>
        <span>{$time}</span>
    </div>
</div>
HTML;
                }
            }
        }

        if (!$hasResult) {
            return '<div class="search-empty">没有找到与 "' . e($keyword) . '" 相关的结果</div>';
        }

        return $html;
    }

    /**
     * 获取搜索关键词（处理编码问题）
     * input() 函数默认将 GBK 转为 UTF-8，但浏览器 URL 参数已是 UTF-8，
     * 直接使用会导致编码破坏。此方法先做 UTF-8 检测，避免重复转换。
     */
    private function getSearchKeyword() {
        if (!isset($_GET['keyword'])) return '';
        $val = urldecode($_GET['keyword']);
        if (!empty($val) && !is_array($val)) {
            if (mb_check_encoding($val, 'UTF-8')) {
                return trim($val);
            }
            $converted = @iconv('GBK', 'UTF-8//IGNORE', $val);
            return trim($converted !== false ? $converted : $val);
        }
        return is_string($val) ? trim($val) : '';
    }

    /**
     * 获取搜索范围
     */
    private function getSearchScope($authorized) {
        // 未指定范围时默认「全部」：此前默认取第一个授权类型（通常是 article），
        // 导致搜索页默认停在「文章」标签，汇总计数有结果而当前列表为空
        if (!isset($_GET['scope'])) return count($authorized) > 1 ? 'all' : ($authorized[0] ?? 'article');
        $val = urldecode($_GET['scope']);
        if (!empty($val) && !is_array($val) && !mb_check_encoding($val, 'UTF-8')) {
            $converted = @iconv('GBK', 'UTF-8//IGNORE', $val);
            $val = ($converted !== false) ? $converted : $val;
        }
        $val = trim($val);
        if (in_array($val, array_merge(['all'], $authorized))) return $val;
        return count($authorized) > 1 ? 'all' : ($authorized[0] ?? 'article');
    }

    /**
     * 关键词高亮
     */
    private function highlight($text, $keyword) {
        if (empty($keyword)) return $text;
        $kw = preg_quote($keyword, '/');
        return preg_replace("/({$kw})/iu", '<mark>$1</mark>', e($text));
    }

    /**
     * 去除 HTML 标签并截断
     */
    private function stripAndLimit($text, $limit = 120) {
        $text = strip_tags($text);
        $text = preg_replace('/\s+/', ' ', $text);
        if (mb_strlen($text) > $limit) {
            $text = mb_substr($text, 0, $limit) . '...';
        }
        return trim($text);
    }

    /**
     * 默认头像
     */
    private function defaultAvatar($username) {
        $first = mb_substr($username, 0, 1);
        $colors = ['#4A6CF7','#52c41a','#fa8c16','#eb2f96','#13c2c2','#722ed1'];
        $color = $colors[abs(crc32($username)) % count($colors)];
        return 'data:image/svg+xml;base64,' . base64_encode(
            '<svg xmlns="http://www.w3.org/2000/svg" width="48" height="48"><rect width="48" height="48" rx="24" fill="' . $color . '"/><text x="24" y="30" text-anchor="middle" fill="#fff" font-size="20">' . $first . '</text></svg>'
        );
    }
}
