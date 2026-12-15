<?php
/**
 * 通用业务控制器（B1）
 *
 * 提供「一套机制承载多种业务」的通用提交入口，业务差异全部由 BizRegistry 注册表与 form_def 表单定义描述：
 *   GET  /business/form?biz_type=xxx   渲染该业务的通用提交页
 *   POST /business/submit              提交（经 FormService 校验后写入 business，状态待处理）
 *   GET  /business/mine                会员查看自己的业务记录（需登录）
 *
 * 说明：
 *   - 继承核心 Controller → 构造函数内 csrf_guard() 对所有非 GET 请求校验 _token；
 *   - 提交数据里必然带有的 _token / biz_type / _format 等保留字段由 FormService 放行，不判为未知字段；
 *   - 入口准入与页面准入共用 BizGate 的三层判定，避免「入口藏了但地址能进」。
 *
 * @package controller
 */
namespace controller;

use qbcms\Core\BizGate;
use qbcms\Core\BizRegistry;
use qbcms\Core\BusinessNotifier;
use qbcms\Core\FormService;
use qbcms\Core\Controller;
use qbcms\Core\Db\BusinessSchema;

class BusinessController extends Controller
{
    /** @var FormService */
    private $forms;

    public function __construct()
    {
        parent::__construct();
        $this->forms = new FormService();
    }

    /**
     * 业务类型（表单字段 biz_type 优先，其次查询串）
     */
    private function bizType()
    {
        $t = '';
        if (isset($_POST['biz_type'])) {
            $t = (string)$_POST['biz_type'];
        } elseif (isset($_GET['biz_type'])) {
            $t = (string)$_GET['biz_type'];
        }
        $t = trim($t);
        return preg_match('/^[a-z0-9_]{1,32}$/', $t) ? $t : '';
    }

    /**
     * 当前会员 ID（未登录返回 0）
     */
    private function memberId()
    {
        if (function_exists('member_is_logged_in') && member_is_logged_in()) {
            $m = function_exists('member_current') ? member_current() : null;
            if (is_array($m) && isset($m['id'])) {
                return (int)$m['id'];
            }
        }
        return 0;
    }

/**
     * 解析业务关联对象 ID（如投递的岗位 ID）
     *
     * 只接受「注册表声明了 model」且对象真实存在并在前台可用的 ID；不合法一律按 0 处理，
     * 避免随手改 URL 把投递挂到不存在/未发布的对象上，污染统计与详情链接。
     */
    private function resolveTargetId($def, $targetId)
    {
        $targetId = (int)$targetId;
        if ($targetId <= 0 || !is_array($def)) {
            return 0;
        }
        $modelName = strtolower(trim((string)$def['model']));
        if ($modelName === '') {
            return 0;
        }
        try {
            $model = \qbcms\Core\DynamicModel::of($modelName);
            $row   = $model->find($targetId);
            if (!is_array($row)) {
                return 0;
            }
            if ($model->hasColumn('status') && isset($row['status']) && (int)$row['status'] !== 1) {
                return 0;
            }
            return $targetId;
        } catch (\Throwable $e) {
            return 0;
        }
    }

    /**
     * 期望 JSON 响应
     */
    private function wantsJson()
    {
        if (isset($_POST['_format']) && (string)$_POST['_format'] === 'json') {
            return true;
        }
        $accept = isset($_SERVER['HTTP_ACCEPT']) ? (string)$_SERVER['HTTP_ACCEPT'] : '';
        return stripos($accept, 'application/json') !== false;
    }

    /**
     * 通用错误输出（HTML 或 JSON）
     */
    private function deny($message, $code = 403)
    {
        if ($this->wantsJson()) {
            $this->json(['success' => false, 'code' => $code, 'message' => $message], $code);
            return;
        }
        http_response_code($code);
        header('Content-Type: text/html; charset=utf-8');
        $safe = htmlspecialchars($message, ENT_QUOTES, 'UTF-8');
        echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8"><title>' . $code . '</title></head>'
            . '<body style="font-family:Microsoft YaHei,sans-serif;text-align:center;padding:60px;">'
            . '<h1 style="color:#e74c3c;font-size:40px;margin:0 0 12px;">' . $code . '</h1>'
            . '<p style="color:#555;">' . $safe . '</p></body></html>';
    }

    /**
     * 通用提交页
     */
    public function form()
    {
        $bizType = $this->bizType();
        if ($bizType === '') {
            $this->deny('缺少业务类型参数', 400);
            return;
        }
        $def   = BizRegistry::get($bizType);
        $perms = BizGate::currentPerms();

        // 交易型业务入口受控：一律要求登录（需归属到人，便于收款核对）
        if ($def && !empty($def['trade']) && $this->memberId() <= 0) {
            $back = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI']
                : ('/business/form?biz_type=' . rawurlencode($bizType));
            $this->redirect(function_exists('member_url')
                ? member_url('login', ['redirect' => urlencode($back)])
                : '/member/login');
            return;
        }

        if (!BizGate::canEnter($perms, $bizType)) {
            // 需要会员权限的业务：未登录先引导登录，登录后回到本页（与投稿入口同口径）
            if ($def && (string)$def['perm'] !== '' && $this->memberId() <= 0) {
                $back = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI']
                    : ('/business/form?biz_type=' . rawurlencode($bizType));
                $this->redirect(function_exists('member_url')
                    ? member_url('login', ['redirect' => urlencode($back)])
                    : '/member/login');
                return;
            }
            $this->deny('该业务当前不可办理（未启用、栏目未发布或暂无权限）', 403);
            return;
        }

        $fields = $this->forms->fieldsFor(BizRegistry::formKey($bizType));
        if (empty($fields)) {
            $this->deny('该业务尚未配置表单定义', 404);
            return;
        }

        // 名额型业务：报满后入口关闭（与 BizGate::visible 同口径，避免入口藏了但地址能进）
        $quota = BizGate::quota($bizType);
        if (!empty($quota['full'])) {
            $this->deny('该业务名额已满（' . (int)$quota['used'] . '/' . (int)$quota['capacity'] . '），入口已关闭', 403);
            return;
        }

        $name     = $def && $def['name'] !== '' ? $def['name'] : $bizType;
        $action   = '/business/submit';
        $targetId = $this->resolveTargetId($def, (int)input('target_id', 0, 'get'));
        $html     = $this->forms->render($fields, [], $bizType, $action, ['target_id' => $targetId]);

        $title = htmlspecialchars($name, ENT_QUOTES, 'UTF-8');
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . $title . '</title>' . $this->formPageStyle() . '</head><body>'
            . '<div class="qbcms-biz-page"><h1>' . $title . '</h1>'
            . $this->quotaHintHtml($quota)
            . $html
            . $this->uploadLimitHint($fields)
            . '</div>'
            . '<script>' . $this->formUploadJs($bizType) . '</script>'
            . '</body></html>';
    }

