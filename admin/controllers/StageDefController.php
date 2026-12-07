<?php
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Db\DDL;
use qbcms\Core\Db\StageSchema;
use qbcms\Core\Log;

/**
 * 办理环节配置（stage_def 的后台管理入口）
 *
 * 定位：办理环节是按业务类型各配一套的数据，但此前只靠数据库与脚本维护，
 *       后台没有入口。本控制器提供：列表（按业务类型）、新增/编辑、上下调序、
 *       启停、删除、跨类型复制。
 *
 * 生效边界：环节定义只在业务首次受理（初始化阶段快照）时读取，之后的
 *       改名 / 调序 / 启停都不改变已受理业务的进度表。
 *
 * 历史保护：已被业务使用过的环节只允许改名 / 调序 / 停用，不允许改环节键
 *       与业务类型，更不允许删除（business_stage 以 biz_type + stage_key 关联）。
 *
 * 权限键：stage_def（独立键，刻意不与 business_* 前缀重叠，避免权限放大）
 */
class StageDefController extends Controller
{
    public function __construct()
    {
        parent::__construct();
        $this->checkAdminLogin();
        $this->ensureSchema();
    }

    /**
     * 幂等补齐环节定义表（存量站点首次进入本页时建表，并按类型播初始环节）
     */
    private function ensureSchema()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            StageSchema::ensure(new DDL($this->db));
        } catch (\Throwable $e) {
            // 建表失败不阻断页面：列表为空并给出提示
        }
    }

    private function requirePerm()
    {
        if (!$this->hasPermission('stage_def')) {
            redirect(admin_url('Dashboard'));
            return false;
        }
        return true;
    }

    /** @return \model\StageDefModel */
    private function stageModel()
    {
        return $this->model('StageDef');
    }

    /**
     * 回到列表页（带上业务类型）
     */
    private function backTo($bizType)
    {
        $params = [];
        if ((string)$bizType !== '') {
            $params['biz_type'] = (string)$bizType;
        }
        return admin_url('StageDef', 'index', $params);
    }

    private function fail($bizType, $msg)
    {
        redirect($this->backTo($bizType) . '&error=' . urlencode((string)$msg));
        exit;
    }

    /**
     * 写操作日志（模块未启用时静默跳过）
     */
    private function audit($action, $objectId, $objectName, $data = null)
    {
        try {
            Log::record('setting', 'stage_def_' . $action, (int)$objectId, (string)$objectName, $data);
        } catch (\Throwable $e) {
        }
    }

    /**
     * 列表：按业务类型列出环节（含停用）
     */
    public function index()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $m     = $this->stageModel();
        $types = $m->bizTypeOptions();

        $bizType = trim((string)input('biz_type', '', 'get'));
        if ($bizType === '' || !isset($types[$bizType])) {
            $bizType = isset($types['guarantee']) ? 'guarantee' : (string)(array_key_first($types) ?: '');
        }

        $rows = $bizType !== '' ? $m->listByType($bizType, false) : [];

        // 每个环节被多少条业务使用过（历史保护判据）
        $usedMap   = [];
        $usedTotal = 0;
        foreach ($rows as $r) {
            $c = $m->usedCount($bizType, (string)$r['stage_key']);
            $usedMap[(int)$r['id']] = $c;
            $usedTotal += $c;
        }

        // 各类型启用环节数（下拉提示 + 是否已配置）
        $typeEnabled = [];
        try {
            foreach ($this->db->fetchAll(
                'SELECT biz_type, COUNT(*) AS c FROM ' . $this->db->table('stage_def')
                . ' WHERE status = 1 GROUP BY biz_type'
            ) as $r) {
                $typeEnabled[(string)$r['biz_type']] = (int)$r['c'];
            }
        } catch (\Throwable $e) {
            $typeEnabled = [];
        }

        // 各类型业务量（用于说明「只影响之后新受理」）
        $bizCounts = [];
        try {
            foreach ($this->db->fetchAll(
                'SELECT biz_type, COUNT(*) AS c FROM ' . $this->db->table('business') . ' GROUP BY biz_type'
            ) as $r) {
                $bizCounts[(string)$r['biz_type']] = (int)$r['c'];
            }
        } catch (\Throwable $e) {
            $bizCounts = [];
        }

        // 当前业务类型在业务类型表里的状态（停用的类型不会出现前台入口）
        $typeRow = null;
        try {
            $typeRow = $this->db->fetch(
                'SELECT * FROM ' . $this->db->table('business_type') . ' WHERE biz_key = ? LIMIT 1',
                [$bizType]
            );
        } catch (\Throwable $e) {
            $typeRow = null;
        }

        // 复制源：其它已配置环节的业务类型
        $copySources = [];
        foreach ($types as $k => $v) {
            if ($k !== $bizType && !empty($typeEnabled[$k])) {
                $copySources[(string)$k] = (string)$v;
            }
        }

        $this->adminDisplay('business_stage_index', [
            'bizType'     => $bizType,
            'bizName'     => isset($types[$bizType]) ? $types[$bizType] : $bizType,
            'types'       => $types,
            'typeEnabled' => $typeEnabled,
            'typeRow'     => $typeRow,
            'rows'        => $rows,
            'usedMap'     => $usedMap,
            'usedTotal'   => $usedTotal,
            'bizCount'    => isset($bizCounts[$bizType]) ? (int)$bizCounts[$bizType] : 0,
            'copySources' => $copySources,
            'admin'       => $this->getAdmin(),
        ]);
    }

    /**
     * 新增 / 编辑环节
     */
    public function form()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $m     = $this->stageModel();
        $types = $m->bizTypeOptions();

        $id = (int)input('id', 0, 'get');
        $row = null;
        $used = 0;
        $maxSeq = 0;
        $bizType = trim((string)input('biz_type', '', 'get'));

        if ($id > 0) {
            $row = $m->findById($id);
            if (!$row) {
                $this->fail('', '环节不存在或已被删除');
                return;
            }
            $bizType = (string)$row['biz_type'];
            $used    = $m->usedCount($bizType, (string)$row['stage_key']);
        } else {
            if ($bizType === '' || !isset($types[$bizType])) {
                $bizType = isset($types['guarantee']) ? 'guarantee' : (string)(array_key_first($types) ?: '');
            }
            foreach ($m->listByType($bizType, false) as $r) {
                $maxSeq = max($maxSeq, (int)$r['seq']);
            }
        }

        $suggestSeq = $id > 0 ? max(1, (int)$row['seq']) : ($maxSeq >= 99 ? 99 : $maxSeq + 1);

        $this->adminDisplay('business_stage_form', [
            'id'         => $id,
            'row'        => $row,
            'bizType'    => $bizType,
            'types'      => $types,
            'used'       => $used,
            'suggestSeq' => $suggestSeq,
            'admin'      => $this->getAdmin(),
        ]);
    }

    /**
     * 保存环节
     */
    public function save()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $m   = $this->stageModel();
        $id  = (int)input('id', 0, 'post');
        $row = $id > 0 ? $m->findById($id) : null;
        if ($id > 0 && !$row) {
            $this->fail('', '环节不存在或已被删除');
            return;
        }

        $bizType  = trim((string)input('biz_type', '', 'post'));
        $stageKey = trim((string)input('stage_key', '', 'post'));
        $used     = 0;

        if ($row) {
            $used = $m->usedCount((string)$row['biz_type'], (string)$row['stage_key']);
            if ($used > 0) {
                // 已有业务按 biz_type + stage_key 关联历史进度，两者必须锁定
                if (strtolower($stageKey) !== strtolower((string)$row['stage_key']) || $bizType !== (string)$row['biz_type']) {
                    $this->fail(
                        (string)$row['biz_type'],
                        '该环节已被 ' . $used . ' 条业务使用，业务类型与环节键不可修改（改名、调序、停用不受影响）'
                    );
                    return;
                }
                $bizType  = (string)$row['biz_type'];
                $stageKey = (string)$row['stage_key'];
            }
        }

        $data = [
            'biz_type'         => $bizType,
            'stage_key'        => $stageKey,
            'name'             => trim((string)input('name', '', 'post')),
            'seq'              => (int)input('seq', 0, 'post'),
            'need_material'    => (int)input('need_material', 0, 'post'),
            'allow_rollback'   => (int)input('allow_rollback', 0, 'post'),
            'allow_skip'       => (int)input('allow_skip', 0, 'post'),
            'notify_on_enter'  => (int)input('notify_on_enter', 0, 'post'),
            'notify_on_finish' => (int)input('notify_on_finish', 0, 'post'),
            'status'           => (int)input('status', 0, 'post'),
        ];

        $v = $m->validateDef($data, $id);
        if (!$v['ok']) {
            $this->fail($bizType, implode('；', $v['errors']));
            return;
        }

        if ($row) {
            $m->updateDef($id, $v['data']);
            $this->audit('update', $id, (string)$v['data']['name'], $v['data']);
        } else {
            $newId = $m->createDef($v['data']);
            $this->audit('create', (int)$newId, (string)$v['data']['name'], $v['data']);
        }

        redirect($this->backTo((string)$v['data']['biz_type']) . '&saved=1');
    }

    /**
     * 启停开关
     */
    public function toggle()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $m   = $this->stageModel();
        $id  = (int)input('id', 0, 'post');
        $row = $m->findById($id);
        if (!$row) {
            $this->fail('', '环节不存在或已被删除');
            return;
        }
        $bizType = (string)$row['biz_type'];
        $target  = ((int)$row['status'] === 1) ? 0 : 1;

        if ($target === 0 && $m->enabledCount($bizType) <= 1) {
            $this->fail($bizType, '每种业务类型至少要保留一个启用中的环节，不能停用最后一个');
            return;
        }

        $m->updateDef($id, ['status' => $target]);
        $this->audit($target === 1 ? 'enable' : 'disable', $id, (string)$row['name']);

        redirect($this->backTo($bizType) . '&saved=1');
    }

    /**
     * 上移 / 下移（相邻两条交换顺序）
     */
    public function move()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $m   = $this->stageModel();
        $id  = (int)input('id', 0, 'post');
        $dir = strtolower(trim((string)input('dir', '', 'post')));
        $row = $m->findById($id);
        if (!$row) {
            $this->fail('', '环节不存在或已被删除');
            return;
        }
        if ($dir !== 'up' && $dir !== 'down') {
            $this->fail((string)$row['biz_type'], '无效的移动方向');
            return;
        }

        $bizType = (string)$row['biz_type'];
        $list    = $m->listByType($bizType, false);
        $idx     = -1;
        foreach ($list as $i => $r) {
            if ((int)$r['id'] === $id) {
                $idx = $i;
                break;
            }
        }
        if ($idx < 0) {
            $this->fail($bizType, '环节不存在或已被删除');
            return;
        }

        $swapIdx = $dir === 'up' ? $idx - 1 : $idx + 1;
        if ($swapIdx < 0 || $swapIdx >= count($list)) {
            redirect($this->backTo($bizType) . '&saved=1');
            return;
        }

        $a = $list[$idx];
        $b = $list[$swapIdx];
        if ((int)$a['seq'] === (int)$b['seq']) {
            // 历史脏数据（顺序相同）：按当前展示顺序重排后再交换一次
            $this->renumber($bizType);
            $list = $m->listByType($bizType, false);
            $idx = -1;
            foreach ($list as $i => $r) {
                if ((int)$r['id'] === $id) {
                    $idx = $i;
                    break;
                }
            }
            $swapIdx = $dir === 'up' ? $idx - 1 : $idx + 1;
            if ($idx < 0 || $swapIdx < 0 || $swapIdx >= count($list)) {
                redirect($this->backTo($bizType) . '&saved=1');
                return;
            }
            $a = $list[$idx];
            $b = $list[$swapIdx];
        }

        $m->updateDef((int)$a['id'], ['seq' => (int)$b['seq']]);
        $m->updateDef((int)$b['id'], ['seq' => (int)$a['seq']]);
        $this->audit('move', $id, (string)$row['name'], ['dir' => $dir]);

        redirect($this->backTo($bizType) . '&saved=1');
    }

    /**
     * 删除环节
     *
     * 历史保护：已被业务使用过的环节不物理删除（只能停用）。
     */
    public function delete()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $m   = $this->stageModel();
        $id  = (int)input('id', 0, 'post');
        $row = $m->findById($id);
        if (!$row) {
            $this->fail('', '环节不存在或已被删除');
            return;
        }
        $bizType = (string)$row['biz_type'];

        $used = $m->usedCount($bizType, (string)$row['stage_key']);
        if ($used > 0) {
            $this->fail($bizType, '环节「' . (string)$row['name'] . '」已被 ' . $used . ' 条业务使用，不能删除；如需下线请点「停用」');
            return;
        }
        if ((int)$row['status'] === 1 && $m->enabledCount($bizType) <= 1) {
            $this->fail($bizType, '每种业务类型至少要保留一个启用中的环节，不能删除最后一个启用环节');
            return;
        }

        $m->deleteById($id);
        // 删除后把后面的序号前移，保持 1..N 连续
        $deletedSeq = (int)$row['seq'];
        foreach ($m->listByType($bizType, false) as $r) {
            if ((int)$r['seq'] > $deletedSeq) {
                $m->updateDef((int)$r['id'], ['seq' => (int)$r['seq'] - 1]);
            }
        }
        $this->audit('delete', $id, (string)$row['name'], $row);

        redirect($this->backTo($bizType) . '&deleted=1');
    }

    /**
     * 从其它业务类型复制环节（解决新业务类型无环节、无进度）
     */
    public function copy()
    {
        if (!$this->requirePerm()) {
            return;
        }
        $m    = $this->stageModel();
        $from = trim((string)input('from', '', 'post'));
        $to   = trim((string)input('to', '', 'post'));

        $result = $m->copyFrom($from, $to);
        if (!empty($result['errors'])) {
            $this->fail($to, implode('；', $result['errors']));
            return;
        }

        $this->audit('copy', 0, $from . ' -> ' . $to, ['from' => $from, 'to' => $to, 'result' => $result]);

        redirect(
            $this->backTo($to)
            . '&copied=' . (int)$result['copied']
            . '&skipped=' . (int)$result['skipped']
        );
    }

    /**
     * 按当前展示顺序把某类型的序号重排为 1..N
     */
    private function renumber($bizType)
    {
        $m   = $this->stageModel();
        $seq = 0;
        foreach ($m->listByType($bizType, false) as $r) {
            $seq++;
            if ((int)$r['seq'] !== $seq) {
                $m->updateDef((int)$r['id'], ['seq' => $seq]);
            }
        }
    }
}