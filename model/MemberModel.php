<?php
namespace model;

use qbcms\Core\Model;

/**
 * 会员模型
 * 管理注册会员的注册、登录、资料、投稿栏目权限等
 */
class MemberModel extends Model
{
    protected $table = 'members';

    /**
     * 注册会员
     * @param array $data [username, password(明文), email, phone, display_name]
     * @return array [success: bool, message: string, id: int]
     */
    public function register($data) {
        $username = trim($data['username'] ?? '');
        $password = $data['password'] ?? '';
        $email = trim($data['email'] ?? '');
        $phone = trim($data['phone'] ?? '');
        $displayName = trim($data['display_name'] ?? '');

        if (empty($username)) {
            return ['success' => false, 'message' => '用户名不能为空'];
        }
        if (mb_strlen($username) < 3 || mb_strlen($username) > 30) {
            return ['success' => false, 'message' => '用户名长度需在 3-30 个字符之间'];
        }
        if (empty($password) || strlen($password) < 6) {
            return ['success' => false, 'message' => '密码至少 6 位'];
        }

        // 检查用户名是否已存在
        $exists = $this->find('username = ?', [$username]);
        if ($exists) {
            // L1 修复：模糊提示，防止用户名枚举
            return ['success' => false, 'message' => '用户名或邮箱已被使用'];
        }

        // 如果填写了邮箱，检查邮箱是否已存在
        if (!empty($email)) {
            $emailExists = $this->find('email = ?', [$email]);
            if ($emailExists) {
                // L1 修复：与用户名冲突提示保持一致，防止邮箱枚举
                return ['success' => false, 'message' => '用户名或邮箱已被使用'];
            }
        }

        // 手机号统一归一化并校验唯一：短信找回密码按手机号定位账号，
        // 同一手机号挂多个账号会导致重置到非本人账号
        if ($phone !== '') {
            if (class_exists('\qbcms\Core\Sms')) {
                $phone = \qbcms\Core\Sms::normalizePhone($phone);
            }
            if ($phone !== '' && $this->find('phone = ?', [$phone])) {
                return ['success' => false, 'message' => '该手机号已被使用'];
            }
        }

        $displayName = $displayName ?: $username;

        $id = $this->insert([
            'username'     => $username,
            'password'     => password_hash($password, PASSWORD_DEFAULT),
            'email'        => $email,
            'phone'        => $phone,
            'display_name' => $displayName,
            'status'       => 1,
            'role_id'      => (int)site_config('member_register_default_role', 1),
            'reg_time'     => time(),
            'login_time'   => 0,
            'login_ip'     => '',
        ]);

        return ['success' => true, 'message' => '注册成功', 'id' => $id];
    }

    /**
     * 会员登录验证
     * @param string $username
     * @param string $password 明文密码
     * @return array [success: bool, message: string, member: array|null]
     */
    public function login($username, $password) {
        $username = trim($username);
        if (empty($username) || empty($password)) {
            return ['success' => false, 'message' => '用户名和密码不能为空', 'member' => null];
        }

        $member = $this->find('username = ?', [$username]);
        if (!$member) {
            return ['success' => false, 'message' => '用户名或密码错误', 'member' => null];
        }

        if ($member['status'] != 1) {
            return ['success' => false, 'message' => '账号已被禁用，请联系管理员', 'member' => null];
        }

        if (!password_verify($password, $member['password'])) {
            return ['success' => false, 'message' => '用户名或密码错误', 'member' => null];
        }

        // 更新登录信息
        $this->updateById($member['id'], [
            'login_time'  => time(),
            'login_ip'    => get_client_ip(),
            'login_count' => (int)($member['login_count'] ?? 0) + 1,
        ]);

        // 加载角色信息（含权限）
        $memberWithRole = $this->getByIdWithRole($member['id']);
        if ($memberWithRole) {
            $member = $memberWithRole;
        }

        // 不返回密码
        unset($member['password']);
        return ['success' => true, 'message' => '登录成功', 'member' => $member];
    }

    /**
     * 修改会员密码
     * @param int $memberId
     * @param string $oldPassword 旧密码
     * @param string $newPassword 新密码
     * @return array [success: bool, message: string]
     */
    public function changePassword($memberId, $oldPassword, $newPassword) {
        $member = $this->findById($memberId);
        if (!$member) {
            return ['success' => false, 'message' => '会员不存在'];
        }
        if (!password_verify($oldPassword, $member['password'])) {
            return ['success' => false, 'message' => '旧密码错误'];
        }
        if (strlen($newPassword) < 6) {
            return ['success' => false, 'message' => '新密码至少 6 位'];
        }
        $this->updateById($memberId, ['password' => password_hash($newPassword, PASSWORD_DEFAULT)]);
        return ['success' => true, 'message' => '密码修改成功'];
    }

