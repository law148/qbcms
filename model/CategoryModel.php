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
        $childCount = $this->count('parent_id = ?', [$id]);
        if ($childCount > 0) {
            return '该栏目下还有子栏目，请先删除子栏目';
        }

        // 检查是否有文章
        $db = $this->db;
        $articleCount = $db->count('articles', 'category_id = ?', [$id]);
        if ($articleCount > 0) {
            return '该栏目下还有文章，请先移动或删除文章';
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
     * 批量删除栏目（带子栏目和文章检查）
     * @param array $ids 栏目ID数组
     * @return array ['success'=>[], 'fail'=>[]]
     */
    public function batchDelete(array $ids) {
        $result = ['success' => [], 'fail' => []];
        if (empty($ids)) return $result;
        foreach (array_filter(array_map('intval', $ids)) as $id) {
            if ($id <= 0) continue;
            $check = $this->deleteWithCheck($id);
            if ($check === true) {
                $result['success'][] = $id;
            } else {
                $result['fail'][$id] = $check;
            }
        }
        return $result;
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
