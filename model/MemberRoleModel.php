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
            return false; // 内置角色（id=1）不可删除；注册默认角色由系统设置决定，可随时改选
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
    public static function basePermissionMap() {
        $map = [
            'dashboard'     => '会员中心',
            'profile'       => '修改资料',
            'contribution'  => '投稿',
            'comment'       => '发表评论',
            'guestbook'     => '发表留言',
            'favorite'      => '文章收藏',
            // B0 业务域权限键：与 BizRegistry 的 perm 字段一一对应
            'apply'         => '业务办理',
            'order'         => '服务工单办理',
            'message'       => '业务消息',
        ];

        // 业务类型数据化后，后台新建的类型可能引入新权限键：
        // 合并业务类型表派生的权限键，保证「会员角色」页可勾选、新建业务能被授权。
        if (class_exists('\\qbcms\\Core\\BizRegistry')) {
            foreach (\qbcms\Core\BizRegistry::permLabels() as $key => $label) {
                if (!isset($map[$key])) {
                    $map[$key] = $label;
                }
            }
        }
        return $map;
    }

    /**
     * 权限点映射（授权页最终口径）：注册表名称覆盖代码默认名
     */
    public static function getPermissionMap() {
        $map = self::basePermissionMap();
        try {
            if (class_exists('\qbcms\Core\PermissionRegistry')) {
                $reg = new \qbcms\Core\PermissionRegistry();
                foreach ($reg->labels('member') as $k => $v) {
                    if ($k !== '' && $v !== '') {
                        $map[$k] = $v;
                    }
                }
                // 注册表停用的权限点必须从授权页移除，否则代码默认清单会把它又带回来
                foreach ($reg->disabled('member') as $k) {
                    unset($map[$k]);
                }
            }
        } catch (\Throwable $e) {
        }
        return $map;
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

    /**
     * 幂等补齐 categories 列（兼容老库：角色表尚无该列时自动 ALTER）
     * 供后台角色编辑/保存入口调用，避免保存时报「no such column: categories」。
     * @return bool 本次是否真正加了列
     */
    public function ensureCategoriesColumn() {
        try {
            $ddl = new \qbcms\Core\Db\DDL();
            return $ddl->addColumn('member_roles', 'categories', [
                'type' => 'text', 'nullable' => false, 'default' => '',
            ]);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 解析角色可投稿栏目（兼容老库无 categories 列的情况）
     * @param mixed $categories JSON 数组字符串 / '*' / null
     * @return array [category_id, ...]
     */
    public static function parseCategories($categories) {
        if ($categories === '*' || $categories === null) {
            return ['*'];
        }
        $arr = json_decode($categories, true);
        return is_array($arr) ? $arr : [];
    }

    /**
     * 编码角色可投稿栏目为存储字符串
     * '*' 表示该角色可向所有栏目投稿（与权限的 '*' 语义一致）
     * @param array $ids
     * @return string
     */
    public static function encodeCategories($ids) {
        if (in_array('*', $ids)) {
            return '*';
        }
        $out = [];
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id > 0) {
                $out[] = $id;
            }
        }
        return json_encode(array_values(array_unique($out)));
    }
}