    /**
     * 后台创建会员（直接设置密码，无需旧密码验证）
     * @param array $data
     * @return array [success, message, id]
     */
    public function adminCreate($data) {
        $username = trim($data['username'] ?? '');
        $password = $data['password'] ?? '';
        $email = trim($data['email'] ?? '');
        $phone = trim($data['phone'] ?? '');
        $qq = trim($data['qq'] ?? '');
        $wechat = trim($data['wechat'] ?? '');
        $displayName = trim($data['display_name'] ?? '');
        $status = isset($data['status']) ? (int)$data['status'] : 1;
        $gender = isset($data['gender']) ? (int)$data['gender'] : 0;
        $address = trim($data['address'] ?? '');
        $roleId = isset($data['role_id']) ? (int)$data['role_id'] : 0;

        if (empty($username)) {
            return ['success' => false, 'message' => '用户名不能为空'];
        }
        if (empty($password) || strlen($password) < 6) {
            return ['success' => false, 'message' => '密码至少 6 位'];
        }

        $exists = $this->find('username = ?', [$username]);
        if ($exists) {
            return ['success' => false, 'message' => '用户名已存在'];
        }

        $displayName = $displayName ?: $username;
        $id = $this->insert([
            'username'     => $username,
            'password'     => password_hash($password, PASSWORD_DEFAULT),
            'email'        => $email,
            'phone'        => $phone,
            'qq'           => $qq,
            'wechat'       => $wechat,
            'display_name' => $displayName,
            'gender'       => $gender,
            'address'      => $address,
            'role_id'      => $roleId,
            'status'       => $status,
            'reg_time'     => time(),
            'login_time'   => 0,
            'login_ip'     => '',
        ]);

        return ['success' => true, 'message' => '创建成功', 'id' => $id];
    }

    /**
     * 后台更新会员（密码可选更新）
     * @param int $id
     * @param array $data
     * @return array [success, message]
     */
    public function adminUpdate($id, $data) {
        $member = $this->findById($id);
        if (!$member) {
            return ['success' => false, 'message' => '会员不存在'];
        }

        $update = [
            'email'        => trim($data['email'] ?? ''),
            'phone'        => trim($data['phone'] ?? ''),
            'qq'           => trim($data['qq'] ?? ''),
            'wechat'       => trim($data['wechat'] ?? ''),
            'display_name' => trim($data['display_name'] ?? ''),
            'status'       => isset($data['status']) ? (int)$data['status'] : 1,
            'gender'       => isset($data['gender']) ? (int)$data['gender'] : 0,
            'address'      => trim($data['address'] ?? ''),
            'role_id'      => isset($data['role_id']) ? (int)$data['role_id'] : 0,
        ];

        // 头像（如果传了新路径）
        if (!empty($data['avatar'])) {
            $update['avatar'] = $data['avatar'];
        }

        if (empty($update['display_name'])) {
            $update['display_name'] = $member['username'];
        }

        // 如果填写了新密码则更新
        $newPassword = $data['password'] ?? '';
        if (!empty($newPassword)) {
            if (strlen($newPassword) < 6) {
                return ['success' => false, 'message' => '新密码至少 6 位'];
            }
            $update['password'] = password_hash($newPassword, PASSWORD_DEFAULT);
        }

        $this->updateById($id, $update);
        return ['success' => true, 'message' => '更新成功'];
    }

    /**
     * 按 ID 获取会员（含角色信息）
     */
    public function getByIdWithRole($id) {
        $sql = "SELECT m.*, r.name AS role_name, r.permissions AS role_permissions
                FROM " . $this->getTable() . " m
                LEFT JOIN " . $this->db->table('member_roles') . " r ON m.role_id = r.id
                WHERE m.id = ?";
        return $this->db->fetch($sql, [$id]);
    }

    /**
     * 后台会员列表（含角色名）
     */
    public function getAdminList($page = 1, $pageSize = 15) {
        $where = '1=1';
        $params = [];

        $total = $this->count($where, $params);
        $offset = ($page - 1) * $pageSize;
        $sql = "SELECT m.*, r.name AS role_name
                FROM " . $this->getTable() . " m
                LEFT JOIN " . $this->db->table('member_roles') . " r ON m.role_id = r.id
                ORDER BY m.id DESC
                LIMIT {$pageSize} OFFSET {$offset}";
        $list = $this->db->fetchAll($sql);

        foreach ($list as &$row) {
            unset($row['password']);
        }

        $totalPages = $total > 0 ? (int)ceil($total / $pageSize) : 1;
        return [
            'list'       => $list,
            'total'      => $total,
            'totalPages' => $totalPages,
            'page'       => $page,
            'pageSize'   => $pageSize,
        ];
    }

