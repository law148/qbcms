<?php
/**
 * PermissionRegistry - 权限点注册表
 *
 * 解决的问题：后台与会员的权限点名称此前分散在 AdminRoleModel / MemberRoleModel 的
 * 硬编码数组里，插件与新功能只能改代码才能出现在授权页。
 *
 * 设计：
 *   - permission_defs 表保存权限点（name 唯一），scope 区分 admin / member；
 *   - ensure() 幂等建表，并把代码内的默认权限点补录进表（已存在的不覆盖，保留运营改过的名称）；
 *   - labels($scope) 返回 name => label，授权页从这里取名称；
 *   - 权限判定仍然按 name 比对，本类只负责「名称与分组」这一层元数据。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

use qbcms\Core\Db\DDL;

class PermissionRegistry
{
    const TABLE = 'permission_defs';

    const SCOPE_ADMIN  = 'admin';
    const SCOPE_MEMBER = 'member';

    /** @var Database */
    private $db;
    /** @var DDL */
    private $ddl;
    /** @var bool */
    private $ensured = false;

    /** @var array|null 权限点原始行缓存（一次查询，多次复用） */
    private $rowsCache = null;

    public function __construct($db = null, $ddl = null)
    {
        $this->db  = $db ?: Database::getInstance();
        $this->ddl = $ddl ?: new DDL($this->db);
    }

    /**
     * 建表并补录默认权限点（幂等）
     * @return void
     */
    public function ensure()
    {
        if ($this->ensured) {
            return;
        }
        if (!$this->ddl->hasTable(self::TABLE)) {
            $this->ddl->createTable(self::TABLE, [
                'id'          => ['type' => 'int', 'auto_increment' => true],
                'name'        => ['type' => 'text', 'length' => 64, 'nullable' => false, 'default' => ''],
                'label'       => ['type' => 'text', 'length' => 64, 'nullable' => false, 'default' => ''],
                'group_key'   => ['type' => 'text', 'length' => 64, 'nullable' => false, 'default' => ''],
                'scope'       => ['type' => 'text', 'length' => 16, 'nullable' => false, 'default' => 'admin'],
                'sort_order'  => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'is_system'   => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'status'      => ['type' => 'int', 'nullable' => false, 'default' => 1],
                'create_time' => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'update_time' => ['type' => 'int', 'nullable' => false, 'default' => 0],
            ], [
                'primary_key' => 'id',
                'keys' => [
                    ['columns' => ['name'], 'unique' => true, 'name' => 'permission_name_uniq'],
                    ['columns' => ['scope'], 'unique' => false, 'name' => 'permission_scope_idx'],
                ],
            ]);
            try {
                $this->ddl->createIndex(self::TABLE, ['name'], true, 'permission_name_uniq');
                $this->ddl->createIndex(self::TABLE, ['scope'], false, 'permission_scope_idx');
            } catch (\Throwable $e) {
            }
        }

        // 一次取出现有权限键，避免每个默认权限点各查一次（授权页单次加载可省掉数十次小查询）
        $existing = [];
        try {
            foreach ($this->db->fetchAll('SELECT name FROM ' . $this->db->table(self::TABLE)) as $row) {
                $existing[(string)$row['name']] = true;
            }
        } catch (\Throwable $e) {
            $existing = [];
        }

        $now = time();
        $inserted = false;
        foreach (self::defaults() as $scope => $items) {
            $order = 0;
            foreach ($items as $name => $label) {
                $order += 10;
                if (isset($existing[(string)$name])) {
                    continue;
                }
                try {
                    $this->db->insert(self::TABLE, [
                        'name'        => (string)$name,
                        'label'       => (string)$label,
                        'group_key'   => $scope === self::SCOPE_MEMBER ? 'member' : 'admin',
                        'scope'       => $scope,
                        'sort_order'  => $order,
                        'is_system'   => 1,
                        'status'      => 1,
                        'create_time' => $now,
                        'update_time' => $now,
                    ]);
                    $inserted = true;
                } catch (\Throwable $e) {
                    // 单条失败不影响其余权限点注入
                }
            }
        }
        $this->ensured = true;
        if ($inserted) {
            $this->rowsCache = null;
        }
    }

    /**
     * 代码内默认权限点（名称 => 显示名）
     * @return array scope => [name => label]
     */
    public static function defaults()
    {
        $admin = [];
        if (class_exists('\\model\\AdminRoleModel')) {
            $admin = \model\AdminRoleModel::basePermissionMap();
        }
        $member = [];
        if (class_exists('\\model\\MemberRoleModel')) {
            $member = \model\MemberRoleModel::basePermissionMap();
        }
        return [self::SCOPE_ADMIN => $admin, self::SCOPE_MEMBER => $member];
    }

    /**
     * 权限点列表
     * @param string $scope admin / member，空取全部
     * @return array
     */
    public function all($scope = '', $enabledOnly = true)
    {
        $rows = $this->loadRows();
        $out = [];
        foreach ($rows as $row) {
            if ($scope !== '' && (string)($row['scope'] ?? '') !== $scope) {
                continue;
            }
            if ($enabledOnly && (int)($row['status'] ?? 1) !== 1) {
                continue;
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * 一次查询读取全部权限点并缓存
     * @return array
     */
    private function loadRows()
    {
        if ($this->rowsCache !== null) {
            return $this->rowsCache;
        }
        $this->ensure();
        try {
            $this->rowsCache = $this->db->fetchAll(
                'SELECT name, label, group_key, scope, sort_order, status, is_system FROM '
                . $this->db->table(self::TABLE)
                . ' ORDER BY scope ASC, sort_order ASC, id ASC'
            );
        } catch (\Throwable $e) {
            $this->rowsCache = [];
        }
        return $this->rowsCache;
    }

    /**
     * 授权页使用的名称映射
     * @param string $scope
     * @return array name => label
     */
    public function labels($scope = self::SCOPE_ADMIN)
    {
        $out = [];
        foreach ($this->all($scope, true) as $row) {
            $name = (string)($row['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[$name] = (string)($row['label'] ?? '') !== '' ? (string)$row['label'] : $name;
        }
        return $out;
    }

    /**
     * 已停用的权限键（授权页需要据此从代码默认清单里剔除）
     * @param string $scope
     * @return array
     */
    public function disabled($scope = self::SCOPE_ADMIN)
    {
        $out = [];
        foreach ($this->loadRows() as $row) {
            if ((string)($row['scope'] ?? '') !== $scope) {
                continue;
            }
            if ((int)($row['status'] ?? 1) === 0) {
                $name = (string)($row['name'] ?? '');
                if ($name !== '') {
                    $out[] = $name;
                }
            }
        }
        return $out;
    }

    /**
     * 授权页分组：name => group_key（仅启用项）
     * @param string $scope
     * @return array
     */
    public function groups($scope = self::SCOPE_ADMIN)
    {
        $out = [];
        foreach ($this->all($scope, true) as $row) {
            $name = (string)($row['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $out[$name] = trim((string)($row['group_key'] ?? ''));
        }
        return $out;
    }

    /**
     * 新增或更新权限点
     *
     * @param array $data name/label/group_key/scope/sort_order/status
     * @return array ['ok'=>bool,'reason'=>string]
     */
    public function save(array $data)
    {
        $this->ensure();
        $name = strtolower(trim((string)($data['name'] ?? '')));
        if ($name === '' || !preg_match('/^[a-z][a-z0-9_.]{0,63}$/', $name)) {
            return ['ok' => false, 'reason' => '权限键需以小写字母开头，仅含小写字母、数字、下划线与点'];
        }
        $scope = (string)($data['scope'] ?? self::SCOPE_ADMIN) === self::SCOPE_MEMBER ? self::SCOPE_MEMBER : self::SCOPE_ADMIN;
        $label = trim((string)($data['label'] ?? ''));
        if ($label === '') {
            $label = $name;
        }
        $now = time();
        $row = [
            'label'       => mb_substr($label, 0, 64),
            'group_key'   => mb_substr(trim((string)($data['group_key'] ?? '')), 0, 64),
            'scope'       => $scope,
            'sort_order'  => (int)($data['sort_order'] ?? 0),
            'status'      => ((int)($data['status'] ?? 1) === 1) ? 1 : 0,
            'update_time' => $now,
        ];
        try {
            $exists = false;
            foreach ($this->loadRows() as $cached) {
                if ((string)($cached['name'] ?? '') === $name) {
                    $exists = true;
                    break;
                }
            }
            if ($exists) {
                $this->db->update(self::TABLE, $row, 'name = ?', [$name]);
            } else {
                $row['name']        = $name;
                $row['is_system']   = 0;
                $row['create_time'] = $now;
                $this->db->insert(self::TABLE, $row);
            }
        } catch (\Throwable $e) {
            return ['ok' => false, 'reason' => '保存失败：' . $e->getMessage()];
        }
        $this->rowsCache = null;
        return ['ok' => true, 'reason' => ''];
    }
}