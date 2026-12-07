<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

/**
 * 日志管理控制器
 *
 * 功能：
 * - index:      日志列表（支持按模块/操作/管理员/关键词/时间范围筛选 + 分页）  [log_view]
 * - detail:     日志详情                                                         [log_view]
 * - config:     日志配置规则（查看 + 保存各模块开关、是否记录详细数据）           [log_config]
 * - delete:     标记删除单条日志（等保合规：软删除，非物理删除）                     [log_delete]
 * - clear:      标记清空全部日志（等保合规：软删除，非物理删除）                     [log_clear]
 * - batchDelete: 按条件批量标记删除日志（等保合规：软删除）                         [log_delete]
 * - audit:      等保审计：查看已标记删除的日志列表（超级管理员专属）
 * - restore:    等保审计：恢复已标记删除的单条日志（超级管理员专属）
 *
 * 等保 2.0 合规说明：
 * - 审计记录不可物理删除，仅做 is_deleted=1 标记
 * - 普通管理员操作"删除"后记录不可见，但数据库中保留
 * - 超级管理员可通过 audit 查看全部记录，通过 restore 恢复误删
 * - 日志表结构：logs 表含 is_deleted 字段（0=正常，1=已删除）
 */
class LogController extends Controller
{
    /** 模块中文名映射 */
    private static $moduleLabels = [
        'category'  => '栏目',
        'article'   => '文章',
        'comment'   => '评论',
        'guestbook' => '留言',
        'topic'     => '专题',
        'member'    => '会员',
        'setting'   => '网站设置',
        'admin'     => '管理员',
        'role'      => '角色',
        'recycle'   => '回收站',
        'login'     => '登录',
        'page'      => '单页',
        'tag'       => '标签',
        'log'       => '日志',
    ];

