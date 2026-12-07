<?php
namespace model;

use qbcms\Core\Model;
use qbcms\Core\Db\BusinessSchema;

/**
 * 交易记录模型（P3 最小交易骨架）
 *
 * 定位：交易型业务（业务类型 trade=1）在受理时生成一条交易记录，
 * 金额/数量从提交快照中取值；收款与退款由后台人工登记，不接第三方支付。
 *
 * 边界：
 *   - 不自动改变业务状态（业务办结仍由工作台审核决定）；
 *   - 一条业务记录对应一条交易（business_id 唯一），重复提交不会产生第二笔；
 *   - 金额一律以「分」为单位存整数，展示时再转元。
 */
class TradeModel extends Model
{
    protected $table = 'business_trade';

    /** 视为金额的字段名（按顺序取第一个有值的数字） */
    const AMOUNT_FIELDS = ['amount', 'price', 'fee', 'cost', 'total'];

    /** 视为数量的字段名 */
    const QUANTITY_FIELDS = ['quantity', 'people', 'count', 'num', 'qty'];

    /**
     * 收款状态文案
     * @return array<int,string>
     */
    public static function payLabels()
    {
        return BusinessSchema::payStatusLabels();
    }

    public static function payLabel($status)
    {
        $labels = self::payLabels();
        $status = (int)$status;
        return isset($labels[$status]) ? $labels[$status] : '未知';
    }

    /**
     * 分 → 元（保留两位小数，不四舍五入到整数）
     */
    public static function yuan($fen)
    {
        return number_format(((int)$fen) / 100, 2, '.', '');
    }

    /**
     * 元 → 分（容错解析：允许 ¥、空格、千分位）
     */
    public static function toFen($yuan)
    {
        $s = trim((string)$yuan);
        if ($s === '') {
            return 0;
        }
        $s = str_replace([',', '，', '¥', '￥', ' '], '', $s);
        if (!is_numeric($s)) {
            return 0;
        }
        return (int)round(((float)$s) * 100);
    }

    /**
     * 从业务快照中解析金额与数量
     *
     * @param array $items BusinessModel::decodePayload 的结果（[{name,label,value}]）
     * @return array ['amount'=>int(分),'quantity'=>int]
     */
    public static function parseAmount(array $items)
    {
        $map = [];
        foreach ($items as $it) {
            $name = isset($it['name']) ? strtolower((string)$it['name']) : '';
            if ($name === '') {
                continue;
            }
            $map[$name] = isset($it['value']) ? $it['value'] : '';
        }

        $amount = 0;
        foreach (self::AMOUNT_FIELDS as $f) {
            if (isset($map[$f]) && is_scalar($map[$f]) && trim((string)$map[$f]) !== '') {
                $amount = self::toFen($map[$f]);
                if ($amount > 0) {
                    break;
                }
            }
        }

        $quantity = 1;
        foreach (self::QUANTITY_FIELDS as $f) {
            if (isset($map[$f]) && is_scalar($map[$f]) && trim((string)$map[$f]) !== '') {
                $q = (int)$map[$f];
                if ($q > 0) {
                    $quantity = $q;
                    break;
                }
            }
        }

        return ['amount' => $amount, 'quantity' => $quantity];
    }

    /**
     * 解析产品费率文本为百分数数值
     * 支持 "1%"、"1.5 %"、"0.8"；无法解析返回 0
     *
     * @param string $text
     * @return float 百分数（1 表示 1%）
     */
    public static function parseRate($text)
    {
        $s = str_replace(['％', '%', ' ', '年'], '', trim((string)$text));
        if ($s === '' || !is_numeric($s)) {
            return 0.0;
        }
        $v = (float)$s;
        return $v > 0 ? $v : 0.0;
    }

