<?php
/**
 * 支付网关异步回调入口（免登录、免 CSRF、免会员会话）
 *
 * 用法：在支付平台把异步通知地址配置成
 *   https://站点域名/pay_notify.php?channel=wechat     微信支付 APIv3
 *   https://站点域名/pay_notify.php?channel=alipay     支付宝
 *   https://站点域名/pay_notify.php?channel=aggregate  聚合支付
 *
 * 处理顺序：识别渠道 → 验签 → 取订单 → 核对金额与交易状态 → 幂等确认收款 → 联动业务 5→0。
 * 任何一步失败都不会改变订单或业务状态，并按渠道要求返回失败应答（支付平台会重试）。
 *
 * 边界：本入口只认验签结果，不读 Cookie、不启动会话；GET 一律拒绝。
 *
 * @package qbcms
 */

define('QBCMS', true);
define('IN_QBCMS', true);

// ===== 配置与自动加载（与前台入口一致，但不启动会话、不做站点开关拦截）=====
if (!file_exists(__DIR__ . '/config.php')) {
    http_response_code(500);
    echo 'config missing';
    exit;
}
require __DIR__ . '/config.php';

require_once APP_PATH . '/Core/PluginClassLoader.php';

spl_autoload_register(function ($class) {
    $class = ltrim(str_replace('\\', '/', $class), '/');
    $map = [
        'qbcms/Core/' => APP_PATH . '/Core/',
        'model/'      => __DIR__ . '/model/',
        'controller/' => __DIR__ . '/controller/',
    ];
    foreach ($map as $prefix => $dir) {
        if (strpos($class, $prefix) === 0) {
            $file = $dir . substr($class, strlen($prefix)) . '.php';
            if (file_exists($file)) {
                require $file;
                return;
            }
        }
    }
    $pluginFile = \qbcms\Core\PluginClassLoader::resolve($class);
    if ($pluginFile !== null) {
        require $pluginFile;
    }
});

require APP_PATH . '/Core/Helper.php';

/**
 * 输出应答：按渠道返回其要求的格式，并结束请求
 *
 * @param string $channel wechat|alipay|aggregate
 * @param bool   $ok
 * @param string $message
 * @param int    $code    微信失败时用 400，其余固定 200 只回 success/fail
 */
function pay_notify_reply($channel, $ok, $message = '', $code = 0)
{
    if ($channel === 'wechat') {
        http_response_code($ok ? 200 : ($code ?: 400));
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($ok
            ? ['code' => 'SUCCESS', 'message' => '成功']
            : ['code' => 'FAIL', 'message' => $message !== '' ? $message : '验签失败'], JSON_UNESCAPED_UNICODE);
        exit;
    }
    // 支付宝与聚合：成功回 success，失败回 fail（平台会按策略重试）
    http_response_code(200);
    header('Content-Type: text/plain; charset=utf-8');
    echo $ok ? 'success' : 'fail';
    exit;
}

/**
 * 写一条回调日志（模块未开启日志时静默跳过），同时写一份到 PHP 错误日志便于排障
 */
function pay_notify_log($order, array $detail, $result)
{
    $orderId   = is_array($order) && isset($order['id']) ? (int)$order['id'] : 0;
    $orderName = is_array($order) && isset($order['order_no']) ? (string)$order['order_no'] : '';
    try {
        \qbcms\Core\Log::record('payment', 'notify', $orderId, $orderName, $detail, $result);
    } catch (\Throwable $e) {
        // 日志失败不影响应答
    }
    try {
        error_log('[qbcms-pay-notify] ' . json_encode($detail + ['result' => $result], JSON_UNESCAPED_UNICODE));
    } catch (\Throwable $e) {
        // 忽略
    }
}

// ===== 只接受 POST =====
$method = strtoupper((string)($_SERVER['REQUEST_METHOD'] ?? 'GET'));
if ($method !== 'POST') {
    http_response_code(405);
    header('Content-Type: text/plain; charset=utf-8');
    echo 'method not allowed';
    exit;
}

$rawBody = (string)file_get_contents('php://input');
$headers = \qbcms\Core\PaymentGateway::requestHeaders();

$channel = strtolower(trim((string)($_GET['channel'] ?? '')));
if ($channel === '') {
    // 没带 channel 时按报文特征推断，便于平台误配时不至于完全无响应
    if (\qbcms\Core\PaymentGateway::header($headers, 'wechatpay-signature') !== '') {
        $channel = 'wechat';
    } elseif (isset($_POST['sign_type'])) {
        $channel = 'alipay';
    } else {
        $channel = 'aggregate';
    }
}
if (!in_array($channel, ['wechat', 'alipay', 'aggregate'], true)) {
    pay_notify_reply('aggregate', false, 'unknown channel');
}

