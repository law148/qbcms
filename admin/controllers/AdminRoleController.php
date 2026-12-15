<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;
use model\AdminRoleModel;

/**
 * 管理角色控制器
 * 创建、编辑、删除管理组（角色），指定权限
 */
class AdminRoleController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 角色列表
     */
    public function index() {
        $error = input('error', '', 'get');
        $success = input('success', 0, 'get');

        $roleModel = new AdminRoleModel();
        $roles = $roleModel->getAllRoles();

        // 为每个角色附加管理员数量
        $adminModel = $this->model('Admin');
        foreach ($roles as &$role) {
            $role['admin_count'] = $adminModel->countByRole($role['id']);
            $role['perm_list'] = AdminRoleModel::parsePermissions($role['permissions']);
        }
        unset($role);

        $this->adminDisplay('admin_role_index', [
            'roles'    => $roles,
            'error'    => $error,
            'success'  => $success,
            'admin'    => $this->getAdmin(),
        ]);
    }

    /**
     * 创建/编辑角色表单
     */
    public function form() {
        $id = (int)input('id', 0, 'get');
        $roleModel = new AdminRoleModel();
        $permMap = AdminRoleModel::getPermissionMap();
        // 权限点注册表里的分组覆盖授权页硬编码分组（未设置时回退硬编码）
        $registryGroups = [];
        try {
            $registryGroups = (new \qbcms\Core\PermissionRegistry())->groups('admin');
        } catch (\Throwable $e) {
            $registryGroups = [];
        }

        $role = null;
        $selectedPerms = [];
        $isSuper = false;

if ($id > 0) {
            $role = $roleModel->getById($id);
            if (!$role) {
                redirect(admin_url('AdminRole'));
            }
            $selectedPerms = AdminRoleModel::parsePermissions($role['permissions']);
            $isSuper = in_array('*', $selectedPerms);
            // M1 修复：非超管不得查看/编辑超管角色
            if ($id == 1 || $isSuper) {
                $currentPerms = $_SESSION['admin_permissions'] ?? [];
                if (!in_array('*', $currentPerms)) {
                    redirect(admin_url('AdminRole', 'index', ['error' => urlencode('无权限操作超管角色')]));
                }
            }
        }

        $this->adminDisplay('admin_role_form', [
            'role'           => $role,
            'permMap'        => $permMap,
            'registryGroups' => $registryGroups,
            'selectedPerms'  => $selectedPerms,
            'isSuper'        => $isSuper,
            'admin'         => $this->getAdmin(),
        ]);
    }

    /**
     * 保存角色（创建或更新）
     */
    public function save() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('AdminRole'));
        }

        $id = (int)input('id', 0, 'post');
        $name = trim(input('name', '', 'post'));
        $description = trim(input('description', '', 'post'));
        $perms = input('perms', [], 'post');
        $isSuper = (int)input('is_super', 0, 'post');

if (empty($name)) {
            redirect(admin_url('AdminRole', 'form', ['id' => $id > 0 ? $id : 0, 'error' => urlencode('角色名称不能为空')]));
        }

// M1 修复：仅超管可设置超管角色或编辑超管角色
        $currentPerms = $_SESSION['admin_permissions'] ?? [];
        if (($isSuper == 1 || $id == 1) && !in_array('*', $currentPerms)) {
            redirect(admin_url('AdminRole', 'index', ['error' => urlencode('无权限操作超管角色')]));
        }

        // M-01 修复：非超管提交的权限集必须是自身权限子集，且不得含通配 '*'（否则等同提权）
        if ($isSuper != 1 && $id != 1) {
            $excess = AdminRoleModel::excessPerms($perms, $currentPerms);
            if (!empty($excess)) {
                Log::record('role', 'deny', $id, $name);
                redirect(admin_url('AdminRole', 'index', [
                    'error' => urlencode('不能分配超出自身权限的项：' . implode(',', array_slice($excess, 0, 5))),
                ]));
            }
        }

        // 处理权限
        if ($isSuper == 1 || $id == 1) {
            $permissions = '*';
        } else {
            $permissions = AdminRoleModel::encodePermissions($perms);
        }

        $roleModel = new AdminRoleModel();

        $data = [
            'name'        => $name,
            'description' => $description,
            'permissions' => $permissions,
            'status'      => 1,
        ];

        if ($id > 0) {
            // 编辑：超级管理员角色保持全部权限
            if ($id == 1) {
                $data['name'] = '超级管理员';
                $data['permissions'] = '*';
            }
            $roleModel->updateRole($id, $data);
            Log::record('role', 'edit', $id, $name);
            redirect(admin_url('AdminRole') . '&success=1');
        } else {
            $data['create_time'] = time();
            $newId = $roleModel->createRole($data);
            Log::record('role', 'add', $newId, $name);
            redirect(admin_url('AdminRole') . '&success=2');
        }
    }

    /**
     * 删除角色
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('AdminRole'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('AdminRole'));
        }

        if ($id == 1) {
            redirect(admin_url('AdminRole', 'index', ['error' => urlencode('超级管理员角色不可删除')]));
        }

        $roleModel = new AdminRoleModel();
        $role = $roleModel->getById($id);
        $result = $roleModel->deleteRole($id);

        if ($result === false) {
            redirect(admin_url('AdminRole', 'index', ['error' => urlencode('该角色下仍有管理员，无法删除')]));
        }

        Log::record('role', 'delete', $id, $role['name'] ?? '');
        redirect(admin_url('AdminRole') . '&success=3');
    }
}