    /**
     * 解析期限文本为年数
     * 支持 "1 年"、"3年"、"6 个月"、"18个月"、"1.5 年"；无法解析返回 0
     *
     * @param string $text
     * @return float 年数
     */
    public static function parseTermYears($text)
    {
        $s = trim((string)$text);
        if ($s === '') {
            return 0.0;
        }
        if (preg_match('/([0-9]+(?:[.][0-9]+)?)\s*个?月/u', $s, $m)) {
            $months = (float)$m[1];
            return $months > 0 ? $months / 12 : 0.0;
        }
        if (preg_match('/([0-9]+(?:[.][0-9]+)?)\s*(?:年|years?|y)/ui', $s, $m)) {
            $years = (float)$m[1];
            return $years > 0 ? $years : 0.0;
        }
        if (is_numeric($s)) {
            $v = (float)$s;
            return $v > 0 ? $v : 0.0;
        }
        return 0.0;
    }

    /**
     * 按目标产品费率估算应收费用（分）
     *
     * 三态返回：
     *   null                        目标模型无 rate 字段 → 调用方沿用快照取值的旧口径
     *   ['status'=>'manual', ...]   有 rate 字段但无法可靠估算（阶梯/多档费率、未标费率、期限不可识别）
     *                               → 不估金额（amount=0），交由工作人员核定
     *   ['status'=>'ok', ...]       可估算：申请金额（万元）× 10000 × 年费率% ÷ 100 × 期限年数
     *
     * @param array $business business 记录
     * @return array|null
     */
    public static function estimateFee(array $business)
    {
        $model    = strtolower(trim((string)(isset($business['model']) ? $business['model'] : '')));
        $targetId = (int)(isset($business['target_id']) ? $business['target_id'] : 0);
        if ($model === '' || $targetId <= 0) {
            return null;
        }
        $target = null;
        try {
            $dm = new \qbcms\Core\DynamicModel($model);
            if ($dm->isSystem() || !$dm->hasColumn('rate')) {
                return null;
            }
            $target = $dm->find($targetId);
        } catch (\Throwable $e) {
            return null;
        }
        if (!is_array($target) || !isset($target['rate'])) {
            return null;
        }

        $rateText = trim((string)$target['rate']);
        if ($rateText === '') {
            return ['status' => 'manual', 'reason' => '产品未标注费率'];
        }
        $rate = self::parseRate($rateText);
        if ($rate <= 0) {
            return ['status' => 'manual', 'reason' => '产品费率需按额度分档或存在多档（' . mb_substr($rateText, 0, 60) . '），无法自动估算'];
        }

        $items = \model\BusinessModel::decodePayload(isset($business['payload']) ? (string)$business['payload'] : '');
        $map = [];
        foreach ($items as $it) {
            $name = isset($it['name']) ? strtolower((string)$it['name']) : '';
            if ($name !== '') {
                $map[$name] = isset($it['value']) ? $it['value'] : '';
            }
        }
        $raw = isset($map['amount']) ? str_replace([',', '，', ' '], '', trim((string)$map['amount'])) : '';
        if ($raw === '' || !is_numeric($raw)) {
            return ['status' => 'manual', 'reason' => '申请金额未填写或无法识别'];
        }
        $wan = (float)$raw;
        if ($wan <= 0) {
            return ['status' => 'manual', 'reason' => '申请金额无效'];
        }

        $termText = isset($map['term']) ? trim((string)$map['term']) : '';
        $years    = self::parseTermYears($termText);
        if ($years <= 0) {
            $termReason = '申请期限未注明或无法识别';
            if ($termText !== '') {
                $termReason .= '（' . mb_substr($termText, 0, 20) . '）';
            }
            return ['status' => 'manual', 'reason' => $termReason];
        }

        $fen = (int)round($wan * 10000 * ($rate / 100) * $years * 100);
        if ($fen <= 0) {
            return ['status' => 'manual', 'reason' => '按当前费率与期限估算结果为零，需人工核定'];
        }
        $rateTextNum = rtrim(rtrim(number_format($rate, 2, '.', ''), '0'), '.');
        $yearText    = rtrim(rtrim(number_format($years, 2, '.', ''), '0'), '.');
        return [
            'status' => 'ok',
            'amount' => $fen,
            'rate'   => $rate,
            'years'  => $years,
            'basis'  => '按产品年费率 ' . $rateTextNum . '% × 期限 ' . $yearText . ' 年估算',
        ];
    }