// ===== 1) 验签 =====
$verify = ['ok' => false, 'reason' => 'unsupported_channel', 'data' => [], 'event' => ''];
if ($channel === 'wechat') {
    $verify = \qbcms\Core\PaymentGateway::verifyWechat($headers, $rawBody);
} elseif ($channel === 'alipay') {
    $verify = \qbcms\Core\PaymentGateway::verifyAlipay($_POST);
} else {
    $verify = \qbcms\Core\PaymentGateway::verifyAggregate($_POST);
}

if (empty($verify['ok'])) {
    pay_notify_log(null, ['channel' => $channel, 'reason' => (string)$verify['reason']], 'verify_failed');
    pay_notify_reply($channel, false, (string)$verify['reason']);
}

$data = isset($verify['data']) && is_array($verify['data']) ? $verify['data'] : [];

// ===== 2) 判断回调类型：支付成功 / 退款结果 =====
$event = isset($verify['event']) ? strtoupper((string)$verify['event']) : '';
$isRefund = false;
if ($channel === 'wechat') {
    $isRefund = in_array($event, ['REFUND.SUCCESS', 'REFUND.ABNORMAL', 'REFUND.CLOSED'], true);
} elseif ($channel === 'alipay') {
    $isRefund = isset($data['refund_fee']) && (string)$data['refund_fee'] !== '';
} else {
    $t = strtolower((string)(isset($data['type']) ? $data['type'] : ''));
    $isRefund = ($t === 'refund' || isset($data['refund_status']) || isset($data['out_refund_no']));
}

$payload = [
    'channel' => $channel,
    'event'   => $event,
    'type'    => $isRefund ? 'refund' : 'pay',
    'order_no' => '',
];

// ---------- 2.1 退款结果 ----------
if ($isRefund) {
    $orderNo  = '';
    $refundNo = '';
    $refundFen = 0;
    $refundOk = false;
    $rawStatus = '';

    if ($channel === 'wechat') {
        $orderNo   = isset($data['out_trade_no']) ? (string)$data['out_trade_no'] : '';
        $refundNo  = isset($data['out_refund_no']) ? (string)$data['out_refund_no'] : '';
        $refundFen = isset($data['amount']['refund']) ? (int)$data['amount']['refund'] : 0;
        $rawStatus = isset($data['refund_status']) ? strtoupper((string)$data['refund_status']) : $event;
        $refundOk  = ($rawStatus === 'SUCCESS' || $event === 'REFUND.SUCCESS');
        $refundId  = isset($data['refund_id']) ? (string)$data['refund_id'] : '';
    } elseif ($channel === 'alipay') {
        $orderNo   = isset($data['out_trade_no']) ? (string)$data['out_trade_no'] : '';
        $refundNo  = isset($data['out_biz_no']) ? (string)$data['out_biz_no'] : (isset($data['out_request_no']) ? (string)$data['out_request_no'] : '');
        $refundFen = isset($data['refund_fee']) ? (int)round(((float)$data['refund_fee']) * 100) : 0;
        $rawStatus = isset($data['refund_status']) ? strtoupper((string)$data['refund_status']) : 'REFUND_SUCCESS';
        // 支付宝退款通知不带独立状态，以「是否给出有效退款金额」作为可信前提，
        // 金额缺失时不再默认成功，交由下方金额校验拒绝。
        $refundOk  = ($refundFen > 0);
        $refundId  = isset($data['trade_no']) ? (string)$data['trade_no'] : '';
    } else {
        $orderNo   = isset($data['out_trade_no']) ? (string)$data['out_trade_no']
            : (isset($data['order_no']) ? (string)$data['order_no'] : '');
        $refundNo  = isset($data['out_refund_no']) ? (string)$data['out_refund_no'] : '';
        $refundFen = isset($data['amount']) ? (int)$data['amount'] : 0;
        $rawStatus = strtoupper((string)(isset($data['refund_status']) ? $data['refund_status'] : (isset($data['status']) ? $data['status'] : '')));
        $refundOk  = in_array($rawStatus, ['SUCCESS', 'REFUNDED', '1'], true);
        $refundId  = isset($data['refund_id']) ? (string)$data['refund_id'] : '';
    }

    $payload['order_no'] = $orderNo;
    $payload['refund_no'] = $refundNo;
    $payload['status'] = $rawStatus;

    if ($orderNo === '') {
        pay_notify_log(null, $payload + ['reason' => 'order_no_missing'], 'refund_rejected');
        pay_notify_reply($channel, false, 'order_no_missing');
    }
    $payModel = new \model\PaymentModel();
    $order    = $payModel->findByOrderNo($orderNo);
    if (!$order) {
        // 订单不存在时重试也无意义，回成功避免平台无限重试
        pay_notify_log(null, $payload + ['reason' => 'order_not_found'], 'refund_ignored');
        pay_notify_reply($channel, true);
    }
    if (!$refundOk) {
        $payModel->failRefund($orderNo, '渠道退款状态：' . $rawStatus);
        pay_notify_log($order, $payload + ['reason' => 'refund_not_success'], 'refund_failed');
        pay_notify_reply($channel, true);
    }
    $expect = (int)$order['amount'];
    // 当前只支持全额退款：渠道未返回金额或与订单不一致，一律拒绝落定，交人工核对
    if ($refundFen <= 0 || $refundFen !== $expect) {
        pay_notify_log($order, $payload + ['expect' => $expect, 'got' => $refundFen], 'refund_amount_mismatch');
        pay_notify_reply($channel, false, 'refund_amount_mismatch');
    }
    $settle = \qbcms\Core\PaymentFlow::refundSettled($orderNo, $refundId, $refundFen, '渠道退款回调');
    if (empty($settle['ok'])) {
        pay_notify_log($order, $payload + ['reason' => (string)$settle['reason']], 'refund_confirm_failed');
        pay_notify_reply($channel, false, 'refund_confirm_failed');
    }
    pay_notify_log(isset($settle['order']) ? $settle['order'] : $order, $payload + [
        'already_refunded' => !empty($settle['first']) ? 0 : 1,
    ], 'refunded');
    pay_notify_reply($channel, true);
}

