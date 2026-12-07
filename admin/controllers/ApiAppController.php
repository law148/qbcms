<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;
use model\ApiAppModel;

/**
 * 接口应用管理控制器
 *
 * 管理「对外统一鉴权与接口限流」的应用登记：
 *   - 列表 / 新建 / 编辑 / 启停 / 删除 / 重新生成密钥
 *   - 应用凭据（app_key + app_secret）在此生成，app_secret 用于
 *     调用方计算 HMAC-SHA256 请求签名（见 qbcms\Core\Api\ApiGateway）
 *
 * 权限键：api_app（由 controllerToPermKey('ApiApp') 推导，与角色权限节点一致）
 */
class ApiAppController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 应用列表 + 调用说明
     */
    public function index() {
        $error   = input('error', '', 'get');
        $success = (int)input('success', 0, 'get');

        $model = new ApiAppModel();
        $list  = $model->getAll();

        // 入口地址（对外接口统一走前台 index.php 的 Openapi 控制器）
        $base   = defined('SITE_URL') && SITE_URL !== '' ? SITE_URL : rtrim(base_url(), '/');
        $entry  = $base . '/index.php?c=Openapi&a=';

        $this->adminDisplay('api_app_index', [
            'list'    => $list,
            'error'   => $error,
            'success' => $success,
            'entry'   => $entry,
            'scopes'  => $this->knownScopes(),
            'admin'   => $this->getAdmin(),
        ]);
    }

    /**
     * 新建 / 编辑表单
     */
    public function form() {
        $id      = (int)input('id', 0, 'get');
        $error   = input('error', '', 'get');
        $success = (int)input('success', 0, 'get');

        $model   = new ApiAppModel();
        $editApp = null;
        if ($id > 0) {
            $editApp = $model->findById($id);
            if (!$editApp) {
                redirect(admin_url('ApiApp', 'index', ['error' => '应用不存在或已被删除']));
            }
        }

        $base  = defined('SITE_URL') && SITE_URL !== '' ? SITE_URL : rtrim(base_url(), '/');
        $entry = $base . '/index.php?c=Openapi&a=';

        $this->adminDisplay('api_app_form', [
            'editApp' => $editApp,
            'error'   => $error,
            'success' => $success,
            'entry'   => $entry,
            'scopes'  => $this->knownScopes(),
            'admin'   => $this->getAdmin(),
        ]);
    }

    /**
     * 保存应用（新建或更新）
     */
    public function save() {
        // 方法级权限校验（与控制器级拦截形成防御纵深）
        if (!$this->hasPermission('api_app')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('ApiApp'));
        }

        $id        = (int)input('id', 0, 'post');
        $name      = trim((string)input('name', '', 'post'));
        $scopeRaw  = trim((string)input('scope', '', 'post'));
        $rateLimit = (int)input('rate_limit', 60, 'post');
        $status    = ((int)input('status', 1, 'post') === 1) ? 1 : 0;
        $remark    = trim((string)input('remark', '', 'post'));

        if ($name === '') {
            redirect(admin_url('ApiApp', 'form', ['id' => $id, 'error' => '应用名称不能为空']));
        }
        if (mb_strlen($name, 'UTF-8') > 50) {
            redirect(admin_url('ApiApp', 'form', ['id' => $id, 'error' => '应用名称最长 50 个字符']));
        }
        if ($rateLimit < 0) {
            $rateLimit = 0;
        }
        if ($rateLimit > 1000000) {
            $rateLimit = 1000000;
        }

        $scope = $this->normalizeScope($scopeRaw);
        $model = new ApiAppModel();

        if ($id > 0) {
            $existing = $model->findById($id);
            if (!$existing) {
                redirect(admin_url('ApiApp', 'index', ['error' => '应用不存在或已被删除']));
            }
            $model->updateApp($id, [
                'name'       => $name,
                'scope'      => $scope,
                'rate_limit' => $rateLimit,
                'status'     => $status,
                'remark'     => $remark,
                'updated_at' => time(),
            ]);
            Log::record('api_app', 'edit', $id, $name);
            redirect(admin_url('ApiApp', 'form', ['id' => $id, 'success' => 2]));
        }

        // 新建：生成唯一凭据
        $creds = ApiAppModel::generateCredentials();
        $newId = $model->createApp([
            'name'         => $name,
            'app_key'      => $creds['app_key'],
            'app_secret'   => $creds['app_secret'],
            'scope'        => $scope,
            'rate_limit'   => $rateLimit,
            'status'       => $status,
            'remark'       => $remark,
            'created_at'   => time(),
            'updated_at'   => time(),
            'last_used_at' => 0,
        ]);
        Log::record('api_app', 'add', $newId, $name);
        redirect(admin_url('ApiApp', 'form', ['id' => $newId, 'success' => 1]));
    }

    /**
     * 启用 / 停用
     */
    public function status() {
        if (!$this->hasPermission('api_app')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('ApiApp'));
        }

        $id     = (int)input('id', 0, 'post');
        $status = ((int)input('status', 1, 'post') === 1) ? 1 : 0;
        if ($id <= 0) {
            redirect(admin_url('ApiApp'));
        }

        $model = new ApiAppModel();
        $row   = $model->findById($id);
        if (!$row) {
            redirect(admin_url('ApiApp', 'index', ['error' => '应用不存在或已被删除']));
        }

        $model->updateApp($id, ['status' => $status, 'updated_at' => time()]);
        Log::record('api_app', $status === 1 ? 'enable' : 'disable', $id, (string)$row['name']);
        redirect(admin_url('ApiApp') . '&success=4');
    }

    /**
     * 重新生成 app_secret（app_key 保持不变）
     */
    public function regenerate() {
        if (!$this->hasPermission('api_app')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('ApiApp'));
        }

        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('ApiApp'));
        }

        $model = new ApiAppModel();
        $row   = $model->findById($id);
        if (!$row) {
            redirect(admin_url('ApiApp', 'index', ['error' => '应用不存在或已被删除']));
        }

        $creds = ApiAppModel::generateCredentials();
        $model->updateApp($id, ['app_secret' => $creds['app_secret'], 'updated_at' => time()]);
        Log::record('api_app', 'edit', $id, (string)$row['name'] . '（重新生成密钥）');
        redirect(admin_url('ApiApp', 'form', ['id' => $id, 'success' => 5]));
    }

    /**
     * 删除应用（同时清理其限流计数）
     */
    public function delete() {
        if (!$this->hasPermission('api_app')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('ApiApp'));
        }

        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('ApiApp'));
        }

        $model = new ApiAppModel();
        $row   = $model->findById($id);
        if (!$row) {
            redirect(admin_url('ApiApp', 'index', ['error' => '应用不存在或已被删除']));
        }

        // 同步清理该应用的限流桶，避免留下无主记录
        try {
            $this->db->delete('api_rate_limits', 'app_key = ?', [(string)$row['app_key']]);
        } catch (\Throwable $e) {
            // 清理失败不影响删除主流程
        }

        $model->deleteApp($id);
        Log::record('api_app', 'delete', $id, (string)$row['name']);
        redirect(admin_url('ApiApp') . '&success=3');
    }

    // ================================================================
    // 内部工具
    // ================================================================

    /**
     * 内置接口范围清单（仅用于界面提示与校验参考，实际判定见 ApiGateway）
     * @return array
     */
    private function knownScopes() {
        return [
            'content.read' => '读取文章与栏目',
            'stats.read'   => '读取站点统计',
        ];
    }

    /**
     * 规范化 scope 文本：兼容逗号/空格/换行分隔与 JSON 数组
     * @param string $raw
     * @return string 逗号分隔的规范化结果（空串表示不限，即全部权限）
     */
    private function normalizeScope($raw) {
        $raw = trim((string)$raw);
        if ($raw === '') {
            return '';
        }

        $tokens = [];
        $decoded = json_decode($raw, true);
        if (is_array($decoded)) {
            $tokens = $decoded;
        } else {
            $tokens = preg_split('/[\s,]+/', $raw);
        }

        $clean = [];
        foreach ($tokens as $token) {
            $token = trim((string)$token);
            if ($token === '') {
                continue;
            }
            // 只保留形如 aaa.bbb / aaa.bbb.* 的安全标识，丢弃其余输入
            if ($token === '*' || preg_match('/^[A-Za-z][A-Za-z0-9_]*(?:\.[A-Za-z0-9_*]+)*$/', $token)) {
                if (!in_array($token, $clean, true)) {
                    $clean[] = $token;
                }
            }
        }
        return implode(',', $clean);
    }
}