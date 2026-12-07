<?php
/**
 * BusinessAudit - 业务审核链路（后台「待审 → 处理中 / 通过 / 拒绝」的统一出口）
 *
 * 定位：所有业务类型的审核动作都走这里，业务差异由 BizRegistry 与表单快照描述：
 *   1. 状态流转统一由 BusinessModel 校验（非法流转一律拒绝）；
 *   2. 「通过」时按字段快照写入对应内容模型（字段名与模型可写列同名的才写入）；
 *      注册表声明 content=false 的交互型业务（应聘投递、活动报名、咨询转办、售后申请）
 *      不写内容，只办结业务本身；
 *   3. 每一步都触发通知链（站内信 + 邮件）。
 *
 * 边界：审核只负责「状态 + 落库 + 通知」；金额、库存等交易语义属于交易域（B3），不在此处理。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

use qbcms\Core\Db\BusinessSchema;

class BusinessAudit
{
    /** @var \model\BusinessModel */
    private $bizModel;

    /** @var BusinessNotifier */
    private $notifier;

    public function __construct($bizModel = null, $notifier = null)
    {
        $this->bizModel = $bizModel ?: new \model\BusinessModel();
        $this->notifier = $notifier ?: new BusinessNotifier();
    }

    /**
     * 处理中
     */
    public function processing($id, $handlerId, $note = '')
    {
        return $this->move($id, BusinessSchema::STATUS_PROCESSING, $handlerId, $note);
    }

    /**
     * 拒绝
     */
    public function reject($id, $handlerId, $note = '')
    {
        return $this->move($id, BusinessSchema::STATUS_REJECTED, $handlerId, $note);
    }

    /**
     * 通过：流转到「已完成」，并按快照写入内容模型
     *
     * @param int   $id
     * @param int   $handlerId 处理人
     * @param string $note     处理意见（会员可见）
     * @param array $extra     额外落库字段（如 category_id）
     * @return array ['ok'=>bool,'reason'=>string,'model_id'=>int,'row'=>array|null]
     */
    public function approve($id, $handlerId, $note = '', array $extra = [])
    {
        // 并发与一致性约定（顺序不可调换）：
        //   1. 先「条件更新占位」认领审核权（audit_lock），并发点同一条时只有一条能继续，
        //      其余安全返回：已办结的当成功（same_status→already_done），别人在审的当忙碌（busy）；
        //   2. 认领成功后再写内容模型；写失败则释放占位、状态不动（不办结）并留 approve_failed 痕迹；
        //   3. 最后带锁值把状态推到「已完成」；万一期间被他人改动导致流转失败，撤销刚写的内容避免脏数据。
        $claim = $this->bizModel->claimAudit($id);
        if (!$claim['ok']) {
            $row = $claim['row'];
            if ($claim['reason'] === 'same_status') {
                // 重复提交（已办结）：安全返回成功，不再落内容、不再重复通知
                $modelId = is_array($row) && isset($row['target_id']) ? (int)$row['target_id'] : 0;
                return ['ok' => true, 'reason' => 'already_done', 'model_id' => $modelId, 'row' => $row];
            }
            if ($claim['reason'] === 'busy') {
                return ['ok' => false, 'reason' => 'audit_busy', 'model_id' => 0, 'row' => $row];
            }
            return ['ok' => false, 'reason' => $claim['reason'], 'model_id' => 0, 'row' => $row];
        }

        $lock = (int)$claim['lock'];
        $row  = $claim['row'];

        $modelId = 0;
        try {
            $written = $this->writeModel($row, $extra);
            if (!$written['ok'] && $written['reason'] !== 'no_model') {
                $this->bizModel->releaseAudit($id, $lock);
                $reason = (string)$written['reason'];
                $this->bizModel->logApproveFailure($id, 'model_write_failed:' . $reason, (int)$handlerId);
                // 栏目类问题直接回传原因：管理员需要「先选栏目再通过」，不是写入异常
                if (in_array($reason, ['need_category', 'invalid_category'], true)) {
                    return ['ok' => false, 'reason' => $reason, 'model_id' => 0, 'row' => $row];
                }
                return ['ok' => false, 'reason' => 'model_write_failed:' . $reason, 'model_id' => 0, 'row' => $row];
            }
            $modelId = (int)$written['model_id'];
        } catch (\Throwable $e) {
            $this->bizModel->releaseAudit($id, $lock);
            $this->bizModel->logApproveFailure($id, 'model_write_exception:' . $e->getMessage(), (int)$handlerId);
            return ['ok' => false, 'reason' => 'model_write_exception', 'model_id' => 0, 'row' => $row];
        }

        $res = $this->move($id, BusinessSchema::STATUS_DONE, $handlerId, $note, $lock);
        if (!$res['ok']) {
            // 状态没落定：撤销刚写入的内容，避免「内容已生成但业务未办结」的脏数据
            if ($modelId > 0) {
                $this->rollbackModel($row, $modelId);
            }
            $this->bizModel->releaseAudit($id, $lock);
            $this->bizModel->logApproveFailure($id, 'transition_failed:' . $res['reason'], (int)$handlerId);
            $res['model_id'] = 0;
            return $res;
        }

        $res['model_id'] = $modelId;
        if ($modelId > 0) {
            // 回填业务记录与已生成内容的关联，供会员中心从业务记录跳转到内容
            try {
                $this->bizModel->updateById($id, ['target_id' => $modelId, 'update_time' => time()]);
            } catch (\Throwable $e) {
                // 回填失败不影响审核结果
            }
        }
        return $res;
    }

    /**
     * 撤销刚写入的内容（审核流转失败时的补偿，避免脏数据）
     */
    private function rollbackModel(array $row, $modelId)
    {
        try {
            $model = $this->resolveModelName($row);
            if ($model === '' || !class_exists('\\qbcms\\Core\\DynamicModel')) {
                return;
            }
            $dm = \qbcms\Core\DynamicModel::of($model);
            if ($dm) {
                $dm->delete((int)$modelId);
            }
        } catch (\Throwable $e) {
            // 补偿失败不影响返回：已有 approve_failed 留痕，可人工清理
        }
    }

    /**
     * 统一流转 + 通知
     *
     * @param int|null $lock 审核占位锁值（仅「通过」传入，流转成功即释放）
     */
    private function move($id, $to, $handlerId, $note, $lock = null)
    {
        $tr = $this->bizModel->transition($id, $to, (int)$handlerId, $note, 'transition', $lock);
        if (!$tr['ok']) {
            return ['ok' => false, 'reason' => $tr['reason'], 'model_id' => 0, 'row' => $tr['row']];
        }
        $row = $this->bizModel->getById($id) ?: $tr['row'];
        try {
            $this->notifier->notifyTransition($row, 0, (int)$to, (int)$handlerId, (string)$note);
        } catch (\Throwable $e) {
            // 通知失败不影响审核结果
        }
        return ['ok' => true, 'reason' => '', 'model_id' => 0, 'row' => $row];
    }

    /**
     * 校验落库栏目：必须存在，且属于目标内容模型（跨模型会把内容挂到别的栏目，前台会出现错位）
     *
     * @return array ['ok'=>bool,'reason'=>string]
     */
    private function checkCategory($categoryId, $model)
    {
        $categoryId = (int)$categoryId;
        if ($categoryId <= 0) {
            return ['ok' => false, 'reason' => 'need_category'];
        }
        try {
            $db = \qbcms\Core\Database::getInstance();
            $cat = $db->fetch(
                'SELECT id, model FROM ' . $db->table('categories') . ' WHERE id = ? LIMIT 1',
                [$categoryId]
            );
        } catch (\Throwable $e) {
            // 栏目表不可用时放行，避免误挡审核
            return ['ok' => true, 'reason' => ''];
        }
        if (!$cat) {
            return ['ok' => false, 'reason' => 'invalid_category'];
        }
        $catModel = strtolower(trim((string)$cat['model']));
        if ($catModel === '') {
            $catModel = 'article';
        }
        if ($catModel !== strtolower((string)$model)) {
            return ['ok' => false, 'reason' => 'invalid_category'];
        }
        return ['ok' => true, 'reason' => ''];
    }

    /**
     * 解析本条业务应写入的内容模型名
     *
     * 先看业务记录上的目标模型：投稿类业务可由栏目模型覆盖注册表的默认模型
     * （文章投稿记录 model=article；自定义模型投稿记录为对应模型名），缺省再回落注册表声明。
     *
     * @param array $row
     * @return string 空串表示无需落内容
     */
    private function resolveModelName(array $row)
    {
        if (!empty($row['model'])) {
            return (string)$row['model'];
        }
        $def = BizRegistry::get(isset($row['biz_type']) ? $row['biz_type'] : '');
        if ($def && (string)$def['model'] !== '') {
            return (string)$def['model'];
        }
        return '';
    }

    /**
     * 按字段快照写入内容模型
     *
     * 规则：只写「快照字段名 == 模型可写列名」的字段；`extra` 可补充 category_id 等上下文；
     *       另有两项派生：member_id 从业务记录继承（内容归属投稿会员）；注册表声明 publish 时按该状态值发布（审核通过即上架）。
     * 未声明模型（BizRegistry.model 与记录 model 均为空）视为无需落库，返回 ok=true / no_model。
     *
     * @return array ['ok'=>bool,'reason'=>string,'model_id'=>int]
     */
    public function writeModel(array $row, array $extra = [])
    {
        $def   = BizRegistry::get(isset($row['biz_type']) ? $row['biz_type'] : '');
        // 交互型业务（注册表 content=false）：审核通过只办结业务，不产出内容记录
        if ($def && !BizRegistry::writesContent($def)) {
            return ['ok' => true, 'reason' => 'no_model', 'model_id' => 0];
        }
        $model = $this->resolveModelName($row);
        if ($model === '') {
            return ['ok' => true, 'reason' => 'no_model', 'model_id' => 0];
        }

        if (!class_exists('\\qbcms\\Core\\DynamicModel')) {
            return ['ok' => false, 'reason' => 'dynamic_model_missing', 'model_id' => 0];
        }
        $dm = \qbcms\Core\DynamicModel::of($model);
        if (!$dm) {
            return ['ok' => false, 'reason' => 'model_not_found', 'model_id' => 0];
        }

        $writable = array_flip($dm->writableColumns());
        // P0：系统列只由服务端写入，业务表单快照中的同名字段一律丢弃
        $systemFields = ['id', 'status', 'member_id', 'category_id', 'sort_order', 'create_time', 'update_time', 'is_top', 'is_recommend'];
        $data = [];
        $payloadCategoryId = 0;
        foreach (\model\BusinessModel::decodePayload(isset($row['payload']) ? $row['payload'] : '') as $item) {
            $name = isset($item['name']) ? (string)$item['name'] : '';
            // 快照里的栏目只作为「归属建议」单独取值，稍后经 checkCategory 校验后才写入，
            // 不允许它绕过系统列过滤直接落到内容表。
            if ($name === 'category_id') {
                $payloadCategoryId = isset($item['value']) ? (int)$item['value'] : 0;
                continue;
            }
            if ($name === '' || !isset($writable[$name]) || in_array($name, $systemFields, true)) {
                continue;
            }
            $data[$name] = isset($item['value']) ? (string)$item['value'] : '';
        }
        foreach ($extra as $k => $v) {
            if (isset($writable[$k])) {
                $data[$k] = $v;
            }
        }

        // 栏目归属：内容模型的 category_id 决定这条内容归哪个栏目，前台栏目页按它过滤。
        // 取值优先级：审核时选的栏目 > 提交快照里的栏目（投稿类自带）> 业务类型预声明的默认栏目；
        // 三者都没有时不再静默写 0（会变成「任何栏目页都看不到」的内容），改为拒绝并提示先选栏目。
        if (isset($writable['category_id'])) {
            $catId = isset($extra['category_id']) ? (int)$extra['category_id'] : 0;
            if ($catId <= 0 && $payloadCategoryId > 0) {
                $catId = (int)$payloadCategoryId;
            }
            if ($catId <= 0 && $def && !empty($def['default_category'])) {
                $catId = (int)$def['default_category'];
            }
            if ($catId <= 0) {
                return ['ok' => false, 'reason' => 'need_category', 'model_id' => 0];
            }
            $check = $this->checkCategory($catId, $model);
            if (!$check['ok']) {
                return ['ok' => false, 'reason' => $check['reason'], 'model_id' => 0];
            }
            $data['category_id'] = $catId;
        }

        // 归属继承：业务记录的会员写入内容模型的归属字段（模型有 member_id 可写列时）
        if (isset($writable['member_id']) && empty($data['member_id']) && !empty($row['member_id'])) {
            $data['member_id'] = (int)$row['member_id'];
        }

        // 上架：注册表声明 publish 时，审核通过即按该状态值发布
        // （仅在内容模型可写列含 status，且 payload/extra 未显式给出 status 时生效）
        if ($def && array_key_exists('publish', $def) && $def['publish'] !== null) {
            if (isset($writable['status']) && !isset($data['status'])) {
                $data['status'] = (int)$def['publish'];
            }
            if ((int)$def['publish'] > 0 && isset($writable['publish_time']) && !isset($data['publish_time'])) {
                $data['publish_time'] = time();
            }
        }

        if (empty($data)) {
            return ['ok' => false, 'reason' => 'no_writable_field', 'model_id' => 0];
        }

        // 标题兜底：模型要求标题但快照未提供时，用业务标题
        if (isset($writable['title']) && empty($data['title']) && !empty($row['title'])) {
            $data['title'] = (string)$row['title'];
        }

        $id = (int)$dm->insert($data);
        if ($id <= 0) {
            return ['ok' => false, 'reason' => 'insert_failed', 'model_id' => 0];
        }
        return ['ok' => true, 'reason' => '', 'model_id' => $id];
    }

    /**
     * 后台工作台列表（按类型/状态筛选）
     */
    public function pendingList($bizType = '', $limit = 20, $offset = 0)
    {
        $filters = ['status' => BusinessSchema::STATUS_PENDING];
        if ($bizType !== '') {
            $filters['biz_type'] = $bizType;
        }
        return $this->bizModel->listForAdmin($filters, $limit, $offset);
    }
}