    /**
     * 业务办理目录（/business）
     *
     * 列出当前确实可办理的业务类型（与会员中心入口共用 BizGate::accepting 判定：
     * 启用 → 栏目可见 → 有权限 → 表单就绪 → 未报满），每项直达提交页。
     * 名额型业务显示剩余名额；无可办理业务时给出说明，不留死链。
     */
    public function catalog()
    {
        $perms = BizGate::currentPerms();
        $types = [];
        try {
            $types = BizGate::visible($perms);
        } catch (\Throwable $e) {
            $types = [];
        }

        $items = '';
        foreach ($types as $key => $def) {
            // 内部键（内容投稿）由投稿模块独占，不在业务目录中出现
            if (class_exists('\qbcms\Core\BizRegistry') && BizRegistry::isInternal((string)$key)) {
                continue;
            }
            $name = isset($def['name']) && (string)$def['name'] !== '' ? (string)$def['name'] : $key;
            $quota = BizGate::quota($key);
            $quotaHtml = '';
            if ((int)$quota['capacity'] > 0) {
                $quotaHtml = '<span class="qbcms-catalog-quota">剩余名额 '
                    . (int)$quota['left'] . ' / ' . (int)$quota['capacity'] . '</span>';
            }
            $href = '/business/form?biz_type=' . rawurlencode((string)$key);
            // 需要权限键，或交易型业务（必须登录归属到人）——未登录一律先引导登录
            $needLogin = ((isset($def['perm']) && (string)$def['perm'] !== '') || !empty($def['trade']))
                && $this->memberId() <= 0;
            if ($needLogin) {
                $href = function_exists('member_url')
                    ? member_url('login', ['redirect' => urlencode($href)])
                    : '/member/login';
            }
            $items .= '<li class="qbcms-catalog-item">'
                . '<div class="qbcms-catalog-main">'
                . '<a class="qbcms-catalog-name" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">'
                . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</a>'
                . $quotaHtml
                . '</div>'
                . '<div class="qbcms-catalog-desc">' . (!empty($def['trade'])
                    ? '需登录办理；提交后由工作人员核对收款，收款状态可在「我的业务」查看。'
                    : '在线提交资料，受理后可凭受理编号查询办理进度。') . '</div>'
                . '<a class="qbcms-catalog-btn" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">'
                . ($needLogin ? '登录后办理' : '去办理') . '</a>'
                . '</li>';
        }
        if ($items === '') {
            $items = '<li class="qbcms-catalog-empty">当前暂无可在线办理的业务。</li>';
        }

        $body = '<h1>业务办理</h1>'
            . '<p class="qbcms-catalog-tip">以下为当前开放办理的业务；提交后可在会员中心「我的业务」查看进度。</p>'
            . '<ul class="qbcms-catalog">' . $items . '</ul>';

        $style = $this->formPageStyle() . '<style>'
            . '.qbcms-catalog-tip{color:#606266;font-size:14px;margin:0 0 18px}'
            . '.qbcms-catalog{list-style:none;margin:0;padding:0}'
            . '.qbcms-catalog-item{position:relative;padding:16px;margin-bottom:12px;border:1px solid #eef1f5;border-radius:10px;background:#fafbfd}'
            . '.qbcms-catalog-main{display:flex;align-items:center;gap:10px;flex-wrap:wrap}'
            . '.qbcms-catalog-name{font-size:16px;font-weight:600;color:#2b4eff;text-decoration:none}'
            . '.qbcms-catalog-quota{font-size:12px;color:#b45309;background:#fff7e6;border:1px solid #ffd591;border-radius:10px;padding:1px 8px}'
            . '.qbcms-catalog-desc{color:#909399;font-size:13px;margin-top:6px}'
            . '.qbcms-catalog-btn{position:absolute;right:16px;top:18px;padding:5px 14px;border-radius:6px;background:#4A6CF7;color:#fff;font-size:13px;text-decoration:none}'
            . '.qbcms-catalog-btn:hover{background:#3a5ef0}'
            . '.qbcms-catalog-empty{color:#909399;font-size:14px;padding:24px 0}'
            . '@media (max-width:640px){.qbcms-catalog-btn{position:static;display:inline-block;margin-top:10px}}'
            . '</style>';

        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>业务办理</title>' . $style . '</head><body>'
            . '<div class="qbcms-biz-page">' . $body . '</div>'
            . '</body></html>';
    }

/**
     * 支付页（/business/pay?order_no=xxx）
     *
     * 展示订单金额与可用渠道，点击渠道发起真实下单（POST /business/payStart）。
     * 测试环境（支付设置开启「模拟支付」）才会额外显示模拟支付按钮。
     */
    public function pay()
    {
        $memberId = $this->memberId();
        $orderNo  = trim((string)input('order_no', '', 'get'));
        if ($memberId <= 0) {
            $back = '/business/pay?order_no=' . rawurlencode($orderNo);
            $this->redirect(function_exists('member_url')
                ? member_url('login', ['redirect' => urlencode($back)])
                : '/member/login');
            return;
        }
        $payModel = new \model\PaymentModel();
        $order    = $payModel->findByOrderNo($orderNo);
        if (!$order || (int)$order['member_id'] !== $memberId) {
            $this->deny('订单不存在或无权查看', 404);
            return;
        }

        $bizId     = (int)$order['business_id'];
        $detailUrl = function_exists('member_url')
            ? member_url('businessDetail', ['id' => $bizId])
            : ('/member/businessDetail?id=' . $bizId);

        if ((int)$order['status'] === \qbcms\Core\Db\BusinessSchema::PAYMENT_PAID) {
            $this->redirect($detailUrl);
            return;
        }
        if ((int)$order['status'] === \qbcms\Core\Db\BusinessSchema::PAYMENT_CANCELED
            || (int)$order['status'] === \qbcms\Core\Db\BusinessSchema::PAYMENT_REFUNDED) {
            $label = \model\PaymentModel::statusLabel((int)$order['status']);
            $safe  = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
            $this->renderPage('订单已关闭',
                '<h1>订单已关闭</h1>'
                . '<div class="qbcms-biz-error">该订单当前为「' . $safe($label) . '」，无需再次支付。如需重新办理，请回到业务入口重新提交。</div>'
                . '<p class="qbcms-biz-tip"><a href="' . $safe($detailUrl) . '">返回业务详情</a></p>');
            return;
        }

        $methods = \model\PaymentModel::methodsForBiz((string)$order['biz_type']);
        $sandbox = \qbcms\Core\PaymentClient::sandbox();
        $this->renderPage('支付订单', $this->payHtml($order, $methods, $sandbox, $detailUrl));
    }

    /**
     * 发起渠道下单（POST）：真实调用微信/支付宝/聚合，成功后进入扫码或跳转页
     */
    public function payStart()
    {
        $memberId = $this->memberId();
        $orderNo  = trim((string)input('order_no', '', 'post'));
        $method   = trim((string)input('method', '', 'post'));
        if ($memberId <= 0) {
            $this->json(['success' => false, 'code' => 401, 'message' => '请先登录'], 401);
            return;
        }
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            $this->redirect('/business/pay?order_no=' . rawurlencode($orderNo));
            return;
        }
        $payModel = new \model\PaymentModel();
        $order    = $payModel->findByOrderNo($orderNo);
        if (!$order || (int)$order['member_id'] !== $memberId) {
            $this->deny('订单不存在或无权操作', 404);
            return;
        }
        $detailUrl = function_exists('member_url')
            ? member_url('businessDetail', ['id' => (int)$order['business_id']])
            : ('/member/businessDetail?id=' . (int)$order['business_id']);
        if ((int)$order['status'] !== \qbcms\Core\Db\BusinessSchema::PAYMENT_PENDING) {
            $this->redirect($detailUrl);
            return;
        }

        $methods = \model\PaymentModel::methodsForBiz((string)$order['biz_type']);
        if (!isset($methods[$method])) {
            $this->renderPage('无法发起支付',
                '<h1>无法发起支付</h1><div class="qbcms-biz-error">该支付方式未启用或不属于本业务。</div>'
                . '<p class="qbcms-biz-tip"><a href="/business/pay?order_no=' . htmlspecialchars(rawurlencode($orderNo), ENT_QUOTES, 'UTF-8') . '">返回重试</a></p>');
            return;
        }

        try {
            $res = \qbcms\Core\PaymentClient::create($method, [
                'order_no'  => (string)$order['order_no'],
                'amount'    => (int)$order['amount'],
                'subject'   => (string)$order['subject'] !== '' ? (string)$order['subject'] : '业务办理费',
                'client_ip' => isset($_SERVER['REMOTE_ADDR']) ? (string)$_SERVER['REMOTE_ADDR'] : '',
                'openid'    => trim((string)input('openid', '', 'post')),
            ]);
        } catch (\Throwable $e) {
            $res = \qbcms\Core\PaymentClient::fail('client_exception', '发起支付时发生异常：' . $e->getMessage());
        }

        if (empty($res['ok'])) {
            $safe = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
            $this->renderPage('发起支付失败',
                '<h1>发起支付失败</h1>'
                . '<div class="qbcms-biz-error">' . $safe($res['message']) . '</div>'
                . '<p class="qbcms-biz-tip">错误码：<code>' . $safe($res['code']) . '</code>。'
                . '请检查「网站设置 → 支付设置」里的渠道参数，或稍后重试。</p>'
                . '<p class="qbcms-biz-tip"><a href="/business/pay?order_no=' . $safe(rawurlencode($orderNo)) . '">返回重试</a></p>');
            return;
        }

