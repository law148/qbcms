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
        $roleModel->ensureCategoriesColumn(); // 兼容老库：确保栏目列存在
        $permMap = MemberRoleModel::getPermissionMap();

        // 投稿栏目树：按 member_post 允许投稿筛选并分层（供横向分列渲染）；与后台「新增文章」同源
        $catModel = $this->model('Category');
        $categories = $this->postableCategories($catModel);

        $role = null;
        $selectedPerms = [];
        $selectedCats = [];
        $isSuper = false;
        $allCategories = false;

        if ($id > 0) {
            $role = $roleModel->getById($id);
            if (!$role) {
                redirect(admin_url('MemberRole'));
            }
            $selectedPerms = MemberRoleModel::parsePermissions($role['permissions']);
            $isSuper = in_array('*', $selectedPerms);
            // 兼容老库无 categories 列的情况
            $selectedCats = MemberRoleModel::parseCategories($role['categories'] ?? '');
            // 老库若存 '*'（全部栏目），视为全选；否则以"可投稿栏目是否全部勾选"回显
            $allCategories = in_array('*', $selectedCats, true) || $this->allCategoriesSelected($categories, $selectedCats);
        }

$this->adminDisplay('member_role_form', [
            'role'           => $role,
            'permMap'        => $permMap,
            'selectedPerms'  => $selectedPerms,
            'isSuper'        => $isSuper,
            'categories'     => $categories,
            'selectedCats'   => $selectedCats,
            'allCategories'  => $allCategories,
            'defaultRoleId'  => (int)site_config('member_register_default_role', 1),
            'admin'         => $this->getAdmin(),
        ]);
    }

    /**
     * 投稿可选栏目树：与后台「新增文章」同源的系统文章栏目树，按 member_post 允许投稿筛选。
     * 筛选规则（自底向上）：
     *   - 栏目自身允许投稿(member_post=1) → 显示，checkbox 可选；
     *   - 父栏目允许投稿 → 其所有后代一并显示（继承投稿权，可选）；
     *   - 父不允许但子/孙允许 → 父仅作分组标题显示，checkbox 不可选(_disabled=true)，只列允许投稿的后代；
     *   - 整组均不允许投稿 → 不显示。
     * 返回按一级栏目分层的嵌套树，节点含 _children / _disabled 供视图分列渲染。
     *
     * @param mixed $catModel 栏目模型
     * @return array 顶层节点数组，每项含 _children / _disabled
     */
    private function postableCategories($catModel) {
        $flat = $catModel->getTreeByModel('article', 0, 0, false);

        // 先按 parent_id 把平铺列表还原成嵌套树
        $byParent = [];
        foreach ($flat as $cat) {
            $pid = (int)(isset($cat['parent_id']) ? $cat['parent_id'] : 0);
            $byParent[$pid][] = $cat;
        }
        $build = function ($pid) use (&$build, $byParent) {
            $nodes = [];
            foreach (isset($byParent[$pid]) ? $byParent[$pid] : [] as $cat) {
                $cat['_children'] = $build((int)$cat['id']);
                $nodes[] = $cat;
            }
            return $nodes;
        };
        $tree = $build(0);

        // 自底向上筛选；$ancestorAllow 表示祖先是否允许投稿（允许则后代继承投稿权）
        // 返回 [保留的节点, 子树内是否存在自身允许投稿的节点]
        $filter = function ($nodes, $ancestorAllow) use (&$filter) {
            $kept = [];
            $anyAllow = false;
            foreach ($nodes as $node) {
                $selfAllow = ((int)(isset($node['member_post']) ? $node['member_post'] : 0) === 1);
                list($childKept, $childAny) = $filter($node['_children'], $ancestorAllow || $selfAllow);
                $anyAllow = $anyAllow || $selfAllow || $childAny;
                // 自身/祖先允许投稿，或子树中有允许投稿者，才需要显示
                if (!$selfAllow && !$ancestorAllow && !$childAny) {
                    continue;
                }
                // 自身不允许、祖先也不允许、仅因子孙允许而显示 → 纯标题，不可勾选
                $node['_disabled'] = (!$selfAllow && !$ancestorAllow && $childAny);
                $node['_children'] = $childKept;
                $kept[] = $node;
            }
            return [$kept, $anyAllow];
        };
        list($result, $_) = $filter($tree, false);
        return $result;
    }

    /**
     * 判断所有"可选"栏目（非纯标题的 _disabled 节点）是否都被勾选，用于"全部栏目"回显
     * @param array $nodes 分层栏目树
     * @param array $selectedCats 已勾选栏目 id
     * @return bool
     */
    private function allCategoriesSelected($nodes, $selectedCats) {
        $sel = array_map('intval', $selectedCats);
        $walk = function ($list) use (&$walk, $sel) {
            foreach ($list as $node) {
                if (empty($node['_disabled']) && !in_array((int)$node['id'], $sel, true)) {
                    return false;
                }
                if (!empty($node['_children']) && $walk($node['_children']) === false) {
                    return false;
                }
            }
            return true;
        };
        return $walk($nodes);
    }

    /**
     * 保存会员角色（创建或更新）
     */
    public function save() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('MemberRole'));
        }

        $roleModel = new MemberRoleModel();
        $roleModel->ensureCategoriesColumn(); // 兼容老库：确保栏目列存在，避免写入时报 no such column

        $id = (int)input('id', 0, 'post');
        $name = trim(input('name', '', 'post'));
        $description = trim(input('description', '', 'post'));
        $perms = input('perms', [], 'post');
        $isSuper = (int)input('is_super', 0, 'post');
        $status = (int)input('status', 1, 'post');
        $categories = input('categories', [], 'post');

        if (empty($name)) {
            redirect(admin_url('MemberRole', 'form', ['id' => $id > 0 ? $id : 0, 'error' => urlencode('角色名称不能为空')]));
        }

        // 处理权限：内置角色不再强制全部权限（权限集合可配置）
        if ($isSuper == 1) {
            $permissions = '*';
        } else {
            $permissions = MemberRoleModel::encodePermissions($perms);
        }

        // 投稿栏目：统一存实际勾选的栏目 id 列表（全选也是逐个勾选，不再写 '*'，保证前台按栏目筛选口径一致）
        $roleCategories = MemberRoleModel::encodeCategories($categories);

        $data = [
            'name'        => $name,
            'description' => $description,
            'permissions' => $permissions,
            'categories'  => $roleCategories,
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
