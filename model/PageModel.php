<?php
namespace model;

use qbcms\Core\Model;

/**
 * 单页模型
 */
class PageModel extends Model
{
    protected $table = 'pages';

    private $columnCache = [];

    /**
     * 检测字段是否存在（用于兼容旧版本数据库未升级的场景）
     * @param string $name 字段名
     * @return bool
     */
    public function hasColumn($name) {
        if (!isset($this->columnCache[$name])) {
            if (!is_string($name) || !preg_match('/^[a-zA-Z0-9_]+$/', $name)) {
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
     * 获取所有单页列表
     */
    public function getAll($status = null) {
        if ($status !== null) {
            return $this->findAll('*', 'status = ?', [$status], 'id DESC');
        }
        return $this->findAll('*', '1=1', [], 'id DESC');
    }

    /**
     * 获取启用的单页列表
     */
    public function getActiveList() {
        return $this->findAll('*', 'status = 1', [], 'id DESC');
    }

    /**
     * 按 ID 获取单页详情
     */
    public function findById($id, $fields = '*') {
        return parent::findById($id, $fields);
    }

    /**
     * 按别名获取单页详情
     */
    public function findByAlias($alias) {
        return $this->find('alias = ? AND status = 1', [$alias]);
    }

    /**
     * 检查别名是否已存在（排除指定 ID，用于编辑时）
     */
    public function aliasExists($alias, $excludeId = 0) {
        $db = $this->db;
        if ($excludeId > 0) {
            $count = $db->fetchColumn(
                "SELECT COUNT(*) FROM " . $db->table('pages') . " WHERE alias = ? AND id != ?",
                [$alias, (int)$excludeId]
            );
        } else {
            $count = $db->fetchColumn(
                "SELECT COUNT(*) FROM " . $db->table('pages') . " WHERE alias = ?",
                [$alias]
            );
        }
        return $count > 0;
    }

    /**
     * 按栏目取绑定的单页（栏目 ↔ 单页一对一）
     * @param int $categoryId
     * @return array|null
     */
    public function findByCategory($categoryId) {
        $categoryId = (int)$categoryId;
        if ($categoryId <= 0 || !$this->hasColumn('category_id')) {
            return null;
        }
        return $this->find('category_id = ?', [$categoryId]);
    }

    /**
     * 把单页绑定到栏目（同一单页只能属于一个栏目）
     * @param int $pageId
     * @param int $categoryId
     * @return bool
     */
    public function bindCategory($pageId, $categoryId) {
        if (!$this->hasColumn('category_id')) {
            return false;
        }
        return $this->updateById((int)$pageId, ['category_id' => (int)$categoryId]);
    }

    /**
     * 解除某栏目下所有单页的绑定（栏目删除/改绑模型时调用，单页本身保留）
     * @param int $categoryId
     * @return void
     */
    public function unbindCategory($categoryId) {
        $categoryId = (int)$categoryId;
        if ($categoryId <= 0 || !$this->hasColumn('category_id')) {
            return;
        }
        try {
            $this->db->query(
                'UPDATE ' . $this->db->table('pages') . ' SET category_id = 0 WHERE category_id = ?',
                [$categoryId]
            );
        } catch (\Throwable $e) {
        }
    }

    /**
     * 确保 pages 表具备 category_id 列（老库自愈；新装库由安装程序建列）
     * @return bool
     */
    public function ensureCategoryColumn() {
        if ($this->hasColumn('category_id')) {
            return true;
        }
        try {
            $table = $this->db->table('pages');
            if (defined('DB_TYPE') && DB_TYPE === 'mysql') {
                $this->db->query('ALTER TABLE `' . $table . '` ADD COLUMN `category_id` INT UNSIGNED DEFAULT 0');
            } else {
                $this->db->query('ALTER TABLE ' . $table . ' ADD COLUMN category_id INTEGER DEFAULT 0');
                $this->db->query('CREATE INDEX IF NOT EXISTS ' . $table . '_idx_category ON ' . $table . '(category_id)');
            }
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 新增单页
     */
    public function add($data) {
        $fields = ['name', 'alias', 'seo_title', 'keywords', 'description', 'content', 'image', 'template', 'status'];
        $insert = [];
        foreach ($fields as $f) {
            $insert[$f] = $data[$f] ?? '';
        }
        if (isset($data['status'])) {
            $insert['status'] = (int)$data['status'];
        }
        if (empty($insert['template'])) {
            $insert['template'] = 'about.html';
        }
        if ($this->hasColumn('category_id')) {
            $insert['category_id'] = (int)($data['category_id'] ?? 0);
        }
        $insert['create_time'] = time();
        $insert['update_time'] = time();
        return $this->insert($insert);
    }

    /**
     * 编辑单页
     */
    public function edit($id, $data) {
        $fields = ['name', 'alias', 'seo_title', 'keywords', 'description', 'content', 'image', 'template', 'status'];
        $update = [];
        foreach ($fields as $f) {
            if (isset($data[$f])) {
                $update[$f] = $data[$f];
            }
        }
        if (isset($update['status'])) {
            $update['status'] = (int)$update['status'];
        }
        if ($this->hasColumn('category_id') && isset($data['category_id'])) {
            $update['category_id'] = (int)$data['category_id'];
        }
        $update['update_time'] = time();
        return $this->updateById($id, $update);
    }

    /**
     * 删除单页
     */
    public function deleteWithCheck($id) {
        $this->deleteById($id);
        return true;
    }

    /**
     * 获取模板目录下（含子目录）的 .html 文件列表
     */
    public function getTemplates() {
        $templatePath = TEMPLATE_PATH . '/' . site_config('template', DEFAULT_TEMPLATE);
        $templates = [];
        if (is_dir($templatePath)) {
            foreach (\scan_template_files($templatePath) as $name) {
                $templates[] = $name . '.html';
            }
        }
        if (!in_array('about.html', $templates)) {
            array_unshift($templates, 'about.html');
        } else {
            // 确保 about.html 是第一个
            $templates = array_diff($templates, ['about.html']);
            $templates = array_merge(['about.html'], $templates);
        }
        return $templates;
    }
}
