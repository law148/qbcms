<?php
namespace model;

use qbcms\Core\Model;

/**
 * 会员角色模型
 * 处理会员角色 CRUD 与权限映射
 * 权限存储格式：'*' = 全部权限，JSON 数组 = 指定权限列表
 */
class MemberRoleModel extends Model
{
    protected $table = 'member_roles';

    public function getAllRoles() {
        return $this->findAll('*', '1=1', [], 'id ASC');
    }

    public function getById($id) {
        return $this->findById($id);
    }

    public function createRole($data) {
        return $this->insert($data);
    }

    public function updateRole($id, $data) {
        return $this->updateById($id, $data);
    }

    public function deleteRole($id) {
        if ($id == 1) {
            return false; // 默认角色不可删除
        }
        // 检查是否有会员关联
        $memberModel = new MemberModel();
        $count = $memberModel->count('role_id = ?', [$id]);
        if ($count > 0) {
            return false;
        }
        return $this->deleteById($id);
    }

    public function countRoles() {
        return $this->count();
    }

    /**
     * 前台权限点定义映射
     */
    public static function getPermissionMap() {
        return [
            'dashboard'     => '会员中心',
            'profile'       => '修改资料',
            'contribution'  => '投稿',
            'comment'       => '发表评论',
            'guestbook'     => '发表留言',
            'favorite'      => '文章收藏',
        ];
    }

    public static function parsePermissions($permissions) {
        if ($permissions === '*' || $permissions === null) {
            return ['*'];
        }
        $arr = json_decode($permissions, true);
        return is_array($arr) ? $arr : [];
    }

    public static function encodePermissions($perms) {
        if (in_array('*', $perms)) {
            return '*';
        }
        return json_encode(array_values(array_unique($perms)));
    }
}