        $payModel->attachChannel((string)$order['order_no'], [
            'prepay_id'      => isset($res['prepay_id']) ? (string)$res['prepay_id'] : '',
            'pay_url'        => isset($res['pay_url']) ? (string)$res['pay_url'] : '',
            'pay_method'     => $method,
            'channel_status' => isset($res['status']) ? (string)$res['status'] : 'WAIT',
        ]);
        $fresh = $payModel->findByOrderNo((string)$order['order_no']) ?: $order;
        $this->renderPayProgress($fresh, $method, $res, $detailUrl);
    }

    /**
     * 支付状态轮询（GET，JSON）：本地已支付直接返回；否则按渠道主动查询一次（3 秒限流）
     */
    public function payStatus()
    {
        $memberId = $this->memberId();
        $orderNo  = trim((string)input('order_no', '', 'get'));
        if ($memberId <= 0) {
            $this->json(['success' => false, 'code' => 401, 'message' => '请先登录', 'status' => 'guest'], 401);
            return;
        }
        $payModel = new \model\PaymentModel();
        $order    = $payModel->findByOrderNo($orderNo);
        if (!$order || (int)$order['member_id'] !== $memberId) {
            $this->json(['success' => false, 'code' => 404, 'message' => '订单不存在', 'status' => 'not_found'], 404);
            return;
        }
        $detailUrl = function_exists('member_url')
            ? member_url('businessDetail', ['id' => (int)$order['business_id']])
            : ('/member/businessDetail?id=' . (int)$order['business_id']);

        if ((int)$order['status'] === \qbcms\Core\Db\BusinessSchema::PAYMENT_PAID) {
            $this->json(['success' => true, 'status' => 'paid', 'redirect' => $detailUrl]);
            return;
        }
        if ((int)$order['status'] !== \qbcms\Core\Db\BusinessSchema::PAYMENT_PENDING) {
            $this->json(['success' => true, 'status' => 'closed', 'redirect' => $detailUrl]);
            return;
        }

        $method = (string)$order['pay_method'];
        $methods = \model\PaymentModel::methodsForBiz((string)$order['biz_type']);
        $now = time();
        if ($method !== '' && isset($methods[$method]) && ($now - (int)$order['last_query_time']) >= 3) {
            try {
                $q = \qbcms\Core\PaymentClient::query($method, $order);
            } catch (\Throwable $e) {
                $q = ['ok' => false, 'status' => '', 'message' => $e->getMessage(), 'trade_no' => '', 'amount' => 0];
            }
            if (!empty($q['ok'])) {
                $payModel->touchChannelStatus($orderNo, (string)$q['status'], (string)$q['trade_no']);
                if ((string)$q['status'] === 'SUCCESS') {
                    $paidFen = (int)$q['amount'];
                    // P0：金额严格相等，渠道未返回金额（0）同样视为不一致，绝不落定
                    if ($paidFen !== (int)$order['amount']) {
                        try {
                            \qbcms\Core\Log::record('payment', 'amount_mismatch', (int)$order['id'], '主动查询金额不符：' . $paidFen . ' != ' . (int)$order['amount']);
                        } catch (\Throwable $e) {
                        }
                        $this->json(['success' => true, 'status' => 'mismatch', 'message' => '支付金额与订单不一致，请联系管理员']);
                        return;
                    }
                    $settle = \qbcms\Core\PaymentFlow::settle($orderNo, $method, [
                        'trade_no' => (string)$q['trade_no'],
                        'channel_status' => 'SUCCESS',
                    ]);
                    if (!empty($settle['ok']) && !empty($settle['first'])) {
                        $this->json(['success' => true, 'status' => 'paid', 'redirect' => $detailUrl]);
                        return;
                    }
                    // 并发下可能已被回调落定
                    $latest = $payModel->findByOrderNo($orderNo);
                    if ($latest && (int)$latest['status'] === \qbcms\Core\Db\BusinessSchema::PAYMENT_PAID) {
                        $this->json(['success' => true, 'status' => 'paid', 'redirect' => $detailUrl]);
                        return;
                    }
                }
            }
        }

        $this->json(['success' => true, 'status' => 'pending']);
    }

    /**
     * 会员提交退款申请（POST）：只登记申请，实际退款由管理员在后台发起
     */
    public function payRefundApply()
    {
        $memberId = $this->memberId();
        $orderNo  = trim((string)input('order_no', '', 'post'));
        $reason   = trim((string)input('reason', '', 'post'));
        if ($memberId <= 0) {
            $this->json(['success' => false, 'code' => 401, 'message' => '请先登录'], 401);
            return;
        }
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            $this->redirect('/business/pay?order_no=' . rawurlencode($orderNo));
            return;
        }
        $payModel = new \model\PaymentModel();
        $order    = $payModel->findByOrderNo($orderNo);
        if (!$order || (int)$order['member_id'] !== $memberId) {
            $this->deny('订单不存在或无权操作', 404);
            return;
        }
        $bizId     = (int)$order['business_id'];
        $detailUrl = function_exists('member_url')
            ? member_url('businessDetail', ['id' => $bizId])
            : ('/member/businessDetail?id=' . $bizId);
        $fee = \model\PaymentModel::feeConfig((string)$order['biz_type']);
        if (empty($fee['refundable'])) {
            $this->renderPage('不支持退款申请',
                '<h1>不支持退款申请</h1><div class="qbcms-biz-error">该业务未开启会员退款申请，请联系工作人员。</div>'
                . '<p class="qbcms-biz-tip"><a href="' . htmlspecialchars($detailUrl, ENT_QUOTES, 'UTF-8') . '">返回业务详情</a></p>');
            return;
        }
        if (mb_strlen($reason) < 5) {
            $this->renderPage('请填写退款原因',
                '<h1>请填写退款原因</h1><div class="qbcms-biz-error">退款原因至少 5 个字，便于工作人员核对。</div>'
                . '<p class="qbcms-biz-tip"><a href="' . htmlspecialchars($detailUrl, ENT_QUOTES, 'UTF-8') . '">返回业务详情</a></p>');
            return;
        }

        $res    = \qbcms\Core\PaymentFlow::requestRefund($orderNo, $reason, $memberId);
        $code   = (string)$res['reason'];
        $latest = isset($res['row']) && is_array($res['row']) ? $res['row'] : $order;

        if (in_array($code, ['already_refunded', 'already_requested', 'already_processing'], true)) {
            $label = \model\PaymentModel::refundStatusLabel((int)$latest['refund_status']);
            $this->renderPage('无需重复申请',
                '<h1>无需重复申请</h1><div class="qbcms-biz-ok">当前退款状态为「' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
                . '」，无需再次提交申请。</div>'
                . '<p class="qbcms-biz-tip"><a href="' . htmlspecialchars($detailUrl, ENT_QUOTES, 'UTF-8') . '">返回业务详情</a></p>');
            return;
        }
        if (empty($res['ok'])) {
            $map = [
                'not_paid'           => '该订单尚未支付，不能申请退款',
                'forbidden'          => '订单不属于当前账号',
                'not_found'          => '订单不存在',
                'concurrent_changed' => '订单状态刚发生变化，请刷新后重试',
            ];
            $msg = isset($map[$code]) ? $map[$code] : ($code !== '' ? $code : '提交失败');
            $this->renderPage('提交失败',
                '<h1>提交失败</h1><div class="qbcms-biz-error">' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</div>'
                . '<p class="qbcms-biz-tip"><a href="' . htmlspecialchars($detailUrl, ENT_QUOTES, 'UTF-8') . '">返回业务详情</a></p>');
            return;
        }

        $this->renderPage('退款申请已提交',
            '<h1>退款申请已提交</h1>'
            . '<div class="qbcms-biz-ok">工作人员核对后会在后台发起退款，退款到账后业务状态会同步取消，名额自动释放。'
            . '如需修改申请，可在业务详情页撤回后重新提交。</div>'
            . '<p class="qbcms-biz-tip"><a href="' . htmlspecialchars($detailUrl, ENT_QUOTES, 'UTF-8') . '">返回业务详情</a></p>');
    }

    /**
     * 会员撤回退款申请（POST）：仅「待处理」可撤回，撤回后可重新申请
     */
    public function payRefundCancel()
    {
        $memberId = $this->memberId();
        $orderNo  = trim((string)input('order_no', '', 'post'));
        if ($memberId <= 0) {
            $this->json(['success' => false, 'code' => 401, 'message' => '请先登录'], 401);
            return;
        }
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            $this->redirect('/business/pay?order_no=' . rawurlencode($orderNo));
            return;
        }
        $payModel = new \model\PaymentModel();
        $order    = $payModel->findByOrderNo($orderNo);
        if (!$order || (int)$order['member_id'] !== $memberId) {
            $this->deny('订单不存在或无权操作', 404);
            return;
        }
        $bizId     = (int)$order['business_id'];
        $detailUrl = function_exists('member_url')
            ? member_url('businessDetail', ['id' => $bizId])
            : ('/member/businessDetail?id=' . $bizId);

        $res  = $payModel->cancelRefundRequest($orderNo, $memberId);
        $code = (string)$res['reason'];
        if (empty($res['ok'])) {
            $map = [
                'not_requested'      => '当前没有待处理的退款申请，无需撤回',
                'not_paid'           => '该订单尚未支付，没有可撤回的退款申请',
                'forbidden'          => '订单不属于当前账号',
                'concurrent_changed' => '订单状态刚发生变化，请刷新后重试',
                'not_found'          => '订单不存在',
            ];
            $msg = isset($map[$code]) ? $map[$code] : ($code !== '' ? $code : '撤回失败');
            $this->renderPage('撤回失败',
                '<h1>撤回失败</h1><div class="qbcms-biz-error">' . htmlspecialchars($msg, ENT_QUOTES, 'UTF-8') . '</div>'
                . '<p class="qbcms-biz-tip"><a href="' . htmlspecialchars($detailUrl, ENT_QUOTES, 'UTF-8') . '">返回业务详情</a></p>');
            return;
        }
        try {
            \qbcms\Core\Log::record('payment', 'refund_cancel', (int)$order['id'], '会员撤回退款申请');
        } catch (\Throwable $e) {
        }
        $this->redirect($detailUrl);
    }

    /**
     * 退款/订单状态查询（GET，JSON）
     *
     * 默认只读本地状态；sync=1 时对「退款中」订单主动查一次渠道（10 秒限流），
     * 让会员不必等后台操作也能看到退款结果。
     */
    public function payRefundStatus()
    {
        $memberId = $this->memberId();
        $orderNo  = trim((string)input('order_no', '', 'get'));
        $sync     = (string)input('sync', '', 'get') === '1';
        if ($memberId <= 0) {
            $this->json(['success' => false, 'code' => 401, 'message' => '请先登录', 'status' => 'guest'], 401);
            return;
        }
        $payModel = new \model\PaymentModel();
        $order    = $payModel->findByOrderNo($orderNo);
        if (!$order || (int)$order['member_id'] !== $memberId) {
            $this->json(['success' => false, 'code' => 404, 'message' => '订单不存在', 'status' => 'not_found'], 404);
            return;
        }
        $detailUrl = function_exists('member_url')
            ? member_url('businessDetail', ['id' => (int)$order['business_id']])
            : ('/member/businessDetail?id=' . (int)$order['business_id']);

        $channel = (string)$order['pay_method'];
        $now     = time();
        if ($sync
            && (int)$order['refund_status'] === \qbcms\Core\Db\BusinessSchema::REFUND_PROCESSING
            && trim((string)$order['refund_no']) !== ''
            && isset(\model\PaymentModel::METHODS[$channel])
            && isset(\model\PaymentModel::enabledMethods()[$channel])
            && ($now - (int)$order['last_query_time']) >= 10) {
            try {
                $q = \qbcms\Core\PaymentClient::queryRefund($channel, $order);
            } catch (\Throwable $e) {
                $q = ['ok' => false, 'status' => '', 'message' => $e->getMessage(), 'refund_id' => '', 'raw_status' => ''];
            }
            if (!empty($q['ok'])) {
                $payModel->touchChannelStatus($orderNo, (string)$q['status'], '');
                if ((string)$q['status'] === 'SUCCESS') {
                    \qbcms\Core\PaymentFlow::refundSettled($orderNo, (string)$q['refund_id'], (int)$order['amount'], '会员主动查询同步');
                } elseif ((string)$q['status'] === 'FAILED') {
                    $payModel->failRefund($orderNo, '渠道退款状态：' . (string)$q['raw_status']);
                }
            }
        }

        $fresh = $payModel->findByOrderNo($orderNo) ?: $order;
        $rs    = (int)$fresh['refund_status'];
        $this->json([
            'success' => true,
            'status'  => (int)$fresh['status'] === \qbcms\Core\Db\BusinessSchema::PAYMENT_REFUNDED ? 'refunded'
                : ((int)$fresh['status'] === \qbcms\Core\Db\BusinessSchema::PAYMENT_PAID ? 'paid' : 'unpaid'),
            'order'   => [
                'order_no'       => (string)$fresh['order_no'],
                'amount'         => \model\PaymentModel::yuan((int)$fresh['amount']),
                'pay_method'     => \model\PaymentModel::methodLabel((string)$fresh['pay_method']),
                'pay_status'     => \model\PaymentModel::statusLabel((int)$fresh['status']),
                'refund_status'  => $rs,
                'refund_label'   => \model\PaymentModel::refundStatusLabel($rs),
                'refund_reason'  => (string)(isset($fresh['refund_reason']) ? $fresh['refund_reason'] : ''),
                'reject_reason'  => (string)(isset($fresh['refund_reject_reason']) ? $fresh['refund_reject_reason'] : ''),
                'request_time'   => (int)(isset($fresh['refund_request_time']) ? $fresh['refund_request_time'] : 0),
                'audit_time'     => (int)(isset($fresh['refund_audit_time']) ? $fresh['refund_audit_time'] : 0),
                'refund_no'      => (string)$fresh['refund_no'],
            ],
            'redirect' => $detailUrl,
        ]);
    }

    /**
     * 模拟支付（POST，仅测试环境）：支付设置未开启「模拟支付」时一律拒绝
     */
    public function payNotify()
    {
        $memberId = $this->memberId();
        $orderNo  = trim((string)input('order_no', '', 'post'));
        $method   = trim((string)input('method', '', 'post'));
        if ($memberId <= 0) {
            $this->json(['success' => false, 'code' => 401, 'message' => '请先登录'], 401);
            return;
        }
        if (!\qbcms\Core\PaymentClient::sandbox()) {
            $this->deny('模拟支付已关闭，请使用真实支付渠道', 403);
            return;
        }
        $payModel = new \model\PaymentModel();
        $order    = $payModel->findByOrderNo($orderNo);
        if (!$order || (int)$order['member_id'] !== $memberId) {
            $this->deny('订单不存在或无权操作', 404);
            return;
        }
        if ($method !== '' && !isset(\model\PaymentModel::enabledMethods()[$method])) {
            $this->deny('该支付方式未启用', 403);
            return;
        }

        $res = \qbcms\Core\PaymentFlow::settle($orderNo, $method, ['channel_status' => 'SANDBOX']);
        if (empty($res['ok'])) {
            $this->deny('支付失败：' . (string)$res['reason'], 400);
            return;
        }
        $detailUrl = function_exists('member_url')
            ? member_url('businessDetail', ['id' => (int)$order['business_id']])
            : ('/member/businessDetail?id=' . (int)$order['business_id']);
        $this->redirect($detailUrl);
    }

    /**
     * 支付页 HTML：金额、可用渠道、有效期、模拟支付入口
     */
    private function payHtml(array $order, array $methods, $sandbox, $detailUrl)
    {
        $safe   = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
        $amount = \model\PaymentModel::yuan((int)$order['amount']);
        $title  = (string)$order['subject'] !== '' ? (string)$order['subject'] : '业务办理费';
        $expire = (int)site_config('pay_expire_minutes', 30);
        $expireAt = (int)$order['create_time'] + $expire * 60;

        $forms = '';
        foreach ($methods as $mk => $ml) {
            $forms .= '<form method="post" action="/business/payStart" class="qbcms-pay-form">'
                . (function_exists('csrf_field') ? csrf_field() : '')
                . '<input type="hidden" name="order_no" value="' . $safe($order['order_no']) . '">'
                . '<input type="hidden" name="method" value="' . $safe($mk) . '">'
                . '<button type="submit" class="qbcms-pay-btn">使用' . $safe($ml) . '支付</button></form>';
        }
        if ($sandbox) {
            $forms .= '<form method="post" action="/business/payNotify" class="qbcms-pay-form" style="margin-top:10px;">'
                . (function_exists('csrf_field') ? csrf_field() : '')
                . '<input type="hidden" name="order_no" value="' . $safe($order['order_no']) . '">'
                . '<button type="submit" class="qbcms-pay-sandbox">模拟支付成功（仅测试环境）</button></form>';
        }
        if ($forms === '') {
            $forms = '<div class="qbcms-biz-error">站点尚未开通在线支付渠道，请联系管理员。</div>';
        }

        $tip = $sandbox
            ? '当前处于测试模式：模拟支付按钮可直接把订单标记为已支付，生产环境请关闭。'
            : '付款成功后自动进入受理队列；未支付不占用名额，超过有效期后渠道会关闭该笔订单。';

        return '<h1>支付订单</h1>'
            . '<div class="qbcms-pay-summary">'
            . '<div class="qbcms-pay-amount">¥' . $safe($amount) . '</div>'
            . '<div class="qbcms-pay-meta">' . $safe($title) . '<br>订单号：' . $safe($order['order_no'])
            . '<br>有效期至：' . $safe(format_time($expireAt, 'Y-m-d H:i')) . '</div>'
            . '</div>'
            . '<p class="qbcms-biz-tip">' . $safe($tip) . '</p>'
            . '<div class="qbcms-pay-actions">' . $forms . '</div>'
            . '<p class="qbcms-biz-tip" style="margin-top:14px;"><a href="' . $safe($detailUrl) . '">返回业务详情</a></p>'
            . $this->payStyle();
    }

    /**
     * 下单成功后的支付进行中页：二维码 / 跳转 / JSAPI 调起 + 轮询
     */
    private function renderPayProgress(array $order, $method, array $res, $detailUrl)
    {
        $safe = function ($v) { return htmlspecialchars((string)$v, ENT_QUOTES, 'UTF-8'); };
        $url  = isset($res['pay_url']) ? (string)$res['pay_url'] : '';
        $jsapi = ($method === 'wechat' && (string)$res['prepay_id'] !== '' && substr(ltrim($url), 0, 1) === '{');
        $amount = \model\PaymentModel::yuan((int)$order['amount']);

        $qrHtml = '';
        $linkHtml = '';
        $jsHtml = '';
        if ($jsapi) {
            $params = json_decode($url, true);
            $paramsJson = json_encode($params, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            $jsHtml = '<div class="qbcms-biz-tip">请在微信内打开本页完成支付；若未自动调起，点击下方按钮。</div>'
                . '<button type="button" class="qbcms-pay-btn" id="wxPayBtn">立即支付</button>'
                . '<script>(function(){var p=' . $paramsJson . ';function go(){WeixinJSBridge.invoke("getBrandWCPayRequest",p,function(r){'
                . 'if(r.err_msg==="get_brand_wcpay_request:ok"){location.href=' . json_encode($detailUrl) . ';}});}'
                . 'var b=document.getElementById("wxPayBtn"); if(b){b.onclick=go;}'
                . 'if(typeof WeixinJSBridge==="undefined"){document.addEventListener("WeixinJSBridgeReady",go,false);}else{go();}})();</script>';
        } elseif ($url !== '') {
            $svg = \qbcms\Core\QrCode::svg($url, 6, 4);
            if ($svg !== '') {
                $qrHtml = '<div class="qbcms-qr">' . $svg . '</div>'
                    . '<div class="qbcms-biz-tip">请使用' . $safe(\model\PaymentModel::methodLabel($method)) . '扫描二维码完成支付。</div>';
            }
            if (preg_match('#^https?://#i', $url)) {
                $linkHtml = '<p class="qbcms-biz-tip">或 <a class="qbcms-pay-link" href="' . $safe($url) . '" target="_blank" rel="noopener">在新窗口打开支付页</a></p>';
            } else {
                $linkHtml = '<p class="qbcms-biz-tip">支付链接：<code style="word-break:break-all;">' . $safe($url) . '</code></p>';
            }
        } else {
            $qrHtml = '<div class="qbcms-biz-error">渠道未返回支付链接，请返回重试或更换支付方式。</div>';
        }

        $pollUrl = '/business/payStatus?order_no=' . rawurlencode((string)$order['order_no']);
        $js = '<script>(function(){var done=false;var url=' . json_encode($pollUrl) . ';var target=' . json_encode($detailUrl) . ';'
            . 'function tick(){if(done){return;}fetch(url,{credentials:"same-origin"}).then(function(r){return r.json();}).then(function(d){'
            . 'if(d&&d.status==="paid"){done=true;location.href=(d.redirect||target);}'
            . '}).catch(function(){});}setInterval(tick,3000);tick();})();</script>';

        $body = '<h1>等待支付</h1>'
            . '<div class="qbcms-pay-summary"><div class="qbcms-pay-amount">¥' . $safe($amount) . '</div>'
            . '<div class="qbcms-pay-meta">订单号：' . $safe($order['order_no'])
            . '<br>支付方式：' . $safe(\model\PaymentModel::methodLabel($method)) . '</div></div>'
            . $qrHtml . $jsHtml . $linkHtml
            . '<p class="qbcms-biz-tip">支付完成后本页会自动跳转；若已付款但状态未更新，可稍等片刻刷新，或联系管理员提供订单号。</p>'
            . '<p class="qbcms-biz-tip"><a href="' . $safe($detailUrl) . '">返回业务详情</a></p>'
            . $this->payStyle() . $js;
        $this->renderPage('等待支付', $body);
    }

    /**
     * 支付相关内联样式（与业务页共用）
     */
    private function payStyle()
    {
        return '<style>'
            . '.qbcms-pay-summary{background:#f8fafc;border:1px solid #eef1f5;border-radius:10px;padding:16px 18px;margin-bottom:14px;}'
            . '.qbcms-pay-amount{font-size:30px;font-weight:700;color:#1a73e8;line-height:1.2;}'
            . '.qbcms-pay-meta{color:#64748b;font-size:13px;margin-top:6px;line-height:1.7;}'
            . '.qbcms-pay-actions{display:flex;flex-wrap:wrap;gap:10px;margin:10px 0 6px;}'
            . '.qbcms-pay-form{display:inline-block;margin:0;}'
            . '.qbcms-pay-btn{border:0;border-radius:8px;background:#1a73e8;color:#fff;font-size:15px;padding:11px 22px;cursor:pointer;}'
            . '.qbcms-pay-sandbox{border:1px dashed #b45309;border-radius:8px;background:#fffbeb;color:#b45309;font-size:14px;padding:10px 18px;cursor:pointer;}'
            . '.qbcms-pay-link{color:#1a73e8;}'
            . '.qbcms-qr{display:inline-block;background:#fff;padding:12px;border:1px solid #e5e7eb;border-radius:10px;margin:8px 0;}'
            . '.qbcms-qr svg{display:block;width:216px;height:216px;}'
            . '</style>';
    }

/**
     * 放弃支付（POST）：关闭订单并把业务置为已取消（名额不占用）
     */
    public function payCancel()
    {
        $memberId = $this->memberId();
        $orderNo  = trim((string)input('order_no', '', 'post'));
        if ($memberId <= 0) {
            $this->json(['success' => false, 'code' => 401, 'message' => '请先登录'], 401);
            return;
        }
        $payModel = new \model\PaymentModel();
        $order    = $payModel->findByOrderNo($orderNo);
        if (!$order || (int)$order['member_id'] !== $memberId) {
            $this->deny('订单不存在或无权操作', 404);
            return;
        }
        $payModel->cancel($orderNo, '会员放弃支付');

        $bizId    = (int)$order['business_id'];
        $bizModel = new \model\BusinessModel();
        $bizRow   = $bizModel->getById($bizId);
        if ($bizRow && (int)$bizRow['status'] === \qbcms\Core\Db\BusinessSchema::STATUS_UNPAID) {
            $bizModel->transition($bizId, \qbcms\Core\Db\BusinessSchema::STATUS_CANCELED, 0, '未支付费用，会员放弃', 'cancel');
        }

        $detailUrl = function_exists('member_url')
            ? member_url('businessDetail', ['id' => $bizId])
            : ('/member/businessDetail?id=' . $bizId);
        $this->redirect($detailUrl);
    }

    /**
     * 业务类型显示名（支付页展示用）
     */
    private function bizNameOf($bizType)
    {
        $def = BizRegistry::get((string)$bizType);
        return ($def && (string)$def['name'] !== '') ? (string)$def['name'] : (string)$bizType;
    }

        /**
     * 受理回执（/business/receipt?id=N）
     *
     * 只对记录本人开放（强制 member_id 条件）；内容为受理编号、业务类型、提交时间、
     * 当前状态、处理意见与提交快照，可直接打印或另存为 PDF 作为回执。
     */
    public function receipt()
    {
        $id = (int)input('id', 0, 'get');
        $memberId = $this->memberId();
        if ($memberId <= 0) {
            $back = '/business/receipt?id=' . $id;
            $this->redirect(function_exists('member_url')
                ? member_url('login', ['redirect' => urlencode($back)])
                : '/member/login');
            return;
        }
        if ($id <= 0) {
            $this->deny('缺少业务记录参数', 400);
            return;
        }

        $row = (new \model\BusinessModel())->findForMember($id, $memberId);
        if (!$row) {
            $this->deny('记录不存在或无权查看', 404);
            return;
        }

        $def  = BizRegistry::get((string)$row['biz_type']);
        $name = ($def && (string)$def['name'] !== '') ? (string)$def['name'] : (string)$row['biz_type'];
        $items = \model\BusinessModel::decodePayload(isset($row['payload']) ? (string)$row['payload'] : '');
        $note  = trim((string)(isset($row['admin_note']) ? $row['admin_note'] : ''));

        $rows = '';
        foreach ($items as $it) {
            $label = isset($it['label']) && $it['label'] !== '' ? (string)$it['label'] : (string)(isset($it['name']) ? $it['name'] : '');
            $val   = isset($it['value']) ? $it['value'] : '';
            if (is_array($val)) {
                $val = implode('、', array_map(function ($v) {
                    return is_scalar($v) ? (string)$v : json_encode($v, JSON_UNESCAPED_UNICODE);
                }, $val));
            }
            $rows .= '<tr><th>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . '</th><td>'
                . nl2br(htmlspecialchars((string)$val, ENT_QUOTES, 'UTF-8')) . '</td></tr>';
        }
        if ($rows === '') {
            $rows = '<tr><td colspan="2" class="qbcms-receipt-empty">无字段快照</td></tr>';
        }

        $receipt = \model\BusinessModel::receiptNo($row);
        $statusLabel = \model\BusinessModel::statusLabel((int)$row['status']);
$safe = function ($s) {
            return htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
        };

        // 申请产品：业务指向的产品（未关联时显示「未指定」，不影响打印）
        $target = \model\BusinessModel::targetInfo($row);
        $targetHtml = $target['title'] !== ''
            ? ($target['url'] !== ''
                ? '<a href="' . $safe($target['url']) . '" target="_blank" rel="noopener" style="color:#1a5fd0;text-decoration:underline;">' . $safe($target['title']) . '</a>'
                : $safe($target['title']))
            : '<span style="color:#999;">未指定</span>';

        $body = '<h1>业务受理回执</h1>'
            . '<table class="qbcms-receipt-head">'
            . '<tr><th>受理编号</th><td><strong class="qbcms-receipt-no">' . $safe($receipt) . '</strong></td>'
            . '<th>业务类型</th><td>' . $safe($name) . '</td></tr>'
            . '<tr><th>申请产品</th><td colspan="3">' . $targetHtml . '</td></tr>'
            . '<tr><th>提交时间</th><td>' . $safe(format_time((int)$row['create_time'], 'Y-m-d H:i')) . '</td>'
            . '<th>当前状态</th><td>' . $safe($statusLabel) . '</td></tr>'
            . '<tr><th>标题</th><td colspan="3">' . $safe((string)$row['title']) . '</td></tr>'
            . '<tr><th>处理意见</th><td colspan="3">' . ($note !== '' ? nl2br($safe($note)) : '--') . '</td></tr>'
            . '</table>'
            . '<h2>提交内容</h2>'
            . '<table class="qbcms-receipt-body">' . $rows . '</table>'
            . '<p class="qbcms-receipt-foot">本回执由系统生成，可作为受理凭证；办理进度以会员中心「我的业务」展示为准。</p>'
            . '<div class="qbcms-receipt-actions"><button type="button" onclick="window.print()">打印 / 另存为 PDF</button></div>'
            . '<style>'
            . '.qbcms-receipt-head,.qbcms-receipt-body{width:100%;border-collapse:collapse;margin:0 0 18px}'
            . '.qbcms-receipt-head th{width:88px;text-align:left;font-weight:500;color:#888;padding:6px 8px 6px 0;vertical-align:top}'
            . '.qbcms-receipt-head td{padding:6px 16px 6px 0;color:#333}'
            . '.qbcms-receipt-body th{width:150px;text-align:left;font-weight:500;color:#666;background:#fafbfd;padding:8px 10px;border:1px solid #eef1f5}'
            . '.qbcms-receipt-body td{padding:8px 10px;border:1px solid #eef1f5;color:#333;word-break:break-all}'
            . '.qbcms-receipt-no{font-family:Consolas,Monaco,monospace;color:#2b4eff}'
            . '.qbcms-receipt-empty{color:#909399;text-align:center}'
            . '.qbcms-receipt-foot{color:#909399;font-size:12px;margin:0 0 18px}'
            . '.qbcms-receipt-actions button{padding:9px 22px;border:0;border-radius:6px;background:#4A6CF7;color:#fff;font:inherit;cursor:pointer}'
            . '@media print{.qbcms-receipt-actions{display:none}body{background:#fff}.qbcms-biz-page{box-shadow:none;padding:0}}'
            . '</style>';

        $this->renderPage('业务受理回执 · ' . $receipt, $body);
    }

    /**
     * 撤回后修改并重新提交（会员自助）
     *
     * GET  /business/resubmit?biz_type=xxx&id=N  回显原提交快照的编辑表单
     * POST /business/resubmit                    校验后回写快照与标题，状态回到「待处理」
     *
     * 仅「已取消（撤回）」状态、且属于当前登录会员的记录可重提；重提后重新进入后台待处理队列。
     */
    public function resubmit()
    {
        $bizType = $this->bizType();
        if ($bizType === '') {
            $this->deny('缺少业务类型参数', 400);
            return;
        }

        $memberId = $this->memberId();
        if ($memberId <= 0) {
            if ($this->wantsJson()) {
                $this->json(['success' => false, 'code' => 401, 'message' => '请先登录'], 401);
                return;
            }
            $back = isset($_SERVER['REQUEST_URI']) ? (string)$_SERVER['REQUEST_URI']
                : ('/business/resubmit?biz_type=' . rawurlencode($bizType));
            $this->redirect(function_exists('member_url')
                ? member_url('login', ['redirect' => urlencode($back)])
                : '/member/login');
            return;
        }

        if (!BizGate::canEnter(BizGate::currentPerms(), $bizType)) {
            if ($this->wantsJson()) {
                $this->json(['success' => false, 'code' => 403,
                    'message' => '该业务当前不可办理（未启用、栏目未发布或暂无权限）'], 403);
                return;
            }
            $this->renderPage('无法修改重提',
                '<h1>无法修改重提</h1>'
                . '<div class="qbcms-biz-error">该业务当前不可办理（未启用、栏目未发布或暂无权限）。</div>'
                . $this->backHint($bizType));
            return;
        }

        $def    = BizRegistry::get($bizType);
        $name   = ($def && (string)$def['name'] !== '') ? (string)$def['name'] : $bizType;
        $fields = $this->forms->fieldsFor(BizRegistry::formKey($bizType));
        if (empty($fields)) {
            $this->deny('该业务尚未配置表单定义', 404);
            return;
        }

        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            $id = (int)input('id', 0, 'post');
        }
        $biz = new \model\BusinessModel();
        $row = $id > 0 ? $biz->findForMember($id, $memberId) : null;

        if (!$row || (string)$row['biz_type'] !== $bizType) {
            $this->renderPage('记录不存在',
                '<h1>记录不存在</h1>'
                . '<div class="qbcms-biz-error">要修改的业务记录不存在或无权操作。</div>'
                . $this->backHint($bizType));
            return;
        }
        if ((int)$row['status'] !== BusinessSchema::STATUS_CANCELED) {
            $label = htmlspecialchars(\model\BusinessModel::statusLabel((int)$row['status']), ENT_QUOTES, 'UTF-8');
            $this->renderPage('暂不可修改重提',
                '<h1>暂不可修改重提</h1>'
                . '<div class="qbcms-biz-error">只有「已取消」的记录可以修改并重新提交，当前状态为「' . $label . '」。</div>'
                . $this->backHint($bizType));
            return;
        }

        $values = $this->payloadValues($row);
        $error  = '';

        // 名额型业务：重提会让记录重新占用名额，报满时不再接受
        $quota = BizGate::quota($bizType);
        if (!empty($quota['full'])) {
            $fullMsg = '该业务名额已满（' . (int)$quota['used'] . '/' . (int)$quota['capacity'] . '），暂不能重新提交。';
            if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
                if ($this->wantsJson()) {
                    $this->json(['success' => false, 'code' => 409, 'message' => $fullMsg], 409);
                    return;
                }
            }
            $this->renderPage('名额已满',
                '<h1>名额已满</h1>'
                . '<div class="qbcms-biz-error">' . htmlspecialchars($fullMsg, ENT_QUOTES, 'UTF-8') . '</div>'
                . $this->backHint($bizType));
            return;
        }

        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) === 'POST') {
            $check = $this->forms->validate($fields, $_POST);
            if ($check['ok']) {
                $payload = FormService::buildPayload($fields, $check['data']);
                $title   = $this->forms->defaultTitle($bizType, $fields, $check['data']);
                $res     = $biz->resubmitByMember($id, $memberId, $payload, $title);
                if (!empty($res['ok'])) {
                    if ($this->wantsJson()) {
                        $this->json(['success' => true, 'id' => $id, 'status' => 0, 'message' => '已重新提交，等待处理'], 200);
                        return;
                    }
                    $this->redirect($this->backUrl($bizType, true));
                    return;
                }
                $error  = '重新提交失败，请稍后再试';
                $values = $this->payloadValuesFromInput($fields, $_POST);
            } else {
                $values = $this->payloadValuesFromInput($fields, $_POST);
                $error  = implode('；', array_map(function ($m) {
                    return is_scalar($m) ? (string)$m : '';
                }, array_values($check['errors'])));
            }
        }

        $action = '/business/resubmit?biz_type=' . rawurlencode($bizType) . '&id=' . $id;
        $body   = ($error !== '' ? '<div class="qbcms-biz-error">' . htmlspecialchars($error, ENT_QUOTES, 'UTF-8') . '</div>' : '')
                . '<div class="qbcms-biz-tip">当前为「已取消」状态；修改后重新提交，记录将回到「待处理」，由后台重新受理。</div>'
                . $this->forms->render($fields, $values, $bizType, $action)
                . $this->uploadLimitHint($fields)
                . $this->backHint($bizType)
                . '<script>' . $this->formUploadJs($bizType) . '</script>';

        $this->renderPage($name . ' · 修改并重新提交',
            '<h1>' . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . ' · 修改并重新提交</h1>' . $body);
    }

    /**
     * 输出一个通用业务页（与 form() 同款外壳，供重提页与提示页复用）
     */
    private function renderPage($title, $innerHtml)
    {
        header('Content-Type: text/html; charset=utf-8');
        echo '<!DOCTYPE html><html lang="zh-CN"><head><meta charset="UTF-8">'
            . '<meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<title>' . htmlspecialchars((string)$title, ENT_QUOTES, 'UTF-8') . '</title>'
            . $this->formPageStyle() . '</head><body>'
            . '<div class="qbcms-biz-page">' . $innerHtml . '</div>'
            . '</body></html>';
    }

    /**
     * 返回列表地址（应聘投递回「我的应聘」，其余回「我的业务」）
     */
    private function backUrl($bizType, $resubmitted = false)
    {
        if (!function_exists('member_url')) {
            return ($bizType === 'apply') ? '/member/myApplications' : '/member/myBusiness';
        }
        if ($bizType === 'apply') {
            return $resubmitted ? member_url('myApplications', ['resubmitted' => 1]) : member_url('myApplications');
        }
        return member_url('myBusiness');
    }

    /**
     * 提示页的返回链接
     */
    private function backHint($bizType)
    {
        return '<div class="qbcms-biz-hint"><a href="'
            . htmlspecialchars($this->backUrl($bizType), ENT_QUOTES, 'UTF-8') . '">返回列表</a></div>';
    }

    /**
     * 从业务快照取出 field name => value（编辑回显用）
     */
    private function payloadValues($row)
    {
        $values = [];
        foreach (\model\BusinessModel::decodePayload(isset($row['payload']) ? (string)$row['payload'] : '') as $it) {
            $n = isset($it['name']) ? (string)$it['name'] : '';
            if ($n !== '') {
                $values[$n] = isset($it['value']) ? (string)$it['value'] : '';
            }
        }
        return $values;
    }

    /**
     * 校验失败时以本次提交内容回显
     */
    private function payloadValuesFromInput(array $fields, array $input)
    {
        $values = [];
        foreach ($fields as $f) {
            $v = isset($input[$f['name']]) ? $input[$f['name']] : '';
            if (is_array($v)) {
                $v = implode(',', array_map('strval', $v));
            }
            $values[$f['name']] = is_scalar($v) ? (string)$v : '';
        }
        return $values;
    }

    /**
     * 通用业务表单的附件上传（POST /business/upload）
     *
     * 与 /business/form 同一套准入：业务可进入 + 会员已登录；
     * 只允许上传该业务表单中确实声明过的文件类字段；校验与落盘复用内核 MediaPicker
     * （扩展名白名单、大小上限、magic bytes 校验、按会员归属落盘 uploads/member/{ID}/）。
     */
    public function upload()
    {
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            $this->deny('仅支持 POST 提交', 405);
            return;
        }
        $bizType = $this->bizType();
        if ($bizType === '') {
            $this->json(['success' => false, 'code' => 400, 'message' => '缺少业务类型'], 400);
            return;
        }
        if (!BizGate::canEnter(BizGate::currentPerms(), $bizType)) {
            $this->json(['success' => false, 'code' => 403, 'message' => '该业务当前不可办理（未启用、栏目未发布或暂无权限）'], 403);
            return;
        }
        if ($this->memberId() <= 0) {
            $this->json(['success' => false, 'code' => 401, 'message' => '请先登录会员账号后再上传'], 401);
            return;
        }

        // 投稿业务的上传按「目标模型字段」授权：会员投稿表单里的图片/附件走同一端点
        if ($bizType === 'contribute') {
            $this->uploadForContributionModel();
            return;
        }

        $kind = (isset($_POST['kind']) && (string)$_POST['kind'] === 'image') ? 'image' : 'file';
        $allowed = false;
        foreach ($this->forms->fieldsFor(BizRegistry::formKey($bizType)) as $f) {
            if (isset($f['type']) && (string)$f['type'] === $kind) {
                $allowed = true;
                break;
            }
        }
        if (!$allowed) {
            $this->json(['success' => false, 'code' => 400,
                'message' => '该业务表单没有可上传的' . ($kind === 'image' ? '图片' : '附件') . '字段'], 400);
            return;
        }
        if (empty($_FILES['file']) || !is_array($_FILES['file'])
            || (isset($_FILES['file']['error']) && (int)$_FILES['file']['error'] === UPLOAD_ERR_NO_FILE)) {
            $this->json(['success' => false, 'code' => 400, 'message' => '请选择要上传的文件'], 400);
            return;
        }
        if (!class_exists('\\qbcms\\Core\\MediaPicker')) {
            $this->json(['success' => false, 'code' => 500, 'message' => '上传组件不可用'], 500);
            return;
        }

        $res = $this->storeUpload($_FILES['file'], ['dir' => $kind, 'subdir' => 'business']);
        if (empty($res['ok'])) {
            $msg = isset($res['error']) && $res['error'] !== '' ? (string)$res['error'] : '上传失败';
            $this->json(['success' => false, 'code' => 422, 'message' => $msg], 422);
            return;
        }
        $this->json([
            'success'  => true,
            'url'      => $res['url'],
            'name'     => $res['name'],
            'original' => $res['original'],
            'size'     => $res['size'],
            'note'     => isset($res['note']) ? $res['note'] : '',
        ], 200);
    }

