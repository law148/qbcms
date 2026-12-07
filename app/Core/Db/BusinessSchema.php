<?php
/**
 * BusinessSchema - 业务域基础表（business / message）的双库表结构定义（唯一定义源）
 *
 * 与 ModelSchema 同构：以同一份表定义驱动三处产出，避免结构发散。
 *   1. 全新安装：install/index.php 的 $sqls（手写 SQL，与本定义结构一致）；
 *   2. 运行期补齐：BusinessSchema::ensure()，由 ModelStore 启动链调用，幂等只增表、只增列、只增索引；
 *   3. 离线迁移：install/upgrade/1.6.0_business.php（CLI，手工补齐与结构校验，与运行期等价）。
 *
 * 字段类型只使用 Manifest::FIELD_TYPES 的可移植集合（int / text / textarea），不含 ENUM / SET / MySQL 专有 JSON。
 * TEXT 系列在 MySQL 8.0.13 之前不允许 DEFAULT，故 payload / content / admin_note 不加默认值。
 *
 * @package qbcms\Core\Db
 */
namespace qbcms\Core\Db;

class BusinessSchema
{
    /** 通用业务记录表（不含前缀） */
    const TABLE_BUSINESS = 'business';

    /** 站内信表（不含前缀） */
    const TABLE_MESSAGE = 'message';

    /** 表单定义表（不含前缀）：业务提交的统一入口定义，按 biz_type 一条 */
    const TABLE_FORM_DEF = 'form_def';

    /** 业务类型表（不含前缀）：业务类型的真源；代码 defaults() 只作安装种子与兜底 */
    const TABLE_BUSINESS_TYPE = 'business_type';

    /** 提交防护表（不含前缀）：频率限制与短时去重，记录尝试与成功提交的指纹 */
    const TABLE_BUSINESS_GUARD = 'business_guard';

    /** 业务流转日志表（不含前缀）：每次状态变更/撤回/重提留痕，处理意见不再因覆盖而丢失 */
    const TABLE_BUSINESS_LOG = 'business_log';

    /** 交易记录表（不含前缀）：交易型业务的金额/数量/收款状态，线下收款后由管理员人工确认 */
    const TABLE_BUSINESS_TRADE = 'business_trade';

    /** 支付订单表（不含前缀）：需先付费才能受理的业务（按业务类型配置）在下单时生成 */
    const TABLE_PAYMENT_ORDER = 'payment_order';

    /** 支付订单状态：待支付 */
    const PAYMENT_PENDING = 0;
    /** 支付订单状态：已支付 */
    const PAYMENT_PAID = 1;
    /** 支付订单状态：已退款 */
    const PAYMENT_REFUNDED = 2;
    /** 支付订单状态：已取消（超时/主动放弃） */
    const PAYMENT_CANCELED = 3;

    /** 退款状态：未发起 */
    const REFUND_NONE = 0;
    /** 退款状态：退款中（已向渠道提交，等待渠道结果） */
    const REFUND_PROCESSING = 1;
    /** 退款状态：退款成功 */
    const REFUND_SUCCESS = 2;
    /** 退款状态：退款失败 */
    const REFUND_FAILED = 3;
    /** 退款状态：会员已申请，待管理员处理 */
    const REFUND_REQUESTED = 4;

    /** 收款状态：待收款 */
    const PAY_PENDING = 0;
    /** 收款状态：已收款 */
    const PAY_PAID = 1;
    /** 收款状态：已退款 */
    const PAY_REFUNDED = 2;
    /** 收款状态：已作废（业务被拒绝/取消，无需收款；不计入待收款） */
    const PAY_VOID = 3;

    /** 业务状态常量：待处理 */
    const STATUS_PENDING = 0;
    /** 业务状态常量：处理中 */
    const STATUS_PROCESSING = 1;
    /** 业务状态常量：已完成 */
    const STATUS_DONE = 2;
    /** 业务状态常量：已拒绝 */
    const STATUS_REJECTED = 3;
    /** 业务状态常量：已取消 */
    const STATUS_CANCELED = 4;
    /** 业务状态常量：待支付（需先付款才进入受理队列；不占名额） */
    const STATUS_UNPAID = 5;

