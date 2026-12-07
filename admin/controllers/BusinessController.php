<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\BizRegistry;
use qbcms\Core\BusinessAudit;
use qbcms\Core\Db\BusinessSchema;
use qbcms\Core\FormService;

/**
 * 业务审核管理控制器（B1 后台业务工作台）
 *
 * 职责：把「会员提交的业务」集中到一处办理——按类型/状态/时间筛选、查看字段快照、
 * 处理中 / 通过 / 拒绝；「通过」时经 BusinessAudit 按快照写入内容模型并通知会员。
 *
 * 权限键：business（后台角色权限，超级管理员默认拥有）
 */
class BusinessController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 权限校验（除 index 外均为写操作）
     */
    private function requirePerm()
    {
        if (!$this->hasPermission('business')) {
            redirect(admin_url('Dashboard'));
        }
    }

    /**
     * 组装筛选条件（供列表与计数共用，避免两处口径不一致）
     *
     * @return array [where, params]
     */
    private function buildFilter($view, $status, $bizType, $handlerId = 0)
    {
        $where  = '1=1';
        $params = [];
        if ($bizType !== '') {
            $where .= ' AND biz_type = ?';
            $params[] = $bizType;
        }
        // 视图口径：待办 = 待处理 + 处理中；全部 = 不限状态；单个状态 = 指定值
        if ($view === 'todo') {
            $where .= ' AND status IN (0, 1)';
        } elseif ($view === 'status' && $status >= 0) {
            $where .= ' AND status = ?';
            $params[] = (int)$status;
        }
        // 指派到人之后，「只看我的」按处理人字段过滤
        if ($handlerId > 0) {
            $where .= ' AND handler_id = ?';
            $params[] = (int)$handlerId;
        }
        return [$where, $params];
    }

    /**
     * 业务列表（待审 / 全部）
     */
    public function index()
    {
        $this->requirePerm();
        $page     = max(1, (int)input('page', 1, 'get'));
        $pageSize = (int)input('pageSize', 20, 'get');
        if (!in_array($pageSize, [10, 20, 50, 100], true)) {
            $pageSize = 20;
        }
        $view    = strtolower(trim((string)input('view', 'todo', 'get')));
        if (!in_array($view, ['todo', 'all', 'status'], true)) {
            $view = 'todo';
        }
        $status  = (int)input('status', 0, 'get');
        if ($view === 'status' && !in_array($status, [0, 1, 2, 3, 4, 5], true)) {
            $status = 0;
        }
        $bizType = trim((string)input('biz_type', '', 'get'));
        $postOnly = (int)input('post', 0, 'get') === 1;
        // 「仅看投稿」：投稿记录在业务工作台办理（文章与非文章模型同一入口），
        // 统一走内部键 contribute 过滤，不依赖业务类型下拉里是否可见。
        if ($postOnly) {
            $bizType = 'contribute';
        }
        $mine    = (int)input('mine', 0, 'get') === 1;
        $meId    = $this->adminId();

        $model = $this->model('Business');
        [$where, $params] = $this->buildFilter($view, $status, $bizType, $mine ? $meId : 0);

        $total = (int)$model->count($where, $params);
        $list  = $model->findAll('*', $where, $params, 'id DESC', $pageSize, ($page - 1) * $pageSize);

        // 各状态数量：与当前类型/处理人筛选同口径，但不叠加状态条件，供顶部视图与状态按钮展示
        $counts = [0 => 0, 1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        try {
            [$cWhere, $cParams] = $this->buildFilter('all', 0, $bizType, $mine ? $meId : 0);
            $cRows = $this->db->fetchAll(
                'SELECT status, COUNT(*) AS c FROM ' . $this->db->table('business')
                . ' WHERE ' . $cWhere . ' GROUP BY status',
                $cParams
            );
            foreach ($cRows as $cRow) {
                $counts[(int)$cRow['status']] = (int)$cRow['c'];
            }
        } catch (\Throwable $e) {
            $counts = [0 => 0, 1 => 0, 2 => 0, 3 => 0, 4 => 0, 5 => 0];
        }
        $todoTotal = $counts[0] + $counts[1];
        $allTotal  = array_sum($counts);

        // 关联会员账号：列表需要显示「谁提交的」，而不是只有会员 ID
        $memberIds = [];
        foreach ($list as $row) {
            $mid = isset($row['member_id']) ? (int)$row['member_id'] : 0;
            if ($mid > 0) {
                $memberIds[$mid] = $mid;
            }
        }
        $memberMap = [];
        if (!empty($memberIds)) {
            $ids     = array_values($memberIds);
            $holders = implode(',', array_fill(0, count($ids), '?'));
            $members = $this->model('Member')->findAll('id, username, display_name', 'id IN (' . $holders . ')', $ids);
            foreach ($members as $m) {
                $memberMap[(int)$m['id']] = $m;
            }
        }

        // 快照解码 + 会员显示名，供列表展开显示
        foreach ($list as &$row) {
            $row['payload_items'] = \model\BusinessModel::decodePayload(isset($row['payload']) ? $row['payload'] : '');

            $mid = isset($row['member_id']) ? (int)$row['member_id'] : 0;
            if ($mid <= 0) {
                // member_id=0：未登录的游客提交
                $row['member_display'] = '游客';
                continue;
            }
            if (!isset($memberMap[$mid])) {
                // 会员记录已被删除，保留 ID 便于追溯
                $row['member_display'] = '会员#' . $mid . '（已删除）';
                continue;
            }
            $username = (string)$memberMap[$mid]['username'];
            $nickname = isset($memberMap[$mid]['display_name']) ? trim((string)$memberMap[$mid]['display_name']) : '';
            $row['member_display'] = ($nickname !== '' && $nickname !== $username)
                ? $username . '（' . $nickname . '）'
                : $username;
        }
        unset($row);

        // P0：下拉只列出已配置表单的业务类型（没有表单的类型无法提交，选中只会得到空列表）
        $forms  = new FormService();
        $allBiz = BizRegistry::all();
        $bizMap = [];
        foreach ($allBiz as $key => $def) {
            // 内部键（contribute）不作为可筛选的业务类型，但历史筛选值仍保留（见下）
            if (BizRegistry::isInternal($key)) {
                continue;
            }
            if (!empty($forms->fieldsFor(BizRegistry::formKey($key)))) {
                $bizMap[$key] = $def;
            }
        }
        // 当前筛选值即使没有表单也保留，避免历史记录因筛选而看不到
        if ($bizType !== '' && isset($allBiz[$bizType]) && !isset($bizMap[$bizType])) {
            $bizMap[$bizType] = $allBiz[$bizType];
        }

        // 指派到人：取管理员清单映射显示名，供列表「处理人」列与指派下拉共用
        $admins    = [];
        $adminMap  = [];
        try {
            // 处理人显示名与指派下拉共用：昵称优先、空回退用户名
            $adminMap = $this->model('Admin')->displayNameMap();
            foreach ($adminMap as $aid => $aname) {
                $admins[] = ['id' => (int)$aid, 'display_name' => (string)$aname];
            }
        } catch (\Throwable $e) {
            $admins = [];
            $adminMap = [];
        }
        foreach ($list as &$row) {
            $hid = isset($row['handler_id']) ? (int)$row['handler_id'] : 0;
            $row['handler_name'] = $hid > 0
                ? (isset($adminMap[$hid]) ? $adminMap[$hid] : '管理员#' . $hid . '（已删除）')
                : '';
            // 停留时长与超期提示：只对未办结（待处理/处理中）计算，超 48 小时标红
            $ct  = isset($row['create_time']) ? (int)$row['create_time'] : 0;
            $age = $ct > 0 ? max(0, time() - $ct) : 0;
            $row['age_seconds'] = $age;
            $row['age_text']    = $this->formatAge($age);
            $row['overdue']     = (in_array((int)$row['status'], [0, 1], true) && $age >= 48 * 3600);
        }
        unset($row);

        // 落库栏目：审核通过时内容归哪个栏目。
        // 选中优先级：提交快照里的 category_id（投稿类）> 业务类型预声明的默认栏目 > 空（审核时必须选）。
        $catOptions = [];
        foreach ($list as &$row) {
            $bizKey = isset($row['biz_type']) ? (string)$row['biz_type'] : '';
            $def    = isset($allBiz[$bizKey]) ? $allBiz[$bizKey] : null;
            $rowModel = isset($row['model']) && (string)$row['model'] !== ''
                ? (string)$row['model']
                : ($def ? (string)$def['model'] : '');
            // 只有「会写内容」的业务才需要选栏目：交互型业务（如应聘投递）不产出内容，
            // 即便模型表有 category_id 列也不显示下拉，避免让管理员误以为选了会生效。
            $willWrite = $def ? BizRegistry::writesContent($def) : ($rowModel !== '');
            $hasCatCol = ($willWrite && $rowModel !== '') ? $this->modelHasCategoryColumn($rowModel) : false;

            $payloadCat = 0;
            foreach ((array)$row['payload_items'] as $pi) {
                if (isset($pi['name']) && (string)$pi['name'] === 'category_id') {
                    $payloadCat = (int)(isset($pi['value']) ? $pi['value'] : 0);
                    break;
                }
            }
            $defaultCat = $def && isset($def['default_category']) ? (int)$def['default_category'] : 0;

            $row['cat_model']    = $hasCatCol ? $rowModel : '';
            $row['cat_selected'] = $payloadCat > 0 ? $payloadCat : $defaultCat;
            $row['cat_from']     = $payloadCat > 0 ? 'payload' : ($defaultCat > 0 ? 'type' : '');
            if ($hasCatCol && !isset($catOptions[$rowModel])) {
                $catOptions[$rowModel] = $this->categoriesOfModel($rowModel);
            }
        }
        unset($row);

        // 指派给我且尚未办结：未勾选「只看我的」时，工作台顶部也会给出这一提示
        $myAssigned = 0;
        try {
            $myAssigned = $this->model('Business')->countMineOpen($meId);
        } catch (\Throwable $e) {
            $myAssigned = 0;
        }

        $this->adminDisplay('business_index', [
            'list'       => $list,
            'total'      => $total,
            'totalPages' => $pageSize > 0 ? (int)ceil($total / $pageSize) : 1,
            'page'       => $page,
            'pageSize'   => $pageSize,
            'view'       => $view,
            'status'     => $status,
            'counts'     => $counts,
            'todoTotal'  => $todoTotal,
            'allTotal'   => $allTotal,
            'bizType'    => $bizType,
            'statusMap'  => BusinessSchema::statusLabels(),
            'bizMap'     => $bizMap,
            'admins'     => $admins,
            'mine'       => $mine,
            'myAssigned' => $myAssigned,
            'postOnly'   => $postOnly,
            'catOptions' => $catOptions,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 指派处理人（只指派到人，不引入部门；不改状态）
     */
    public function assign()
    {
        $this->requirePerm();
        $this->writeGuard();
        $id  = (int)input('id', 0, 'get');
        $hid = (int)input('handler_id', 0, 'post');
        if ($id <= 0) {
            redirect(admin_url('Business'));
        }
        $row = $this->model('Business')->findById($id);
        if (!$row) {
            redirect(admin_url('Business') . '&error=' . urlencode('记录不存在'));
        }
        if ($hid > 0) {
            $admin = $this->model('Admin')->findById($hid);
            if (!$admin) {
                redirect(admin_url('Business') . '&error=' . urlencode('指派对象不存在'));
            }
        }
        $this->model('Business')->updateById($id, [
            'handler_id'  => $hid,
            'update_time' => time(),
        ]);
        redirect(admin_url('Business') . '&assigned=1');
    }

    /**
     * 停留时长文案（秒 → 分钟/小时/天）
     *
     * @param int $seconds
     * @return string
     */
    /**
     * 模型是否存在 category_id 列（缓存，供审核时判断是否需要选栏目）
     */
    private function modelHasCategoryColumn($model)
    {
        static $cache = [];
        $model = (string)$model;
        if ($model === '') {
            return false;
        }
        if (isset($cache[$model])) {
            return $cache[$model];
        }
        $has = false;
        try {
            $dm = \qbcms\Core\DynamicModel::of($model);
            $has = $dm ? $dm->hasColumn('category_id') : false;
        } catch (\Throwable $e) {
            $has = false;
        }
        $cache[$model] = $has;
        return $has;
    }

    /**
     * 某模型下的栏目清单（含隐藏栏目：审核时可能需要把内容归到暂未显示的栏目）
     *
     * @return array [{id,name,level_prefix}]
     */
    private function categoriesOfModel($model)
    {
        static $cache = [];
        $model = (string)$model;
        if (isset($cache[$model])) {
            return $cache[$model];
        }
        $out = [];
        try {
            foreach ($this->model('Category')->getTreeByModel($model, 0, 0, false) as $cat) {
                $out[] = [
                    'id'           => (int)$cat['id'],
                    'name'         => (string)$cat['name'],
                    'level_prefix' => (string)(isset($cat['level_prefix']) ? $cat['level_prefix'] : ''),
                ];
            }
        } catch (\Throwable $e) {
            $out = [];
        }
        $cache[$model] = $out;
        return $out;
    }

    private function formatAge($seconds)
    {
        $seconds = (int)$seconds;
        if ($seconds < 60) {
            return '刚刚';
        }
        if ($seconds < 3600) {
            return (int)floor($seconds / 60) . ' 分钟';
        }
        if ($seconds < 86400) {
            return (int)floor($seconds / 3600) . ' 小时';
        }
        return (int)floor($seconds / 86400) . ' 天';
    }

    /**
     * CSV 单元格防公式注入（SEC-07）
     *
     * Excel / WPS 会把以 = + - @ 开头的单元格按公式执行；前置单引号强制按文本显示。
     * 同时覆盖前导空白（含制表符、回车）后再接公式字符的情况。
     *
     * @param  mixed $value
     * @return string
     */
    private function csvSafe($value)
    {
        $v = (string)$value;
        if ($v === '') {
            return '';
        }
        if (preg_match('/^[\s]*[=+\-@]/', $v)) {
            return "'" . $v;
        }
        return $v;
    }

    /**
     * 按当前筛选导出 CSV（UTF-8 BOM，Excel 直接打开不乱码）
     */
    public function export()
    {
        $this->requirePerm();
        $view    = strtolower(trim((string)input('view', 'todo', 'get')));
        if (!in_array($view, ['todo', 'all', 'status'], true)) {
            $view = 'todo';
        }
        $status   = (int)input('status', 0, 'get');
        $bizType  = trim((string)input('biz_type', '', 'get'));
        $postOnly = (int)input('post', 0, 'get') === 1;
        if ($postOnly) {
            $bizType = 'contribute';
        }
        $mine = (int)input('mine', 0, 'get') === 1;

        [$where, $params] = $this->buildFilter($view, $status, $bizType, $mine ? $this->adminId() : 0);
        $rows = $this->model('Business')->findAll('*', $where, $params, 'id DESC', 5000, 0);

        $bizMap = BizRegistry::all();
        $statusLabels = BusinessSchema::statusLabels();
        $adminMap = [];
        try {
            // 导出给业务人员看，处理人用显示名（昵称优先、空回退用户名）
            $adminMap = $this->model('Admin')->displayNameMap();
        } catch (\Throwable $e) {
            $adminMap = [];
        }

        $filename = 'business_' . date('Ymd_His') . '.csv';
        // 屏蔽 PHP 8.5 的弃用提示，避免告警写进 CSV；显式给 escape 参数，避开默认转义已弃用
        $prevErr = error_reporting();
        error_reporting($prevErr & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
        header('Content-Type: text/csv; charset=UTF-8');
        header('Content-Disposition: attachment; filename="' . $filename . '"');
        $out = fopen('php://output', 'w');
        fwrite($out, "\xEF\xBB\xBF");
        fputcsv($out, ['受理编号', 'ID', '业务类型', '标题', '状态', '处理人', '会员ID', '创建时间', '处理意见', '快照摘要'], ',', '"', '');
        foreach ($rows as $row) {
            $key  = (string)$row['biz_type'];
            $name = isset($bizMap[$key]) && $bizMap[$key]['name'] !== '' ? $bizMap[$key]['name'] : $key;
            $items = \model\BusinessModel::decodePayload(isset($row['payload']) ? (string)$row['payload'] : '');
            $parts = [];
            foreach ($items as $it) {
                $parts[] = (isset($it['label']) ? $it['label'] : '') . '：' . (isset($it['value']) ? $it['value'] : '');
            }
            $hid = isset($row['handler_id']) ? (int)$row['handler_id'] : 0;
            fputcsv($out, [
                $this->csvSafe(\model\BusinessModel::receiptNo($row)),
                (int)$row['id'],
                $this->csvSafe($name),
                $this->csvSafe((string)$row['title']),
                $this->csvSafe(isset($statusLabels[(int)$row['status']]) ? $statusLabels[(int)$row['status']] : (string)$row['status']),
                $this->csvSafe($hid > 0 ? (isset($adminMap[$hid]) ? $adminMap[$hid] : '管理员#' . $hid) : ''),
                (int)$row['member_id'],
                $this->csvSafe(!empty($row['create_time']) ? date('Y-m-d H:i:s', (int)$row['create_time']) : ''),
                $this->csvSafe((string)$row['admin_note']),
                $this->csvSafe(implode(' | ', $parts)),
            ], ',', '"', '');
        }
        fclose($out);
        exit;
    }

    /**
     * 批量办理：通过 / 拒绝 / 处理中（逐条走状态机与审核落库，非法迁移自动跳过）
     */
    public function batch()
    {
        $this->requirePerm();
        $this->writeGuard();
        $ids    = isset($_POST['ids']) && is_array($_POST['ids']) ? $_POST['ids'] : [];
        $action = strtolower(trim((string)input('batch_action', '', 'post')));
        $note   = (string)input('note', '', 'post');
        if (!in_array($action, ['approve', 'reject', 'processing'], true) || empty($ids)) {
            redirect(admin_url('Business') . '&error=' . urlencode('请选择记录并指定批量操作'));
        }
        $audit = new BusinessAudit();
        // 批量通过时的落库栏目：只对「目标模型与该栏目一致」的记录生效，其余跳过并在计数里体现
        $catId    = (int)input('category_id', 0, 'post');
        $catModel = '';
        if ($catId > 0) {
            $cat = $this->db->fetch(
                'SELECT id, model FROM ' . $this->db->table('categories') . ' WHERE id = ? LIMIT 1',
                [$catId]
            );
            if (!$cat) {
                redirect(admin_url('Business') . '&error=' . urlencode('所选栏目不存在'));
            }
            $catModel = strtolower(trim((string)$cat['model']));
            if ($catModel === '') {
                $catModel = 'article';
            }
        }
        $ok = 0;
        $skip = 0;
        foreach ($ids as $id) {
            $id = (int)$id;
            if ($id <= 0) {
                continue;
            }
            if ($action === 'approve') {
                $extra = [];
                if ($catId > 0) {
                    $row = $this->model('Business')->findById($id);
                    $rowModel = $row && (string)$row['model'] !== ''
                        ? strtolower((string)$row['model'])
                        : '';
                    if ($rowModel === '' && $row) {
                        $def = BizRegistry::get((string)$row['biz_type']);
                        $rowModel = $def ? strtolower((string)$def['model']) : '';
                    }
                    if ($rowModel !== $catModel) {
                        $skip++;
                        continue;
                    }
                    $extra = ['category_id' => $catId];
                }
                $res = $audit->approve($id, $this->adminId(), $note, $extra);
            } elseif ($action === 'reject') {
                $res = $audit->reject($id, $this->adminId(), $note);
            } else {
                $res = $audit->processing($id, $this->adminId(), $note);
            }
            if (!empty($res['ok'])) {
                $ok++;
            } else {
                $skip++;
            }
        }
        redirect(admin_url('Business') . '&batch_ok=' . $ok . '&batch_skip=' . $skip);
    }

    /**
     * 处理中
     */
    public function processing()
    {
        $this->requirePerm();
        $this->writeGuard();
        $id   = (int)input('id', 0, 'get');
        $note = (string)input('note', '', 'post');
        if ($id > 0) {
            $res = (new BusinessAudit())->processing($id, $this->adminId(), $note);
            redirect(admin_url('Business') . ($res['ok'] ? '&done=1' : '&error=' . urlencode($res['reason'])));
        }
        redirect(admin_url('Business'));
    }

    /**
     * 审核通过（落内容模型 + 通知）
     */
    public function approve()
    {
        $this->requirePerm();
        $this->writeGuard();
        $id     = (int)input('id', 0, 'get');
        $note   = (string)input('note', '', 'post');
        $catId  = (int)input('category_id', 0, 'post');
        $extra  = $catId > 0 ? ['category_id' => $catId] : [];
        if ($id > 0) {
            $res = (new BusinessAudit())->approve($id, $this->adminId(), $note, $extra);
            if (!empty($res['ok'])) {
                // already_done：重复点击/并发下的安全返回，不重复落内容，提示「已办结」而不是「刚通过」
                $already = (isset($res['reason']) && $res['reason'] === 'already_done') ? 1 : 0;
                redirect(admin_url('Business') . '&approved=1&already=' . $already . '&model_id=' . (int)$res['model_id']);
            }
            redirect(admin_url('Business') . '&error=' . urlencode($this->auditReasonText((string)$res['reason'])));
        }
        redirect(admin_url('Business'));
    }

    /**
     * 拒绝
     */
    public function reject()
    {
        $this->requirePerm();
        $this->writeGuard();
        $id   = (int)input('id', 0, 'get');
        $note = (string)input('note', '', 'post');
        if ($id > 0) {
            $res = (new BusinessAudit())->reject($id, $this->adminId(), $note);
            redirect(admin_url('Business') . ($res['ok'] ? '&rejected=1' : '&error=' . urlencode($res['reason'])));
        }
        redirect(admin_url('Business'));
    }

    /**
     * 快照详情（AJAX）
     */
    public function detail()
    {
        $this->requirePerm();
        $id  = (int)input('id', 0, 'get');
        $row = $id > 0 ? $this->model('Business')->findById($id) : null;
        if (!$row) {
            $this->json(['success' => false, 'message' => '记录不存在'], 404);
            return;
        }
        $row['payload_items'] = \model\BusinessModel::decodePayload(isset($row['payload']) ? $row['payload'] : '');
        $row['status_label']  = \model\BusinessModel::statusLabel($row['status']);

        // 流转历史：状态变更/撤回/重提/补资料的处理意见都在这里，admin_note 被覆盖也不丢
        $statusLabels = BusinessSchema::statusLabels();
        $adminMap = [];
        try {
            // 流转记录的处理人显示名：昵称优先、空回退用户名
            $adminMap = $this->model('Admin')->displayNameMap();
        } catch (\Throwable $e) {
            $adminMap = [];
        }
        $logs = [];
        try {
            $rows = $this->db->fetchAll(
                'SELECT * FROM ' . $this->db->table(\qbcms\Core\Db\BusinessSchema::TABLE_BUSINESS_LOG)
                . ' WHERE business_id = ? ORDER BY id ASC',
                [(int)$id]
            );
            foreach ($rows as $lg) {
                $hid = (int)$lg['handler_id'];
                $logs[] = [
                    'event'       => (string)$lg['event'],
                    'from_label'  => isset($statusLabels[(int)$lg['from_status']]) ? $statusLabels[(int)$lg['from_status']] : '',
                    'to_label'    => isset($statusLabels[(int)$lg['to_status']]) ? $statusLabels[(int)$lg['to_status']] : '',
                    'handler'     => $hid > 0 ? (isset($adminMap[$hid]) ? $adminMap[$hid] : '管理员#' . $hid) : '',
                    'note'        => (string)$lg['note'],
                    'create_time' => (int)$lg['create_time'],
                    'time_text'   => !empty($lg['create_time']) ? date('Y-m-d H:i', (int)$lg['create_time']) : '',
                ];
            }
        } catch (\Throwable $e) {
            $logs = [];
        }
        $row['logs'] = $logs;
        // 受理编号：与会员回执、CSV 导出同一口径
        $row['receipt_no'] = \model\BusinessModel::receiptNo($row);

        // 业务类型中文名：工作台展示用，避免只看到 guarantee 这类内部键
        $row['biz_type_name'] = '';
        try {
            $bizDef = \qbcms\Core\BizRegistry::get((string)$row['biz_type']);
            if (is_array($bizDef) && !empty($bizDef['name'])) {
                $row['biz_type_name'] = (string)$bizDef['name'];
            }
        } catch (\Throwable $e) {
            $row['biz_type_name'] = '';
        }

        // 申请产品：业务指向的产品/内容名称与前台地址，便于工作人员一眼看出办的是哪个产品
        $row['target_title'] = '';
        $row['target_url']   = '';
        $targetModel = isset($row['model']) ? strtolower(trim((string)$row['model'])) : '';
        $targetId    = (int)(isset($row['target_id']) ? $row['target_id'] : 0);
        if ($targetModel !== '' && $targetId > 0) {
            try {
                $targetDm  = new \qbcms\Core\DynamicModel($targetModel);
                $targetRow = $targetDm->find($targetId);
                if (is_array($targetRow)) {
                    $row['target_title'] = (string)(isset($targetRow['title']) ? $targetRow['title'] : '');
                    if (function_exists('content_url')) {
                        $row['target_url'] = (string)content_url($targetModel, $targetId);
                    }
                }
            } catch (\Throwable $e) {
                $row['target_title'] = '';
                $row['target_url']   = '';
            }
        }

        // 交易信息：交易型业务才有，供详情提示收款状态（收款登记在「交易记录」页）
        $row['trade'] = null;
        try {
            $trade = (new \model\TradeModel())->findByBusiness($id);
            if ($trade) {
                $row['trade'] = [
                    'id'          => (int)$trade['id'],
                    'amount'      => (int)$trade['amount'],
                    'amount_text' => \model\TradeModel::yuan((int)$trade['amount']),
                    'amount_pending' => (int)$trade['amount'] > 0 ? 0 : 1,
                    'quantity'    => (int)$trade['quantity'],
                    'pay_status'  => (int)$trade['pay_status'],
                    'pay_label'   => \model\TradeModel::payLabel((int)$trade['pay_status']),
                    'note'        => (string)$trade['note'],
                ];
            }
        } catch (\Throwable $e) {
            $row['trade'] = null;
        }

        // 阶段进度：多环节业务的内部办理过程（无阶段模板时为空）
        $row['stages'] = [];
        $row['stage_progress'] = ['total' => 0, 'done' => 0, 'percent' => 0, 'current' => ''];
        try {
            $stageService = new \qbcms\Core\StageService();
            $stageService->ensureForBusiness($row);
            $progress = $stageService->progressFor($id);
            $stageLabels = \qbcms\Core\StageService::statusLabels();
            foreach ($progress['stages'] as $k => $st) {
                $progress['stages'][$k]['status_label'] = isset($stageLabels[(int)$st['status']]) ? $stageLabels[(int)$st['status']] : '未知';
                // 统一为附件元数据（路径 / 会员可见 / 原文件名 / 大小），兼容历史纯路径数组
                $progress['stages'][$k]['attachments_list'] = \qbcms\Core\StageAttachments::normalize($st['attachments']);
            }
            $current = $stageService->currentStage($id);
            $row['stages'] = $progress['stages'];
            $row['stage_progress'] = [
                'total'   => $progress['total'],
                'done'    => $progress['done'],
                'percent' => $progress['percent'],
                'current' => $current ? (string)$current['name'] : '',
            ];
        } catch (\Throwable $e) {
            $row['stages'] = [];
        }

        $this->json(['success' => true, 'item' => $row], 200);
    }

    /**
     * 阶段操作（多环节办理）：完成 / 退回 / 跳过 / 终止 / 恢复
     *
     * 退回与终止必须填写意见；退回不改变业务主状态，终止会把业务置为「已拒绝」。
     */
    public function stage()
    {
        $this->requirePerm();
        $this->writeGuard();

        $id      = (int)input('id', 0, 'post');
        $key     = trim((string)input('stage_key', '', 'post'));
        $action  = trim((string)input('action', '', 'post'));
        $note    = trim((string)input('note', '', 'post'));

        if ($id <= 0 || $key === '') {
            redirect(admin_url('Business', 'index', ['error' => '参数不完整']));
        }
        $svc = new \qbcms\Core\StageService();
        $svc->ensureForBusiness((array)(new \model\BusinessModel())->findById($id));

        switch ($action) {
            case 'complete':
                $res = $svc->complete($id, $key, $this->adminId(), $note);
                break;
            case 'rollback':
                $res = $svc->rollback($id, $key, $this->adminId(), $note);
                break;
            case 'skip':
                $res = $svc->skip($id, $key, $this->adminId(), $note);
                break;
            case 'terminate':
                $res = $svc->terminate($id, $key, $this->adminId(), $note);
                break;
            case 'resume':
                $res = $svc->resume($id, $key, $this->adminId(), $note);
                break;
            default:
                $res = ['ok' => false, 'reason' => 'unknown_action'];
        }

        $msg = !empty($res['ok']) ? 'ok' : (string)($res['reason'] ?? 'failed');
        header('Location: ' . admin_url('Business', 'index', ['stage_msg' => $msg]));
        exit;
    }

    /**
     * 阶段回执附件上传（尽调报告 / 审批结果 / 合同 / 函件等）
     *
     * 存到 uploads/business/stage/{业务ID}/，路径追加到 business_stage.attachments，
     * 会员端在对应环节可直接下载。
     */
    public function stageUpload()
    {
        $this->requirePerm();
        $this->writeGuard();

        $id  = (int)input('id', 0, 'post');
        $key = trim((string)input('stage_key', '', 'post'));
        if ($id <= 0 || $key === '' || empty($_FILES['file'])) {
            redirect(admin_url('Business', 'index', ['stage_msg' => 'upload_params']));
        }

        $file  = $_FILES['file'];
        $error = (int)(isset($file['error']) ? $file['error'] : 4);
        if ($error !== 0) {
            redirect(admin_url('Business', 'index', ['stage_msg' => 'upload_failed']));
        }
        $ext   = strtolower(pathinfo((string)$file['name'], PATHINFO_EXTENSION));
        $allow = ['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx', 'xls', 'xlsx', 'zip', 'rar'];
        if (!in_array($ext, $allow, true) || (int)$file['size'] > 20 * 1024 * 1024) {
            redirect(admin_url('Business', 'index', ['stage_msg' => 'upload_type']));
        }

        $dir = UPLOAD_PATH . '/business/stage/' . $id;
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        $name = $key . '-' . date('YmdHis') . '-' . mt_rand(1000, 9999) . '.' . $ext;
        if (!@move_uploaded_file((string)$file['tmp_name'], $dir . '/' . $name)) {
            redirect(admin_url('Business', 'index', ['stage_msg' => 'upload_move']));
        }
        $path = '/uploads/business/stage/' . $id . '/' . $name;

        // 会员可见性：默认「仅内部」；勾选后会员中心才显示并可下载
        $memberVisible = ((int)input('member_visible', 0, 'post') === 1)
            ? \qbcms\Core\StageAttachments::VISIBLE_MEMBER
            : \qbcms\Core\StageAttachments::VISIBLE_INTERNAL;

        $svc = new \qbcms\Core\StageService();
        $svc->ensureForBusiness((array)(new \model\BusinessModel())->findById($id));
        $stage = $this->db->fetch(
            'SELECT * FROM ' . $this->db->table('business_stage') . ' WHERE business_id = ? AND stage_key = ? LIMIT 1',
            [$id, $key]
        );
        if ($stage) {
            // 存元数据（路径 + 可见性 + 原始文件名 + 大小），历史字符串数组由 StageAttachments 归一化
            $encoded = \qbcms\Core\StageAttachments::add(
                $stage['attachments'],
                $path,
                $memberVisible,
                (string)$file['name'],
                (int)$file['size']
            );
            $this->db->update('business_stage', [
                'attachments' => $encoded,
                'update_time' => time(),
            ], 'id = ?', [(int)$stage['id']]);
        }

        header('Location: ' . admin_url('Business', 'index', ['stage_msg' => 'upload_ok']));
        exit;
    }

    /**
     * 写操作守卫：仅 POST + 已登录（CSRF 由基类 csrf_guard 处理）
     */
    private function writeGuard()
    {
        if (PHP_SAPI !== 'cli' && strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            redirect(admin_url('Business'));
        }
    }

    /**
     * 当前管理员 ID
     */
    private function adminId()
    {
        $admin = $this->getAdmin();
        return is_array($admin) && isset($admin['id']) ? (int)$admin['id'] : 0;
    }

    /**
     * 审核失败原因 → 管理员可读文案
     *
     * 底层 reason 保留英文机读码（便于日志与排查），这里只负责页面展示。
     */
    private function auditReasonText($reason)
    {
        $reason = trim((string)$reason);
        $map = [
            'not_found'              => '记录不存在或已被删除',
            'same_status'            => '该业务已是目标状态，无需重复办理',
            'invalid_transition'     => '当前状态不允许该操作（可能已办结或已撤回）',
            'concurrent_changed'     => '该记录刚被其他管理员处理，请刷新后重试',
            'audit_busy'             => '该业务正在被其他管理员审核，请稍后刷新重试',
            'model_write_exception'  => '写入内容模型时发生异常，业务未办结，可查看流转记录后重试',
            'no_writable_field'      => '当前业务没有可写入内容模型的字段，业务未办结',
            'dynamic_model_missing'  => '内容模型组件不可用，业务未办结',
            'model_not_found'        => '业务指向的内容模型不存在，业务未办结',
            'insert_failed'          => '写入内容失败，业务未办结',
            'need_category'          => '该业务审核通过会写入内容，请先选择落库栏目再点通过',
            'invalid_category'       => '所选栏目不存在或不属于该内容模型，请重新选择栏目',
            'not_cancelable'         => '当前状态不可撤回',
            'not_resubmitable'       => '当前状态不可重新提交',
        ];
        if (isset($map[$reason])) {
            return $map[$reason];
        }
        // 带细节的机读码：model_write_failed:xxx / transition_failed:xxx
        if (strpos($reason, 'model_write_failed:') === 0) {
            $sub = substr($reason, strlen('model_write_failed:'));
            return '写入内容模型失败（' . (isset($map[$sub]) ? $map[$sub] : $sub) . '），业务未办结';
        }
        if (strpos($reason, 'transition_failed:') === 0) {
            $sub = substr($reason, strlen('transition_failed:'));
            return '状态更新失败（' . (isset($map[$sub]) ? $map[$sub] : $sub) . '），业务未办结';
        }
        return $reason !== '' ? $reason : '未知错误';
    }
}