/**
     * 上传落盘（屏蔽 PHP 8.5 对 imagedestroy 的弃用提示，避免告警串进 JSON 响应）
     *
     * @param array $file $_FILES 单文件
     * @param array $opts MediaPicker::store 选项
     * @return array
     */
    private function storeUpload($file, array $opts)
    {
        $prev = error_reporting();
        error_reporting($prev & ~E_DEPRECATED & ~E_NOTICE & ~E_WARNING);
        try {
            $res = \qbcms\Core\MediaPicker::store($file, $opts);
        } finally {
            error_reporting($prev);
        }
        return is_array($res) ? $res : ['ok' => false, 'error' => '上传失败'];
    }

    /**
     * 会员投稿（模型字段表单）的上传：只允许模型确实声明过的图片/附件字段
     *
     * 授权口径：已登录 + 有投稿权限 + 目标模型已开启「允许前台投稿」+ 模型含对应类型字段。
     * 落盘目录 uploads/.../contribution，与业务表单上传分开，便于清理与审计。
     */
    private function uploadForContributionModel()
    {
        if (!function_exists('member_has_permission') || !member_has_permission('contribution')) {
            $this->json(['success' => false, 'code' => 403, 'message' => '您的账号暂无投稿权限'], 403);
            return;
        }
        $model = strtolower(trim((string)input('model', '', 'post')));
        if ($model === '') {
            $this->json(['success' => false, 'code' => 400, 'message' => '缺少目标模型'], 400);
            return;
        }
        $kind = (isset($_POST['kind']) && (string)$_POST['kind'] === 'image') ? 'image' : 'file';
        try {
            $registry = \qbcms\Core\ModelRegistry::instance();
            if (!$registry->allowsMemberPost($model)) {
                $this->json(['success' => false, 'code' => 403, 'message' => '该模型未开启前台投稿'], 403);
                return;
            }
            $def    = $registry->get($model);
            $types  = [];
            if (is_array($def) && !empty($def['fields'])) {
                foreach ($def['fields'] as $f) {
                    $types[] = isset($f['type']) ? (string)$f['type'] : '';
                }
            }
        } catch (\Throwable $e) {
            $this->json(['success' => false, 'code' => 500, 'message' => '模型定义不可用'], 500);
            return;
        }
        $allowed = ($kind === 'image')
            ? (in_array('image', $types, true) || in_array('images', $types, true))
            : in_array('file', $types, true);
        if (!$allowed) {
            $this->json(['success' => false, 'code' => 400,
                'message' => '该模型的投稿表单没有可上传的' . ($kind === 'image' ? '图片' : '附件') . '字段'], 400);
            return;
        }
        if (empty($_FILES['file']) || !is_array($_FILES['file'])
            || (isset($_FILES['file']['error']) && (int)$_FILES['file']['error'] === UPLOAD_ERR_NO_FILE)) {
            $this->json(['success' => false, 'code' => 400, 'message' => '请选择要上传的文件'], 400);
            return;
        }
        if (!class_exists('\\qbcms\\Core\\MediaPicker')) {
            $this->json(['success' => false, 'code' => 500, 'message' => '上传组件不可用'], 500);
            return;
        }
        $res = $this->storeUpload($_FILES['file'], ['dir' => $kind, 'subdir' => 'contribution']);
        if (empty($res['ok'])) {
            $msg = isset($res['error']) && $res['error'] !== '' ? (string)$res['error'] : '上传失败';
            $this->json(['success' => false, 'code' => 422, 'message' => $msg], 422);
            return;
        }
        $this->json([
            'success'  => true,
            'url'      => $res['url'],
            'name'     => $res['name'],
            'original' => $res['original'],
            'size'     => $res['size'],
            'note'     => isset($res['note']) ? $res['note'] : '',
        ], 200);
    }

    /**
     * 业务提交页内联样式（该页不经主题渲染，内联一份极简样式保证可读可用）
     */
    private function formPageStyle()
    {
        return '<style>'
            . 'body{margin:0;padding:24px 16px;background:#f5f6fa;color:#2b2f36;font:15px/1.7 -apple-system,BlinkMacSystemFont,"Segoe UI","Microsoft YaHei",sans-serif}'
            . '.qbcms-biz-page{max-width:760px;margin:0 auto;background:#fff;border-radius:12px;padding:28px 32px 32px;box-shadow:0 4px 20px rgba(0,0,0,.06)}'
            . '.qbcms-biz-page h1{margin:0 0 20px;padding-left:10px;border-left:4px solid #4A6CF7;font-size:22px;line-height:1.4}'
            . '.qbcms-field{margin:0 0 16px}'
            . '.qbcms-field label{display:block;margin-bottom:6px;font-weight:600}'
            . '.qbcms-field .req{color:#e74c3c;margin-left:4px}'
            . '.qbcms-form input[type=text],.qbcms-form input[type=number],.qbcms-form input[type=email],.qbcms-form input[type=date],.qbcms-form input[type=datetime-local],.qbcms-form select,.qbcms-form textarea{width:100%;box-sizing:border-box;padding:8px 10px;border:1px solid #dcdfe6;border-radius:6px;font:inherit;background:#fff}'
            . '.qbcms-form textarea{min-height:96px}'
            . '.qbcms-form input[readonly]{background:#f7f8fa;color:#606266}'
            . '.qbcms-upload-picker{position:absolute;width:1px;height:1px;opacity:0;overflow:hidden}'
            . '.qbcms-upload-btn{margin-top:8px;padding:6px 14px;border:1px solid #4A6CF7;border-radius:6px;background:#f2f5ff;color:#4A6CF7;font:inherit;cursor:pointer}'
            . '.qbcms-upload-btn:hover{background:#e6ecff}'
            . '.qbcms-upload-status{display:block;margin-top:6px;font-size:13px;color:#909399}'
            . '.qbcms-upload-status.is-ok{color:#52c41a}'
            . '.qbcms-upload-status.is-err{color:#cf1322}'
            . '.qbcms-actions{margin-top:24px}'
            . '.qbcms-actions button{padding:10px 28px;border:0;border-radius:6px;background:#4A6CF7;color:#fff;font:inherit;cursor:pointer}'
            . '.qbcms-actions button:hover{background:#3a5ef0}'
            . '.qbcms-biz-error{margin:0 0 16px;padding:10px 12px;border-radius:8px;background:#fff1f0;color:#cf1322;font-size:14px}'
            . '.qbcms-biz-tip{margin:0 0 16px;padding:10px 12px;border-radius:8px;background:#f2f5ff;color:#4A6CF7;font-size:14px}'
            . '.qbcms-biz-hint{margin:20px 0 0;padding:10px 12px;border-radius:8px;background:#f7f8fa;font-size:13px;color:#606266}'
            . '</style>';
    }

