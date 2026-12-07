<?php
/**
 * BizRegistry - 业务类型注册表（统一机制的「唯一扩展点」）
 *
 * 定位：新增一类业务 = 注册一条 biz_type，其余（存储、流转、通知、会员中心入口、后台筛选）
 * 全部由注册表派生。状态机、表单定义、权限键、会员入口的可见性都从本表读取，避免在代码里写死业务分支。
 *
 * 约定：
 *   - perm    ：进入该业务所需的会员权限键；空串表示仅需登录。与会员角色权限键（MemberRoleModel::getPermissionMap）一致。
 *   - model   ：审核通过后落库的内容模型名（可空）；同时参与准入判定的「栏目已发布可见」闸门。
 *   - content ：审核通过时是否按快照写入内容模型（默认 true）。交互型业务（应聘投递、活动报名、
 *               服务工单）设 false：只流转业务状态并通知会员，不产出内容记录。
 *   - form    ：关联的表单定义 biz_type（可空）。
 *   - route   ：会员中心入口的会员路由（如 'member:business'）；空串表示尚未提供会员页面，不渲染入口（避免死链）。
 *   - trade   ：是否交易型业务（交易域，排在最后建设）。
 *   - fee_*   ：先付费才受理。fee_enabled 开启且 fee_amount>0 时，提交即生成待支付订单，
 *               付款成功才进入受理队列；fee_methods 为空表示跟随「支付设置」的启用渠道。
 *   - enabled ：是否启用。false = 配好但不开放（表单可维护，前台入口与准入一律关闭）。
 *   - publish ：审核通过落库内容模型后，内容的状态值（null = 不干预，保持模型默认）；
 *               如投稿类业务设 1，表示「审核通过即上架」。仅在模型可写列含 status 时生效。
 *
 * 内部键：INTERNAL_KEYS 中的类型由专用模块独占（如 contribute 由 /contribution/* 投稿链路使用），
 * 不作为「可新增业务类型」暴露——后台业务类型列表、表单管理的未建表单清单、业务工作台下拉均需过滤，
 * 且 seedDefaults() 不播种，避免删除后又被自愈写回。
 *
 * 扩展：插件可调用 BizRegistry::register() 追加自有业务类型。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

use qbcms\Core\Db\BusinessSchema;

class BizRegistry
{
    /**
     * 内部业务键：由专用模块独占，不作为「可新增业务类型」暴露
     *
     * contribute —— 投稿记录的真源（/contribution/* 直接按 biz_type=contribute 读写 business 与表单定义），
     * 因此键与表单必须保留，但不出现在业务类型配置、表单未建清单与工作台下拉中。
     */
    const INTERNAL_KEYS = ['contribute'];

    /**
     * 是否为内部业务键
     *
     * @param string $key
     * @return bool
     */
    public static function isInternal($key)
    {
        return in_array((string)$key, self::INTERNAL_KEYS, true);
    }

    /** @var array 运行时追加的业务类型 */
    private static $registered = [];

    /** @var array|null 业务类型表缓存（null = 尚未读取；表缺失时置空数组） */
    private static $dbCache = null;

    /**
     * 默认业务类型（必播部分）
     *
     * v1.8.x 起不再默认播种「应聘投递 / 活动报名 / 服务工单」三条示例业务：
     * 内置类型 is_system=1 不可删除，装完即永久占位；其中应聘投递还引用了安装时并不存在的
     * job 模型，形成悬空引用（前台入口永远不可见）。示例改为新建业务类型页的「场景模板」按需套用。
     *
     * 这里只保留内部键 contribute（投稿链路按它读写 business 与 form_def），
     * seedDefaults() 会用 isInternal() 跳过它，因此默认不再向业务类型表写任何行。
     *
     * @return array<string,array>
     */
    public static function defaults()
    {
        return [
            'contribute' => [
                // 内部键：投稿已有内置入口（我的投稿 / 我要投稿），不声明 route，也不作为可新增业务类型暴露
                'name' => '内容投稿', 'perm' => 'contribution', 'model' => 'article', 'form' => 'contribute',
                'route' => '', 'trade' => false, 'enabled' => true, 'publish' => 1,
            ],
        ];
    }

    /**
     * 示例业务类型（不默认播种，供新建业务类型页「场景模板」一键套用）
     *
     * 三条示例的落库模型一律留空：应聘投递原先写死 job，而 job 属「常用模型预设」，
     * 站点未必已建，留空可避免再产生指向不存在模型的悬空引用。
     *
     * @return array<string,array>
     */
    public static function examples()
    {
        return [
            'apply' => [
                'name' => '应聘投递', 'perm' => 'apply', 'model' => '', 'form' => 'apply',
                'route' => '', 'trade' => false, 'enabled' => false, 'content' => false,
            ],
            'signup' => [
                'name' => '活动报名', 'perm' => 'apply', 'model' => '', 'form' => 'signup',
                'route' => '', 'trade' => false, 'enabled' => false, 'content' => false,
            ],
            'aftersale' => [
                'name' => '服务工单', 'perm' => 'order', 'model' => '', 'form' => 'aftersale',
                'route' => '', 'trade' => false, 'enabled' => false, 'content' => false,
            ],
        ];
    }

    /**
     * 注册/覆盖一个业务类型（插件扩展点）
     *
     * @param string $key 业务类型标识（小写字母、数字、下划线）
     * @param array  $def 定义（见类注释；缺失字段取默认值）
     */
    public static function register($key, array $def)
    {
        $key = trim((string)$key);
        if ($key === '' || !preg_match('/^[a-z0-9_]{1,32}$/', $key)) {
            return false;
        }
        self::$registered[$key] = array_merge(self::blank(), $def);
        return true;
    }

    /**
     * 取消注册
     */
    public static function unregister($key)
    {
        unset(self::$registered[$key]);
    }

    /**
     * 单个定义字段的默认值
     */
    private static function blank()
    {
        return [
            'name' => '', 'perm' => '', 'model' => '', 'form' => '',
            'route' => '', 'trade' => false, 'enabled' => true, 'publish' => null,
            'content' => true, 'capacity' => 0, 'default_category' => 0,
            // 收费：默认不收费；由后台业务类型逐项开启（金额、费用名称、可退、可用渠道）
            'fee_enabled' => false, 'fee_amount' => 0, 'fee_title' => '',
            'fee_refundable' => false, 'fee_methods' => [],
        ];
    }

    /**
     * 读取业务类型表（带进程内缓存；表不存在或查询失败时返回空数组，退回代码默认值）
     *
     * @return array<string,array>
     */
    private static function fromDb()
    {
        if (self::$dbCache !== null) {
            return self::$dbCache;
        }
        self::$dbCache = [];
        try {
            $db = Database::getInstance();
            $rows = $db->fetchAll(
                'SELECT * FROM ' . $db->table(BusinessSchema::TABLE_BUSINESS_TYPE)
                . ' ORDER BY sort_order ASC, id ASC'
            );
            foreach ($rows as $row) {
                $key = isset($row['biz_key']) ? (string)$row['biz_key'] : '';
                if ($key === '') {
                    continue;
                }
                $publish = isset($row['publish_status']) ? (int)$row['publish_status'] : -1;
                self::$dbCache[$key] = [
                    'name'    => (string)$row['name'],
                    'perm'    => (string)$row['perm'],
                    'model'   => (string)$row['model'],
                    'form'    => (string)$row['form_key'],
                    'route'   => (string)$row['route'],
                    'trade'   => !empty($row['trade']),
                    'content' => !empty($row['writes_content']),
                    'publish' => $publish >= 0 ? $publish : null,
                    'enabled' => !empty($row['enabled']),
                    'capacity' => isset($row['capacity']) ? max(0, (int)$row['capacity']) : 0,
                    'default_category' => isset($row['default_category_id']) ? max(0, (int)$row['default_category_id']) : 0,
                    'fee_enabled' => !empty($row['fee_enabled']),
                    'fee_amount' => isset($row['fee_amount']) ? max(0, (int)$row['fee_amount']) : 0,
                    'fee_title' => isset($row['fee_title']) ? trim((string)$row['fee_title']) : '',
                    'fee_refundable' => !empty($row['fee_refundable']),
                    'fee_methods' => isset($row['fee_methods'])
                        ? array_values(array_filter(array_map('trim', explode(',', (string)$row['fee_methods']))))
                        : [],
                    'sort'    => (int)$row['sort_order'],
                    'is_system' => !empty($row['is_system']),
                ];
            }
        } catch (\Throwable $e) {
            self::$dbCache = [];
        }
        return self::$dbCache;
    }

    /**
     * 清空业务类型缓存（后台保存/删除后调用，使同请求内后续读取生效）
     */
    public static function flushCache()
    {
        self::$dbCache = null;
    }

    /**
     * 全部业务类型（代码默认值 ← 业务类型表 ← 运行时注册，后者覆盖前者）
     * @return array<string,array>
     */
    public static function all()
    {
        $all = self::defaults();

        // 数据表为真源：同名键以库中配置覆盖代码默认值
        foreach (self::fromDb() as $k => $def) {
            $all[$k] = array_merge(isset($all[$k]) ? $all[$k] : self::blank(), $def);
        }

        // 插件在代码里注册的类型优先级最高（保持原有扩展语义）
        foreach (self::$registered as $k => $def) {
            $all[$k] = array_merge(isset($all[$k]) ? $all[$k] : self::blank(), $def);
        }
        return $all;
    }

    /**
     * 把代码默认业务类型幂等播种进业务类型表（已存在的键保持不动）
     *
     * @return array ['created'=>string[], 'kept'=>string[]]
     */
    public static function seedDefaults()
    {
        $report = ['created' => [], 'kept' => []];
        $db = Database::getInstance();
        $table = $db->table(BusinessSchema::TABLE_BUSINESS_TYPE);
        $now = time();
        $sort = 0;
        foreach (self::defaults() as $key => $def) {
            // 内部键由专用模块独占，不播种：删除后不会被自愈写回，避免重新出现在业务类型配置里
            if (self::isInternal($key)) {
                continue;
            }
            $exists = $db->fetch('SELECT id FROM ' . $table . ' WHERE biz_key = ? LIMIT 1', [$key]);
            if ($exists) {
                $report['kept'][] = $key;
                $sort++;
                continue;
            }
            $db->insert(BusinessSchema::TABLE_BUSINESS_TYPE, [
                'biz_key'        => $key,
                'name'           => (string)$def['name'],
                'perm'           => (string)$def['perm'],
                'model'          => (string)$def['model'],
                'form_key'       => (string)$def['form'],
                'route'          => (string)$def['route'],
                'trade'          => !empty($def['trade']) ? 1 : 0,
                'writes_content' => self::writesContent($def) ? 1 : 0,
                'publish_status' => isset($def['publish']) && $def['publish'] !== null ? (int)$def['publish'] : -1,
                'enabled'        => !empty($def['enabled']) ? 1 : 0,
                'sort_order'     => $sort++,
                'remark'         => '',
                'is_system'      => 1,
                'create_time'    => $now,
                'update_time'    => $now,
            ]);
            $report['created'][] = $key;
        }
        self::flushCache();
        return $report;
    }

    /**
     * 修正历史默认值：应聘投递（apply）在 1.6.x 的默认种子里是「启用」，
     * 与「内置业务默认不开放」的定位不一致。
     *
     * 仅当该行仍是播种时的原样（is_system=1、enabled=1、create_time=update_time）
     * 且没有任何业务记录时才置为未启用；管理员手工启停/保存过的行、
     * 以及已有业务数据的站点保持不动。
     *
     * @return bool 是否发生了修正
     */
    public static function normalizeLegacyApplyDefault()
    {
        $db = Database::getInstance();
        $table = $db->table(BusinessSchema::TABLE_BUSINESS_TYPE);
        try {
            $row = $db->fetch(
                'SELECT id, create_time, update_time FROM ' . $table
                . " WHERE biz_key = 'apply' AND enabled = 1 AND is_system = 1 LIMIT 1"
            );
            if (!$row || (int)$row['create_time'] !== (int)$row['update_time']) {
                return false;
            }
            $used = (int)$db->fetchColumn(
                'SELECT COUNT(*) FROM ' . $db->table(BusinessSchema::TABLE_BUSINESS) . " WHERE biz_type = 'apply'"
            );
            if ($used > 0) {
                return false;
            }
            $db->update(BusinessSchema::TABLE_BUSINESS_TYPE, ['enabled' => 0], 'id = ?', [(int)$row['id']]);
            self::flushCache();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /**
     * 权限键 => 显示名（供会员角色权限勾选列表合并，保证新建业务类型能被授权）
     *
     * @return array<string,string>
     */
    public static function permLabels()
    {
        $out = [];
        foreach (self::all() as $key => $def) {
            $perm = trim((string)$def['perm']);
            if ($perm === '' || isset($out[$perm])) {
                continue;
            }
            $name = trim((string)$def['name']) !== '' ? (string)$def['name'] : $key;
            $out[$perm] = $name . '办理';
        }
        return $out;
    }

    /**
     * 取单个业务类型定义
     */
    public static function get($key)
    {
        $all = self::all();
        return isset($all[$key]) ? $all[$key] : null;
    }

    /**
     * 该业务类型审核通过时是否产出内容
     *
     * 交互型业务（应聘投递、活动报名、服务工单）在注册表声明 content=false，
     * 审核通过只办结业务本身并通知会员，不向内容模型写记录。缺省（含插件旧声明）视为 true。
     *
     * @param array $def 业务类型定义
     * @return bool
     */
    public static function writesContent(array $def)
    {
        return !isset($def['content']) || $def['content'] !== false;
    }

    /**
     * 启用中的业务类型
     */
    public static function enabled()
    {
        return array_filter(self::all(), function ($def) {
            return !empty($def['enabled']);
        });
    }

    /**
     * 某角色权限集合下可见的业务类型
     *
     * @param array $perms 会员权限键数组（['*'] 表示全部）
     * @return array<string,array>
     */
    public static function visibleFor(array $perms)
    {
        $all = in_array('*', $perms, true);
        return array_filter(self::enabled(), function ($def) use ($perms, $all) {
            if ($all) {
                return true;
            }
            $perm = (string)$def['perm'];
            return $perm === '' || in_array($perm, $perms, true);
        });
    }

    /**
     * 会员中心入口（只输出声明了 route 的业务类型，避免渲染死链）
     *
     * @param array $perms 会员权限键数组
     * @return array key => ['name','route','perm','trade']
     */
    public static function memberMenuEntries(array $perms)
    {
        $entries = [];
        foreach (self::visibleFor($perms) as $key => $def) {
            if ((string)$def['route'] === '') {
                continue;
            }
            $entries[$key] = [
                'name'  => (string)$def['name'] !== '' ? (string)$def['name'] : $key,
                'route' => (string)$def['route'],
                'perm'  => (string)$def['perm'],
                'trade' => !empty($def['trade']),
            ];
        }
        return $entries;
    }

    /**
     * 业务是否需要该权限键（供控制器准入判定复用）
     */
    public static function permitKey($key)
    {
        $def = self::get($key);
        return $def ? (string)$def['perm'] : '';
    }

    /**
     * 业务类型实际使用的表单定义标识
     *
     * 绑定表单（form_key）优先，未绑定时回退到业务标识本身；
     * 表单定义表按 biz_type 一条，故这里就是 form_def.biz_type 的取值。
     */
    public static function formKey($bizType)
    {
        $def = self::get($bizType);
        $form = $def ? trim((string)$def['form']) : '';
        return $form !== '' ? $form : (string)$bizType;
    }
}