    /**
     * 按业务记录建一条交易（幂等：同一 business_id 只建一次）
     *
     * @param array $business business 记录
     * @return int 交易 ID；未建成返回 0
     */
    public function createForBusiness(array $business)
    {
        $businessId = isset($business['id']) ? (int)$business['id'] : 0;
        if ($businessId <= 0) {
            return 0;
        }
        $exists = $this->find('business_id = ?', [$businessId]);
        if ($exists) {
            return (int)$exists['id'];
        }
        $items = \model\BusinessModel::decodePayload(isset($business['payload']) ? (string)$business['payload'] : '');
        $parsed = self::parseAmount($items);
        // 三态：可估算→自动金额；有费率但不可靠→金额置 0 待核定；无费率字段→沿用快照取值
        $feeNote  = '';
        $estimate = self::estimateFee($business);
        if ($estimate !== null && isset($estimate['status']) && $estimate['status'] === 'ok') {
            $parsed['amount'] = (int)$estimate['amount'];
            $feeNote = (string)$estimate['basis'];
        } elseif ($estimate !== null) {
            $parsed['amount'] = 0;
            $feeNote = '待工作人员核定：' . (isset($estimate['reason']) ? (string)$estimate['reason'] : '费率或期限无法自动估算');
        }
        $now = time();
        try {
            return (int)$this->insert([
                'business_id' => $businessId,
                'biz_type'    => isset($business['biz_type']) ? (string)$business['biz_type'] : '',
                'amount'      => (int)$parsed['amount'],
                'quantity'    => (int)$parsed['quantity'],
                'pay_status'  => BusinessSchema::PAY_PENDING,
                'note'        => $feeNote,
                'operator_id' => 0,
                'paid_time'   => 0,
                'refund_time' => 0,
                'create_time' => $now,
                'update_time' => $now,
            ]);
        } catch (\Throwable $e) {
            // 交易表缺失或唯一键冲突时静默跳过，不影响业务提交
            return 0;
        }
    }

    /**
     * 按业务记录 ID 取交易
     */
    public function findByBusiness($businessId)
    {
        return $this->find('business_id = ?', [(int)$businessId]);
    }

    /**
     * 业务状态对应的交易动作
     *
     * 拒绝(3)/取消(4) → 'void'；待处理(0)/处理中(1) → 'restore'；其余状态不动作
     *
     * @param int $status 业务状态
     * @return string '' / 'void' / 'restore'
     */
    public static function statusEffect($status)
    {
        $status = (int)$status;
        if ($status === BusinessSchema::STATUS_REJECTED || $status === BusinessSchema::STATUS_CANCELED) {
            return 'void';
        }
        if ($status === BusinessSchema::STATUS_PENDING || $status === BusinessSchema::STATUS_PROCESSING) {
            return 'restore';
        }
        return '';
    }

    /**
     * 业务状态变化后同步交易记录
     *
     * 拒绝/取消：待收款 → 已作废，避免后台留下无法闭环的应收；
     * 重提/恢复受理：已作废 → 待收款；
     * 已收款、已退款一律不动（退款仍由人工登记）。
     *
     * @param int $businessId
     * @param int $status 业务最新状态
     * @return string '' / 'voided' / 'restored'
     */
    public function syncForBusinessStatus($businessId, $status)
    {
        $effect = self::statusEffect($status);
        if ($effect === '') {
            return '';
        }
        $trade = $this->findByBusiness((int)$businessId);
        if (!$trade) {
            return '';
        }
        if ($effect === 'void' && (int)$trade['pay_status'] === BusinessSchema::PAY_PENDING) {
            $res = $this->void((int)$trade['id'], 0, '业务已拒绝/取消，应收自动作废');
            return !empty($res['ok']) ? 'voided' : '';
        }
        if ($effect === 'restore' && (int)$trade['pay_status'] === BusinessSchema::PAY_VOID) {
            $res = $this->restore((int)$trade['id'], 0, '业务恢复受理，应收重新生效');
            return !empty($res['ok']) ? 'restored' : '';
        }
        return '';
    }