    /** 操作类型中文名映射 */
    private static $actionLabels = [
        'add'     => '新增',
        'edit'    => '编辑',
        'delete'  => '删除',
        'audit'   => '审核',
        'login'   => '登录',
        'logout'  => '登出',
        'clear'   => '清空',
        'restore' => '恢复',
        'config'  => '配置',
    ];

    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 日志列表（筛选 + 分页）
     */
    public function index() {
        if (!$this->hasPermission('log_view')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $page = (int)input('page', 1, 'get');
        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('log'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('log');
        }

        // 筛选参数
        $filters = [
            'module'     => input('module', '', 'get'),
            'action'     => input('action', '', 'get'),
            'admin_id'   => (int)input('admin_id', 0, 'get'),
            'keyword'    => trim(input('keyword', '', 'get')),
            'start_time' => 0,
            'end_time'   => 0,
        ];

        // 日期范围 → 时间戳
        $startDate = input('start_date', '', 'get');
        $endDate   = input('end_date', '', 'get');
        if ($startDate) {
            $ts = strtotime($startDate . ' 00:00:00');
            if ($ts) $filters['start_time'] = $ts;
        }
        if ($endDate) {
            $ts = strtotime($endDate . ' 23:59:59');
            if ($ts) $filters['end_time'] = $ts;
        }

        // 模块白名单校验
        if (!isset(self::$moduleLabels[$filters['module']])) {
            $filters['module'] = '';
        }
        if (!isset(self::$actionLabels[$filters['action']])) {
            $filters['action'] = '';
        }

        $result = Log::getList($filters, $page, $pageSize);

        $adminDisplayMap = $this->adminDisplayMap();

        // 为每条记录附加中文名
        foreach ($result['list'] as &$row) {
            $row['module_label'] = self::$moduleLabels[$row['module']] ?? $row['module'];
            $row['action_label'] = self::$actionLabels[$row['action']] ?? $row['action'];
            $row['admin_display'] = isset($adminDisplayMap[(int)$row['admin_id']])
                ? $adminDisplayMap[(int)$row['admin_id']]
                : (string)$row['admin_username'];
            $row['time_str'] = !empty($row['create_time'])
                ? date('Y-m-d H:i:s', $row['create_time'])
                : '-';
        }
        unset($row);

        $this->adminDisplay('log_list', [
            'list'        => $result['list'],
            'total'       => $result['total'],
            'totalPages'  => $result['totalPages'],
            'page'        => $result['page'],
            'pageSize'    => $result['pageSize'],
            'filters'     => $filters,
            'moduleLabels'=> self::$moduleLabels,
            'actionLabels'=> self::$actionLabels,
            'startDate'   => $startDate,
            'endDate'     => $endDate,
            'admin'       => $this->getAdmin(),
        ]);
    }

    /**
     * 日志详情
     */
    public function detail() {
        if (!$this->hasPermission('log_view')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            redirect(admin_url('Log'));
        }

        $log = Log::getById($id);
        if (!$log) {
            $this->adminDisplay('log_detail', [
                'log'   => null,
                'error' => '日志记录不存在或已被删除',
                'admin' => $this->getAdmin(),
            ]);
            return;
        }

        // 附加中文名
        $log['module_label'] = self::$moduleLabels[$log['module']] ?? $log['module'];
        $log['action_label'] = self::$actionLabels[$log['action']] ?? $log['action'];
        $log['time_str'] = !empty($log['create_time'])
            ? date('Y-m-d H:i:s', $log['create_time'])
            : '-';

        // 解析 object_data
        $objectData = null;
        if (!empty($log['object_data'])) {
            $decoded = json_decode($log['object_data'], true);
            $objectData = is_array($decoded) ? $decoded : $log['object_data'];
        }

        $this->adminDisplay('log_detail', [
            'log'         => $log,
            'objectData'  => $objectData,
            'error'       => '',
            'admin'       => $this->getAdmin(),
        ]);
    }

    /**
     * 日志配置规则（查看 + 保存）
     */
    public function config() {
        if (!$this->hasPermission('log_config')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $saved = false;
        $errorMsg = '';

        // POST: 保存配置
        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $modules = input('modules', [], 'post');
            if (!is_array($modules)) {
                $modules = [];
            }

            $successCount = 0;
            foreach ($modules as $module => $settings) {
                if (!isset(self::$moduleLabels[$module])) {
                    continue; // 白名单校验
                }
                $enabled = !empty($settings['enabled']) ? 1 : 0;
                $recordData = !empty($settings['record_data']) ? 1 : 0;
                if (Log::setModuleConfig($module, $enabled, $recordData)) {
                    $successCount++;
                }
            }

            // 保存保留天数设置
            $retentionDays = (int)input('log_retention_days', 90, 'post');
            if ($retentionDays < 0) $retentionDays = 0;
            $settingsModel = $this->model('Settings');
            $settingsModel->set('log_retention_days', (string)$retentionDays);

            $saved = true;

            // 记录配置操作日志
            Log::record('setting', 'config', 0, '日志配置规则', ['modules' => count($modules), 'retention' => $retentionDays]);
        }

        // GET: 获取当前配置
        $configs = Log::getModuleConfig();
        $configMap = [];
        foreach ($configs as $cfg) {
            $cfg['module_label'] = self::$moduleLabels[$cfg['module']] ?? $cfg['module'];
            $configMap[$cfg['module']] = $cfg;
        }

        $retentionDays = (int)site_config('log_retention_days', '90');

        $this->adminDisplay('log_config', [
            'configMap'     => $configMap,
            'moduleLabels'  => self::$moduleLabels,
            'retentionDays' => $retentionDays,
            'saved'         => $saved,
            'errorMsg'      => $errorMsg,
            'admin'         => $this->getAdmin(),
        ]);
    }

    /**
     * 标记删除单条日志（等保合规：软删除，非物理删除）
     */
    public function delete() {
        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Log'));
        }
        if (!$this->hasPermission('log_delete')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('Log'));
        }