// ---------- 2.2 支付结果 ----------
$orderNo = '';
$amountFen = 0;
$paid = false;
$state = '';

if ($channel === 'wechat') {
    $orderNo   = isset($data['out_trade_no']) ? (string)$data['out_trade_no'] : '';
    $amountFen = isset($data['amount']['total']) ? (int)$data['amount']['total'] : 0;
    $state     = isset($data['trade_state']) ? strtoupper((string)$data['trade_state']) : '';
    $paid      = ($state === 'SUCCESS');
} elseif ($channel === 'alipay') {
    $orderNo = isset($data['out_trade_no']) ? (string)$data['out_trade_no'] : '';
    $yuan    = isset($data['total_amount']) ? (string)$data['total_amount'] : '0';
    $amountFen = (int)round(((float)$yuan) * 100);
    $state   = isset($data['trade_status']) ? strtoupper((string)$data['trade_status']) : '';
    $paid    = in_array($state, ['TRADE_SUCCESS', 'TRADE_FINISHED'], true);
} else {
    $orderNo = isset($data['out_trade_no']) ? (string)$data['out_trade_no']
        : (isset($data['order_no']) ? (string)$data['order_no'] : '');
    $amountFen = isset($data['amount']) ? (int)$data['amount'] : 0;
    $state = strtolower((string)(isset($data['status']) ? $data['status'] : ''));
    $paid  = in_array($state, ['paid', '1', 'success', 'trade_success'], true);
}

$payload['order_no'] = $orderNo;
$payload['status'] = $state;

if ($orderNo === '') {
    pay_notify_log(null, $payload + ['reason' => 'order_no_missing'], 'rejected');
    pay_notify_reply($channel, false, 'order_no_missing');
}
if (!$paid) {
    // 非成功状态（关单、支付失败等）只记录，不作为错误重试
    pay_notify_log(null, $payload, 'ignored_state');
    pay_notify_reply($channel, true);
}

$payModel = new \model\PaymentModel();
$order    = $payModel->findByOrderNo($orderNo);
if (!$order) {
    pay_notify_log(null, $payload + ['reason' => 'order_not_found'], 'order_not_found');
    pay_notify_reply($channel, false, 'order_not_found');
}
if ((int)$order['amount'] !== $amountFen) {
    pay_notify_log($order, $payload + ['expect' => (int)$order['amount'], 'got' => $amountFen], 'amount_mismatch');
    pay_notify_reply($channel, false, 'amount_mismatch');
}

// 已支付/已退款订单收到重复支付通知：直接回成功，避免渠道无限重试（状态不再变化）
if (in_array((int)$order['status'], [
    \qbcms\Core\Db\BusinessSchema::PAYMENT_PAID,
    \qbcms\Core\Db\BusinessSchema::PAYMENT_REFUNDED,
], true)) {
    pay_notify_log($order, $payload + ['reason' => 'already_final'], 'duplicate_paid');
    pay_notify_reply($channel, true);
}

// ===== 3) 落定：订单 + 业务 + 通知（幂等，重复通知安全）=====
$tradeNo = '';
if ($channel === 'wechat') {
    $tradeNo = isset($data['transaction_id']) ? (string)$data['transaction_id'] : '';
} elseif ($channel === 'alipay') {
    $tradeNo = isset($data['trade_no']) ? (string)$data['trade_no'] : '';
} else {
    $tradeNo = isset($data['trade_no']) ? (string)$data['trade_no'] : '';
}

$settle = \qbcms\Core\PaymentFlow::settle($orderNo, $channel, [
    'trade_no' => $tradeNo,
    'channel_status' => $state,
]);
if (empty($settle['ok'])) {
    pay_notify_log($order, $payload + ['reason' => (string)$settle['reason']], 'settle_failed');
    pay_notify_reply($channel, false, 'settle_failed');
}

pay_notify_log(isset($settle['order']) ? $settle['order'] : $order, $payload + [
    'trade_no' => $tradeNo,
    'already_paid' => !empty($settle['first']) ? 0 : 1,
], 'paid');

pay_notify_reply($channel, true);
