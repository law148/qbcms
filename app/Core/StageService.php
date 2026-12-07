<?php
/**
 * StageService - 业务阶段引擎（多环节办理的「过程」层）
 *
 * 定位：业务主表（business）表达对外结果状态，本服务表达内部办理过程。
 *   - 阶段模板存 stage_def（按业务类型配置），阶段实例存 business_stage；
 *   - 支持完成 / 退回 / 跳过 / 终止 / 恢复，退回不改变业务主状态；
 *   - 首环节完成不改变主状态，末环节完成后主状态置「已完成」；
 *   - 每次阶段变更写站内信，会员可在「我的业务」查看进度。
 *
 * 边界：不写内容模型、不处理金额；交易与内容仍由 BusinessAudit / TradeModel 负责。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class StageService
{
    /** 阶段状态：未开始 */
    const ST_PENDING = 0;
    /** 阶段状态：进行中 */
    const ST_ACTIVE = 1;
    /** 阶段状态：已完成 */
    const ST_DONE = 2;
    /** 阶段状态：已退回（需补充材料） */
    const ST_RETURNED = 3;
    /** 阶段状态：已跳过 */
    const ST_SKIPPED = 4;
    /** 阶段状态：已终止（不予受理） */
    const ST_TERMINATED = 5;

    /** @var \qbcms\Core\Database */
    private $db;
    /** @var \model\BusinessModel */
    private $bizModel;

    public function __construct($db = null, $bizModel = null)
    {
        $this->db       = $db ?: Database::getInstance();
        $this->bizModel = $bizModel ?: new \model\BusinessModel();
    }

    public static function statusLabels()
    {
        return [
            self::ST_PENDING    => '未开始',
            self::ST_ACTIVE     => '进行中',
            self::ST_DONE       => '已完成',
            self::ST_RETURNED   => '已退回（待补充材料）',
            self::ST_SKIPPED    => '已跳过',
            self::ST_TERMINATED => '已终止',
        ];
    }

    public static function statusLabel($status)
    {
        $labels = self::statusLabels();
        return isset($labels[(int)$status]) ? $labels[(int)$status] : '未知';
    }

    /** 阶段模板（按业务类型） */
    public function defsFor($bizType)
    {
        return $this->db->fetchAll(
            'SELECT * FROM ' . $this->db->table('stage_def') . ' WHERE biz_type = ? AND status = 1 ORDER BY seq ASC, id ASC',
            [(string)$bizType]
        );
    }

    /** 阶段实例 */
    public function listFor($businessId)
    {
        return $this->db->fetchAll(
            'SELECT * FROM ' . $this->db->table('business_stage') . ' WHERE business_id = ? ORDER BY seq ASC, id ASC',
            [(int)$businessId]
        );
    }

    /**
     * 为业务初始化阶段实例（幂等）
     *
     * 首个环节视为「客户申请」，业务提交即已完成；第二个环节进入进行中。
     */
    public function ensureForBusiness(array $business)
    {
        $businessId = (int)$business['id'];
        $bizType    = (string)$business['biz_type'];
        if ($businessId <= 0 || $bizType === '') {
            return 0;
        }
        $defs = $this->defsFor($bizType);
        if (empty($defs)) {
            return 0;
        }
        $now = time();
        $created = 0;
        $first = true;
        foreach ($defs as $def) {
            $exists = $this->db->fetch(
                'SELECT id FROM ' . $this->db->table('business_stage') . ' WHERE business_id = ? AND stage_key = ? LIMIT 1',
                [$businessId, (string)$def['stage_key']]
            );
            if ($exists) {
                $first = false;
                continue;
            }
            $status = self::ST_PENDING;
            $start  = 0;
            $finish = 0;
            if ($first) {
                $status = self::ST_DONE;
                $start  = (int)($business['create_time'] ?? $now);
                $finish = $start;
                $first  = false;
            } elseif ((int)$def['seq'] === 2) {
                $status = self::ST_ACTIVE;
                $start  = $now;
            }
            $this->db->insert('business_stage', [
                'business_id' => $businessId,
                'stage_key'   => (string)$def['stage_key'],
                'name'        => (string)$def['name'],
                'seq'         => (int)$def['seq'],
                'status'      => $status,
                'handler_id'  => 0,
                'note'        => '',
                'attachments' => '',
                'start_time'  => $start,
                'finish_time' => $finish,
                'create_time' => $now,
                'update_time' => $now,
            ]);
            $created++;
        }
        return $created;
    }

    /** 当前进行中阶段 */
    public function currentStage($businessId)
    {
        return $this->db->fetch(
            'SELECT * FROM ' . $this->db->table('business_stage') . ' WHERE business_id = ? AND status IN (?, ?) ORDER BY seq ASC LIMIT 1',
            [(int)$businessId, self::ST_ACTIVE, self::ST_RETURNED]
        );
    }

    /**
     * 完成某一阶段：写完成信息，激活下一阶段；末阶段完成则业务置「已完成」
     */
    public function complete($businessId, $stageKey, $handlerId, $note = '', array $attachments = [])
    {
        $businessId = (int)$businessId;
        $stage = $this->findStage($businessId, $stageKey);
        if (!$stage) {
            return ['ok' => false, 'reason' => 'stage_not_found'];
        }
        if (!in_array((int)$stage['status'], [self::ST_ACTIVE, self::ST_RETURNED], true)) {
            return ['ok' => false, 'reason' => 'stage_not_active'];
        }
        $now = time();
        $fields = [
            'status'      => self::ST_DONE,
            'handler_id'  => (int)$handlerId,
            'note'        => (string)$note,
            'finish_time' => $now,
            'update_time' => $now,
        ];
        // 完成环节不得抹掉已上传的回执：只有显式传入附件时才更新该列
        //（原先无条件写 ''，导致「先上传回执、再点完成」的记录被清空、界面看不到回执）
        if ($attachments) {
            $fields['attachments'] = json_encode(array_values($attachments), JSON_UNESCAPED_UNICODE);
        }
        $this->db->update('business_stage', $fields, 'id = ?', [(int)$stage['id']]);

        $next = $this->nextStage($businessId, (int)$stage['seq']);
        if ($next) {
            $this->db->update('business_stage', [
                'status'      => self::ST_ACTIVE,
                'start_time'  => $now,
                'update_time' => $now,
            ], 'id = ?', [(int)$next['id']]);
            $this->syncBusiness($businessId, 'processing', (int)$handlerId, '进入环节：' . (string)$next['name']);
            $this->notifyMember($businessId, '阶段完成：' . (string)$stage['name'], '您的业务已通过「' . (string)$stage['name'] . '」，当前进入「' . (string)$next['name'] . '」。' . ($note !== '' ? "\n处理意见：" . $note : ''));
            return ['ok' => true, 'next' => $next, 'finished_all' => false];
        }

        $this->syncBusiness($businessId, 'done', (int)$handlerId, '全部环节办理完成');
        $this->notifyMember($businessId, '办理完成：' . (string)$stage['name'], '您的业务已完成全部环节办理。' . ($note !== '' ? "\n处理意见：" . $note : ''));
        return ['ok' => true, 'next' => null, 'finished_all' => true];
    }

    /**
     * 退回当前阶段（要求补充材料），不改变业务主状态
     */
    public function rollback($businessId, $stageKey, $handlerId, $note)
    {
        $businessId = (int)$businessId;
        $stage = $this->findStage($businessId, $stageKey);
        if (!$stage) {
            return ['ok' => false, 'reason' => 'stage_not_found'];
        }
        if ((int)$stage['status'] !== self::ST_ACTIVE) {
            return ['ok' => false, 'reason' => 'stage_not_active'];
        }
        if (trim((string)$note) === '') {
            return ['ok' => false, 'reason' => 'note_required'];
        }
        $now = time();
        $this->db->update('business_stage', [
            'status'      => self::ST_RETURNED,
            'handler_id'  => (int)$handlerId,
            'note'        => (string)$note,
            'update_time' => $now,
        ], 'id = ?', [(int)$stage['id']]);
        $this->notifyMember($businessId, '需补充材料：' . (string)$stage['name'], '您的业务在「' . (string)$stage['name'] . '」环节需补充材料。' . "\n处理意见：" . (string)$note);
        return ['ok' => true, 'stage' => $stage];
    }

    /** 恢复被退回的阶段（会员补充材料后，或工作人员重新受理） */
    public function resume($businessId, $stageKey, $handlerId = 0, $note = '')
    {
        $stage = $this->findStage((int)$businessId, $stageKey);
        if (!$stage || (int)$stage['status'] !== self::ST_RETURNED) {
            return ['ok' => false, 'reason' => 'stage_not_returned'];
        }
        $now = time();
        $this->db->update('business_stage', [
            'status'      => self::ST_ACTIVE,
            'handler_id'  => (int)$handlerId,
            'note'        => (string)$note,
            'update_time' => $now,
        ], 'id = ?', [(int)$stage['id']]);
        $this->notifyMember($businessId, '材料已接收：' . (string)$stage['name'], '您补充的材料已接收，「' . (string)$stage['name'] . '」环节继续办理。');
        return ['ok' => true];
    }

    /** 跳过当前阶段 */
    public function skip($businessId, $stageKey, $handlerId, $note = '')
    {
        $businessId = (int)$businessId;
        $stage = $this->findStage($businessId, $stageKey);
        if (!$stage || (int)$stage['status'] !== self::ST_ACTIVE) {
            return ['ok' => false, 'reason' => 'stage_not_active'];
        }
        $now = time();
        $this->db->update('business_stage', [
            'status'      => self::ST_SKIPPED,
            'handler_id'  => (int)$handlerId,
            'note'        => (string)$note,
            'finish_time' => $now,
            'update_time' => $now,
        ], 'id = ?', [(int)$stage['id']]);
        $next = $this->nextStage($businessId, (int)$stage['seq']);
        if ($next) {
            $this->db->update('business_stage', [
                'status' => self::ST_ACTIVE, 'start_time' => $now, 'update_time' => $now,
            ], 'id = ?', [(int)$next['id']]);
        }
        $this->syncBusiness($businessId, 'processing', (int)$handlerId, '跳过环节：' . (string)$stage['name']);
        return ['ok' => true, 'next' => $next];
    }

    /** 终止（不予受理），业务置「已拒绝」 */
    public function terminate($businessId, $stageKey, $handlerId, $note)
    {
        $businessId = (int)$businessId;
        $stage = $this->findStage($businessId, $stageKey);
        if (!$stage) {
            return ['ok' => false, 'reason' => 'stage_not_found'];
        }
        if (trim((string)$note) === '') {
            return ['ok' => false, 'reason' => 'note_required'];
        }
        $now = time();
        $this->db->update('business_stage', [
            'status'      => self::ST_TERMINATED,
            'handler_id'  => (int)$handlerId,
            'note'        => (string)$note,
            'finish_time' => $now,
            'update_time' => $now,
        ], 'id = ?', [(int)$stage['id']]);
        $this->syncBusiness($businessId, 'rejected', (int)$handlerId, $note);
        $this->notifyMember($businessId, '业务终止：' . (string)$stage['name'], '您的业务在「' . (string)$stage['name'] . '」环节终止。' . "\n处理意见：" . (string)$note);
        return ['ok' => true];
    }

    /** 阶段进度（供会员端与后台渲染） */
    public function progressFor($businessId)
    {
        $rows = $this->listFor($businessId);
        $total = count($rows);
        $done  = 0;
        foreach ($rows as $r) {
            if ((int)$r['status'] === self::ST_DONE || (int)$r['status'] === self::ST_SKIPPED) {
                $done++;
            }
        }
        return [
            'total'    => $total,
            'done'     => $done,
            'percent'  => $total > 0 ? (int)round($done * 100 / $total) : 0,
            'stages'   => $rows,
        ];
    }

    private function findStage($businessId, $stageKey)
    {
        return $this->db->fetch(
            'SELECT * FROM ' . $this->db->table('business_stage') . ' WHERE business_id = ? AND stage_key = ? LIMIT 1',
            [(int)$businessId, (string)$stageKey]
        );
    }

    private function nextStage($businessId, $seq)
    {
        return $this->db->fetch(
            'SELECT * FROM ' . $this->db->table('business_stage') . ' WHERE business_id = ? AND seq > ? ORDER BY seq ASC LIMIT 1',
            [(int)$businessId, (int)$seq]
        );
    }

    /** 同步业务主状态（仅用状态机允许的流转） */
    private function syncBusiness($businessId, $target, $handlerId, $note)
    {
        $row = $this->bizModel->getById((int)$businessId);
        if (!$row) {
            return false;
        }
        $from = (int)$row['status'];
        $to   = $target === 'done' ? 2 : ($target === 'rejected' ? 3 : 1);
        if ($from === $to) {
            return true;
        }
        if (!\model\BusinessModel::canTransition($from, $to)) {
            return false;
        }
        $this->bizModel->updateById((int)$businessId, [
            'status'      => $to,
            'handler_id'  => (int)$handlerId,
            'admin_note'  => (string)$note,
            'update_time' => time(),
        ]);
        try {
            $this->db->insert('business_log', [
                'business_id' => (int)$businessId,
                'biz_type'    => (string)$row['biz_type'],
                'from_status' => $from,
                'to_status'   => $to,
                'handler_id'  => (int)$handlerId,
                'note'        => (string)$note,
                'event'       => 'stage_sync',
                'create_time' => time(),
            ]);
        } catch (\Throwable $e) {
            // 日志失败不影响流转
        }
        return true;
    }

    /** 写站内信 */
    private function notifyMember($businessId, $title, $content)
    {
        try {
            $row = $this->bizModel->getById((int)$businessId);
            if (!$row || (int)$row['member_id'] <= 0) {
                return false;
            }
            $this->db->insert('message', [
                'member_id'   => (int)$row['member_id'],
                'biz_type'    => (string)$row['biz_type'],
                'business_id' => (int)$businessId,
                'title'       => (string)$title,
                'content'     => (string)$content,
                'type'        => 'business',
                'sender_id'   => 0,
                'batch_id'    => '',
                'is_read'     => 0,
                'create_time' => time(),
            ]);
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }
}