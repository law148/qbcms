<?php
/**
 * BizGate - 业务入口准入判定（三层：启用开关 → 栏目已发布可见 → 角色有权限）
 *
 * 定位：会员中心入口渲染与页面准入共用同一套判定，避免「入口藏了但地址能进」。
 *   - 第一层 enabled：业务类型是否启用（BizRegistry）；
 *   - 第二层 栏目可见：业务声明的 model 必须存在且启用，并且该模型下至少有一个「已发布可见」的栏目
 *     （判定以「栏目已发布可见」为准，不以「栏目记录存在」为准；model 为空则本层直接通过）；
 *   - 第三层 权限：会员角色权限键需含业务 perm（perm 为空表示仅需登录/游客可提交）。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class BizGate
{
    /**
     * 当前登录会员的权限键集合（未登录返回空数组）
     *
     * @return array
     */
    public static function currentPerms()
    {
        if (!function_exists('member_is_logged_in') || !member_is_logged_in()) {
            return [];
        }
        $member = function_exists('member_current') ? member_current() : null;
        if (!is_array($member)) {
            return [];
        }
        if (isset($member['permissions']) && is_array($member['permissions'])) {
            return array_values($member['permissions']);
        }
        if (isset($member['role_id']) && class_exists('\model\MemberRoleModel')) {
            try {
                $role = (new \model\MemberRoleModel())->findById((int)$member['role_id']);
                if ($role) {
                    return \model\MemberRoleModel::parsePermissions($role['permissions']);
                }
            } catch (\Throwable $e) {
                return [];
            }
        }
        return [];
    }

    /**
     * 第一层：业务是否启用
     */
    public static function enabled($bizType)
    {
        $def = BizRegistry::get($bizType);
        return $def ? !empty($def['enabled']) : false;
    }

    /**
     * 第二层：栏目是否已发布可见
     */
    public static function categoryVisible($bizType)
    {
        $def = BizRegistry::get($bizType);
        if (!$def) {
            return false;
        }
        $model = (string)$def['model'];
        if ($model === '') {
            return true;
        }

        $db = Database::getInstance();
        try {
            $m = $db->fetch('SELECT * FROM ' . $db->table('models') . ' WHERE name = ? LIMIT 1', [$model]);
            if (!$m || (int)$m['status'] !== 1) {
                return false;
            }
        } catch (\Throwable $e) {
            return false;
        }

        // 栏目：优先按「已发布可见」判定；列不存在时退化为按模型计数
        try {
            $n = (int)$db->fetchColumn(
                'SELECT COUNT(*) FROM ' . $db->table('categories') . ' WHERE model = ? AND is_visible = 1',
                [$model]
            );
            if ($n > 0) {
                return true;
            }
            // 该模型存在但尚无可见栏目 → 视为不可见（以「已发布可见」为准）
            return false;
        } catch (\Throwable $e) {
            try {
                $n = (int)$db->fetchColumn('SELECT COUNT(*) FROM ' . $db->table('categories') . ' WHERE model = ?', [$model]);
                return $n > 0;
            } catch (\Throwable $e2) {
                return false;
            }
        }
    }

    /**
     * 第三层：权限
     *
     * @param array $perms 会员权限键（['*'] 表示全部）
     */
    public static function hasPermission(array $perms, $bizType)
    {
        $def = BizRegistry::get($bizType);
        if (!$def) {
            return false;
        }
        $perm = (string)$def['perm'];
        if ($perm === '') {
            return true;
        }
        return in_array('*', $perms, true) || in_array($perm, $perms, true);
    }

    /**
     * 表单是否就绪：未绑定表单（或表单无字段）的业务类型前台不可办理，
     * 与后台「先建类型、再绑表单」的顺序保持一致，避免入口藏不住而页面 404。
     */
    public static function formReady($bizType)
    {
        try {
            $forms = new FormService();
            return !empty($forms->fieldsFor(BizRegistry::formKey($bizType)));
        } catch (\Throwable $e) {
            // 表单服务不可用时保持放行，交由页面自身给出提示
            return true;
        }
    }

    /**
     * 三层（外加表单就绪）同时满足才可进入
     */
    public static function canEnter(array $perms, $bizType)
    {
        return self::enabled($bizType)
            && self::categoryVisible($bizType)
            && self::hasPermission($perms, $bizType)
            && self::formReady($bizType);
    }

    /**
     * 名额用量（名额型业务）
     *
     * 口径：该业务下「待处理 + 处理中 + 已完成」的记录数占用名额；
     *       已拒绝 / 已取消 不占名额（会员撤回后名额释放，可被他人重新占用）。
     * capacity=0 表示不限，full 恒为 false。
     *
     * @param string $bizType
     * @param bool   $fresh   为真时跳过进程内缓存（写入后复核用）
     * @return array ['capacity'=>int,'used'=>int,'left'=>int,'full'=>bool]
     */
    public static function quota($bizType, $fresh = false)
    {
        static $cache = [];
        $bizType = (string)$bizType;
        if (!$fresh && isset($cache[$bizType])) {
            return $cache[$bizType];
        }

        $capacity = 0;
        $def = BizRegistry::get($bizType);
        if ($def && isset($def['capacity'])) {
            $capacity = max(0, (int)$def['capacity']);
        }

        $used = 0;
        if ($capacity > 0) {
            try {
                $db = Database::getInstance();
                $used = (int)$db->fetchColumn(
                    'SELECT COUNT(*) FROM ' . $db->table('business')
                    . ' WHERE biz_type = ? AND status IN (0, 1, 2)',
                    [$bizType]
                );
            } catch (\Throwable $e) {
                // 业务表不可用时按「未占用」处理，避免误关入口
                $used = 0;
            }
        }

        $out = [
            'capacity' => $capacity,
            'used'     => $used,
            'left'     => $capacity > 0 ? max(0, $capacity - $used) : 0,
            'full'     => $capacity > 0 && $used >= $capacity,
        ];
        $cache[$bizType] = $out;
        return $out;
    }

    /**
     * 当前是否还可受理（三层准入 + 未报满）
     */
    public static function accepting(array $perms, $bizType)
    {
        if (!self::canEnter($perms, $bizType)) {
            return false;
        }
        $q = self::quota($bizType);
        return empty($q['full']);
    }

    /**
     * 某权限集合下可进入的业务类型（报满的名额型业务不再出现在入口里，历史记录仍可查看）
     *
     * @return array<string,array>
     */
    public static function visible(array $perms)
    {
        $out = [];
        foreach (BizRegistry::enabled() as $key => $def) {
            if (self::accepting($perms, $key)) {
                $out[$key] = $def;
            }
        }
        return $out;
    }
}