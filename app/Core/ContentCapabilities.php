<?php
/**
 * ContentCapabilities - 自定义内容模型的声明式能力表
 *
 * 定位（见《QBCMS v1.5.0 自定义模型与栏目行为开关实施方案（v1.1）》3.2 节）：
 * 本表是「声明 + 默认值 + 元数据注册表」，集中登记能力的键名、显示名、类型、
 * 物理列、适用范围、缺省值、主体维度与生效域，并把各消费点以指针形式记录下来；
 * 它本身不执行装配，列型能力的消费点集中在机械的三处，门控型与流程型必须逐项落地。
 *
 * 实施纪律：表内登记不等于消费点已实现。消费点尚未落地的能力必须令 available 为 false，
 * 后台表单不渲染该能力，避免出现「开关能勾但无效果」。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

use qbcms\Core\Db\ModelSchema;

class ContentCapabilities
{
    /** 开关类型：列型（物理布尔列，靠交集自动收放） */
    const KIND_COLUMN = 'column';

    /** 开关类型：门控型（无物理列，前台显隐 + 受理端与读取端拦截） */
    const KIND_GATE = 'gate';

    /** 开关类型：流程型（物理归属列 + 入口 + 审核流分发） */
    const KIND_FLOW = 'flow';

    /** 适用范围：自定义模型 */
    const SCOPE_CUSTOM = 'custom';

    /** 适用范围：系统内置模型 */
    const SCOPE_BUILTIN = 'builtin';

    /** 主体维度：游客与会员均可 */
    const AUDIENCE_GUEST = 'guest';

    /** 主体维度：仅登录会员 */
    const AUDIENCE_MEMBER = 'member';

    /**
     * 主体维度：仅指定角色（会员角色白名单）
     *
     * 判据：访客必须是已登录会员，且其角色在能力配置的角色白名单内；
     * 白名单为空时按「任意登录会员」处理，避免误配置把功能整体禁掉。
     */
    const AUDIENCE_ROLE = 'role';

    /** 栏目受限字段策略：跟随模型声明（缺省） */
    const CATEGORY_RESTRICT_INHERIT = 'inherit';

    /** 栏目受限字段策略：本栏目强制启用 */
    const CATEGORY_RESTRICT_ON = 'on';

    /** 栏目受限字段策略：本栏目强制关闭 */
    const CATEGORY_RESTRICT_OFF = 'off';

    /** 生效域：模型层（随模型定义生效） */
    const DOMAIN_MODEL = 'model';

    /** 生效域：栏目层（随栏目开关生效） */
    const DOMAIN_CATEGORY = 'category';

    /** 生效域：记录层（随单条内容生效，优先级最高） */
    const DOMAIN_RECORD = 'record';

    /**
     * 模型 options 中的「会员受限字段」键名
     *
     * 值为一组字段名，由模型层声明哪些字段属于「受限正文」：
     * 未登录访客在详情页看不到这些字段的值，其余字段照常展示。
     * 每字段独立受限，避免用整篇隐藏的粗粒度开关覆盖产品价格、岗位部门等公开信息。
     */
    const OPTION_RESTRICTED_FIELDS = 'restricted_fields';

    /**
     * 能力表
     *
     * 字段含义：
     *   key         开关键名（写入 models.options）
     *   label       后台显示名
     *   kind        开关类型 column / gate / flow
     *   column      物理列名（列型与流程型才有）
     *   columnDef   列定义（需物理列者才有）
     *   scope       适用模型范围 custom / builtin
     *   default     缺省值，分 existing（存量模型）与 new（新建模型），取值 on / off
     *   audience    默认主体维度（门控型才有）
     *   audienceKey 主体维度的 options 键名（有主体维度的门控型才有）
     *   sortAlias   前台排序别名（列型才有）
     *   available   消费点是否已落地；未落地者后台表单不渲染
     *   frontGate   前台渲染拦截点（消费点指针，仅登记）
     *   acceptGate  受理端拦截点（消费点指针，仅登记）
     *   staticRefresh 静态刷新目标（消费点指针，仅登记）
     *
     * @return array key => 定义
     */
    public static function all()
    {
        return [
            'feature_top' => [
                'key'           => 'feature_top',
                'label'         => '置顶',
                'kind'          => self::KIND_COLUMN,
                'column'        => 'is_top',
                'columnDef'     => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'scope'         => self::SCOPE_CUSTOM,
                'default'       => ['existing' => 'off', 'new' => 'on'],
                'audience'      => '',
                'audienceKey'   => '',
                'sortAlias'     => 'top',
                'available'     => true,
                'frontGate'     => '列表与详情按列值展示与排序（DynamicModel::FEATURE_COLUMNS 交集收放）',
                'acceptGate'    => '无，走内容写入白名单',
                'staticRefresh' => self::DOMAIN_MODEL,
            ],
            'feature_recommend' => [
                'key'           => 'feature_recommend',
                'label'         => '推荐',
                'kind'          => self::KIND_COLUMN,
                'column'        => 'is_recommend',
                'columnDef'     => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'scope'         => self::SCOPE_CUSTOM,
                'default'       => ['existing' => 'off', 'new' => 'on'],
                'audience'      => '',
                'audienceKey'   => '',
                'sortAlias'     => 'recommend',
                'available'     => true,
                'frontGate'     => '列表与详情按列值展示与排序（DynamicModel::FEATURE_COLUMNS 交集收放）',
                'acceptGate'    => '无，走内容写入白名单',
                'staticRefresh' => self::DOMAIN_MODEL,
            ],
            'feature_comment' => [
                'key'           => 'feature_comment',
                'label'         => '允许评论',
                'kind'          => self::KIND_GATE,
                'column'        => '',
                'columnDef'     => null,
                'scope'         => self::SCOPE_CUSTOM,
                // 存量模型与内置模型默认开启（保持既有站点零回归）；新建自定义模型默认关闭（安全默认）
                'default'       => ['existing' => 'on', 'new' => 'off'],
                'audience'      => self::AUDIENCE_GUEST,
                'audienceKey'   => 'feature_comment_audience',
                'sortAlias'     => '',
                'available'     => true,
                'frontGate'     => 'template/default/content_detail.html、product_detail.html、job_detail.html 评论区',
                'acceptGate'    => 'ArticleController::comment()（模型校验之后、handleComment 调用之前）',
                'staticRefresh' => 'model-all',
            ],
            // ---- 以下为登记项：消费点尚未落地，available 为 false，后台不渲染 ----
            'feature_like' => [
                'key'           => 'feature_like',
                'label'         => '允许点赞',
                'kind'          => self::KIND_GATE,
                'column'        => '',
                'columnDef'     => null,
                'scope'         => self::SCOPE_CUSTOM,
                'default'       => ['existing' => 'on', 'new' => 'on'],
                'audience'      => self::AUDIENCE_GUEST,
                'audienceKey'   => 'feature_like_audience',
                'sortAlias'     => '',
                'available'     => false,
                'frontGate'     => '详情页互动按钮（待实现）',
                'acceptGate'    => 'ArticleController::like()（待实现）',
                'staticRefresh' => 'model-all',
            ],
            'feature_favorite' => [
                'key'           => 'feature_favorite',
                'label'         => '允许收藏',
                'kind'          => self::KIND_GATE,
                'column'        => '',
                'columnDef'     => null,
                'scope'         => self::SCOPE_CUSTOM,
                'default'       => ['existing' => 'on', 'new' => 'on'],
                'audience'      => self::AUDIENCE_MEMBER,
                'audienceKey'   => 'feature_favorite_audience',
                'sortAlias'     => '',
                'available'     => false,
                'frontGate'     => '详情页互动按钮（待实现）',
                'acceptGate'    => 'ArticleController::favorite()（待实现）',
                'staticRefresh' => 'model-all',
            ],
            'feature_member' => [
                'key'           => 'feature_member',
                'label'         => '可被会员投稿',
                'kind'          => self::KIND_FLOW,
                'column'        => 'member_id',
                'columnDef'     => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'scope'         => self::SCOPE_CUSTOM,
                'default'       => ['existing' => 'off', 'new' => 'on'],
                'audience'      => self::AUDIENCE_MEMBER,
                'audienceKey'   => 'feature_member_audience',
                'sortAlias'     => '',
                'available'     => false,
                'frontGate'     => '会员中心投稿入口与投稿表单（待实现）',
                'acceptGate'    => 'controller/ContributionController.php 按模型分发（待实现）',
                'staticRefresh' => self::DOMAIN_CATEGORY,
            ],
        ];
    }

    /** @return array 全部能力键名 */
    public static function keys()
    {
        return array_keys(self::all());
    }

    /**
     * @param string $key
     * @return array|null 单项能力定义
     */
    public static function get($key)
    {
        $all = self::all();
        $key = (string)$key;
        return isset($all[$key]) ? $all[$key] : null;
    }

    /**
     * 已落地（可在后台勾选）的能力清单
     * @param string $kind 仅取某一类型；为空取全部
     * @return array key => 定义
     */
    public static function available($kind = '')
    {
        $out = [];
        foreach (self::all() as $key => $def) {
            if (empty($def['available'])) {
                continue;
            }
            if ($kind !== '' && $def['kind'] !== $kind) {
                continue;
            }
            $out[$key] = $def;
        }
        return $out;
    }

    /**
     * 列型能力：开关键 => 物理列名
     * @return array
     */
    public static function columnMap()
    {
        $out = [];
        foreach (self::all() as $key => $def) {
            if ($def['kind'] === self::KIND_COLUMN && $def['column'] !== '') {
                $out[$key] = $def['column'];
            }
        }
        return $out;
    }

    /**
     * 列型能力的物理列名清单（供 DynamicModel 白名单交集收放使用）
     * @return string[]
     */
    public static function columnNames()
    {
        return array_values(self::columnMap());
    }

    /**
     * 列型能力的前台排序别名：by 取值 => 物理列名
     * @return array
     */
    public static function sortAliases()
    {
        $out = [];
        foreach (self::all() as $key => $def) {
            if ($def['kind'] === self::KIND_COLUMN && $def['sortAlias'] !== '' && $def['column'] !== '') {
                $out[$def['sortAlias']] = $def['column'];
            }
        }
        return $out;
    }

    /**
     * 能力是否启用（运行时口径）
     *
     * options 中不存在该键时按「存量缺省」取值：存量站点未改造前行为保持不变（零回归）。
     * 「新建缺省」由后台表单回填决定，保存后即落为显式 0 或 1。
     *
     * @param array  $options 模型 options
     * @param string $key     能力键名
     * @return bool
     */
    public static function enabled(array $options, $key)
    {
        $def = self::get($key);
        if ($def === null) {
            return false;
        }
        if (!array_key_exists($key, $options)) {
            return $def['default']['existing'] === 'on';
        }
        return !empty($options[$key]);
    }

    /**
     * 后台表单回填状态
     * @param string $key     能力键名
     * @param array  $options 模型 options
     * @param bool   $isNew   是否新建（新建取 new 缺省，编辑取 existing 缺省）
     * @return bool
     */
    public static function formChecked($key, array $options, $isNew)
    {
        $def = self::get($key);
        if ($def === null) {
            return false;
        }
        if (array_key_exists($key, $options)) {
            return !empty($options[$key]);
        }
        $slot = $isNew ? 'new' : 'existing';
        return $def['default'][$slot] === 'on';
    }

    /**
     * 主体维度取值（门控型）
     * @param array  $options 模型 options
     * @param string $key     能力键名
     * @return string guest|member
     */
    public static function audience(array $options, $key)
    {
        $def = self::get($key);
        if ($def === null) {
            return self::AUDIENCE_GUEST;
        }
        $default = ($def['audience'] !== '') ? $def['audience'] : self::AUDIENCE_GUEST;
        $optKey  = ($def['audienceKey'] !== '') ? $def['audienceKey'] : '';
        if ($optKey === '' || !isset($options[$optKey])) {
            return $default;
        }
        $value = (string)$options[$optKey];
        return in_array($value, [self::AUDIENCE_GUEST, self::AUDIENCE_MEMBER, self::AUDIENCE_ROLE], true)
            ? $value : $default;
    }

    /**
     * 主体维度的角色白名单选项键名（约定：能力键名 + _roles）
     * @param string $key 能力键名
     * @return string
     */
    public static function audienceRolesKey($key)
    {
        return (string)$key . '_roles';
    }

    /**
     * 主体维度的角色白名单（仅主体为「仅指定角色」时有意义）
     * @param array  $options 模型 options
     * @param string $key     能力键名
     * @return int[] 角色 ID 数组
     */
    public static function audienceRoles(array $options, $key)
    {
        $optKey = self::audienceRolesKey($key);
        if (!isset($options[$optKey]) || !is_array($options[$optKey])) {
            return [];
        }
        $out = [];
        foreach ($options[$optKey] as $rid) {
            $rid = (int)$rid;
            if ($rid > 0 && !in_array($rid, $out, true)) {
                $out[] = $rid;
            }
        }
        return $out;
    }

    /**
     * 当前访客的会员角色 ID（未登录返回 0）
     * @return int
     */
    public static function visitorRoleId()
    {
        if (!function_exists('member_is_logged_in') || !member_is_logged_in()) {
            return 0;
        }
        $roleId = (int)($_SESSION['member_role_id'] ?? 0);
        if ($roleId <= 0 && function_exists('member_current')) {
            $cur    = member_current();
            $roleId = (int)($cur['role_id'] ?? 0);
        }
        return $roleId;
    }

    /**
     * 角色白名单是否放行当前访客
     *
     * 白名单为空表示「任意登录会员」；未登录一律不放行。
     *
     * @param array|string $roles  角色 ID 数组或逗号分隔文本
     * @param int|null     $roleId 指定角色 ID；为空时取当前访客
     * @return bool
     */
    public static function rolesAllowVisitor($roles, $roleId = null)
    {
        $roleId = ($roleId === null) ? self::visitorRoleId() : (int)$roleId;
        if ($roleId <= 0) {
            return false;
        }
        if (is_string($roles)) {
            $roles = (trim($roles) === '') ? [] : explode(',', $roles);
        }
        if (!is_array($roles) || $roles === []) {
            return true;
        }
        foreach ($roles as $rid) {
            if ((int)$rid === $roleId) {
                return true;
            }
        }
        return false;
    }

    /**
     * 主体维度是否放行当前访客（门控型能力的统一判据）
     *
     * 游客与会员均可 → 恒放行；仅登录会员 → 需登录；仅指定角色 → 需登录且角色命中白名单。
     *
     * @param array  $options 模型 options
     * @param string $key     能力键名
     * @return bool
     */
    public static function audienceAllows(array $options, $key)
    {
        $audience = self::audience($options, $key);
        if ($audience === self::AUDIENCE_GUEST) {
            return true;
        }
        if (!function_exists('member_is_logged_in') || !member_is_logged_in()) {
            return false;
        }
        if ($audience === self::AUDIENCE_MEMBER) {
            return true;
        }
        $roles = self::audienceRoles($options, $key);
        if ($roles === []) {
            return true; // 选了「仅指定角色」但未勾选具体角色：按任意登录会员处理
        }
        return in_array(self::visitorRoleId(), $roles, true);
    }

    /**
     * 主体维度不放行时的提示文案（区分未登录与角色不符）
     * @param array  $options
     * @param string $key
     * @return string
     */
    public static function audienceDenyMessage(array $options, $key)
    {
        if (self::audience($options, $key) === self::AUDIENCE_ROLE) {
            $loggedIn = function_exists('member_is_logged_in') && member_is_logged_in();
            if ($loggedIn) {
                return '您的会员角色暂无此权限';
            }
        }
        return '该操作需要登录后使用，请先登录';
    }

    /**
     * 是否限定为「仅登录会员」
     * @param array  $options
     * @param string $key
     * @return bool
     */
    public static function isMemberOnly(array $options, $key)
    {
        return self::audience($options, $key) === self::AUDIENCE_MEMBER;
    }

    /** @return array 主体维度选项：值 => 显示名 */
    public static function audienceLabels()
    {
        return [
            self::AUDIENCE_GUEST  => '游客与会员均可',
            self::AUDIENCE_MEMBER => '仅登录会员',
            self::AUDIENCE_ROLE   => '仅指定会员角色',
        ];
    }

    /**
     * 栏目「仅会员可读」判定
     *
     * 生效域为栏目层，不影响列表、搜索、标签与站点地图的收录口径，只限制详情页正文：
     * 未登录访客不返回正文，由详情页提示登录（静态页走骨架 + 前端二次校验注入）。
     *
     * @param array|int|null $category 栏目数据行或栏目 ID
     * @return bool
     */
    public static function categoryMemberRead($category)
    {
        $column = ModelSchema::CATEGORY_MEMBER_READ_COLUMN;
        if (is_array($category)) {
            return !empty($category[$column]);
        }
        $categoryId = (int)$category;
        if ($categoryId <= 0) {
            return false;
        }
        try {
            $db = Database::getInstance();
        } catch (\Throwable $e) {
            return false;
        }
        try {
            $row = $db->fetch(
                'SELECT ' . $column . ' FROM ' . $db->table('categories') . ' WHERE id = ?',
                [$categoryId]
            );
        } catch (\Throwable $e) {
            return false;
        }
        return is_array($row) && !empty($row[$column]);
    }

    /**
     * 读取栏目数据行（请求内缓存，避免逐条内容重复查库）
     * @param array|int|null $category 栏目数据行或栏目 ID
     * @return array|null
     */
    public static function categoryRow($category)
    {
        if (is_array($category)) {
            return $category;
        }
        $categoryId = (int)$category;
        if ($categoryId <= 0) {
            return null;
        }
        static $cache = [];
        if (array_key_exists($categoryId, $cache)) {
            return $cache[$categoryId];
        }
        try {
            $db  = Database::getInstance();
            $row = $db->fetch('SELECT * FROM ' . $db->table('categories') . ' WHERE id = ?', [$categoryId]);
        } catch (\Throwable $e) {
            $row = null;
        }
        $cache[$categoryId] = is_array($row) ? $row : null;
        return $cache[$categoryId];
    }

    /**
     * 栏目人群角色白名单
     *
     * 列值为逗号分隔的角色 ID；空值表示「任意登录会员」；列不存在（旧库）时同样按空处理。
     *
     * @param array|int|null $category 栏目数据行或栏目 ID
     * @return int[]
     */
    public static function categoryRoles($category)
    {
        $row = self::categoryRow($category);
        if (!is_array($row)) {
            return [];
        }
        $column = ModelSchema::CATEGORY_ROLES_COLUMN;
        if (!isset($row[$column])) {
            return [];
        }
        $raw = trim((string)$row[$column]);
        if ($raw === '') {
            return [];
        }
        $out = [];
        foreach (explode(',', $raw) as $rid) {
            $rid = (int)trim($rid);
            if ($rid > 0 && !in_array($rid, $out, true)) {
                $out[] = $rid;
            }
        }
        return $out;
    }

    /**
     * 栏目人群是否放行当前访客（未登录一律不放行；白名单为空 = 任意登录会员）
     * @param array|int|null $category 栏目数据行或栏目 ID
     * @return bool
     */
    public static function categoryAllowsVisitor($category)
    {
        return self::rolesAllowVisitor(self::categoryRoles($category));
    }

    /**
     * 栏目「仅会员可读」对当前访客是否构成限制
     *
     * 与 categoryMemberRead() 的区别：后者是栏目开关本身，本方法把访客身份一并算进来——
     * 开关开启且访客不满足栏目人群（未登录，或已登录但角色不在白名单）时为 true。
     *
     * @param array|int|null $category 栏目数据行或栏目 ID
     * @return bool
     */
    public static function categoryReadLimited($category)
    {
        if (!self::categoryMemberRead($category)) {
            return false;
        }
        return !self::categoryAllowsVisitor($category);
    }

    /**
     * 栏目的受限字段策略取值：inherit / on / off（缺列或非法值一律按 inherit）
     * @param array|int|null $category 栏目数据行或栏目 ID
     * @return string
     */
    public static function categoryRestrictMode($category)
    {
        $row    = self::categoryRow($category);
        $column = ModelSchema::CATEGORY_RESTRICT_COLUMN;
        $mode   = (is_array($row) && isset($row[$column])) ? strtolower(trim((string)$row[$column])) : '';
        $valid  = [
            self::CATEGORY_RESTRICT_INHERIT,
            self::CATEGORY_RESTRICT_ON,
            self::CATEGORY_RESTRICT_OFF,
        ];
        return in_array($mode, $valid, true) ? $mode : self::CATEGORY_RESTRICT_INHERIT;
    }

    /**
     * 栏目是否启用「会员受限字段」保护
     *
     * off → 本栏目强制关闭；on → 本栏目强制启用；inherit（或缺列）→ 跟随模型是否声明受限字段。
     * on 且模型未声明任何受限字段时，消费点按「整篇正文受限」处理。
     *
     * @param array|int|null $category     栏目数据行或栏目 ID
     * @param array          $modelOptions 模型 options
     * @return bool
     */
    public static function categoryRestrictEnabled($category, array $modelOptions)
    {
        $mode = self::categoryRestrictMode($category);
        if ($mode === self::CATEGORY_RESTRICT_OFF) {
            return false;
        }
        if ($mode === self::CATEGORY_RESTRICT_ON) {
            return true;
        }
        return self::hasRestricted($modelOptions);
    }

    /**
     * 文章是否对当前访客受限（记录级 member_only 恒生效；栏目层按开关与人群判定）
     *
     * @param array      $article  文章数据行
     * @param array|null $category 所属栏目数据行
     * @return bool
     */
    public static function articleRestricted(array $article, $category = null)
    {
        if (!empty($article['member_only'])) {
            return true;
        }
        if ($category === null) {
            $category = (int)($article['category_id'] ?? 0);
        }
        return self::categoryReadLimited($category);
    }

    /**
     * 会员受限字段清单（模型层声明的逐字段受限集合）
     *
     * 声明即启用：清单为空表示该模型不做字段级会员限制（行为与改造前一致）。
     * 字段名一律过滤为合法标识符，避免脏数据进入渲染链路。
     *
     * @param array $options 模型 options
     * @return string[] 字段名数组
     */
    public static function restrictedFields(array $options)
    {
        if (!isset($options[self::OPTION_RESTRICTED_FIELDS]) || !is_array($options[self::OPTION_RESTRICTED_FIELDS])) {
            return [];
        }
        $out = [];
        foreach ($options[self::OPTION_RESTRICTED_FIELDS] as $name) {
            $name = (string)$name;
            if ($name !== '' && preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name)) {
                $out[] = $name;
            }
        }
        return array_values(array_unique($out));
    }

    /**
     * 模型是否声明了会员受限字段
     * @param array $options 模型 options
     * @return bool
     */
    public static function hasRestricted(array $options)
    {
        return self::restrictedFields($options) !== [];
    }
}