    /**
     * 允许的状态集合
     * @return int[]
     */
    public static function statuses()
    {
        return [self::STATUS_PENDING, self::STATUS_PROCESSING, self::STATUS_DONE, self::STATUS_REJECTED, self::STATUS_CANCELED, self::STATUS_UNPAID];
    }

    /**
     * 状态文案（供后台与会员中心共用）
     * @return array<int,string>
     */
    public static function statusLabels()
    {
        return [
            self::STATUS_PENDING    => '待处理',
            self::STATUS_PROCESSING => '处理中',
            self::STATUS_DONE       => '已完成',
            self::STATUS_REJECTED   => '已拒绝',
            self::STATUS_CANCELED   => '已取消',
            self::STATUS_UNPAID     => '待支付',
        ];
    }

    /**
     * 表定义清单
     * @return array[]
     */
    public static function tables()
    {
        return [
            self::businessTable(), self::messageTable(), self::formDefTable(),
            self::businessTypeTable(), self::businessGuardTable(), self::businessLogTable(),
            self::businessTradeTable(),
            self::paymentOrderTable(),
        ];
    }

    /**
     * qbcms_business 通用业务记录表
     * @return array ['table'=>..,'columns'=>..,'options'=>..]
     */
    public static function businessTable()
    {
        return [
            'table' => self::TABLE_BUSINESS,
            'columns' => [
                'id'          => ['type' => 'int',  'auto_increment' => true],
                'biz_type'    => ['type' => 'text', 'length' => 32,  'nullable' => false, 'default' => ''],
                // 关联内容模型名（可空串：纯表单类业务不落模型）
                'model'       => ['type' => 'text', 'length' => 64,  'nullable' => false, 'default' => ''],
                // 业务关联对象 ID（如投递的岗位 ID、提报的商品 ID）
                'target_id'   => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 来源表单 ID（来自表单服务定义；无表单时为 0）
                'form_id'     => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 提交会员；0 = 游客
                'member_id'   => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 列表展示标题
                'title'       => ['type' => 'text', 'length' => 255, 'nullable' => false, 'default' => ''],
                // 字段快照 JSON：与表单定义同构（[{name,label,value}]）
                'payload'     => ['type' => 'textarea', 'nullable' => false],
                'status'      => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 处理意见（会员可见）
                'admin_note'  => ['type' => 'textarea', 'nullable' => false],
                'handler_id'  => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 审核占位锁：0=空闲；非 0=某次「审核通过」正在进行，值为认领时间戳（秒）。
                // 靠条件更新认领，保证同一条业务并发审核时只会落一次内容；超过 TTL 视为中断，可被重新认领。
                'audit_lock'  => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'create_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'update_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
            ],
            'options' => [
                'primary_key' => 'id',
                'keys' => [
                    ['columns' => ['member_id', 'status', 'create_time'], 'unique' => false, 'name' => 'business_member_idx'],
                    ['columns' => ['biz_type', 'status'], 'unique' => false, 'name' => 'business_type_idx'],
                    ['columns' => ['model', 'target_id'], 'unique' => false, 'name' => 'business_target_idx'],
                ],
            ],
        ];
    }

