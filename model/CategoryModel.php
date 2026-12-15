<?php
namespace model;

use qbcms\Core\Model;

/**
 * 栏目模型
 * 支持无限级目录树
 */
class CategoryModel extends Model
{
    protected $table = 'categories';

    private $columnCache = [];

    /**
     * 检测字段是否存在（用于兼容旧版本数据库未升级的场景）
     * @param string $name 字段名
     * @return bool
     */
    public function hasColumn($name) {
        if (!isset($this->columnCache[$name])) {
            if (!preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
                return false;
            }
            try {
                $this->db->fetch("SELECT {$name} FROM " . $this->getTable() . " LIMIT 1", []);
                $this->columnCache[$name] = true;
            } catch (\PDOException $e) {
                $this->columnCache[$name] = false;
            }
        }
        return $this->columnCache[$name];
    }

/**
     * 确保栏目表具备 topic_id 列（老库自愈；新装库由安装程序建列）
     * @return bool
     */
    public function ensureTopicColumn() {
        if ($this->hasColumn('topic_id')) {
            return true;
        }
        try {
            $table = $this->getTable();
            if (defined('DB_TYPE') && DB_TYPE === 'mysql') {
                $this->db->query('ALTER TABLE `' . $table . '` ADD COLUMN `topic_id` INT UNSIGNED NOT NULL DEFAULT 0');
            } else {
                $this->db->query('ALTER TABLE ' . $table . ' ADD COLUMN topic_id INTEGER NOT NULL DEFAULT 0');
            }
            $this->columnCache['topic_id'] = true;
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 确保栏目表具备 page_id 列（老库自愈；新装库由安装程序建列）
     * @return bool
     */
    public function ensurePageColumn() {
        if ($this->hasColumn('page_id')) {
            return true;
        }
        try {
            $table = $this->getTable();
            if (defined('DB_TYPE') && DB_TYPE === 'mysql') {
                $this->db->query('ALTER TABLE `' . $table . '` ADD COLUMN `page_id` INT UNSIGNED NOT NULL DEFAULT 0');
            } else {
                $this->db->query('ALTER TABLE ' . $table . ' ADD COLUMN page_id INTEGER NOT NULL DEFAULT 0');
            }
            $this->columnCache['page_id'] = true;
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

/**
     * 确保栏目表具备通用转向字段（link_type / link_url / link_target）
     * 老库自愈，新装库由安装程序建列；逐列判断，允许中途失败后重试
     * @return bool 全部字段可用返回 true
     */
    public function ensureLinkColumns() {
        $isMysql = (defined('DB_TYPE') && DB_TYPE === 'mysql');
        $table = $this->getTable();

        $defs = [
            'link_type'   => $isMysql
                ? "ALTER TABLE `{$table}` ADD COLUMN `link_type` VARCHAR(20) NOT NULL DEFAULT 'default'"
                : "ALTER TABLE {$table} ADD COLUMN link_type TEXT NOT NULL DEFAULT 'default'",
            'link_url'    => $isMysql
                ? "ALTER TABLE `{$table}` ADD COLUMN `link_url` VARCHAR(255) NOT NULL DEFAULT ''"
                : "ALTER TABLE {$table} ADD COLUMN link_url TEXT NOT NULL DEFAULT ''",
            'link_target' => $isMysql
                ? "ALTER TABLE `{$table}` ADD COLUMN `link_target` TINYINT NOT NULL DEFAULT 0"
                : "ALTER TABLE {$table} ADD COLUMN link_target INTEGER NOT NULL DEFAULT 0",
        ];

        $ok = true;
        foreach ($defs as $col => $sql) {
            if ($this->hasColumn($col)) {
                continue;
            }
            try {
                $this->db->query($sql);
                $this->columnCache[$col] = true;
            } catch (\Throwable $e) {
                $this->columnCache[$col] = false;
                $ok = false;
            }
        }
        return $ok;
    }

    /**
     * 检查别名是否已存在（排除指定 ID，用于编辑时）
     */
    public function aliasExists($alias, $excludeId = 0) {
        if (empty($alias)) return false;
        $db = $this->db;
        if ($excludeId > 0) {
            $count = $db->fetchColumn(
                "SELECT COUNT(*) FROM " . $db->table('categories') . " WHERE alias = ? AND id != ?",
                [$alias, (int)$excludeId]
            );
        } else {
            $count = $db->fetchColumn(
                "SELECT COUNT(*) FROM " . $db->table('categories') . " WHERE alias = ?",
                [$alias]
            );
        }
        return $count > 0;
    }

    /**
     * 获取所有栏目的树形结构
     * @param int $pid 父栏目 ID
     * @param int $level 当前层级（用于缩进）
     * @return array
     */
    public function getTree($pid = 0, $level = 0, $visibleOnly = true) {
        $where = 'parent_id = ?';
        $params = [$pid];
        if ($visibleOnly && $this->hasColumn('is_visible')) {
            $where .= ' AND is_visible = 1';
        }
        $categories = $this->findAll('*', $where, $params, 'sort_order ASC, id ASC');
        $tree = [];
        foreach ($categories as $cat) {
            $cat['level'] = $level;
            $cat['level_prefix'] = str_repeat('|--', $level);
            $tree[] = $cat;
            $children = $this->getTree($cat['id'], $level + 1, $visibleOnly);
            $tree = array_merge($tree, $children);
        }
        return $tree;
    }

    /**
     * 获取某模型下的栏目树（仅返回 model 与指定模型一致的栏目）
     * 与 getTree() 口径一致：返回按层级平铺的列表，每项含 level / level_prefix。
     * @param string $model 模型标识（如 article / product）
     * @param int    $pid
     * @param int    $level
     * @param bool   $visibleOnly 是否仅取前台显示（is_visible=1）的栏目
     * @return array
     */
    public function getTreeByModel($model, $pid = 0, $level = 0, $visibleOnly = true) {
        $model = (string)$model;
        $where = 'parent_id = ? AND model = ?';
        $params = [$pid, $model];
        if ($visibleOnly && $this->hasColumn('is_visible')) {
            $where .= ' AND is_visible = 1';
        }
        $categories = $this->findAll('*', $where, $params, 'sort_order ASC, id ASC');
        $tree = [];
        foreach ($categories as $cat) {
            $cat['level'] = $level;
            $cat['level_prefix'] = str_repeat('|--', $level);
            $tree[] = $cat;
            $children = $this->getTreeByModel($model, $cat['id'], $level + 1, $visibleOnly);
            $tree = array_merge($tree, $children);
        }
        return $tree;
    }

    /**
     * 获取指定栏目的所有子栏目 ID（递归）
     * @param int $pid 父栏目 ID
     * @return array 子栏目 ID 数组
     */
    public function getChildIds($pid) {
        $ids = [];
        $children = $this->findAll('id', 'parent_id = ?', [$pid]);
        foreach ($children as $child) {
            $ids[] = (int)$child['id'];
            $ids = array_merge($ids, $this->getChildIds((int)$child['id']));
        }
        return $ids;
    }

    /**
     * 获取指定栏目的直接子栏目
     */
    public function getChildren($pid, $visibleOnly = true) {
        $where = 'parent_id = ? AND status = 1';
        $params = [$pid];
        if ($visibleOnly && $this->hasColumn('is_visible')) {
            $where .= ' AND is_visible = 1';
        }
        return $this->findAll('*', $where, $params, 'sort_order ASC, id ASC');
    }

    /**
     * 获取栏目面包屑导航
     */
    public function getBreadcrumb($id) {
        $breadcrumb = [];
        $current = $this->findById($id);
        while ($current) {
            array_unshift($breadcrumb, $current);
            if ($current['parent_id'] > 0) {
                $current = $this->findById($current['parent_id']);
            } else {
                break;
            }
        }
        return $breadcrumb;
    }

    /**
     * 删除栏目（同时检查子栏目）
     * @return bool|string 成功返回 true，有子栏目返回提示
     */
    public function deleteWithCheck($id) {
        $id = (int)$id;
        $category = $this->findById($id);
        if (!$category) {
            return '栏目不存在';
        }

        $childCount = $this->count('parent_id = ?', [$id]);
        if ($childCount > 0) {
            return '该栏目下还有子栏目，请先删除子栏目';
        }

        $db = $this->db;

        // 检查文章内容
        $articleCount = $db->count('articles', 'category_id = ?', [$id]);
        if ($articleCount > 0) {
            return '该栏目下还有文章，请先移动或删除文章';
        }

// P0 守卫：按栏目绑定模型统计自定义模型内容，不能只查 articles
        // 单页模型栏目例外：绑定的一篇单页是栏目自身的展示内容，删除栏目时保留为未归类单页
        // 专题模型栏目例外：专题是独立内容，栏目只是入口，不构成"栏目下的内容"
        // 留言/友链例外：同为入口型栏目，短信/链接不在栏目下挂载，无内容可统计
        $model = isset($category['model']) ? strtolower(trim((string)$category['model'])) : 'article';
        if ($model !== '' && $model !== 'article' && $model !== 'page' && $model !== 'topic'
            && $model !== 'guestbook' && $model !== 'link') {
            try {
                $registry = \qbcms\Core\ModelRegistry::instance();
                $def = $registry->get($model);
                $table = $registry->table($model);
                if ($table !== null && $table !== '') {
                    $physical = $db->table($table);
                    try {
                        $n = (int)$db->fetchColumn(
                            'SELECT COUNT(*) FROM ' . $physical . ' WHERE category_id = ?',
                            [$id]
                        );
                        if ($n > 0) {
                            $title = is_array($def) && !empty($def['title']) ? (string)$def['title'] : $model;
                            return '该栏目下还有 ' . $n . ' 条「' . $title . '」内容，请先移动或删除内容';
                        }
                    } catch (\Throwable $e) {
                        // 模型表没有 category_id：无法判断归属，存在数据即拒绝删除
                        $n = (int)$db->fetchColumn('SELECT COUNT(*) FROM ' . $physical);
                        if ($n > 0) {
                            return '该栏目绑定的模型表缺少 category_id，无法确认内容归属，请先人工核对并清理内容';
                        }
                    }
                }
            } catch (\Throwable $e) {
                return '无法读取栏目绑定模型的内容，已阻止删除：' . $e->getMessage();
            }
        }

        // 业务类型把该栏目作为默认落库栏目时不可删除
        try {
            $bizN = (int)$db->fetchColumn(
                'SELECT COUNT(*) FROM ' . $db->table('business_type') . ' WHERE default_category_id = ?',
                [$id]
            );
            if ($bizN > 0) {
                return '该栏目被 ' . $bizN . ' 个业务类型用作默认落库栏目，请先调整业务类型配置';
            }
        } catch (\Throwable $e) {
            // 业务表不存在或旧库缺列时跳过
        }

        $this->deleteById($id);
        return true;
    }

    /**
     * 批量更新栏目状态（显示/隐藏）
     * @param array $ids 栏目ID数组
     * @param int $isVisible 1=显示, 0=隐藏
     * @return int 受影响记录数
     */
    public function batchUpdateVisible(array $ids, $isVisible) {
        if (empty($ids)) return 0;
        // 旧库未补 is_visible 列时安全降级（结构自愈由 ModelSchema::ensure() 负责）
        if (!$this->hasColumn('is_visible')) return 0;
        // 仅允许正整数ID
        $safeIds = array_filter(array_map('intval', $ids), function($v) { return $v > 0; });
        if (empty($safeIds)) return 0;
        $placeholders = implode(',', array_fill(0, count($safeIds), '?'));
        $sql = "UPDATE " . $this->getTable() . " SET is_visible = ? WHERE id IN ($placeholders)";
        $params = array_merge([(int)$isVisible], $safeIds);
        $stmt = $this->db->query($sql, $params);
        return $stmt->rowCount();
    }

/**
     * 批量更新栏目启用状态（启用/停用）
     * @param array $ids 栏目ID数组
     * @param int $status 1=启用, 0=停用
     * @return int 受影响记录数
     */
    public function batchUpdateStatus(array $ids, $status) {
        if (empty($ids)) return 0;
        if (!$this->hasColumn('status')) return 0;
        $safeIds = array_filter(array_map('intval', $ids), function($v) { return $v > 0; });
        if (empty($safeIds)) return 0;
        $placeholders = implode(',', array_fill(0, count($safeIds), '?'));
        $sql = "UPDATE " . $this->getTable() . " SET status = ? WHERE id IN ($placeholders)";
        $params = array_merge([(int)$status], $safeIds);
        $stmt = $this->db->query($sql, $params);
        return $stmt->rowCount();
    }

    /**
     * 批量删除栏目（带子栏目和文章检查）
     * @param array $ids 栏目ID数组
     * @return array ['success'=>[], 'fail'=>[]]
     */
    public function batchDelete(array $ids) {
        $result = ['success' => [], 'fail' => []];
        $safeIds = array_values(array_unique(array_filter(array_map('intval', $ids), function ($v) {
            return $v > 0;
        })));
        if (empty($safeIds)) return $result;

        // 按层级倒序：先删子栏目再删父栏目，避免父栏目因仍有子栏目而失败
        $parents = [];
        $placeholders = implode(',', array_fill(0, count($safeIds), '?'));
        try {
            foreach ($this->db->fetchAll(
                'SELECT id, parent_id FROM ' . $this->getTable() . ' WHERE id IN (' . $placeholders . ')',
                $safeIds
            ) as $row) {
                $parents[(int)$row['id']] = (int)$row['parent_id'];
            }
        } catch (\Throwable $e) {
        }
        $depthOf = function ($id) use (&$depthOf, &$parents) {
            $depth = 0;
            $seen = [];
            $cur = $id;
            while ($cur > 0 && isset($parents[$cur]) && !isset($seen[$cur]) && $depth < 50) {
                $seen[$cur] = true;
                $cur = (int)$parents[$cur];
                $depth++;
            }
            return $depth;
        };
        usort($safeIds, function ($a, $b) use ($depthOf) {
            return $depthOf($b) <=> $depthOf($a);
        });

        $pdo = $this->db->getPdo();
        $ownTransaction = !$pdo->inTransaction();
        if ($ownTransaction) {
            $pdo->beginTransaction();
        }
        try {
            foreach ($safeIds as $id) {
                $check = $this->deleteWithCheck($id);
                if ($check !== true) {
                    throw new \RuntimeException($id . '|' . $check);
                }
            }
            if ($ownTransaction) {
                $pdo->commit();
            }
            foreach ($safeIds as $id) {
                $result['success'][] = $id;
            }
        } catch (\Throwable $e) {
            if ($ownTransaction && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            $badId = 0;
            $msg = $e->getMessage();
            if (strpos($msg, '|') !== false) {
                list($badId, $msg) = explode('|', $msg, 2);
                $badId = (int)$badId;
            }
            foreach ($safeIds as $id) {
                $result['fail'][$id] = ($badId === (int)$id) ? $msg : '批量删除已回滚，请先处理失败项';
            }
        }
        return $result;
    }

    /**
     * 按模型分组的模板候选（列表 / 详情）
     *
     * 过滤口径：只保留当前主题下真实存在的文件；列表组优先 {model}_list、list、content_list
     * 以及文件名带 _list 的模板；详情组优先 {model}_detail、content_detail、article 与 _detail。
     * 返回顺序即下拉展示顺序，便于运营一眼选中当前模型的模板。
     *
     * @param string $model 栏目绑定的模型标识
     * @return array ['list'=>array, 'detail'=>array]
     */
    public function getTemplatesGrouped($model = 'article') {
        $all = array_values($this->getTemplates());
        $model = strtolower(trim((string)$model));
        if ($model === '') {
            $model = 'article';
        }
        $pick = function (array $preferred, array $all, $suffix) {
            $out = [];
            foreach ($preferred as $p) {
                if (in_array($p, $all, true) && !in_array($p, $out, true)) {
                    $out[] = $p;
                }
            }
            foreach ($all as $f) {
                if (substr($f, -strlen($suffix)) === $suffix && !in_array($f, $out, true)) {
                    $out[] = $f;
                }
            }
            return $out;
        };
        $list = $pick([$model . '_list', 'list', 'content_list'], $all, '_list.html');
        $detail = $pick([$model . '_detail', 'content_detail', 'article'], $all, '_detail.html');
        return ['list' => $list, 'detail' => $detail];
    }

    /**
     * 获取可选模板列表（递归扫描子目录）
     */
    public function getTemplates() {
        $templates = [];
        $dir = TEMPLATE_PATH . '/' . site_config('template', DEFAULT_TEMPLATE);
        if (is_dir($dir)) {
            foreach (\scan_template_files($dir) as $name) {
                $templates[$name] = $name;
            }
        }
        return $templates;
    }
}
