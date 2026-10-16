<?php
namespace model;

use qbcms\Core\Model;

/**
 * 管理员角色模型
 * 处理角色 CRUD 与权限映射
 */
class AdminRoleModel extends Model
{
    protected $table = 'admin_roles';

    /**
     * 获取所有角色
     */
    public function getAllRoles() {
        return $this->findAll('*', '1=1', [], 'id ASC');
    }

    /**
     * 按 ID 获取角色
     */
    public function getById($id) {
        return $this->findById($id);
    }

    /**
     * 创建角色
     */
    public function createRole($data) {
        return $this->insert($data);
    }

    /**
     * 更新角色
     */
    public function updateRole($id, $data) {
        return $this->updateById($id, $data);
    }

    /**
     * 删除角色（不可删除超级管理员角色和有管理员关联的角色）
     */
    public function deleteRole($id) {
        if ($id == 1) {
            return false; // 超级管理员角色不可删除
        }
        // 检查是否有管理员关联
        $adminModel = new AdminModel();
        $count = $adminModel->count('role_id = ?', [$id]);
        if ($count > 0) {
            return false;
        }
        return $this->deleteById($id);
    }

    /**
     * 获取角色数量
     */
    public function countRoles() {
        return $this->count();
    }

    /**
     * 权限点定义映射
     * key = 控制器名（小写），value = 显示名称
     * 新增后台功能时，在此处添加对应权限点即可
     */
    public static function getPermissionMap() {
        $map = [
            'dashboard'          => '控制台',
            'settings'           => '网站设置',
            'category'           => '栏目管理',
            'article'            => '文章管理',
            'topic'              => '专题管理',
            'comment'            => '评论管理',
            'guestbook'          => '留言管理',
            'guestbook_category' => '留言类别',
            'member'             => '会员管理',
            'member_role'        => '会员角色管理',
            'contribution'       => '投稿审核',
            'admin_role'         => '管理角色',
            'admin_account'      => '管理员账号',
            'recycle'            => '回收站',
            'log'                => '日志管理',
            'log_view'           => '日志查看',
            'log_config'         => '日志配置',
            'log_clear'          => '日志清空',
            'log_delete'         => '日志删除',
            'hook'               => 'Hook调试',
            'page'               => '单页管理',
            'tag'                => '标签管理',
            'link'               => '友情链接管理',
            'link_group'         => '链接分组管理',
            'slider'             => '轮播图管理',
            'database_backup'    => '数据库备份',
            'cache'              => '缓存管理',
            'upload_manage'      => '上传文件管理',
            'template_edit'      => '模板编辑',
            'static_html'        => '静态 HTML',
            'tag_guide'          => '模板标签手册',
            'tag_generator'      => '标签生成器',
            'custom_tag'         => '自定义标签',
            'plugin'             => '应用中心（总览）',
            'plugin.install'     => '插件安装',
            'plugin.uninstall'   => '插件卸载',
            'plugin.enable'      => '插件启用',
            'plugin.disable'     => '插件停用',
            'plugin.config'      => '插件配置',
        ];
        // 合并已安装插件声明的动态权限节点
        $dynamic = self::getDynamicPluginPermissions();
        return array_merge($map, $dynamic);
    }

    /**
     * 获取已启用插件声明的动态权限节点
     * 仅加载数据库中 enabled=1 的插件权限，未安装或未启用的插件不显示
     * @return array [permKey => label]
     */
    public static function getDynamicPluginPermissions() {
        $result = [];
        $pluginDir = APP_PATH . '/plugins';
        if (!is_dir($pluginDir)) {
            return $result;
        }

        // 查询数据库获取已启用的插件列表，未安装/未启用的插件不加载权限
        try {
            $db = \qbcms\Core\Database::getInstance();
            $rows = $db->fetchAll("SELECT name FROM " . $db->table('plugins') . " WHERE enabled = 1");
            $enabledPlugins = array_column($rows, 'name');
        } catch (\Exception $e) {
            $enabledPlugins = [];
        }

        if (empty($enabledPlugins)) {
            return $result;
        }

        foreach ($enabledPlugins as $name) {
            $jsonFile = $pluginDir . '/' . $name . '/plugin.json';
            if (!is_file($jsonFile)) {
                continue;
            }
            $meta = json_decode(file_get_contents($jsonFile), true);
            if (!is_array($meta) || empty($meta['permissions'])) {
                continue;
            }
            foreach ($meta['permissions'] as $perm) {
                $key = $perm['key'] ?? '';
                $label = $perm['label'] ?? $key;
                if ($key !== '') {
                    $result[$key] = $label;
                }
            }
        }
        return $result;
    }

    /**
     * 注册插件权限节点（安装时调用）
     * 自动将新权限追加到超级管理员角色
     * @param string $pluginName 插件标识名
     * @param array  $permissions 权限节点列表 [['key'=>'...','label'=>'...'],...]
     */
    public function registerPluginPermissions($pluginName, array $permissions) {
        if (empty($permissions)) {
            return;
        }
        // 只处理超级管理员角色（id=1），其他角色保持现有权限不变
        $role = $this->findById(1);
        if (!$role) {
            return;
        }
        $perms = self::parsePermissions($role['permissions'] ?? '[]');
        if (in_array('*', $perms, true)) {
            return; // 已有全部权限，无需追加
        }
        $newKeys = [];
        foreach ($permissions as $perm) {
            $key = is_array($perm) ? ($perm['key'] ?? '') : $perm;
            if ($key !== '' && !in_array($key, $perms, true)) {
                $newKeys[] = $key;
            }
        }
        if (empty($newKeys)) {
            return;
        }
        $merged = array_merge($perms, $newKeys);
        $this->updateById(1, ['permissions' => self::encodePermissions($merged)]);
    }

    /**
     * 注销插件权限节点（卸载时调用）
     * 从所有角色中移除该插件注册的权限键
     * @param string $pluginName 插件标识名
     */
    public function unregisterPluginPermissions($pluginName) {
        $prefix = 'plugin.' . $pluginName . '.';
        $roles = $this->getAllRoles();
        foreach ($roles as $role) {
            $perms = self::parsePermissions($role['permissions'] ?? '[]');
            if (in_array('*', $perms, true)) {
                continue; // 超级权限无需清理
            }
            $filtered = array_filter($perms, function ($p) use ($prefix, $pluginName) {
                // 移除以 plugin.{name}. 开头的键，或恰好等于 plugin.{name} 的键
                return strpos($p, $prefix) !== 0 && $p !== 'plugin.' . $pluginName;
            });
            $filtered = array_values($filtered);
            if (count($filtered) !== count($perms)) {
                $this->updateById($role['id'], ['permissions' => self::encodePermissions($filtered)]);
            }
        }
    }

    /**
     * 解析角色权限为数组
     * @param string $permissions 权限字段值（'*' 或 JSON 数组）
     * @return array 权限列表，'*' 返回 ['*']
     */
    public static function parsePermissions($permissions) {
        if ($permissions === '*' || $permissions === null) {
            return ['*'];
        }
        $arr = json_decode($permissions, true);
        return is_array($arr) ? $arr : [];
    }

    /**
     * 将权限数组编码为存储格式
     * @param array $perms 权限数组
     * @return string '*' 或 JSON 字符串
     */
    public static function encodePermissions($perms) {
        if (in_array('*', $perms)) {
            return '*';
        }
        return json_encode(array_values(array_unique($perms)));
    }
}