    /**
     * qbcms_message 站内信表
     * @return array
     */
    public static function messageTable()
    {
        return [
            'table' => self::TABLE_MESSAGE,
            'columns' => [
                'id'          => ['type' => 'int',  'auto_increment' => true],
                'member_id'   => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'biz_type'    => ['type' => 'text', 'length' => 32,  'nullable' => false, 'default' => ''],
                // 关联业务记录 ID；0 = 与具体业务无关的系统通知
                'business_id' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'title'       => ['type' => 'text', 'length' => 255, 'nullable' => false, 'default' => ''],
                'content'     => ['type' => 'textarea', 'nullable' => false],
                // 消息类型：business 业务通知 / system 系统通知（单人）/ broadcast 广播
                'type'        => ['type' => 'text', 'length' => 16, 'nullable' => false, 'default' => 'business'],
                // 发送人（后台管理员 ID）；业务通知为 0
                'sender_id'   => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 广播批次号（仅 type=broadcast），便于按批次查看与整批撤回
                'batch_id'    => ['type' => 'text', 'length' => 32, 'nullable' => false, 'default' => ''],
                'is_read'     => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'create_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
            ],
            'options' => [
                'primary_key' => 'id',
                'keys' => [
                    ['columns' => ['member_id', 'is_read', 'create_time'], 'unique' => false, 'name' => 'message_member_idx'],
                    ['columns' => ['business_id'], 'unique' => false, 'name' => 'message_business_idx'],
                ],
            ],
        ];
    }

    /**
     * qbcms_form_def 表单定义表（业务提交统一入口）
     *
     * 每个 biz_type 一条定义；fields 为 JSON 字段数组：
     *   [{name,label,type,required,options,placeholder}]
     * 由 FormService 负责解析、渲染与校验。
     *
     * @return array
     */
    public static function formDefTable()
    {
        return [
            'table' => self::TABLE_FORM_DEF,
            'columns' => [
                'id'          => ['type' => 'int',  'auto_increment' => true],
                'biz_type'    => ['type' => 'text', 'length' => 32,  'nullable' => false, 'default' => ''],
                'name'        => ['type' => 'text', 'length' => 100, 'nullable' => false, 'default' => ''],
                'fields'      => ['type' => 'textarea', 'nullable' => false],
                'status'      => ['type' => 'int',  'nullable' => false, 'default' => 1],
                'create_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'update_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
            ],
            'options' => [
                'primary_key' => 'id',
                'keys' => [
                    ['columns' => ['biz_type'], 'unique' => true, 'name' => 'form_def_ukey_biz'],
                ],
            ],
        ];
    }

