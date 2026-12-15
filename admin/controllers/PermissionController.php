<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\PermissionRegistry;

/**
 * 权限点管理
 *
 * 权限键的「名称 / 分组 / 排序 / 启停」由 permission_defs 维护；
 * 授权页（管理角色、会员角色）从这里取名称，新增功能不再只能改代码。
 */
class PermissionController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
    }

    private function requirePerm()
    {
        if (!$this->hasPermission('permission_defs')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            exit;
        }
    }

    public function index()
    {
        $this->requirePerm();
        $registry = new PermissionRegistry();
        $registry->ensure();

        $scope = strtolower(trim((string)input('scope', 'admin', 'get')));
        if (!in_array($scope, [PermissionRegistry::SCOPE_ADMIN, PermissionRegistry::SCOPE_MEMBER], true)) {
            $scope = PermissionRegistry::SCOPE_ADMIN;
        }
        $rows = $registry->all($scope, false);
        $this->adminDisplay('permission_defs', [
            'rows'   => $rows,
            'scope'  => $scope,
            'saved'  => (int)input('saved', 0, 'get'),
            'error'  => (string)input('error', '', 'get'),
            'admin'  => $this->getAdmin(),
        ]);
    }

    /**
     * 批量保存列表中的权限点名称 / 分组 / 排序 / 状态
     */
    public function saveAll()
    {
        if (PHP_SAPI !== 'cli' && (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')) {
            redirect(admin_url('Permission'));
        }
        $this->requirePerm();
        $scope = strtolower(trim((string)input('scope', 'admin', 'post')));
        if (!in_array($scope, [PermissionRegistry::SCOPE_ADMIN, PermissionRegistry::SCOPE_MEMBER], true)) {
            $scope = PermissionRegistry::SCOPE_ADMIN;
        }
        $labels = isset($_POST['label']) && is_array($_POST['label']) ? $_POST['label'] : [];
        $groups = isset($_POST['group_key']) && is_array($_POST['group_key']) ? $_POST['group_key'] : [];
        $sorts  = isset($_POST['sort_order']) && is_array($_POST['sort_order']) ? $_POST['sort_order'] : [];
        $states = isset($_POST['status']) && is_array($_POST['status']) ? $_POST['status'] : [];
        $registry = new PermissionRegistry();
        $bad = '';
        foreach ($labels as $name => $label) {
            $res = $registry->save([
                'name'       => $name,
                'label'      => $label,
                'group_key'  => $groups[$name] ?? '',
                'scope'      => $scope,
                'sort_order' => $sorts[$name] ?? 0,
                'status'     => $states[$name] ?? 1,
            ]);
            if (empty($res['ok'])) {
                $bad = (string)$res['reason'];
                break;
            }
        }
        if ($bad !== '') {
            redirect(admin_url('Permission', 'index', ['scope' => $scope]) . '&error=' . urlencode($bad));
        }
        redirect(admin_url('Permission', 'index', ['scope' => $scope]) . '&saved=1');
    }

    public function save()
    {
        if (PHP_SAPI !== 'cli' && (!isset($_SERVER['REQUEST_METHOD']) || $_SERVER['REQUEST_METHOD'] !== 'POST')) {
            redirect(admin_url('Permission'));
        }
        $this->requirePerm();
        $registry = new PermissionRegistry();
        $res = $registry->save([
            'name'       => input('name', '', 'post'),
            'label'      => input('label', '', 'post'),
            'group_key'  => input('group_key', '', 'post'),
            'scope'      => input('scope', PermissionRegistry::SCOPE_ADMIN, 'post'),
            'sort_order' => input('sort_order', 0, 'post'),
            'status'     => input('status', 1, 'post'),
        ]);
        $scope = input('scope', PermissionRegistry::SCOPE_ADMIN, 'post');
        if (!empty($res['ok'])) {
            redirect(admin_url('Permission', 'index', ['scope' => $scope]) . '&saved=1');
        }
        redirect(admin_url('Permission', 'index', ['scope' => $scope]) . '&error=' . urlencode((string)$res['reason']));
    }
}