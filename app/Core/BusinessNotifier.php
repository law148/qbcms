<?php
/**
 * BusinessNotifier - 业务状态变更通知器（站内信 + 邮件 + 短信）
 *
 * 定位：业务中枢通知链的唯一出口。任何业务的状态变更都走这里，避免各业务各写一套通知。
 *   1. 站内信：写入 qbcms_message（会员在「我的消息」查看）；
 *   2. 邮件：优先用后台可维护的邮件模板（email_templates.code），模板缺失或 SMTP 未配置时静默跳过，
 *      绝不因通知失败影响状态流转本身；
 *   3. 短信：按「短信通知」开关向会员手机号 / 管理员手机号补一条摘要，
 *      未开启或未配置短信服务时同样静默跳过。
 *
 * 模板 code 约定（可在后台「邮件模板」维护，缺失时静默降级）：
 *   biz_created   —— 提交成功受理
 *   biz_status    —— 状态变更（处理中 / 已完成 / 已拒绝 / 已取消）
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class BusinessNotifier
{
    const TPL_CREATED = 'biz_created';
    const TPL_STATUS  = 'biz_status';

    /** @var \model\BusinessModel|null */
    private $bizModel;

    /** @var \model\MessageModel|null */
    private $msgModel;

    public function __construct($bizModel = null, $msgModel = null)
    {
        $this->bizModel = $bizModel ?: new \model\BusinessModel();
        $this->msgModel = $msgModel ?: new \model\MessageModel();
    }

    /**
     * 提交受理通知（创建业务记录后调用）
     *
     * @param array      $row    业务记录
     * @param array|null $member 会员信息（含 email）；null 时按 row.member_id 查询
     * @return array ['message_id'=>int,'mail_sent'=>bool,'sms_sent'=>bool]
     */
    public function notifyCreated(array $row, $member = null)
    {
        $bizName = $this->bizName(isset($row['biz_type']) ? $row['biz_type'] : '');
        $title   = '已受理：' . (string)$row['title'];
        $content = '您提交的「' . $bizName . '」已受理，当前状态：待处理。我们会尽快处理并通知您结果。';

        return $this->push($row, $member, $title, $content, self::TPL_CREATED, [
            '{biz_name}'   => $bizName,
            '{biz_title}'  => (string)$row['title'],
            '{status}'     => '待处理',
            '{admin_note}' => '',
        ]);
    }

    /**
     * 状态变更通知（流转成功后调用）
     *
     * @param array $row     业务记录（已含新状态）
     * @param int   $from    原状态
     * @param int   $to      新状态
     * @param int   $actorId 处理人 ID（后台管理员）
     * @param string $note   处理意见（会员可见）
     */
    public function notifyTransition(array $row, $from, $to, $actorId = 0, $note = '')
    {
        $bizName = $this->bizName(isset($row['biz_type']) ? $row['biz_type'] : '');
        $label   = \model\BusinessModel::statusLabel($to);
        $title   = '状态更新：' . (string)$row['title'] . '（' . $label . '）';
        $content = '您提交的「' . $bizName . '」状态已更新为：' . $label . '。';
        if (trim((string)$note) !== '') {
            $content .= "\n处理意见：" . (string)$note;
        }

        return $this->push($row, null, $title, $content, self::TPL_STATUS, [
            '{biz_name}'   => $bizName,
            '{biz_title}'  => (string)$row['title'],
            '{status}'     => $label,
            '{admin_note}' => (string)$note,
        ]);
    }

    /**
     * 管理员提醒：新业务提交
     *
     * 后台没有管理员收件箱，因此提醒走「站点邮箱邮件 + 操作日志」两条：
     * 邮件能直达，日志保证即使 SMTP 未配置也有可追溯记录（工作台待办数量本身也是提醒）。
     *
     * @param array $row 业务记录
     * @return bool 邮件是否发送成功
     */
    public function notifyAdminNew(array $row)
    {
        return $this->notifyAdmin($row, '新提交待处理', 'submit', '');
    }

    /**
     * 管理员提醒：会员补充资料（状态不变，但处理人需要知道有更新）
     *
     * @param array  $row
     * @param string $handlerName 处理人显示名（可空）
     * @return bool
     */
    public function notifyAdminSupplement(array $row, $handlerName = '')
    {
        $extra = $handlerName !== ''
            ? '处理人：' . $handlerName . '（会员补充了资料，状态未变）'
            : '会员补充了资料（当前未指派处理人，状态未变）';
        return $this->notifyAdmin($row, '会员补充资料', 'supplement', $extra);
    }

    /**
     * 管理员提醒实现：站点邮箱 + 操作日志
     *
     * @param array  $row
     * @param string $subjectPrefix
     * @param string $event
     * @param string $extra
     * @return bool
     */
    private function notifyAdmin(array $row, $subjectPrefix, $event, $extra = '')
    {
        $bizName = $this->bizName(isset($row['biz_type']) ? $row['biz_type'] : '');
        $id      = isset($row['id']) ? (int)$row['id'] : 0;
        $title   = isset($row['title']) ? (string)$row['title'] : '';
        $member  = isset($row['member_id']) ? (int)$row['member_id'] : 0;

        // 1) 操作日志：始终写，保证可追溯（SMTP 未配置时也有记录）
        try {
            \qbcms\Core\Log::record('business', $event, $id, $title, [
                'biz_type'  => isset($row['biz_type']) ? (string)$row['biz_type'] : '',
                'member_id' => $member,
                'extra'     => $extra,
            ]);
        } catch (\Throwable $e) {
            // 日志失败不影响提交
        }

        // 2) 短信：管理员手机号（独立开关，不依赖邮件开关）
        $this->smsAdmin($row, $subjectPrefix, $extra);

        // 3) 邮件：受「业务通知」开关控制；未开启时只保留上面的日志
        if (!$this->emailBusinessEnabled()) {
            return false;
        }
        // 发站点邮箱（后台管理员没有独立邮箱字段）
        $to = function_exists('site_config') ? trim((string)site_config('site_email')) : '';
        if ($to === '') {
            return false;
        }
        $link = (defined('SITE_URL') ? rtrim((string)SITE_URL, '/') : '') . '/admin/index.php?c=Business&a=index&view=todo';
        $siteName = function_exists('site_config') ? (string)site_config('site_name', '本站') : '本站';
        $body = $siteName . ' 业务提醒' . "\n\n"
              . '类型：' . $bizName . "\n"
              . '标题：' . $title . "\n"
              . '记录 ID：' . $id . "\n"
              . '提交会员 ID：' . ($member > 0 ? $member : '游客') . "\n"
              . '时间：' . date('Y-m-d H:i:s') . "\n"
              . ($extra !== '' ? $extra . "\n" : '')
              . '后台处理：' . $link;
        try {
            $mailer = \qbcms\Core\Mailer::fromSettings();
            if (!$mailer->isConfigured()) {
                return false;
            }
            return (bool)$mailer->send($to, '【' . $siteName . '】' . $subjectPrefix . '：' . $title, $body, false);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 站内信 + 邮件 + 短信
     */
    private function push(array $row, $member, $title, $content, $tplCode, array $map)
    {
        $result = ['message_id' => 0, 'mail_sent' => false, 'sms_sent' => false];

        $memberId = isset($row['member_id']) ? (int)$row['member_id'] : 0;
        $bizId    = isset($row['id']) ? (int)$row['id'] : 0;
        $bizType  = isset($row['biz_type']) ? (string)$row['biz_type'] : '';

        // 1) 站内信（游客提交 producer 无会员，跳过）
        if ($memberId > 0) {
            $result['message_id'] = (int)$this->msgModel->notify($memberId, $bizId, $bizType, $title, $content);
        }

        // 2) 短信：独立开关，只发状态摘要，完整内容以站内信 / 邮件为准
        if ($this->smsBusinessEnabled()) {
            $phone = $this->resolvePhone($row, $member);
            if ($phone !== '') {
                $result['sms_sent'] = $this->sendSms($phone, $title, $content);
            }
        }

        // 3) 邮件：受「业务通知」开关控制；未开启时只写站内信，不调用邮箱
        if (!$this->emailBusinessEnabled()) {
            return $result;
        }
        $email = $this->resolveEmail($row, $member);
        if ($email !== '') {
            $siteName = function_exists('site_config') ? (string)site_config('site_name', '本站') : '本站';
            $tplMap = array_merge(['{site_name}' => $siteName], $map);
            $sent   = false;
            try {
                $sent = (bool)\qbcms\Core\Mailer::sendTemplate($tplCode, $email, $tplMap);
            } catch (\Throwable $e) {
                $sent = false;
            }
            // 模板缺失（或模板发送失败）时用内置文案兜底：开关开启就应能发出，
            // 不要求管理员先建模板；模板存在时仍以模板内容为准。
            if (!$sent) {
                try {
                    $mailer = \qbcms\Core\Mailer::fromSettings();
                    if ($mailer->isConfigured()) {
                        $sent = (bool)$mailer->send($email, '【' . $siteName . '】' . $title, $content, false);
                    }
                } catch (\Throwable $e) {
                    $sent = false;
                }
            }
            $result['mail_sent'] = $sent;
        }

        return $result;
    }

    /**
     * 业务邮件开关（网站设置 → 邮件通知 → 业务通知）
     *
     * 只影响邮件发送；站内信始终写入，保证会员在会员中心仍能看到通知。
     *
     * @return bool
     */
    private function emailBusinessEnabled()
    {
        if (!function_exists('site_config')) {
            return false;
        }
        try {
            return (string)site_config('notify_business', '0') === '1';
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 业务短信开关（网站设置 → 短信通知 → 业务通知）
     *
     * 与邮件开关相互独立：只影响短信，站内信始终写入。
     *
     * @return bool
     */
    private function smsBusinessEnabled()
    {
        if (!function_exists('site_config')) {
            return false;
        }
        try {
            return (string)site_config('sms_notify_business', '0') === '1'
                && class_exists('\qbcms\Core\Sms');
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 发送一条业务短信（失败静默，不影响状态流转）
     *
     * @param string $phone
     * @param string $title
     * @param string $content
     * @return bool
     */
    private function sendSms($phone, $title, $content)
    {
        try {
            // 短信只放摘要：标题 + 正文压缩为单行，避免超出运营商 70 字计费单位
            $text = trim($title . '。' . preg_replace('/\s+/u', ' ', (string)$content));
            $res = \qbcms\Core\Sms::notify($phone, mb_substr($text, 0, 60));
            return !empty($res['ok']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 管理员短信提醒：新业务提交 / 会员补充资料
     *
     * @param array  $row
     * @param string $subjectPrefix
     * @param string $extra
     * @return bool
     */
    private function smsAdmin(array $row, $subjectPrefix, $extra = '')
    {
        if (!function_exists('site_config') || !class_exists('\qbcms\Core\Sms')) {
            return false;
        }
        try {
            if ((string)site_config('sms_admin_business', '0') !== '1') {
                return false;
            }
            $bizName = $this->bizName(isset($row['biz_type']) ? $row['biz_type'] : '');
            $title   = isset($row['title']) ? (string)$row['title'] : '';
            $text    = $subjectPrefix . '：' . $bizName . '「' . mb_substr($title, 0, 24) . '」';
            $res = \qbcms\Core\Sms::notifyAdmin($text, '');
            return !empty($res['ok']);
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 解析收件手机号：显式传入 > row 内手机号 > 按 member_id 查询
     */
    private function resolvePhone(array $row, $member)
    {
        if (is_array($member) && !empty($member['phone'])) {
            return \qbcms\Core\Sms::normalizePhone($member['phone']);
        }
        if (!empty($row['phone'])) {
            return \qbcms\Core\Sms::normalizePhone($row['phone']);
        }
        $memberId = isset($row['member_id']) ? (int)$row['member_id'] : 0;
        if ($memberId <= 0 || !class_exists('\model\MemberModel')) {
            return '';
        }
        try {
            $m = (new \model\MemberModel())->findById($memberId);
            if (is_array($m) && !empty($m['phone'])) {
                return \qbcms\Core\Sms::normalizePhone($m['phone']);
            }
        } catch (\Throwable $e) {
            return '';
        }
        return '';
    }

    /**
     * 解析收件邮箱：显式传入 > row 内邮箱 > 按 member_id 查询
     */
    private function resolveEmail(array $row, $member)
    {
        if (is_array($member) && !empty($member['email'])) {
            return trim((string)$member['email']);
        }
        if (!empty($row['email'])) {
            return trim((string)$row['email']);
        }
        $memberId = isset($row['member_id']) ? (int)$row['member_id'] : 0;
        if ($memberId <= 0 || !class_exists('\model\MemberModel')) {
            return '';
        }
        try {
            $m = (new \model\MemberModel())->findById($memberId);
            if (is_array($m) && !empty($m['email'])) {
                return trim((string)$m['email']);
            }
        } catch (\Throwable $e) {
            return '';
        }
        return '';
    }

    /**
     * 业务类型展示名（注册表优先，缺失时回落到 biz_type 原文）
     */
    private function bizName($bizType)
    {
        $def = BizRegistry::get($bizType);
        if ($def && (string)$def['name'] !== '') {
            return (string)$def['name'];
        }
        return (string)$bizType;
    }
}