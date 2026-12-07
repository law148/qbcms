<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;
use model\AdminRoleModel;

/**
 * 管理员账号管理控制器
 * 创建、编辑、删除管理员，分配角色
 */
class AdminAccountController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 管理员列表
     */
    public function index() {
        $error = input('error', '', 'get');
        $success = input('success', 0, 'get');

        $adminModel = $this->model('Admin');
        $list = $adminModel->getAllAdmins();

        $currentAdminId = (int)($_SESSION['admin_id'] ?? 0);

        $this->adminDisplay('admin_account_index', [
            'list'             => $list,
            'error'            => $error,
            'success'          => $success,
            'admin'            => $this->getAdmin(),
            'current_admin_id' => $currentAdminId,
        ]);
    }

    /**
     * 创建/编辑管理员表单
     */
    public function form() {
        $id = (int)input('id', 0, 'get');
        $error = input('error', '', 'get');

        $roleModel = new AdminRoleModel();
        $roles = $roleModel->getAllRoles();

        $adminModel = $this->model('Admin');
        $editAdmin = null;
        if ($id > 0) {
            $editAdmin = $adminModel->getById($id);
            if (!$editAdmin) {
                redirect(admin_url('AdminAccount'));
            }
            // M1 修复：非超管不得查看/编辑超管账号
            if ((int)$editAdmin['role_id'] === 1) {
                $currentPerms = $_SESSION['admin_permissions'] ?? [];
                if (!in_array('*', $currentPerms)) {
                    redirect(admin_url('AdminAccount', 'index', ['error' => urlencode('无权限操作超管账号')]));
                }
            }
        }

        $this->adminDisplay('admin_account_form', [
            'editAdmin' => $editAdmin,
            'roles'     => $roles,
            'error'     => $error,
            'admin'     => $this->getAdmin(),
        ]);
    }

    /**
     * 保存管理员（创建或更新）
     */
    public function save() {
        // 方法级权限校验（与控制器级拦截形成防御纵深）
        if (!$this->hasPermission('admin_account')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('AdminAccount'));
        }

        $id = (int)input('id', 0, 'post');
        $username = trim(input('username', '', 'post'));
        $password = input('password', '', 'post');
        $roleId = (int)input('role_id', 0, 'post');
        // 中文昵称：仅用于后台显示，登录仍用 username；留空则回退显示用户名
        $nickname = normalize_admin_nickname(input('nickname', '', 'post'));
        $currentAdminId = (int)($_SESSION['admin_id'] ?? 0);

        if (empty($username)) {
            redirect(admin_url('AdminAccount', 'form', ['id' => $id, 'error' => urlencode('用户名不能为空')]));
        }

        if ($roleId <= 0) {
            redirect(admin_url('AdminAccount', 'form', ['id' => $id, 'error' => urlencode('请选择角色')]));
        }

        $adminModel = $this->model('Admin');
        $roleModel = new AdminRoleModel();

        // 统一口径：超级管理员（id=1）的用户名不可修改，与个人信息页一致
        // （表单对该账号已 readonly，正常提交回传原值；此处仅对篡改请求做归一化兜底）
        if ($id === 1) {
            $superRow = $adminModel->getById(1);
            if ($superRow) {
                $username = $superRow['username'];
            }
        }

        // 检查用户名唯一性
        $existing = $adminModel->findByUsername($username);
        if ($existing && (int)$existing['id'] !== $id) {
            redirect(admin_url('AdminAccount', 'form', ['id' => $id, 'error' => urlencode('用户名已存在')]));
        }

        // 确保角色存在且启用
        $role = $roleModel->getById($roleId);
        if (!$role) {
            redirect(admin_url('AdminAccount', 'form', ['id' => $id, 'error' => urlencode('角色不存在')]));
        }

        // M1 修复：仅超管可分配超管角色或编辑超管账号
        $currentPerms = $_SESSION['admin_permissions'] ?? [];
        if (($roleId == 1 || $id == 1) && !in_array('*', $currentPerms)) {
            redirect(admin_url('AdminAccount', 'index', ['error' => urlencode('无权限操作超管账号')]));
        }

        if ($id > 0) {
            // ===== 编辑 =====
            $isSuperAdmin = ($id === 1);
            $isSelfEdit = ($id === $currentAdminId);

            // 超级管理员的角色不可更改
            if ($isSuperAdmin) {
                $roleId = 1;
            }

            // 不能更改自己的角色（防止锁死自己）
            if ($isSelfEdit && !$isSuperAdmin) {
                $currentAdmin = $adminModel->getById($currentAdminId);
                if ($currentAdmin && (int)$currentAdmin['role_id'] !== $roleId) {
                    redirect(admin_url('AdminAccount', 'form', ['id' => $id, 'error' => urlencode('不能修改自己的角色，请由其他管理员操作')]));
                }
            }

            $data = [
                'username' => $username,
                'nickname' => $nickname,
                'role_id'  => $roleId,
            ];

            // 密码为空则不修改，有值则更新（L4 修复：增加密码强度校验）
            if (!empty($password)) {
                $strength = validate_password_strength($password);
                if (!$strength['valid']) {
                    redirect(admin_url('AdminAccount', 'form', ['id' => $id, 'error' => urlencode($strength['message'])]));
                }
                $data['password'] = password_hash($password, PASSWORD_BCRYPT);
            }

            $adminModel->updateById($id, $data);

            // 如果编辑的是当前管理员，同步更新 session 权限
            if ($isSelfEdit) {
                $_SESSION['admin_role_id'] = $roleId;
                $_SESSION['admin_permissions'] = AdminRoleModel::parsePermissions($role['permissions']);
                // 自己改了自己的昵称：同步会话，顶栏立即生效
                $_SESSION['admin_nickname'] = $nickname;
            }

            Log::record('admin', 'edit', $id, $username);
            redirect(admin_url('AdminAccount') . '&success=1');
        } else {
            // ===== 创建 =====
            if (empty($password)) {
                redirect(admin_url('AdminAccount', 'form', ['error' => urlencode('请设置密码')]));
            }
            $strength = validate_password_strength($password);
            if (!$strength['valid']) {
                redirect(admin_url('AdminAccount', 'form', ['error' => urlencode($strength['message'])]));
            }

            $data = [
                'username'   => $username,
                'nickname'   => $nickname,
                'password'   => password_hash($password, PASSWORD_BCRYPT),
                'role_id'    => $roleId,
                'login_time' => 0,
                'login_ip'   => '',
            ];

            $newId = $adminModel->createAdmin($data);
            Log::record('admin', 'add', $newId, $username);
            redirect(admin_url('AdminAccount') . '&success=2');
        }
    }

    /**
     * 删除管理员
     */
    public function delete() {
        // 方法级权限校验（与控制器级拦截形成防御纵深）
        if (!$this->hasPermission('admin_account')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('AdminAccount'));
        }
        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('AdminAccount'));
        }

        $currentAdminId = (int)($_SESSION['admin_id'] ?? 0);

        // 不能删除自己
        if ($id === $currentAdminId) {
            redirect(admin_url('AdminAccount', 'index', ['error' => urlencode('不能删除自己')]));
        }

        // 超级管理员不可删除
        if ($id === 1) {
            redirect(admin_url('AdminAccount', 'index', ['error' => urlencode('超级管理员不可删除')]));
        }

        $adminModel = $this->model('Admin');

        // 检查是否是最后一个超级管理员
        $target = $adminModel->getById($id);
        if ($target && (int)$target['role_id'] === 1) {
            $superCount = $adminModel->countByRole(1);
            if ($superCount <= 1) {
                redirect(admin_url('AdminAccount', 'index', ['error' => urlencode('至少保留一个超级管理员')]));
            }
        }

        $adminModel->deleteById($id);
        Log::record('admin', 'delete', $id, $target['username'] ?? '');
        redirect(admin_url('AdminAccount') . '&success=3');
    }
}
