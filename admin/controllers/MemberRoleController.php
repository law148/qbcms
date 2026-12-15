<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;
use model\MemberRoleModel;
use model\MemberModel;

/**
 * 会员角色管理控制器
 * 创建、编辑、删除会员角色，指定前台权限
 */
class MemberRoleController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 会员角色列表
     */
    public function index() {
        $error = input('error', '', 'get');
        $success = input('success', 0, 'get');

        $roleModel = new MemberRoleModel();
        $roles = $roleModel->getAllRoles();

        // 为每个角色附加会员数量
        $memberModel = new MemberModel();
        foreach ($roles as &$role) {
            $role['member_count'] = $memberModel->count('role_id = ?', [$role['id']]);
            $role['perm_list'] = MemberRoleModel::parsePermissions($role['permissions']);
        }
unset($role);

        // 注册默认角色取自系统设置（与「内置角色 id=1」是两个概念，前者可随时改选）
        $defaultRoleId = (int)site_config('member_register_default_role', 1);

        $this->adminDisplay('member_role_index', [
            'roles'         => $roles,
            'defaultRoleId' => $defaultRoleId,
            'error'         => $error,
            'success'       => $success,
            'admin'         => $this->getAdmin(),
        ]);
    }

    /**
     * 创建/编辑会员角色表单
     */
    public function form() {
        $id = (int)input('id', 0, 'get');
        $roleModel = new MemberRoleModel();
        $permMap = MemberRoleModel::getPermissionMap();

        $role = null;
        $selectedPerms = [];
        $isSuper = false;

        if ($id > 0) {
            $role = $roleModel->getById($id);
            if (!$role) {
                redirect(admin_url('MemberRole'));
            }
            $selectedPerms = MemberRoleModel::parsePermissions($role['permissions']);
            $isSuper = in_array('*', $selectedPerms);
        }

$this->adminDisplay('member_role_form', [
            'role'           => $role,
            'permMap'        => $permMap,
            'selectedPerms'  => $selectedPerms,
            'isSuper'        => $isSuper,
            'defaultRoleId'  => (int)site_config('member_register_default_role', 1),
            'admin'         => $this->getAdmin(),
        ]);
    }

    /**
     * 保存会员角色（创建或更新）
     */
    public function save() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('MemberRole'));
        }

        $id = (int)input('id', 0, 'post');
        $name = trim(input('name', '', 'post'));
        $description = trim(input('description', '', 'post'));
        $perms = input('perms', [], 'post');
        $isSuper = (int)input('is_super', 0, 'post');
        $status = (int)input('status', 1, 'post');

        if (empty($name)) {
            redirect(admin_url('MemberRole', 'form', ['id' => $id > 0 ? $id : 0, 'error' => urlencode('角色名称不能为空')]));
        }

        // 处理权限：内置角色不再强制全部权限（权限集合可配置）
        if ($isSuper == 1) {
            $permissions = '*';
        } else {
            $permissions = MemberRoleModel::encodePermissions($perms);
        }

        $roleModel = new MemberRoleModel();

        $data = [
            'name'        => $name,
            'description' => $description,
            'permissions' => $permissions,
            'status'      => $status,
        ];

if ($id > 0) {
            // 编辑：内置角色（id=1）保护名称与启用状态（权限集合可自由配置）；
            // 注册默认角色由系统设置的 member_register_default_role 决定，与此保护逻辑无关
            if ($id == 1) {
                $data['name'] = '普通会员';
                $data['status'] = 1;
            }
            $roleModel->updateRole($id, $data);
            Log::record('member_role', 'edit', $id, $name);
            redirect(admin_url('MemberRole') . '&success=1');
        } else {
            $data['create_time'] = time();
            $newId = $roleModel->createRole($data);
            Log::record('member_role', 'add', $newId, $name);
            redirect(admin_url('MemberRole') . '&success=2');
        }
    }

    /**
     * 删除会员角色
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('MemberRole'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('MemberRole'));
        }

        if ($id == 1) {
            redirect(admin_url('MemberRole', 'index', ['error' => urlencode('内置角色不可删除（如需调整注册默认角色，请在系统设置中改选）')]));
        }

        $roleModel = new MemberRoleModel();
        $role = $roleModel->getById($id);
        $result = $roleModel->deleteRole($id);

        if ($result === false) {
            redirect(admin_url('MemberRole', 'index', ['error' => urlencode('该角色下仍有会员，无法删除')]));
        }

        Log::record('member_role', 'delete', $id, $role['name'] ?? '');
        redirect(admin_url('MemberRole') . '&success=3');
    }
}