    /**
     * qbcms_business_type 业务类型表
     *
     * 业务类型的真源：后台「业务类型」页维护，BizRegistry 启动时读本表；
     * 代码 BizRegistry::defaults() 只作为安装种子与表缺失时的兜底。
     *
     * @return array
     */
    public static function businessTypeTable()
    {
        return [
            'table' => self::TABLE_BUSINESS_TYPE,
            'columns' => [
                'id'             => ['type' => 'int',  'auto_increment' => true],
                'biz_key'        => ['type' => 'text', 'length' => 32,  'nullable' => false, 'default' => ''],
                'name'           => ['type' => 'text', 'length' => 100, 'nullable' => false, 'default' => ''],
                // 进入该业务所需的会员权限键（空串 = 仅需登录）
                'perm'           => ['type' => 'text', 'length' => 32,  'nullable' => false, 'default' => ''],
                // 审核通过后落库的内容模型名（空串 = 不落内容）
                'model'          => ['type' => 'text', 'length' => 64,  'nullable' => false, 'default' => ''],
                // 关联表单定义 biz_type（空串 = 未绑定表单，前台不可提交）
                'form_key'       => ['type' => 'text', 'length' => 32,  'nullable' => false, 'default' => ''],
                'route'          => ['type' => 'text', 'length' => 100, 'nullable' => false, 'default' => ''],
                'trade'          => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 审核通过是否按快照写入内容模型
                'writes_content' => ['type' => 'int',  'nullable' => false, 'default' => 1],
                // 落库内容的状态值；-1 表示不干预（保持模型默认）
                'publish_status' => ['type' => 'int',  'nullable' => false, 'default' => -1],
                'enabled'        => ['type' => 'int',  'nullable' => false, 'default' => 1],
                // 名额上限：0 = 不限；>0 时为「在办 + 已完成」记录数上限，报满后入口自动关闭、提交被拒
                'capacity'       => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 默认落库栏目：0 = 未声明；审核通过写入内容时，快照未带栏目则回落到这里
                'default_category_id' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 收费：提交该业务时是否先付费才受理（默认关闭，由管理员按业务类型自行开启）
                'fee_enabled'    => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 应付金额（单位：分）；fee_enabled=1 时必须 > 0
                'fee_amount'     => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 费用名称（订单标题/前台提示，如「应聘押金」「报名费」；空则用业务名称）
                'fee_title'      => ['type' => 'text', 'length' => 100, 'nullable' => false, 'default' => ''],
                // 是否允许会员申请退款：1 = 允许（进入待处理申请），0 = 不允许
                'fee_refundable' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 本业务可用的支付方式（逗号分隔 wechat,alipay,aggregate）；空 = 跟随「支付设置」启用项
                'fee_methods'    => ['type' => 'text', 'length' => 64, 'nullable' => false, 'default' => ''],
                'sort_order'     => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'remark'         => ['type' => 'text', 'length' => 255, 'nullable' => false, 'default' => ''],
                // 1 = 由代码 defaults() 播种，后台只允许改配置、不允许删除
                'is_system'      => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'create_time'    => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'update_time'    => ['type' => 'int',  'nullable' => false, 'default' => 0],
            ],
            'options' => [
                'primary_key' => 'id',
                'keys' => [
                    ['columns' => ['biz_key'], 'unique' => true, 'name' => 'business_type_ukey_key'],
                    ['columns' => ['enabled', 'sort_order'], 'unique' => false, 'name' => 'business_type_enabled_idx'],
                ],
            ],
        ];
    }

    /**
     * qbcms_business_guard 提交防护表
     *
     * scope=attempt：每次提交尝试都记一条，用于频率限制；
     * scope=submit：提交成功后记一条，key_hash 用于短时去重（命中则直接返回已提交）。
     *
     * @return array
     */
    public static function businessGuardTable()
    {
        return [
            'table' => self::TABLE_BUSINESS_GUARD,
            'columns' => [
                'id'          => ['type' => 'int',  'auto_increment' => true],
                // attempt / submit
                'scope'       => ['type' => 'text', 'length' => 16, 'nullable' => false, 'default' => 'attempt'],
                // 提交内容指纹（业务类型 + 会员 + 表单字段规范化后 sha1）
                'key_hash'    => ['type' => 'text', 'length' => 64, 'nullable' => false, 'default' => ''],
                'member_id'   => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'ip'          => ['type' => 'text', 'length' => 45, 'nullable' => false, 'default' => ''],
                'biz_type'    => ['type' => 'text', 'length' => 32, 'nullable' => false, 'default' => ''],
                // 去重命中时可直接回显已提交的记录
                'business_id' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'create_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
            ],
            'options' => [
                'primary_key' => 'id',
                'keys' => [
                    ['columns' => ['key_hash', 'create_time'], 'unique' => false, 'name' => 'business_guard_key_idx'],
                    ['columns' => ['member_id', 'create_time'], 'unique' => false, 'name' => 'business_guard_member_idx'],
                    ['columns' => ['ip', 'create_time'], 'unique' => false, 'name' => 'business_guard_ip_idx'],
                ],
            ],
        ];
    }