        $log = Log::getById($id);
        if ($log) {
            Log::delete($id);
            // 等保合规：删除行为本身也必须被审计记录
            Log::record('log', 'delete', $id, $log['object_name'] ?: '日志#' . $id);
        }
        redirect(admin_url('Log') . '&deleted=1');
    }

    /**
     * 标记清空全部日志（等保合规：软删除，非物理删除）
     */
    public function clear() {

        // M1 修复：删除操作强制 POST，防止 CSRF 诱导
        if (PHP_SAPI !== 'cli' && $_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Log'));
        }

        if (!$this->hasPermission('log_clear')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        Log::clearAll();
        // 等保合规：清空行为本身也必须被审计记录
        Log::record('log', 'clear', 0, '清空全部操作日志');
        redirect(admin_url('Log') . '&cleared=1');
    }

    /**
     * 按条件批量标记删除日志（等保合规：软删除）
     */
    public function batchDelete() {
        if (!$this->hasPermission('log_delete')) {
            $this->adminDisplay('no_permission', ['admin' => $this->getAdmin()]);
            return;
        }

        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Log'));
        }

        $filters = [
            'module'     => input('module', '', 'post'),
            'action'     => input('action', '', 'post'),
            'admin_id'   => (int)input('admin_id', 0, 'post'),
            'start_time' => 0,
            'end_time'   => 0,
        ];

        $startDate = input('start_date', '', 'post');
        $endDate   = input('end_date', '', 'post');
        if ($startDate) {
            $ts = strtotime($startDate . ' 00:00:00');
            if ($ts) $filters['start_time'] = $ts;
        }
        if ($endDate) {
            $ts = strtotime($endDate . ' 23:59:59');
            if ($ts) $filters['end_time'] = $ts;
        }

        if (!isset(self::$moduleLabels[$filters['module']])) {
            $filters['module'] = '';
        }
        if (!isset(self::$actionLabels[$filters['action']])) {
            $filters['action'] = '';
        }

        $deleted = Log::deleteByFilter($filters);
        // 等保合规：批量删除行为本身也必须被审计记录
        Log::record('log', 'delete', 0, '批量删除操作日志', ['count' => $deleted, 'filters' => $filters]);
        redirect(admin_url('Log') . '&batch_deleted=' . $deleted);
    }

    /**
     * 管理员 ID → 展示名（昵称优先，回退用户名）
     *
     * 日志表写入时只落 username，展示层按 admin_id 现查昵称；
     * 账号已被删除时回退日志中记录的历史用户名，避免列表出现空白。
     */
    private function adminDisplayMap() {
        $map = [];
        try {
            foreach ($this->model('Admin')->getAllAdmins() as $adminRow) {
                $map[(int)$adminRow['id']] = admin_display_name($adminRow);
            }
        } catch (\Throwable $e) {
            $map = [];
        }
        return $map;
    }

    /**
     * 等保审计：查看已标记删除的日志列表（超级管理员专属）
     */
    public function audit() {
        // 仅超级管理员可访问等保审计记录
        $admin = $this->getAdmin();
        $perms = $admin['permissions'] ?? [];
        if (!$this->hasPermission('log_view') || !in_array('*', $perms)) {
            $this->adminDisplay('no_permission', ['admin' => $admin]);
            return;
        }

        $page = (int)input('page', 1, 'get');
        if ($page < 1) $page = 1;
        $pageSize = (int)input('pageSize', get_admin_pagesize('log'), 'get');
        if ($pageSize < 1 || !in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = get_admin_pagesize('log');
        }

        $filters = [
            'module'     => input('module', '', 'get'),
            'action'     => input('action', '', 'get'),
            'admin_id'   => (int)input('admin_id', 0, 'get'),
            'keyword'    => trim(input('keyword', '', 'get')),
            'start_time' => 0,
            'end_time'   => 0,
        ];

        $startDate = input('start_date', '', 'get');
        $endDate   = input('end_date', '', 'get');
        if ($startDate) {
            $ts = strtotime($startDate . ' 00:00:00');
            if ($ts) $filters['start_time'] = $ts;
        }
        if ($endDate) {
            $ts = strtotime($endDate . ' 23:59:59');
            if ($ts) $filters['end_time'] = $ts;
        }

        if (!isset(self::$moduleLabels[$filters['module']])) {
            $filters['module'] = '';
        }
        if (!isset(self::$actionLabels[$filters['action']])) {
            $filters['action'] = '';
        }

        $result = Log::getAuditList($filters, $page, $pageSize);


        foreach ($result['list'] as &$row) {
            $row['module_label'] = self::$moduleLabels[$row['module']] ?? $row['module'];
            $row['action_label'] = self::$actionLabels[$row['action']] ?? $row['action'];
            $row['time_str'] = !empty($row['create_time']) ? date('Y-m-d H:i:s', $row['create_time']) : '-';
        }
        unset($row);

        $this->adminDisplay('log_audit', [
            'list'        => $result['list'],
            'total'       => $result['total'],
            'totalPages'  => $result['totalPages'],
            'page'        => $result['page'],
            'pageSize'    => $result['pageSize'],
            'filters'     => $filters,
            'moduleLabels'=> self::$moduleLabels,
            'actionLabels'=> self::$actionLabels,
            'startDate'   => $startDate,
            'endDate'     => $endDate,
            'admin'       => $admin,
        ]);
    }

    /**
     * 等保审计：恢复已标记删除的单条日志（超级管理员专属）
     */
public function restore() {
        // M1 修复：恢复操作强制 POST，防止 CSRF 诱导
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Log', 'audit'));
        }
        // 仅超级管理员可恢复已删除的审计记录
        $admin = $this->getAdmin();
        $perms = $admin['permissions'] ?? [];
        if (!$this->hasPermission('log_view') || !in_array('*', $perms)) {
            $this->adminDisplay('no_permission', ['admin' => $admin]);
            return;
        }

        $id = (int)input('id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('Log'));
        }

        Log::restore($id);
        redirect(admin_url('Log', 'audit') . '&restored=1');
    }
}