/**
     * 名额提示：名额型业务在表单页顶部显示「已报 / 上限 / 剩余」
     */
    private function quotaHintHtml(array $quota)
    {
        $capacity = isset($quota['capacity']) ? (int)$quota['capacity'] : 0;
        if ($capacity <= 0) {
            return '';
        }
        $used = isset($quota['used']) ? (int)$quota['used'] : 0;
        $left = isset($quota['left']) ? (int)$quota['left'] : 0;
        $text = '名额：已报 ' . $used . ' / 上限 ' . $capacity . '，剩余 ' . $left . ' 个';
        return '<div class="qbcms-biz-hint">' . htmlspecialchars($text, ENT_QUOTES, 'UTF-8') . '</div>';
    }

    /**
     * 上传限制提示：允许格式与单文件上限，口径与 MediaPicker 一致（取自站点设置）
     */
    private function uploadLimitHint(array $fields)
    {
        $kinds = [];
        foreach ($fields as $f) {
            if (isset($f['type']) && in_array((string)$f['type'], ['image', 'file'], true)) {
                $kinds[(string)$f['type']] = true;
            }
        }
        if (empty($kinds) || !class_exists('\\qbcms\\Core\\MediaPicker')) {
            return '';
        }
        $map      = \qbcms\Core\MediaPicker::extensionMap();
        $imgLimit = (int)\qbcms\Core\MediaPicker::maxSize();
        $attLimit = (int)\qbcms\Core\MediaPicker::attachmentMaxSize();
        $parts    = [];
        foreach (array_keys($kinds) as $kind) {
            $exts  = isset($map[$kind]) ? (array)$map[$kind] : [];
            $limit = $kind === 'image' ? $imgLimit : $attLimit;
            $part  = ($kind === 'image' ? '图片' : '附件') . '允许 ' . (empty($exts) ? '（未配置）' : implode(' / ', $exts));
            if ($limit > 0) {
                $part .= '，单个不超过 ' . round($limit / 1048576, 1) . ' MB';
            }
            $parts[] = $part;
        }
        $hint = implode('；', $parts);
        return '<div class="qbcms-biz-hint">上传说明：' . htmlspecialchars($hint, ENT_QUOTES, 'UTF-8')
            . '。格式或大小不符会被拒绝；如需调整，请在后台「网站设置 → 上传文件类型 / 图片单文件上限 / 附件单文件上限」中修改。</div>';
    }

    /**
     * 表单页脚本：为 data-upload 的 file/image 字段接上真实上传（选择 → 上传 → 回填路径）
     */
    private function formUploadJs($bizType)
    {
        $biz = json_encode((string)$bizType, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        return '(function(){'
            . 'var form=document.querySelector("form.qbcms-form");if(!form){return;}'
            . 'var tokInput=form.querySelector("input[name=_token]");var tok=tokInput?tokInput.value:"";'
            . 'var biz=' . $biz . ';'
            . 'var inputs=form.querySelectorAll("input[data-upload]");'
            . 'Array.prototype.forEach.call(inputs,function(input){'
            . 'var kind=input.getAttribute("data-upload")||"file";input.readOnly=true;'
            . 'var host=input;'
            . 'while(host&&!(host.className||"").toString().match(/qbcms-field/)){host=host.parentNode;}'
            . 'if(!host||!host.appendChild){host=input.parentNode;}'
            . 'var picker=document.createElement("input");picker.type="file";picker.className="qbcms-upload-picker";'
            . 'var btn=document.createElement("button");btn.type="button";btn.className="qbcms-upload-btn";btn.textContent="选择并上传";'
            . 'var tip=document.createElement("span");tip.className="qbcms-upload-status";'
            . 'host.appendChild(picker);host.appendChild(btn);host.appendChild(tip);'
            . 'btn.addEventListener("click",function(){picker.click();});'
            . 'picker.addEventListener("change",function(){'
            . 'if(!picker.files||!picker.files.length){return;}'
            . 'var fd=new FormData();fd.append("_token",tok);fd.append("biz_type",biz);fd.append("kind",kind);fd.append("file",picker.files[0]);'
            . 'tip.className="qbcms-upload-status";tip.textContent="上传中…";btn.disabled=true;'
            . 'var xhr=new XMLHttpRequest();xhr.open("POST","/business/upload",true);xhr.setRequestHeader("X-CSRF-Token",tok);'
            . 'xhr.onload=function(){btn.disabled=false;var r=null;try{r=JSON.parse(xhr.responseText);}catch(e){}'
            . 'if(r&&r.success){input.value=r.url;tip.className="qbcms-upload-status is-ok";tip.textContent="已上传："+(r.original||r.name||"文件");}'
            . 'else{tip.className="qbcms-upload-status is-err";tip.textContent=(r&&r.message)?r.message:"上传失败，请重试";}};'
            . 'xhr.onerror=function(){btn.disabled=false;tip.className="qbcms-upload-status is-err";tip.textContent="上传失败，请检查网络后重试";};'
            . 'xhr.send(fd);});});'
            . '})();';
    }

    /**
     * 提交通用业务（POST）
     */
    public function submit()
    {
        if (strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET')) !== 'POST') {
            $this->deny('仅支持 POST 提交', 405);
            return;
        }

        $bizType = $this->bizType();
        if ($bizType === '') {
            $this->json(['success' => false, 'code' => 400, 'message' => '缺少业务类型'], 400);
            return;
        }

        $perms = BizGate::currentPerms();
        if (!BizGate::canEnter($perms, $bizType)) {
            $this->json(['success' => false, 'code' => 403, 'message' => '该业务当前不可办理（未启用、栏目未发布或暂无权限）'], 403);
            return;
        }

        $memberId = $this->memberId();
        $def      = BizRegistry::get($bizType);

        // 交易型业务入口受控：必须登录（需要归属到人，后续才能核对收款），游客一律拒绝
        if ($def && !empty($def['trade']) && $memberId <= 0) {
            $this->json(['success' => false, 'code' => 401, 'message' => '该业务需登录后办理'], 401);
            return;
        }

        // 名额校验：写入前先拦一次（报满直接拒），写入后再复核一次（防并发双写超额）
        $quota = BizGate::quota($bizType);
        if (!empty($quota['full'])) {
            $this->json([
                'success' => false, 'code' => 409,
                'message' => '该业务名额已满（' . (int)$quota['used'] . '/' . (int)$quota['capacity'] . '）',
            ], 409);
            return;
        }

        // 提交防护：频率限制 + 短时去重（表缺失时自动放行，不影响业务可用性）
        $guard = new \qbcms\Core\BusinessGuard();
        $gate  = $guard->check($bizType, $memberId, $_POST);
        if (!empty($gate['blocked'])) {
            if ($gate['reason'] === 'duplicate') {
                if ($this->wantsJson()) {
                    $this->json([
                        'success' => true, 'id' => (int)$gate['business_id'], 'duplicate' => true,
                        'message' => $gate['message'],
                    ], 200);
                    return;
                }
                $back = $memberId > 0 && function_exists('member_url')
                    ? member_url('businessDetail', ['id' => (int)$gate['business_id']])
                    : ('/business/form?biz_type=' . rawurlencode($bizType));
                $this->redirect($back);
                return;
            }
            $this->json(['success' => false, 'code' => 429, 'message' => $gate['message']], 429);
            return;
        }

        // 表单定义按业务绑定的表单取值（未绑定时回退到业务标识），并记录到 business.form_id
        $formKey  = BizRegistry::formKey($bizType);
        $formDef  = $this->forms->getDefinition($formKey);
        $formId   = $formDef ? (int)$formDef['id'] : 0;
        $result   = $this->forms->submit($bizType, $_POST, $memberId, [
            'form_key'  => $formKey,
            'model'     => $def ? (string)$def['model'] : '',
            'target_id' => $this->resolveTargetId($def, isset($_POST['target_id']) ? (int)$_POST['target_id'] : 0),
            'form_id'   => $formId,
        ]);

        if (!$result['ok']) {
            $this->json(['success' => false, 'code' => 422, 'errors' => $result['errors']], 422);
            return;
        }

        // 名额复核：并发提交可能同时通过前置校验，写入后按真实计数复核，超额即撤回本条
        if (!empty($quota['capacity'])) {
            $after = BizGate::quota($bizType, true);
            if ((int)$after['used'] > (int)$after['capacity']) {
                try {
                    (new \model\BusinessModel())->deleteCascade((int)$result['id']);
                } catch (\Throwable $e) {
                    // 撤回失败时保留记录，交由管理员人工处理
                }
                $this->json([
                    'success' => false, 'code' => 409,
                    'message' => '名额刚被占满，本次提交未受理（' . (int)$after['used'] . '/' . (int)$after['capacity'] . '）',
                ], 409);
                return;
            }
        }

        // 交易记录：交易型业务受理即建一条「待收款」交易（金额/数量取自快照，管理员线下核对后确认）
        if ($def && !empty($def['trade'])) {
            try {
                $created = (new \model\BusinessModel())->getById((int)$result['id']);
                if ($created) {
                    (new \model\TradeModel())->createForBusiness($created);
                }
            } catch (\Throwable $e) {
                // 交易记录失败不影响受理本身
            }
        }

// 收费：按业务类型配置（business_type.fee_*）判断是否需要先付费。
        // 开启时先生成待支付订单并把业务置为「待支付(5)」，付款成功才推进到「待处理」并占名额。
        $needPay   = false;
        $payOrder  = null;
        try {
            $feeCfg = \model\PaymentModel::feeConfig((string)$bizType);
            if (!empty($feeCfg['enabled'])) {
                $createdRow = (new \model\BusinessModel())->getById((int)$result['id']);
                if (!$createdRow) {
                    throw new \RuntimeException('业务记录创建后读取失败');
                }
                $orderRes = (new \model\PaymentModel())->createForBusiness($createdRow);
                if (empty($orderRes['order'])) {
                    throw new \RuntimeException('支付订单创建失败');
                }
                $payOrder = $orderRes['order'];
                $needPay  = true;
                if (!empty($orderRes['created'])) {
                    (new \model\BusinessModel())->markUnpaid((int)$result['id']);
                }
            }
        } catch (\Throwable $e) {
            // P0：收费业务禁止降级为免费受理。下单失败即撤回刚写入的业务记录，
            // 返回可重试错误，避免出现「未付款却已受理」的记录。
            try {
                (new \model\BusinessModel())->deleteCascade((int)$result['id']);
            } catch (\Throwable $e2) {
            }
            try {
                \qbcms\Core\Log::record('business', 'payment_create_failed', (int)$result['id'], $e->getMessage());
            } catch (\Throwable $e2) {
            }
            $this->json([
                'success' => false,
                'code'    => 402,
                'message' => '收费业务支付订单创建失败，请稍后重试或联系管理员',
            ], 402);
            return;
        }

        // 记录成功指纹，供 10 分钟内的重复提交直接返回（支付单失败时不写，允许重试）
        $guard->complete($bizType, $memberId, (string)$gate['ip'], (string)$gate['hash'], (int)$result['id']);

// 通知链：受理即产生会员站内信，同时提醒管理员（站点邮箱 + 操作日志）
        // 待支付的业务在付款成功后再通知，避免「已受理」误导
        if (!$needPay) {
            try {
                $row = (new \model\BusinessModel())->getById($result['id']);
if ($row) {
                    $notifier = new BusinessNotifier();
                    $notifier->notifyCreated($row, null);
                    $notifier->notifyAdminNew($row);
                    // 多环节业务：提交即初始化阶段实例（无阶段模板的业务自动跳过）
                    try {
                        (new \qbcms\Core\StageService())->ensureForBusiness($row);
                    } catch (\Throwable $e) {
                        // 阶段初始化失败不影响提交结果
                    }
                }
            } catch (\Throwable $e) {
                // 通知失败不影响提交结果
            }
        }

        if ($this->wantsJson()) {
            // 回执：返回受理编号，前端可直接展示或据此查询进度
            $receipt = '';
            try {
                $created = (new \model\BusinessModel())->getById((int)$result['id']);
                if ($created) {
                    $receipt = \model\BusinessModel::receiptNo($created);
                }
            } catch (\Throwable $e) {
                $receipt = '';
            }
            $payloadOut = [
                'success' => true, 'id' => (int)$result['id'], 'status' => $needPay ? 5 : 0,
                'receipt_no' => $receipt,
                'message'  => $needPay ? '已创建订单，请完成支付后进入受理' : '已提交，等待处理',
            ];
            if ($needPay && $payOrder) {
                $payloadOut['payment'] = [
                    'order_no' => (string)$payOrder['order_no'],
                    'amount'   => \model\PaymentModel::yuan((int)$payOrder['amount']),
                    'methods'  => \model\PaymentModel::enabledMethods(),
                    'pay_url'  => '/business/pay?order_no=' . rawurlencode((string)$payOrder['order_no']),
                ];
            }
            $this->json($payloadOut, 200);
            return;
        }
        // 待支付：浏览器直接落到支付页，付完再回业务详情
        if ($needPay && $payOrder) {
            $this->redirect('/business/pay?order_no=' . rawurlencode((string)$payOrder['order_no']));
            return;
        }
        // HTML（浏览器）路径：会员直接落到该条业务详情，当场看到受理编号与回执入口
        if ($memberId > 0 && function_exists('member_url')) {
            $this->redirect(member_url('businessDetail', ['id' => (int)$result['id']]));
            return;
        }
        // 游客提交（无会员中心）交由会员办事中心呈现，登录后可见
        $this->redirect(function_exists('member_url') ? member_url('myBusiness') : '/member/myBusiness');
    }

    /**
     * 我的业务（B2 起并入会员办事中心）
     *
     * JSON/AJAX 请求仍返回结构化数据（供小程序/第三方复用）；浏览器请求跳转到会员中心「我的业务」页。
     */
    public function mine()
    {
        $memberId = $this->memberId();
        if ($memberId <= 0) {
            if ($this->wantsJson()) {
                $this->json(['success' => false, 'code' => 401, 'message' => '请先登录'], 401);
                return;
            }
            $this->redirect(function_exists('member_url') ? member_url('login') : '/member/login');
            return;
        }

        if ($this->wantsJson()) {
            $bizType = $this->bizType();
            $model   = new \model\BusinessModel();
            $rows    = $model->listForMember($memberId, $bizType, 50, 0);
            $this->json(['success' => true, 'count' => count($rows), 'items' => $rows], 200);
            return;
        }

        $this->redirect(function_exists('member_url') ? member_url('myBusiness') : '/member/myBusiness');
    }
}