    /**
     * qbcms_business_log 业务流转日志表
     *
     * event：transition 状态流转 / cancel 会员撤回 / resubmit 会员重提 / supplement 补充资料
     * note 保留每次处理意见，避免 admin_note 被后一次覆盖后丢失历史。
     *
     * @return array
     */
    public static function businessLogTable()
    {
        return [
            'table' => self::TABLE_BUSINESS_LOG,
            'columns' => [
                'id'          => ['type' => 'int',  'auto_increment' => true],
                'business_id' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'biz_type'    => ['type' => 'text', 'length' => 32, 'nullable' => false, 'default' => ''],
                'from_status' => ['type' => 'int',  'nullable' => false, 'default' => -1],
                'to_status'   => ['type' => 'int',  'nullable' => false, 'default' => -1],
                'handler_id'  => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'note'        => ['type' => 'textarea', 'nullable' => false],
                'event'       => ['type' => 'text', 'length' => 20, 'nullable' => false, 'default' => 'transition'],
                'create_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
            ],
            'options' => [
                'primary_key' => 'id',
                'keys' => [
                    ['columns' => ['business_id', 'create_time'], 'unique' => false, 'name' => 'business_log_biz_idx'],
                ],
            ],
        ];
    }

    /**
     * qbcms_business_trade 交易记录表（P3 最小交易骨架，不接第三方支付）
     *
     * 一条交易对应一条业务记录（business_id 唯一）。金额以「分」为单位存整数，避免浮点误差。
     * 收款状态：0 待收款 / 1 已收款 / 2 已退款；确认收款与退款都由后台人工登记，
     * 不做在线支付回调，也不自动改变业务状态（业务办结仍由工作台审核决定）。
     *
     * @return array
     */
    public static function businessTradeTable()
    {
        return [
            'table' => self::TABLE_BUSINESS_TRADE,
            'columns' => [
                'id'          => ['type' => 'int',  'auto_increment' => true],
                'business_id' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'biz_type'    => ['type' => 'text', 'length' => 32, 'nullable' => false, 'default' => ''],
                // 金额（单位：分）
                'amount'      => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'quantity'    => ['type' => 'int',  'nullable' => false, 'default' => 1],
                'pay_status'  => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'note'        => ['type' => 'textarea', 'nullable' => false],
                'operator_id' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'paid_time'   => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'refund_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'create_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'update_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
            ],
            'options' => [
                'primary_key' => 'id',
                'keys' => [
                    ['columns' => ['business_id'], 'unique' => true, 'name' => 'business_trade_ukey_biz'],
                    ['columns' => ['pay_status', 'create_time'], 'unique' => false, 'name' => 'business_trade_status_idx'],
                ],
            ],
        ];
    }

