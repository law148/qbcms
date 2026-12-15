<?php
namespace model;

use qbcms\Core\Model;

/**
 * 管理员模型
 * 处理管理员登录验证
 */
class AdminModel extends Model
{
    protected $table = 'admins';

    /**
     * 按用户名查找管理员
     */
    public function findByUsername($username) {
        return $this->find('username = ?', [$username]);
    }

    /**
     * 验证登录
     * @param string $username 用户名
     * @param string $password 明文密码
     * @return array|false 验证通过返回管理员数组，否则 false
     */
    public function verifyLogin($username, $password) {
        $admin = $this->findByUsername($username);
        if (!$admin) {
            return false;
        }
        if (!password_verify($password, $admin['password'])) {
            return false;
        }
        return $admin;
    }

    /**
     * 更新登录信息
     */
    public function updateLoginInfo($id, $ip) {
        $this->updateById($id, [
            'login_time' => time(),
            'login_ip' => $ip,
        ]);
    }

    /**
     * 获取所有管理员（含角色名）
     */
    public function getAllAdmins() {
        $sql = "SELECT a.*, r.name AS role_name
                FROM " . $this->getTable() . " a
                LEFT JOIN " . $this->db->table('admin_roles') . " r ON a.role_id = r.id
                ORDER BY a.id ASC";
        return $this->db->fetchAll($sql);
    }

    /**
     * 按 ID 获取管理员（含角色信息）
     */
    public function getById($id) {
        $sql = "SELECT a.*, r.name AS role_name, r.permissions AS role_permissions
                FROM " . $this->getTable() . " a
                LEFT JOIN " . $this->db->table('admin_roles') . " r ON a.role_id = r.id
                WHERE a.id = ?";
        return $this->db->fetch($sql, [$id]);
    }

    /**
     * 创建管理员
     */
    public function createAdmin($data) {
        return $this->insert($data);
    }

    /**
     * 统计指定角色的管理员数量
     */
    public function countByRole($roleId) {
        return $this->count('role_id = ?', [$roleId]);
    }

    /**
     * 管理员显示名映射：id => 昵称优先、空回退用户名
     *
     * 老库尚未补 nickname 列时自动回退为只取 username，不抛错。
     *
     * @return array<int,string>
     */
    public function displayNameMap() {
        return $this->buildDisplayNameMap('id');
    }

    /**
     * 管理员显示名映射：username => 昵称优先、空回退用户名
     *
     * 供只存了管理员用户名的历史数据（如操作日志）反查显示名。
     *
     * @return array<string,string>
     */
    public function displayNameByUsernameMap() {
        return $this->buildDisplayNameMap('username');
    }

    /**
     * 构建显示名映射
     *
     * @param string $key id|username
     * @return array
     */
    private function buildDisplayNameMap($key) {
        $rows = [];
        try {
            $rows = $this->db->fetchAll(
                'SELECT id, username, nickname FROM ' . $this->getTable() . ' ORDER BY id ASC'
            );
        } catch (\Throwable $e) {
            try {
                $rows = $this->db->fetchAll(
                    'SELECT id, username FROM ' . $this->getTable() . ' ORDER BY id ASC'
                );
            } catch (\Throwable $e2) {
                $rows = [];
            }
        }
        $map = [];
        foreach ($rows as $row) {
            $mapKey = ($key === 'username') ? (string)$row['username'] : (int)$row['id'];
            if ($mapKey === '' || $mapKey === 0) {
                continue;
            }
            $map[$mapKey] = admin_display_name($row);
        }
        return $map;
    }
}
