<?php
namespace model;

use qbcms\Core\Model;

/**
 * 单页模型
 */
class PageModel extends Model
{
    protected $table = 'pages';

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
     * 新增单页
     */
    public function add($data) {
        $fields = ['name', 'alias', 'keywords', 'description', 'content', 'image', 'template', 'status'];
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
        $insert['create_time'] = time();
        $insert['update_time'] = time();
        return $this->insert($insert);
    }

    /**
     * 编辑单页
     */
    public function edit($id, $data) {
        $fields = ['name', 'alias', 'keywords', 'description', 'content', 'image', 'template', 'status'];
        $update = [];
        foreach ($fields as $f) {
            if (isset($data[$f])) {
                $update[$f] = $data[$f];
            }
        }
        if (isset($update['status'])) {
            $update['status'] = (int)$update['status'];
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