    /**
     * qbcms_payment_order 支付订单表
     *
     * 定位：按业务类型配置「先付费才受理」的业务下单时生成一条订单，
     * 付款成功后才把业务记录从「待支付」推进到「待处理」，因此未付款不占名额。
     * 金额以「分」为单位存整数；同时保存渠道交易号/预支付标识/退款状态，
     * 使同一条链路可直接复用于下一版的商城订单（scene=shop）。
     *
     * @return array
     */
    public static function paymentOrderTable()
    {
        return [
            'table' => self::TABLE_PAYMENT_ORDER,
            'columns' => [
                'id'          => ['type' => 'int',  'auto_increment' => true],
                // 商户订单号：业务提交时生成，回调与对账都用它定位
                'order_no'    => ['type' => 'text', 'length' => 40, 'nullable' => false, 'default' => ''],
                'business_id' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'biz_type'    => ['type' => 'text', 'length' => 32, 'nullable' => false, 'default' => ''],
                'member_id'   => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 金额（单位：分）
                'amount'      => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 支付方式：wechat / alipay / aggregate
                'pay_method'  => ['type' => 'text', 'length' => 16, 'nullable' => false, 'default' => ''],
                // 订单场景：business = 业务办理收费；shop = 商城/其它交易（下一版复用同一套支付链路）
                'scene'       => ['type' => 'text', 'length' => 16, 'nullable' => false, 'default' => 'business'],
                // 订单标题（渠道下单必填，取业务费用名称或商品名）
                'subject'     => ['type' => 'text', 'length' => 128, 'nullable' => false, 'default' => ''],
                // 下单时会员客户端 IP（渠道风控需要，H5 下单必填）
                'client_ip'   => ['type' => 'text', 'length' => 45, 'nullable' => false, 'default' => ''],
                // 渠道侧交易号（微信 transaction_id / 支付宝 trade_no / 聚合 trade_no）
                'channel_trade_no' => ['type' => 'text', 'length' => 64, 'nullable' => false, 'default' => ''],
                // 渠道预支付标识（微信 prepay_id）；退款与对账时也可作辅助定位
                'prepay_id'   => ['type' => 'text', 'length' => 64, 'nullable' => false, 'default' => ''],
                // 支付跳转/二维码链接（微信 code_url、支付宝 qr_code/跳转地址、聚合 pay_url），可重复取用
                // 注：可空是为了存量表能幂等补列（MySQL 旧版本 TEXT 不允许 DEFAULT），写入时统一给空串
                'pay_url'     => ['type' => 'textarea', 'nullable' => true],
                // 渠道返回的原始交易状态（SUCCESS / TRADE_SUCCESS / WAIT_BUYER_PAY 等）
                'channel_status' => ['type' => 'text', 'length' => 32, 'nullable' => false, 'default' => ''],
                // 最近一次主动查询渠道的时间（秒）
                'last_query_time' => ['type' => 'int', 'nullable' => false, 'default' => 0],
                // 退款状态：0 未发起 / 1 退款中 / 2 已退款 / 3 退款失败 / 4 会员已申请待处理
                'refund_status' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 商户退款单号（一次订单一次全额退款，唯一可追溯）
                'refund_no'   => ['type' => 'text', 'length' => 64, 'nullable' => false, 'default' => ''],
                // 退款金额（单位：分）
                'refund_amount' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 渠道退款单号（微信 refund_id / 支付宝 refund_fee 无单号 / 聚合 refund_id）
                'refund_id'   => ['type' => 'text', 'length' => 64, 'nullable' => false, 'default' => ''],
                // 退款原因 / 处理说明（会员申请理由与管理员备注共用，保留最近一次）
                'refund_reason' => ['type' => 'textarea', 'nullable' => true],
                // 会员提交退款申请的时间（秒）
                'refund_request_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 审批时间（通过或驳回的时刻）
                'refund_audit_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 审批管理员 ID（通过或驳回的人）
                'refund_auditor_id' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // 驳回原因（会员可见；非空且 refund_status=未退款 表示上次申请被驳回，可重新申请）
                'refund_reject_reason' => ['type' => 'textarea', 'nullable' => true],
                // 发起退款的管理员 ID
                'refund_operator_id' => ['type' => 'int', 'nullable' => false, 'default' => 0],
                // 预留扩展（JSON 文本）：商城 SKU/数量/收货信息等，后续版本使用，不改表结构
                'extra'       => ['type' => 'textarea', 'nullable' => true],
                'status'      => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'note'        => ['type' => 'textarea', 'nullable' => false],
                'operator_id' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'paid_time'   => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'refund_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'create_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'update_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
            ],
            'options' => [
                'primary_key' => 'id',
                'keys' => [
                    ['columns' => ['order_no'], 'unique' => true, 'name' => 'payment_order_ukey_no'],
                    ['columns' => ['business_id'], 'unique' => false, 'name' => 'payment_order_biz_idx'],
                    ['columns' => ['status', 'create_time'], 'unique' => false, 'name' => 'payment_order_status_idx'],
                ],
            ],
        ];
    }

    /**
     * 支付订单状态文案
     * @return array<int,string>
     */
    public static function paymentStatusLabels()
    {
        return [
            self::PAYMENT_PENDING  => '待支付',
            self::PAYMENT_PAID     => '已支付',
            self::PAYMENT_REFUNDED => '已退款',
            self::PAYMENT_CANCELED => '已取消',
        ];
    }