    /**
     * 作废待收款交易（业务拒绝/取消时自动调用，也可后台手工操作）
     */
    public function void($id, $operatorId = 0, $note = '')
    {
        return $this->changePayStatus((int)$id, BusinessSchema::PAY_VOID, $operatorId, $note, '应收作废');
    }

    /**
     * 恢复已作废交易为待收款（业务重提或恢复受理）
     */
    public function restore($id, $operatorId = 0, $note = '')
    {
        return $this->changePayStatus((int)$id, BusinessSchema::PAY_PENDING, $operatorId, $note, '恢复待收款');
    }

    /**
     * 收款状态迁移（只允许 待收款↔已作废，条件更新防并发；已收/已退不可迁）
     *
     * @return array ['ok'=>bool,'reason'=>string,'row'=>array|null]
     */
    private function changePayStatus($id, $to, $operatorId, $note, $label)
    {
        $row = $this->findById((int)$id);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        $from = (int)$row['pay_status'];
        $to   = (int)$to;
        if ($from === $to) {
            return ['ok' => true, 'reason' => 'unchanged', 'row' => $row];
        }
        $allowed = [
            BusinessSchema::PAY_PENDING => [BusinessSchema::PAY_VOID],
            BusinessSchema::PAY_VOID    => [BusinessSchema::PAY_PENDING],
        ];
        if (!isset($allowed[$from]) || !in_array($to, $allowed[$from], true)) {
            return ['ok' => false, 'reason' => 'status_locked', 'row' => $row];
        }
        $now     = time();
        $oldNote = trim((string)$row['note']);
        $logNote = $label . (trim((string)$note) !== '' ? '；' . trim((string)$note) : '');
        $data = [
            'pay_status'  => $to,
            'operator_id' => (int)$operatorId,
            'update_time' => $now,
            'note'        => mb_substr($oldNote !== '' ? $oldNote . ' | ' . $logNote : $logNote, 0, 2000),
        ];
        $affected = $this->update($data, 'id = ? AND pay_status = ?', [(int)$id, $from]);
        if ((int)$affected < 1) {
            $latest = $this->findById((int)$id);
            return ['ok' => false, 'reason' => 'concurrent_changed', 'row' => $latest];
        }
        $row['pay_status'] = $to;
        return ['ok' => true, 'reason' => '', 'row' => $row];
    }

    /**
     * 修改应收金额（条件更新：只有「待收款」可改，金额以分存储）
     *
     * @return array ['ok'=>bool,'reason'=>string,'row'=>array|null]
     */
    public function setAmount($id, $fen, $operatorId = 0, $note = '')
    {
        $row = $this->findById((int)$id);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if ((int)$row['pay_status'] !== BusinessSchema::PAY_PENDING) {
            return ['ok' => false, 'reason' => 'amount_locked', 'row' => $row];
        }
        $fen = (int)$fen;
        if ($fen <= 0) {
            return ['ok' => false, 'reason' => 'amount_invalid', 'row' => $row];
        }
        if ($fen === (int)$row['amount']) {
            return ['ok' => true, 'reason' => 'unchanged', 'row' => $row];
        }
        $now = time();
        $logNote = ((int)$row['amount'] > 0)
            ? '应收金额由 ' . self::yuan((int)$row['amount']) . ' 调整为 ' . self::yuan($fen)
            : '应收金额核定为 ' . self::yuan($fen);
        $extra   = trim((string)$note);
        if ($extra !== '') {
            $logNote .= '；' . $extra;
        }
        $oldNote = trim((string)$row['note']);
        $data = [
            'amount'      => $fen,
            'operator_id' => (int)$operatorId,
            'update_time' => $now,
            'note'        => mb_substr($oldNote !== '' ? $oldNote . ' | ' . $logNote : $logNote, 0, 2000),
        ];
        $affected = $this->update($data, 'id = ? AND pay_status = ? AND amount = ?', [(int)$id, BusinessSchema::PAY_PENDING, (int)$row['amount']]);
        if ($affected < 1) {
            $latest = $this->findById((int)$id);
            $ok = $latest && (int)$latest['amount'] === $fen;
            return ['ok' => $ok, 'reason' => $ok ? 'unchanged' : 'concurrent_changed', 'row' => $latest];
        }
        $row['amount'] = $fen;
        return ['ok' => true, 'reason' => '', 'row' => $row];
    }