    /**
     * 获取会员可投稿的栏目 ID 列表
     * @param int $memberId
     * @return array [category_id, ...]
     */
    public function getCategories($memberId) {
        $memberId = (int)$memberId;
        $table = $this->db->table('member_categories');
        $rows = $this->db->fetchAll(
            "SELECT category_id FROM {$table} WHERE member_id = ?",
            [$memberId]
        );
        $ids = [];
        foreach ($rows as $row) {
            $ids[] = (int)$row['category_id'];
        }
        return $ids;
    }

    /**
     * 设置会员可投稿的栏目
     * @param int $memberId
     * @param array $categoryIds
     */
    public function setCategories($memberId, $categoryIds) {
        $memberId = (int)$memberId;
        $table = $this->db->table('member_categories');

        // 先清空旧权限
        $this->db->query(
            "DELETE FROM {$table} WHERE member_id = ?",
            [$memberId]
        );

        // 写入新权限
        foreach ($categoryIds as $cid) {
            $cid = (int)$cid;
            if ($cid > 0) {
                $this->db->query(
                    "INSERT INTO {$table} (member_id, category_id) VALUES (?, ?)",
                    [$memberId, $cid]
                );
            }
        }
    }

    /**
     * 检查会员是否有权投稿某栏目
     * @param int $memberId
     * @param int $categoryId
     * @return bool
     */
    public function canContribute($memberId, $categoryId) {
        $memberId = (int)$memberId;
        $categoryId = (int)$categoryId;
        $table = $this->db->table('member_categories');
        $row = $this->db->fetch(
            "SELECT COUNT(*) AS cnt FROM {$table} WHERE member_id = ? AND category_id = ?",
            [$memberId, $categoryId]
        );
        return $row && (int)$row['cnt'] > 0;
    }

    /**
     * 获取会员的投稿列表（分页）
     * @param int $memberId
     * @param int $page
     * @param int $pageSize
     * @return array
     */
    public function getMemberArticles($memberId, $page = 1, $pageSize = 10) {
        $memberId = (int)$memberId;
        $table = $this->db->table('articles');
        $catTable = $this->db->table('categories');

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$table} WHERE member_id = ?",
            [$memberId]
        );

        $offset = ($page - 1) * $pageSize;
        $sql = "SELECT a.*, c.name AS category_name
                FROM {$table} a
                LEFT JOIN {$catTable} c ON a.category_id = c.id
                WHERE a.member_id = ?
                ORDER BY a.id DESC
                LIMIT {$offset}, {$pageSize}";
        $list = $this->db->fetchAll($sql, [$memberId]);

        $totalPages = $total > 0 ? (int)ceil($total / $pageSize) : 1;
        return [
            'list'       => $list,
            'total'      => $total,
            'totalPages' => $totalPages,
            'page'       => $page,
            'pageSize'   => $pageSize,
        ];
    }

    /**
     * 获取会员的评论列表（分页，带文章标题）
     */
    public function getMemberComments($memberId, $page = 1, $pageSize = 10) {
        $memberId = (int)$memberId;
        $table = $this->db->table('comments');

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$table} WHERE member_id = ?",
            [$memberId]
        );

        $offset = ($page - 1) * $pageSize;
        // 多态互动：不再 JOIN articles —— 模型 / 专题 / 留言目标的 article_id 会与同号文章错配，
        // 目标标题与链接统一交由 InteractionTarget 按 (target_type, target_key) 解析。
        $sql = "SELECT c.* FROM {$table} c
                WHERE c.member_id = ?
                ORDER BY c.id DESC
                LIMIT {$offset}, {$pageSize}";

        $list = $this->db->fetchAll($sql, [$memberId]);
        $totalPages = $total > 0 ? (int)ceil($total / $pageSize) : 1;
        return [
            'list'       => $list,
            'total'      => $total,
            'totalPages' => $totalPages,
            'page'       => $page,
            'pageSize'   => $pageSize,
        ];
    }

    /**
     * 获取会员的留言列表（分页）
     */
    public function getMemberGuestbook($memberId, $page = 1, $pageSize = 10) {
        $memberId = (int)$memberId;
        $table = $this->db->table('guestbook');

        $total = (int)$this->db->fetchColumn(
            "SELECT COUNT(*) FROM {$table} WHERE member_id = ?",
            [$memberId]
        );

        $offset = ($page - 1) * $pageSize;
        $sql = "SELECT * FROM {$table} WHERE member_id = ? ORDER BY id DESC LIMIT {$offset}, {$pageSize}";
        $list = $this->db->fetchAll($sql, [$memberId]);

        $totalPages = $total > 0 ? (int)ceil($total / $pageSize) : 1;
        return [
            'list'       => $list,
            'total'      => $total,
            'totalPages' => $totalPages,
            'page'       => $page,
            'pageSize'   => $pageSize,
        ];
    }
}
