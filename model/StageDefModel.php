<?php
namespace model;

use qbcms\Core\Model;

/**
 * 办理环节定义（stage_def）
 *
 * 环节按业务类型各配一套；业务首次进入时由 StageService 按这里生成该业务的阶段快照。
 * 本模型负责：增删改查、启停、校验、使用情况统计、跨类型复制。
 */
class StageDefModel extends Model
{
    protected $table = 'stage_def';

    /** 环节键格式：小写字母开头，允许小写字母/数字/下划线，最长 32 */
    const KEY_PATTERN = '/^[a-z][a-z0-9_]{0,31}$/';

    /**
     * 某业务类型的环节（含停用）
     */
    public function listByType($bizType, $onlyEnabled = false)
    {
        $where  = 'biz_type = ?';
        $params = [(string)$bizType];
        if ($onlyEnabled) {
            $where .= ' AND status = 1';
        }
        return $this->findAll('*', $where, $params, 'seq ASC, id ASC');
    }

    /**
     * 按 ID 取一条环节定义
     *
     * 签名必须与 Model::findById($id, $fields = '*') 兼容，否则加载本类即 fatal
     */
    public function findById($id, $fields = '*')
    {
        return $this->find('id = ?', [(int)$id], $fields);
    }

    /**
     * 该环节被多少条业务实例使用过（历史保护：用过的不能物理删除）
     */
    public function usedCount($bizType, $stageKey)
    {
        try {
            $row = $this->db->fetch(
                'SELECT COUNT(*) AS c FROM ' . $this->db->table('business_stage') . ' s'
                . ' JOIN ' . $this->db->table('business') . ' b ON b.id = s.business_id'
                . ' WHERE b.biz_type = ? AND s.stage_key = ?',
                [(string)$bizType, (string)$stageKey]
            );
            return $row ? (int)$row['c'] : 0;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 某业务类型启用中的环节数
     */
    public function enabledCount($bizType)
    {
        $row = $this->db->fetch(
            'SELECT COUNT(*) AS c FROM ' . $this->getTable() . ' WHERE biz_type = ? AND status = 1',
            [(string)$bizType]
        );
        return $row ? (int)$row['c'] : 0;
    }

    /**
     * 业务类型下拉（biz_key => name），供配置页切换
     */
    public function bizTypeOptions()
    {
        $out = [];
        try {
            foreach ($this->db->fetchAll(
                'SELECT biz_key, name FROM ' . $this->db->table('business_type') . ' ORDER BY sort_order ASC, id ASC'
            ) as $row) {
                $key = (string)$row['biz_key'];
                if ($key === '') { continue; }
                $out[$key] = (string)$row['name'] !== '' ? (string)$row['name'] : $key;
            }
        } catch (\Throwable $e) {
            $out = [];
        }
        return $out;
    }

    /**
     * 校验环节数据
     *
     * @param array $data biz_type/stage_key/name/seq/status...
     * @param int   $id   编辑时为自身 ID（唯一性校验排除自己）
     * @return array ['ok'=>bool,'errors'=>string[],'data'=>array]
     */
    public function validateDef(array $data, $id = 0)
    {
        $id     = (int)$id;
        $errors = [];
        $bizType = trim((string)($data['biz_type'] ?? ''));
        $stageKey = strtolower(trim((string)($data['stage_key'] ?? '')));
        $name     = trim((string)($data['name'] ?? ''));
        $seq      = (int)($data['seq'] ?? 0);
        $status   = (int)($data['status'] ?? 1) === 1 ? 1 : 0;

        if ($bizType === '') {
            $errors[] = '缺少业务类型';
        } elseif (!isset($this->bizTypeOptions()[$bizType])) {
            $errors[] = '业务类型不存在';
        }
        if (!preg_match(self::KEY_PATTERN, $stageKey)) {
            $errors[] = '环节键需小写字母开头，只能包含小写字母、数字、下划线（最长 32）';
        }
        if ($name === '') {
            $errors[] = '环节名称不能为空';
        } elseif (mb_strlen($name, 'UTF-8') > 32) {
            $errors[] = '环节名称最长 32 字';
        }
        if ($seq < 1 || $seq > 99) {
            $errors[] = '顺序需在 1–99 之间';
        }

        if (!$errors) {
            // 同类型内环节键唯一
            $dup = $this->db->fetch(
                'SELECT id FROM ' . $this->getTable() . ' WHERE biz_type = ? AND stage_key = ?' . ($id > 0 ? ' AND id <> ?' : ''),
                $id > 0 ? [$bizType, $stageKey, $id] : [$bizType, $stageKey]
            );
            if ($dup) {
                $errors[] = '该业务类型下已存在相同环节键';
            }
            // 同类型内顺序唯一
            $dupSeq = $this->db->fetch(
                'SELECT id, name FROM ' . $this->getTable() . ' WHERE biz_type = ? AND seq = ?' . ($id > 0 ? ' AND id <> ?' : ''),
                $id > 0 ? [$bizType, $seq, $id] : [$bizType, $seq]
            );
            if ($dupSeq) {
                $errors[] = '顺序 ' . $seq . ' 已被「' . (string)$dupSeq['name'] . '」占用';
            }
            // 停用最后一个启用环节会清空流程
            if ($status === 0) {
                $active = $this->db->fetch(
                    'SELECT id FROM ' . $this->getTable() . ' WHERE biz_type = ? AND status = 1' . ($id > 0 ? ' AND id <> ?' : ''),
                    $id > 0 ? [$bizType, $id] : [$bizType]
                );
                if (!$active) {
                    $errors[] = '每种业务类型至少要保留一个启用中的环节';
                }
            }
        }

        return [
            'ok'     => empty($errors),
            'errors' => $errors,
            'data'   => [
                'biz_type'          => $bizType,
                'stage_key'         => $stageKey,
                'name'              => $name,
                'seq'               => $seq,
                'need_material'     => (int)($data['need_material'] ?? 0) === 1 ? 1 : 0,
                'allow_rollback'    => (int)($data['allow_rollback'] ?? 0) === 1 ? 1 : 0,
                'allow_skip'        => (int)($data['allow_skip'] ?? 0) === 1 ? 1 : 0,
                'notify_on_enter'   => (int)($data['notify_on_enter'] ?? 1) === 1 ? 1 : 0,
                'notify_on_finish'  => (int)($data['notify_on_finish'] ?? 0) === 1 ? 1 : 0,
                'status'            => $status,
            ],
        ];
    }

    /**
     * 新增环节
     */
    public function createDef(array $validData)
    {
        $now = time();
        $validData['create_time'] = $now;
        $validData['update_time'] = $now;
        return $this->insert($validData);
    }

    /**
     * 更新环节
     */
    public function updateDef($id, array $validData)
    {
        $validData['update_time'] = time();
        return $this->updateById((int)$id, $validData);
    }

    /**
     * 从其他业务类型复制环节（追加，已存在的环节键跳过）
     *
     * @return array ['copied'=>int,'skipped'=>int,'errors'=>string[]]
     */
    public function copyFrom($fromType, $toType)
    {
        $fromType = trim((string)$fromType);
        $toType   = trim((string)$toType);
        $out = ['copied' => 0, 'skipped' => 0, 'errors' => []];
        if ($fromType === '' || $toType === '' || $fromType === $toType) {
            $out['errors'][] = '请选择不同的源业务类型';
            return $out;
        }
        $types = $this->bizTypeOptions();
        if (!isset($types[$fromType]) || !isset($types[$toType])) {
            $out['errors'][] = '业务类型不存在';
            return $out;
        }
        $source = $this->listByType($fromType, true);
        if (!$source) {
            $out['errors'][] = '源业务类型没有启用中的环节';
            return $out;
        }
        $existing = [];
        $maxSeq = 0;
        foreach ($this->listByType($toType, false) as $row) {
            $existing[(string)$row['stage_key']] = true;
            $maxSeq = max($maxSeq, (int)$row['seq']);
        }
        $now = time();
        foreach ($source as $row) {
            $key = (string)$row['stage_key'];
            if (isset($existing[$key])) {
                $out['skipped']++;
                continue;
            }
            $maxSeq++;
            $this->insert([
                'biz_type'          => $toType,
                'stage_key'         => $key,
                'name'              => (string)$row['name'],
                'seq'               => $maxSeq,
                'need_material'     => (int)$row['need_material'],
                'allow_rollback'    => (int)$row['allow_rollback'],
                'allow_skip'        => (int)$row['allow_skip'],
                'notify_on_enter'   => (int)$row['notify_on_enter'],
                'notify_on_finish'  => (int)$row['notify_on_finish'],
                'status'            => 1,
                'create_time'       => $now,
                'update_time'       => $now,
            ]);
            $existing[$key] = true;
            $out['copied']++;
        }
        return $out;
    }
}