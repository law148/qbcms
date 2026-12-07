<?php
/**
 * BusinessGuard - 业务提交防护（频率限制 + 短时重复提交去重）
 *
 * 定位：在进入表单校验之前先做一层「提交行为」判断，避免同一账号/同一 IP 短时间反复提交，
 * 以及网络重试、双击造成的重复业务记录。指纹只基于业务类型、会员与去敏后的提交字段，
 * 不写入密码类数据（表单本身没有密码字段）。
 *
 * 依赖：qbcms_business_guard 表（BusinessSchema::businessGuardTable()，运行期幂等补齐）。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

use qbcms\Core\Db\BusinessSchema;

class BusinessGuard
{
    /** 频率统计窗口（秒） */
    const WINDOW_SECONDS = 60;
    /** 同一会员窗口内允许的提交尝试次数 */
    const MEMBER_LIMIT = 5;
    /** 同一 IP 窗口内允许的提交尝试次数（未登录或会员跨账号） */
    const GUEST_LIMIT = 3;
    /** 相同内容的去重窗口（秒） */
    const DEDUPE_SECONDS = 600;

    /** @var Database */
    private $db;

    public function __construct(?Database $db = null)
    {
        $this->db = $db ?: Database::getInstance();
    }

    /**
     * 提交前检查：先记一次尝试，再做频率与去重判断
     *
     * @param string $bizType
     * @param int    $memberId
     * @param array  $input 原始提交数据（$_POST）
     * @return array ['blocked'=>bool,'reason'=>'rate|duplicate','message'=>string,'hash'=>string,'ip'=>string,'business_id'=>int]
     */
    public function check($bizType, $memberId, array $input)
    {
        $bizType  = (string)$bizType;
        $memberId = (int)$memberId;
        $ip       = $this->clientIp();
        $now      = time();

        $this->ensureTable();

        try {
            $this->cleanup($now);
        } catch (\Throwable $e) {
            // 清理失败不阻断提交
        }

        $limit = $memberId > 0 ? self::MEMBER_LIMIT : self::GUEST_LIMIT;
        try {
            if ($memberId > 0) {
                $n = (int)$this->db->fetchColumn(
                    'SELECT COUNT(*) FROM ' . $this->db->table(BusinessSchema::TABLE_BUSINESS_GUARD)
                    . ' WHERE scope = ? AND member_id = ? AND create_time >= ?',
                    ['attempt', $memberId, $now - self::WINDOW_SECONDS]
                );
            } else {
                $n = (int)$this->db->fetchColumn(
                    'SELECT COUNT(*) FROM ' . $this->db->table(BusinessSchema::TABLE_BUSINESS_GUARD)
                    . ' WHERE scope = ? AND member_id = 0 AND ip = ? AND create_time >= ?',
                    ['attempt', $ip, $now - self::WINDOW_SECONDS]
                );
            }
            if ($n >= $limit) {
                return [
                    'blocked' => true, 'reason' => 'rate', 'business_id' => 0, 'hash' => '', 'ip' => $ip,
                    'message' => '提交过于频繁，请稍后再试（每分钟最多 ' . $limit . ' 次）',
                ];
            }
        } catch (\Throwable $e) {
            // 表不可用时保持放行，避免防护层导致业务不可用
        }

        $hash = $this->fingerprint($bizType, $memberId, $input);

        try {
            $dup = $this->db->fetch(
                'SELECT business_id, create_time FROM ' . $this->db->table(BusinessSchema::TABLE_BUSINESS_GUARD)
                . ' WHERE scope = ? AND key_hash = ? AND create_time >= ? ORDER BY id DESC LIMIT 1',
                ['submit', $hash, $now - self::DEDUPE_SECONDS]
            );
            if ($dup) {
                return [
                    'blocked' => true, 'reason' => 'duplicate', 'business_id' => (int)$dup['business_id'],
                    'hash' => $hash, 'ip' => $ip,
                    'message' => '该内容刚刚已提交，请勿重复提交',
                ];
            }
            $this->db->insert(BusinessSchema::TABLE_BUSINESS_GUARD, [
                'scope'       => 'attempt',
                'key_hash'    => '',
                'member_id'   => $memberId,
                'ip'          => $ip,
                'biz_type'    => $bizType,
                'business_id' => 0,
                'create_time' => $now,
            ]);
        } catch (\Throwable $e) {
            // 记录失败时放行
        }

        return ['blocked' => false, 'reason' => '', 'business_id' => 0, 'hash' => $hash, 'ip' => $ip, 'message' => ''];
    }

    /**
     * 提交成功后记录指纹，供短时去重命中
     *
     * @param string $bizType
     * @param int    $memberId
     * @param string $ip
     * @param string $hash
     * @param int    $businessId
     * @return void
     */
    public function complete($bizType, $memberId, $ip, $hash, $businessId)
    {
        if ((string)$hash === '') {
            return;
        }
        try {
            $this->db->insert(BusinessSchema::TABLE_BUSINESS_GUARD, [
                'scope'       => 'submit',
                'key_hash'    => (string)$hash,
                'member_id'   => (int)$memberId,
                'ip'          => (string)$ip,
                'biz_type'    => (string)$bizType,
                'business_id' => (int)$businessId,
                'create_time' => time(),
            ]);
        } catch (\Throwable $e) {
            // 指纹记录失败不影响提交结果
        }
    }

    /**
     * 指纹：业务类型 + 会员 + 去敏排序后的字段值
     *
     * @param string $bizType
     * @param int    $memberId
     * @param array  $input
     * @return string
     */
    private function fingerprint($bizType, $memberId, array $input)
    {
        $skip = ['_token', '_form_token', '_form_hp', '_format', 'biz_type', 'id', 'form_id'];
        $data = [];
        foreach ($input as $k => $v) {
            if (in_array((string)$k, $skip, true)) {
                continue;
            }
            $data[(string)$k] = is_array($v) ? implode(',', array_map('strval', $v)) : (string)$v;
        }
        ksort($data);
        return sha1((string)$bizType . '|' . (int)$memberId . '|' . json_encode($data, JSON_UNESCAPED_UNICODE));
    }

    /**
     * 客户端 IP（仅取 REMOTE_ADDR，代理头不可信）
     *
     * @return string
     */
    private function clientIp()
    {
        $ip = isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '';
        return mb_substr($ip, 0, 45);
    }

    /**
     * 运行期幂等补齐防护表（首次调用执行一次；失败时由后续查询自行降级）
     *
     * @return void
     */
    private function ensureTable()
    {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        try {
            BusinessSchema::ensure(new \qbcms\Core\Db\DDL());
        } catch (\Throwable $e) {
            // 表存在或数据库不可用时忽略
        }
    }

    /**
     * 清理 7 天前的防护记录（低频触发，避免表无限增长）
     *
     * @param int $now
     * @return void
     */
    private function cleanup($now)
    {
        if (mt_rand(1, 50) !== 1) {
            return;
        }
        $this->db->exec(
            'DELETE FROM ' . $this->db->table(BusinessSchema::TABLE_BUSINESS_GUARD) . ' WHERE create_time < ?',
            [$now - 7 * 86400]
        );
    }
}