    /**
     * 退款状态文案
     * @return array<int,string>
     */
    public static function refundStatusLabels()
    {
        return [
            self::REFUND_NONE       => '未退款',
            self::REFUND_PROCESSING => '退款中',
            self::REFUND_SUCCESS    => '已退款',
            self::REFUND_FAILED     => '退款失败',
            self::REFUND_REQUESTED  => '退款申请待处理',
        ];
    }

    /**
     * 收款状态文案
     * @return array<int,string>
     */
    public static function payStatusLabels()
    {
        return [
            self::PAY_PENDING  => '待收款',
            self::PAY_PAID     => '已收款',
            self::PAY_REFUNDED => '已退款',
            self::PAY_VOID     => '已作废',
        ];
    }

    /**
     * 幂等补齐：只增表、只增列、只增索引（绝不删除或改写既有列）
     *
     * @param DDL|null $ddl
     * @return array ['created'=>string[],'skipped'=>string[],'added'=>string[],'indexes'=>string[]]
     */
    public static function ensure($ddl = null)
    {
        $ddl = $ddl ?: new DDL();
        $result = ['created' => [], 'skipped' => [], 'added' => [], 'indexes' => []];

        foreach (self::tables() as $def) {
            $created = $ddl->createTable($def['table'], $def['columns'], $def['options']);
            if ($created) {
                $result['created'][] = $def['table'];
            } else {
                $result['skipped'][] = $def['table'];
            }

            // 既有表缺列时按当前定义幂等补齐（跳过自增列；NOT NULL 且无默认值的列无法安全追加）
            foreach ($def['columns'] as $colName => $colDef) {
                if (!empty($colDef['auto_increment'])) {
                    continue;
                }
                $nullable = isset($colDef['nullable']) ? (bool)$colDef['nullable'] : true;
                $hasDefault = array_key_exists('default', $colDef) && $colDef['default'] !== null;
                if (!$nullable && !$hasDefault) {
                    continue;
                }
                if ($ddl->addColumn($def['table'], $colName, $colDef)) {
                    $result['added'][] = $def['table'] . '.' . $colName;
                }
            }

            // 只增索引
            $keys = isset($def['options']['keys']) ? $def['options']['keys'] : [];
            foreach ($keys as $key) {
                if (empty($key['columns'])) {
                    continue;
                }
                $name = isset($key['name']) ? $key['name'] : null;
                // 索引名与 install 统一为「前缀 + 名称」；顺带清理历史遗留的无前缀重复索引
                $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
                if ($name !== null && $prefix !== '' && strpos($name, $prefix) !== 0) {
                    $plainName = $name;
                    $name = $prefix . $plainName;
                    $hasPlain = $ddl->indexExists($def['table'], $plainName);
                    $hasPref  = $ddl->indexExists($def['table'], $name);
                    if ($hasPlain && !$hasPref) {
                        // 迁移：先建带前缀版（与 install 一致），再删无前缀版
                        try {
                            $ddl->createIndex($def['table'], $key['columns'], !empty($key['unique']), $name);
                        } catch (\Throwable $e) {
                        }
                        try {
                            $ddl->dropIndex($def['table'], $plainName);
                        } catch (\Throwable $e) {
                        }
                        $result['indexes'][] = $def['table'] . '.' . $name;
                        continue;
                    }
                    if ($hasPlain && $hasPref) {
                        try {
                            $ddl->dropIndex($def['table'], $plainName);
                        } catch (\Throwable $e) {
                        }
                        continue;
                    }
                    if ($hasPref) {
                        continue;
                    }
                }
                if ($name && $ddl->indexExists($def['table'], $name)) {
                    continue;
                }
                try {
                    if ($ddl->createIndex($def['table'], $key['columns'], !empty($key['unique']), $name)) {
                        $result['indexes'][] = $def['table'] . '.' . ($name ?: implode('_', $key['columns']));
                    }
                } catch (\Throwable $e) {
                    // 索引已存在或等价索引冲突时忽略，保持幂等
                }
            }
        }

        return $result;
    }
}