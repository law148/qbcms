<?php
namespace model;

use qbcms\Core\Model;

/**
 * 网站设置模型
 * 键值对存储，方便扩展
 */
class SettingsModel extends Model
{
    protected $table = 'settings';

    /**
     * 获取所有设置
     * @return array [name => value]
     */
    public function getAll() {
        $rows = $this->findAll();
        $result = [];
        foreach ($rows as $row) {
            $result[$row['name']] = $row['value'];
        }
        return $result;
    }

    /**
     * 获取单个设置
     */
    public function get($name, $default = '') {
        $row = $this->find('name = ?', [$name]);
        return $row ? $row['value'] : $default;
    }

    /**
     * 设置值（不存在则创建，存在则更新）
     */
    public function set($name, $value) {
        $existing = $this->find('name = ?', [$name]);
        if ($existing) {
            $this->update(['value' => $value], 'name = ?', [$name]);
        } else {
            $this->insert(['name' => $name, 'value' => $value]);
        }
        // 清除 site_config() 静态缓存，确保后续读取到最新值
        if (function_exists('clear_site_config')) {
            clear_site_config();
        }
    }

    /**
     * 批量设置
     * @param array $data [name => value]
     */
    public function setBatch($data) {
        foreach ($data as $name => $value) {
            $this->set($name, $value);
        }
    }
}