    /**
     * 确认收款（条件更新：只有「待收款」能被确认，重复点击安全返回）
     *
     * @return array ['ok'=>bool,'reason'=>string,'row'=>array|null]
     */
    public function confirmPaid($id, $operatorId = 0, $note = '')
    {
        $row = $this->findById((int)$id);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if ((int)$row['pay_status'] === BusinessSchema::PAY_PAID) {
            return ['ok' => true, 'reason' => 'already_paid', 'row' => $row];
        }
        if ((int)$row['pay_status'] === BusinessSchema::PAY_REFUNDED) {
            return ['ok' => false, 'reason' => 'refunded', 'row' => $row];
        }
        $now = time();
        $data = [
            'pay_status'  => BusinessSchema::PAY_PAID,
            'operator_id' => (int)$operatorId,
            'paid_time'   => $now,
            'update_time' => $now,
        ];
        if (trim((string)$note) !== '') {
            $data['note'] = mb_substr((string)$note, 0, 2000);
        }
        $affected = $this->update($data, 'id = ? AND pay_status = ?', [(int)$id, BusinessSchema::PAY_PENDING]);
        if ($affected < 1) {
            $latest = $this->findById((int)$id);
            $reason = $latest && (int)$latest['pay_status'] === BusinessSchema::PAY_PAID ? 'already_paid' : 'concurrent_changed';
            return ['ok' => $reason === 'already_paid', 'reason' => $reason, 'row' => $latest];
        }
        $row['pay_status'] = BusinessSchema::PAY_PAID;
        return ['ok' => true, 'reason' => '', 'row' => $row];
    }

    /**
     * 登记退款（条件更新：只有「已收款」能退款）
     *
     * @return array ['ok'=>bool,'reason'=>string,'row'=>array|null]
     */
    public function refund($id, $operatorId = 0, $note = '')
    {
        $row = $this->findById((int)$id);
        if (!$row) {
            return ['ok' => false, 'reason' => 'not_found', 'row' => null];
        }
        if ((int)$row['pay_status'] === BusinessSchema::PAY_REFUNDED) {
            return ['ok' => true, 'reason' => 'already_refunded', 'row' => $row];
        }
        if ((int)$row['pay_status'] !== BusinessSchema::PAY_PAID) {
            return ['ok' => false, 'reason' => 'not_paid', 'row' => $row];
        }
        $now = time();
        $data = [
            'pay_status'  => BusinessSchema::PAY_REFUNDED,
            'operator_id' => (int)$operatorId,
            'refund_time' => $now,
            'update_time' => $now,
        ];
        $note = trim((string)$note);
        if ($note !== '') {
            $data['note'] = mb_substr($note, 0, 2000);
        }
        $affected = $this->update($data, 'id = ? AND pay_status = ?', [(int)$id, BusinessSchema::PAY_PAID]);
        if ($affected < 1) {
            $latest = $this->findById((int)$id);
            $reason = $latest && (int)$latest['pay_status'] === BusinessSchema::PAY_REFUNDED ? 'already_refunded' : 'concurrent_changed';
            return ['ok' => $reason === 'already_refunded', 'reason' => $reason, 'row' => $latest];
        }
        $row['pay_status'] = BusinessSchema::PAY_REFUNDED;
        return ['ok' => true, 'reason' => '', 'row' => $row];
    }
}