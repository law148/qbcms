<?php
/**
 * ModelSchema - 动态内容模型 / 字段引擎的双库表结构定义（唯一定义源）
 *
 * 职责：
 *   1. 以同一份表定义驱动三处产出，避免结构发散：
 *        a. 全新安装：install/index.php 的 getTableSQL()（手写 SQL，与本定义结构一致）；
 *        b. 离线脚本：install.sql（SQLite）/ install.mysql.sql（MySQL），由 DDL::writeInstallFiles() 生成；
 *        c. 运行期补齐：ModelRegistry 启动时调用 ensure()，对既有站点幂等补表、补列、补索引。
 *   2. 只增表、只增列：绝不删除或改写既有列（categories 仅追加 model 列，默认 article）。
 *   3. 字段类型只使用 Manifest::FIELD_TYPES 的可移植集合，不含 ENUM / SET / MySQL 专有 JSON。
 *
 * 依赖：qbcms\Core\Db\DDL（双库 DDL 工具）、qbcms\Core\Manifest（类型白名单与标识符规则）。
 *
 * @package qbcms\Core\Db
 */
namespace qbcms\Core\Db;

class ModelSchema
{
    /** 模型定义表（不含前缀） */
    const TABLE_MODELS = 'models';

    /** 模型字段定义表（不含前缀） */
    const TABLE_MODEL_FIELDS = 'model_fields';

    /** 栏目表上的模型归属列 */
    const CATEGORY_MODEL_COLUMN = 'model';

    /** 栏目模型归属列的默认值（既有站点与既有栏目一律视为文章模型） */
    const DEFAULT_CATEGORY_MODEL = 'article';

    /** 栏目表上的前台显示开关列 */
    const CATEGORY_VISIBLE_COLUMN = 'is_visible';

    /** 栏目显示开关的默认值（1=显示） */
    const DEFAULT_CATEGORY_VISIBLE = 1;

    /**
     * 栏目表上的「仅会员可读」开关列
     *
     * 生效域为栏目层：开启后该栏目下文章的详情正文仅登录会员可见（未登录物理清空正文），
     * 列表、搜索、标签与站点地图的收录口径不受影响，仍照常展示标题与摘要。
     */
    const CATEGORY_MEMBER_READ_COLUMN = 'member_read';

    /** 栏目「仅会员可读」开关的默认值（0=公开） */
    const DEFAULT_CATEGORY_MEMBER_READ = 0;

    /**
     * 栏目表上的「允许会员投稿」开关列
     *
     * 与模型级「允许前台投稿」共同决定会员能否向该栏目投稿：
     * 只有「栏目开启 && 模型开启 && 会员被授权该栏目」三者同时成立，栏目才会出现在会员投稿下拉中。
     * 默认 0（不开放）；存量站点由迁移脚本把文章模型栏目置为 1，保持既有投稿行为不变。
     */
    const CATEGORY_POST_COLUMN = 'member_post';

    /** 栏目「允许会员投稿」开关的默认值（0=不开放） */
    const DEFAULT_CATEGORY_POST = 0;

    /**
     * 栏目表上的人群角色白名单列
     *
     * 逗号分隔的会员角色 ID；空值表示「任意登录会员」。
     * 同时服务于栏目「仅会员可读」与栏目受限字段策略：白名单外的会员与游客一视同仁。
     */
    const CATEGORY_ROLES_COLUMN = 'member_roles';

    /**
     * 栏目表上的受限字段策略列
     *
     * 取值 inherit（跟随模型声明，默认）/ on（本栏目强制启用）/ off（本栏目强制关闭）。
     */
    const CATEGORY_RESTRICT_COLUMN = 'member_restrict';

    /** 栏目受限字段策略列的默认值（跟随模型声明） */
    const DEFAULT_CATEGORY_RESTRICT = 'inherit';

    /** 留言分类表（不含前缀） */
    const TABLE_GUESTBOOK_CATEGORY = 'guestbook_category';

    /**
     * 留言分类表上的「仅登录会员可留言」开关列
     *
     * 生效域为分类层：开启后该分类只接受已登录会员提交的留言（受理端拦截，覆盖游客），
     * 与会员角色权限（guestbook）是「与」关系；关闭时游客与会员均可留言。
     */
    const GUESTBOOK_CATEGORY_MEMBER_ONLY_COLUMN = 'member_only';

    /** 留言分类会员开关的默认值（0=游客与会员均可留言） */
    const DEFAULT_GUESTBOOK_CATEGORY_MEMBER_ONLY = 0;

    /** 动态内容表上的栏目归属列 */
    const CONTENT_CATEGORY_COLUMN = 'category_id';

    /** 动态内容表栏目归属列的默认值（0=未归属栏目） */
    const DEFAULT_CONTENT_CATEGORY = 0;

    /** 互动表（评论/点赞/收藏）上的目标类型列（多态互动：article / model / topic / guestbook） */
    const INTERACTION_TARGET_COLUMN = 'target_type';

    /** 互动表目标类型的默认值（既有数据一律视为文章，保持零回归） */
    const DEFAULT_INTERACTION_TARGET = 'article';

    /**
     * 互动表（评论/点赞/收藏）上的目标模型标识列
     *
     * 仅当目标类型为 model 时有值（如 product），其余类型一律空串。
     * 目标类型只说明「是某个自定义模型的内容」，无法区分是哪个模型；不同模型的记录 ID
     * 会重号，故必须再记一列模型标识，才能把互动记录唯一归属到具体模型。
     */
    const INTERACTION_TARGET_KEY_COLUMN = 'target_key';

    /** 互动表目标模型标识的默认值（空串 = 非模型目标，或迁移前的历史行） */
    const DEFAULT_INTERACTION_TARGET_KEY = '';

    /** 留言表（不含前缀） */
    const TABLE_GUESTBOOK = 'guestbook';

    /** 留言表上的「最后修改时间」列（与 reply_time「首次回复时间」语义分离） */
    const GUESTBOOK_REPLY_UPDATE_COLUMN = 'reply_update_time';

    /** 收藏表（不含前缀） */
    const TABLE_ARTICLE_FAVORITES = 'article_favorites';

    /** 收藏表唯一索引名（约束「同一会员 + 同一目标 ID + 同一目标类型」唯一） */
    const FAVORITE_UNIQUE_INDEX = 'fav_unique';

    /** 评论表（不含前缀） */
    const TABLE_COMMENTS = 'comments';

    /** 评论表上的管理员回复正文列 */
    const COMMENT_REPLY_COLUMN = 'reply';

    /** 评论表上的「首次回复时间」列（时效判定基准，仅首次回复时写入） */
    const COMMENT_REPLY_TIME_COLUMN = 'reply_time';

    /** 评论表上的「最后修改时间」列（每次保存回复都刷新） */
    const COMMENT_REPLY_UPDATE_COLUMN = 'reply_update_time';

    /** 评论表上的「回复管理员」列 */
    const COMMENT_REPLY_ADMIN_COLUMN = 'reply_admin';

    /** 参与多态改造的互动表清单（不含前缀） */
    public static function interactionTables()
    {
        return ['comments', 'article_likes', 'article_favorites'];
    }

    /**
     * 收藏表唯一索引的目标列集合（多态互动改造后：会员 + 目标 ID + 目标类型）
     * @return array
     */
    public static function favoriteUniqueColumns()
    {
        return ['member_id', 'article_id', self::INTERACTION_TARGET_COLUMN, self::INTERACTION_TARGET_KEY_COLUMN];
    }

    /**
     * 收藏表唯一索引的历史列集合清单（迁移时逐类删除过窄索引）
     *
     * 依次为：多态改造前（会员 + 文章 ID）、加入目标类型后（会员 + 目标 ID + 目标类型）。
     * 后者在引入「目标模型标识」后过窄：不同模型可能共用同一条记录 ID，
     * 若不扩列，product#2 与 job#2 对同一会员会被视作同一条收藏（串号）。
     *
     * @return array
     */
    public static function supersededFavoriteUniqueColumns()
    {
        return [
            self::legacyFavoriteUniqueColumns(),
            ['member_id', 'article_id', self::INTERACTION_TARGET_COLUMN],
        ];
    }

    /**
     * 收藏表唯一索引的历史列集合（多态改造前：会员 + 文章 ID）
     * @return array
     */
    public static function legacyFavoriteUniqueColumns()
    {
        return ['member_id', 'article_id'];
    }

    /**
     * 结构修订号：凡变更 ensure() 的补表/补列范围时递增。
     * 注册中心缓存带此值校验，修订号变化即让旧缓存失效并重新触发 ensure() 自愈。
     */
    const SCHEMA_REVISION = 10;

    /**
     * 返回全部表定义（供 DDL::writeInstallFiles() 生成安装脚本）
     * @return array
     */
    public static function tables()
    {
        return [self::modelsTable(), self::modelFieldsTable()];
    }

    /**
     * qbcms_models 表定义
     * @return array ['table'=>..,'columns'=>..,'options'=>..]
     */
    public static function modelsTable()
    {
        return [
            'table' => self::TABLE_MODELS,
            'columns' => [
                'id'          => ['type' => 'int',  'auto_increment' => true],
                'name'        => ['type' => 'text', 'length' => 32,  'nullable' => false],
                'title'       => ['type' => 'text', 'length' => 100, 'nullable' => false, 'default' => ''],
                'table_name'  => ['type' => 'text', 'length' => 64,  'nullable' => false, 'default' => ''],
                'is_system'   => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'description' => ['type' => 'text', 'length' => 500, 'nullable' => false, 'default' => ''],
                // TEXT 系列在 MySQL 8.0.13 之前不允许 DEFAULT，故不加默认值，避免跨版本不可执行
                'options'     => ['type' => 'textarea', 'nullable' => false],
                'status'      => ['type' => 'int',  'nullable' => false, 'default' => 1],
                'sort_order'  => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'create_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'update_time' => ['type' => 'int',  'nullable' => false, 'default' => 0],
            ],
            'options' => [
                'primary_key' => 'id',
                'keys' => [
                    ['columns' => ['name'], 'unique' => true,  'name' => 'models_ukey_name'],
                    ['columns' => ['status', 'sort_order'], 'unique' => false, 'name' => 'models_status_idx'],
                ],
            ],
        ];
    }

    /**
     * qbcms_model_fields 表定义
     * @return array
     */
    public static function modelFieldsTable()
    {
        return [
            'table' => self::TABLE_MODEL_FIELDS,
            'columns' => [
                'id'            => ['type' => 'int',  'auto_increment' => true],
                'model_id'      => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'name'          => ['type' => 'text', 'length' => 64,  'nullable' => false],
                'title'         => ['type' => 'text', 'length' => 100, 'nullable' => false, 'default' => ''],
                'type'          => ['type' => 'text', 'length' => 32,  'nullable' => false, 'default' => 'text'],
                'length'        => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'required'      => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'index_type'    => ['type' => 'text', 'length' => 10,  'nullable' => false, 'default' => ''],
                'default_value' => ['type' => 'textarea', 'nullable' => true, 'default' => null],
                // TEXT 系列在 MySQL 8.0.13 之前不允许 DEFAULT，故不加默认值，避免跨版本不可执行
                'options'       => ['type' => 'textarea', 'nullable' => false],
                'sort_order'    => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'searchable'    => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // locked=1 表示系统内置字段：不可删除、不可改字段名与类型（显示名/必填/可搜索/默认值/排序仍可改）
                'locked'        => ['type' => 'int',  'nullable' => false, 'default' => 0],
                // label_locked=1 表示连显示名也不可改（如文章模型的 title / content，前台模板按字段名硬编码调用）
                'label_locked'  => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'status'        => ['type' => 'int',  'nullable' => false, 'default' => 1],
                'create_time'   => ['type' => 'int',  'nullable' => false, 'default' => 0],
                'update_time'   => ['type' => 'int',  'nullable' => false, 'default' => 0],
            ],
            'options' => [
                'primary_key' => 'id',
                'keys' => [
                    ['columns' => ['model_id', 'name'], 'unique' => true,  'name' => 'model_fields_ukey'],
                    ['columns' => ['model_id', 'sort_order'], 'unique' => false, 'name' => 'model_fields_sort_idx'],
                ],
            ],
        ];
    }

    /**
     * categories 表追加的 model 列定义（只增列）
     * @return array
     */
    public static function categoryModelColumn()
    {
        return [
            'type'     => 'text',
            'length'   => 32,
            'nullable' => false,
            'default'  => self::DEFAULT_CATEGORY_MODEL,
        ];
    }

    /**
     * categories 表追加的 is_visible 列定义（只增列）
     * @return array
     */
    public static function categoryVisibleColumn()
    {
        return [
            'type'     => 'int',
            'nullable' => false,
            'default'  => self::DEFAULT_CATEGORY_VISIBLE,
        ];
    }

    /**
     * categories 表追加的 member_read 列定义（只增列）
     *
     * 与 is_visible 同构的布尔开关，走 NOT NULL DEFAULT 0；既有站点由 ensure() 幂等补齐。
     *
     * @return array
     */
    public static function categoryMemberReadColumn()
    {
        return [
            'type'     => 'int',
            'nullable' => false,
            'default'  => self::DEFAULT_CATEGORY_MEMBER_READ,
        ];
    }

    /**
     * categories 表追加的 member_post 列定义（只增列）
     *
     * 与 member_read 同构的布尔开关，走 NOT NULL DEFAULT 0（不开放）；既有站点由 ensure() 幂等补齐，
     * 存量文章模型栏目由迁移脚本置 1，保持升级前的投稿行为不变。
     *
     * @return array
     */
    public static function categoryPostColumn()
    {
        return [
            'type'     => 'int',
            'nullable' => false,
            'default'  => self::DEFAULT_CATEGORY_POST,
        ];
    }

    /**
     * guestbook_category 表追加的 member_only 列定义（只增列）
     *
     * 与 categories.member_read 同构的布尔开关，走 NOT NULL DEFAULT 0；既有站点由 ensure() 幂等补齐。
     *
     * @return array
     */
    public static function guestbookCategoryMemberOnlyColumn()
    {
        return [
            'type'     => 'int',
            'nullable' => false,
            'default'  => self::DEFAULT_GUESTBOOK_CATEGORY_MEMBER_ONLY,
        ];
    }

    /**
     * categories 表追加的 member_roles 列定义（只增列）
     *
     * 逗号分隔的角色 ID 文本，NOT NULL DEFAULT ''（空 = 任意登录会员）；既有站点由 ensure() 幂等补齐。
     *
     * @return array
     */
    public static function categoryRolesColumn()
    {
        return [
            'type'     => 'text',
            'length'   => 200,
            'nullable' => false,
            'default'  => '',
        ];
    }

    /**
     * categories 表追加的 member_restrict 列定义（只增列）
     *
     * 受限字段策略文本（inherit / on / off），NOT NULL DEFAULT 'inherit'，既有站点行为不变。
     *
     * @return array
     */
    public static function categoryRestrictColumn()
    {
        return [
            'type'     => 'text',
            'length'   => 10,
            'nullable' => false,
            'default'  => self::DEFAULT_CATEGORY_RESTRICT,
        ];
    }

    /**
     * 动态内容表追加的 category_id 列定义（只增列；0 = 未归属栏目）
     * @return array
     */
    public static function contentCategoryColumn()
    {
        return [
            'type'     => 'int',
            'nullable' => false,
            'default'  => self::DEFAULT_CONTENT_CATEGORY,
        ];
    }

    /**
     * 互动表追加的 target_key 列定义（只增列；默认空串，兼容既有数据）
     *
     * 目标模型标识，仅在目标类型为 model 时有值。
     * 历史 target_type='model' 的行不回填（缺少模型归属、按 id 猜测会串号），保持空串即「不可解析」。
     *
     * @return array
     */
    public static function interactionTargetKeyColumn()
    {
        return [
            'type'     => 'text',
            'length'   => 64,
            'nullable' => false,
            'default'  => self::DEFAULT_INTERACTION_TARGET_KEY,
        ];
    }

    /**
     * 互动表追加的 target_type 列定义（只增列；默认 article，兼容既有数据）
     *
     * 定案：VARCHAR(20) NOT NULL DEFAULT '' —— DDL::defaultLiteral() 对空串渲染为 ''，
     * SQLite（TEXT DEFAULT ''）与 MySQL 均合法。既有行回填 'article' 在 ensure() 内完成。
     *
     * @return array
     */
    public static function interactionTargetColumn()
    {
        return [
            'type'     => 'text',
            'length'   => 20,
            'nullable' => false,
            'default'  => '',
        ];
    }

    /**
     * 留言表追加的 reply_update_time 列定义（只增列；默认 0，兼容既有数据）
     *
     * 语义分离：reply_time 仅记录「首次回复时间」，作为回复时效的判定基准；
     * reply_update_time 记录「最后修改时间」，每次保存回复都刷新。
     * 既有行回填 reply_update_time = reply_time 在 ensure() 内完成。
     *
     * @return array
     */
    public static function guestbookReplyUpdateColumn()
    {
        return [
            'type'     => 'int',
            'nullable' => false,
            'default'  => 0,
        ];
    }

    /**
     * 评论表追加的回复相关列定义（只增列；无回复时正文为空）
     *
     * 四列语义与留言表 guestbook 保持一致（同一套后台回复交互）：
     *   reply              回复正文（TEXT；MySQL 8.0.13 之前不允许 TEXT 带 DEFAULT，故不加默认值）
     *   reply_time         首次回复时间（时效判定基准，仅首次回复时写入，此后修改不再改动）
     *   reply_update_time  最后修改时间（每次保存回复都刷新，与 reply_time 互不覆盖）
     *   reply_admin        回复管理员账号名
     *
     * @return array 列名 => 列定义
     */
    public static function commentReplyColumns()
    {
        return [
            self::COMMENT_REPLY_COLUMN => [
                'type'     => 'textarea',
                'nullable' => true,
            ],
            self::COMMENT_REPLY_TIME_COLUMN => [
                'type'     => 'int',
                'nullable' => false,
                'default'  => 0,
            ],
            self::COMMENT_REPLY_UPDATE_COLUMN => [
                'type'     => 'int',
                'nullable' => false,
                'default'  => 0,
            ],
            self::COMMENT_REPLY_ADMIN_COLUMN => [
                'type'     => 'text',
                'length'   => 255,
                'nullable' => false,
                'default'  => '',
            ],
        ];
    }

    /**
     * 索引清单：[表名, 列, 是否唯一, 索引名]
     *
     * 说明：MySQL 建表时会把同一批键内联（见各表 options.keys），createIndex() 因
     * indexExists() 预检一致会幂等跳过；SQLite 建表时不内联，由此清单显式建索引。
     *
     * @return array
     */
    public static function indexes()
    {
        return [
            [self::TABLE_MODELS, ['name'], true, 'models_ukey_name'],
            [self::TABLE_MODELS, ['status', 'sort_order'], false, 'models_status_idx'],
            [self::TABLE_MODEL_FIELDS, ['model_id', 'name'], true, 'model_fields_ukey'],
            [self::TABLE_MODEL_FIELDS, ['model_id', 'sort_order'], false, 'model_fields_sort_idx'],
        ];
    }

    /**
     * 幂等补齐表结构（建表 / 补列 / 建索引），供既有站点运行期自愈使用。
     *
     * 返回：
     *   created  string[]  本次新建的表
     *   skipped  string[]  已存在的表
     *   added    string[]  本次新增的列（形如 models.locked、categories.model）
     *   indexes  string[]  本次新建的索引名
     *
     * @param DDL|null $ddl
     * @return array
     */
    public static function ensure($ddl = null)
    {
        $ddl = $ddl ?: new DDL();
        $result = ['created' => [], 'skipped' => [], 'added' => [], 'indexes' => [], 'dropped' => []];

        foreach (self::tables() as $def) {
            if ($ddl->createTable($def['table'], $def['columns'], $def['options'])) {
                $result['created'][] = $def['table'];
                continue;
            }
            $result['skipped'][] = $def['table'];

            // 只增列：既有站点缺列时按当前定义幂等补齐（跳过主键 / 自增列，绝不改列）
            // DDL::addColumn() 内部先 hasColumn()，重复调用安全。
            // 安全阈值：NOT NULL 且无默认值的列无法对已有数据的表安全追加（SQLite 会拒绝），
            // 故仅补「可空」或「带默认值」的列；本引擎新增列（locked / label_locked）均带默认值。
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
        }

        // 只增列：categories.model（默认 article）；既有站点首次升级到此版本时补齐
        if ($ddl->hasTable('categories') && !$ddl->hasColumn('categories', self::CATEGORY_MODEL_COLUMN)) {
            $ddl->addColumn('categories', self::CATEGORY_MODEL_COLUMN, self::categoryModelColumn());
            $result['added'][] = 'categories.' . self::CATEGORY_MODEL_COLUMN;
        }

        // 只增列：categories.is_visible（默认 1=显示）；点亮既有前台的显示/隐藏与批量操作
        if ($ddl->hasTable('categories') && !$ddl->hasColumn('categories', self::CATEGORY_VISIBLE_COLUMN)) {
            $ddl->addColumn('categories', self::CATEGORY_VISIBLE_COLUMN, self::categoryVisibleColumn());
            $result['added'][] = 'categories.' . self::CATEGORY_VISIBLE_COLUMN;
        }

        // 只增列：categories.member_read（默认 0=公开）；栏目级「仅会员可读」开关，
        // 只影响详情页正文，不改动列表、搜索、标签与站点地图的收录口径。
        if ($ddl->hasTable('categories') && !$ddl->hasColumn('categories', self::CATEGORY_MEMBER_READ_COLUMN)) {
            $ddl->addColumn('categories', self::CATEGORY_MEMBER_READ_COLUMN, self::categoryMemberReadColumn());
            $result['added'][] = 'categories.' . self::CATEGORY_MEMBER_READ_COLUMN;
        }

        // 只增列：categories.member_post（默认 0=不开放）；栏目级「允许会员投稿」开关，
        // 与模型级「允许前台投稿」共同决定会员投稿下拉里是否出现该栏目。
        if ($ddl->hasTable('categories') && !$ddl->hasColumn('categories', self::CATEGORY_POST_COLUMN)) {
            $ddl->addColumn('categories', self::CATEGORY_POST_COLUMN, self::categoryPostColumn());
            $result['added'][] = 'categories.' . self::CATEGORY_POST_COLUMN;
        }

        // 只增列：categories.member_roles（栏目人群角色白名单，逗号分隔角色 ID；空 = 任意登录会员）
        if ($ddl->hasTable('categories') && !$ddl->hasColumn('categories', self::CATEGORY_ROLES_COLUMN)) {
            $ddl->addColumn('categories', self::CATEGORY_ROLES_COLUMN, self::categoryRolesColumn());
            $result['added'][] = 'categories.' . self::CATEGORY_ROLES_COLUMN;
        }

        // 只增列：categories.member_restrict（受限字段策略 inherit/on/off，默认 inherit=跟随模型声明）
        if ($ddl->hasTable('categories') && !$ddl->hasColumn('categories', self::CATEGORY_RESTRICT_COLUMN)) {
            $ddl->addColumn('categories', self::CATEGORY_RESTRICT_COLUMN, self::categoryRestrictColumn());
            $result['added'][] = 'categories.' . self::CATEGORY_RESTRICT_COLUMN;
        }

        // 只增列：guestbook_category.member_only（默认 0=游客与会员均可留言）；
        // 留言分类级「仅登录会员可留言」开关，受理端拦截，覆盖游客。
        if ($ddl->hasTable(self::TABLE_GUESTBOOK_CATEGORY)
            && !$ddl->hasColumn(self::TABLE_GUESTBOOK_CATEGORY, self::GUESTBOOK_CATEGORY_MEMBER_ONLY_COLUMN)) {
            $ddl->addColumn(
                self::TABLE_GUESTBOOK_CATEGORY,
                self::GUESTBOOK_CATEGORY_MEMBER_ONLY_COLUMN,
                self::guestbookCategoryMemberOnlyColumn()
            );
            $result['added'][] = self::TABLE_GUESTBOOK_CATEGORY . '.' . self::GUESTBOOK_CATEGORY_MEMBER_ONLY_COLUMN;
        }

        // 只增列：互动表补 target_type（多态互动：article/model/topic/guestbook）
        // 既有行回填 'article'，保持历史查询口径不变（零回归）。
        foreach (self::interactionTables() as $table) {
            if (!$ddl->hasTable($table) || $ddl->hasColumn($table, self::INTERACTION_TARGET_COLUMN)) {
                continue;
            }
            $ddl->addColumn($table, self::INTERACTION_TARGET_COLUMN, self::interactionTargetColumn());
            $result['added'][] = $table . '.' . self::INTERACTION_TARGET_COLUMN;
            try {
                $db = \qbcms\Core\Database::getInstance();
                $db->exec(
                    'UPDATE ' . $db->table($table) . ' SET ' . self::INTERACTION_TARGET_COLUMN . ' = ? WHERE ' . self::INTERACTION_TARGET_COLUMN . ' = ?',
                    [self::DEFAULT_INTERACTION_TARGET, '']
                );
            } catch (\Throwable $e) {
                // 回填失败不阻断自愈流程（查询侧以 target_type 为空视同 article 兜底）
            }
        }

        // 只增列：互动表补 target_key（目标模型标识，仅在 target_type = model 时有值）
        // 历史行一律留空（不回填、不猜测）：早于本列之前写入的 model 目标只知记录 ID，
        // 无法判断属于哪个模型，按 id 猜测会串号；留空即「不可解析」，由消费端按空值处理。
        foreach (self::interactionTables() as $table) {
            if (!$ddl->hasTable($table) || $ddl->hasColumn($table, self::INTERACTION_TARGET_KEY_COLUMN)) {
                continue;
            }
            $ddl->addColumn($table, self::INTERACTION_TARGET_KEY_COLUMN, self::interactionTargetKeyColumn());
            $result['added'][] = $table . '.' . self::INTERACTION_TARGET_KEY_COLUMN;
        }

        // 索引迁移：收藏表唯一索引由历史列集合（会员+文章 / 会员+目标ID+目标类型）
        // 修正为「会员+目标ID+目标类型+目标模型标识」；依赖上面的补列，故必须在其后执行。
        // DDL 侧只增列不删列，唯一途径为重建索引（删索引不删数据，不触及既有记录）。
        $favIndex = self::ensureFavoriteUniqueIndex($ddl);
        if ($favIndex !== null) {
            $result['indexes'][] = $favIndex;
        }

        // 只增列：留言表补 reply_update_time（「最后修改时间」）
        // 与 reply_time（「首次回复时间」，时效判定基准）语义分离；既有行回填 reply_time。
        if ($ddl->hasTable(self::TABLE_GUESTBOOK) && !$ddl->hasColumn(self::TABLE_GUESTBOOK, self::GUESTBOOK_REPLY_UPDATE_COLUMN)) {
            $ddl->addColumn(self::TABLE_GUESTBOOK, self::GUESTBOOK_REPLY_UPDATE_COLUMN, self::guestbookReplyUpdateColumn());
            $result['added'][] = self::TABLE_GUESTBOOK . '.' . self::GUESTBOOK_REPLY_UPDATE_COLUMN;
            try {
                $db = \qbcms\Core\Database::getInstance();
                $db->exec(
                    'UPDATE ' . $db->table(self::TABLE_GUESTBOOK) . ' SET ' . self::GUESTBOOK_REPLY_UPDATE_COLUMN . ' = reply_time WHERE ' . self::GUESTBOOK_REPLY_UPDATE_COLUMN . ' = 0'
                );
            } catch (\Throwable $e) {
                // 回填失败不阻断自愈流程（显示侧以 reply_time 兜底）
            }
        }

        // 只增列：评论表补管理员回复相关列（reply / reply_time / reply_update_time / reply_admin）
        // 与留言表同一套回复语义；既有行均为无回复状态（各列默认值即为该状态，无需回填）。
        if ($ddl->hasTable(self::TABLE_COMMENTS)) {
            foreach (self::commentReplyColumns() as $colName => $colDef) {
                if ($ddl->hasColumn(self::TABLE_COMMENTS, $colName)) {
                    continue;
                }
                $ddl->addColumn(self::TABLE_COMMENTS, $colName, $colDef);
                $result['added'][] = self::TABLE_COMMENTS . '.' . $colName;
            }
        }

        // 只增列：自定义内容模型表统一补 category_id（0=未归属栏目），让内容真正按栏目归属
        foreach (self::customContentTables($ddl) as $table) {
            if (!$ddl->hasTable($table) || $ddl->hasColumn($table, self::CONTENT_CATEGORY_COLUMN)) {
                continue;
            }
            $ddl->addColumn($table, self::CONTENT_CATEGORY_COLUMN, self::contentCategoryColumn());
            $result['added'][] = $table . '.' . self::CONTENT_CATEGORY_COLUMN;
        }

        foreach (self::indexes() as $idx) {
            list($table, $columns, $unique, $name) = $idx;
            if ($ddl->createIndex($table, $columns, $unique, $name)) {
                $result['indexes'][] = $name;
            }
        }

        // v1.11.0 去重：历史版本用不带前缀的索引名（models_ukey_name / model_fields_ukey），
        // 统一命名后带前缀索引与旧索引在同一张表上并存，造成写放大；
        // 带前缀索引已存在时删除无前缀的重复项（无重复则不动，幂等）。
        $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
        if ($prefix !== '') {
            foreach (self::indexes() as $idx) {
                list($table, , , $name) = $idx;
                if (strpos($name, $prefix) === 0) {
                    continue;
                }
                if ($ddl->indexExists($table, $prefix . $name) && $ddl->indexExists($table, $name)) {
                    if ($ddl->dropIndex($table, $name)) {
                        $result['dropped'][] = $name;
                    }
                }
            }
        }

        return $result;
    }

    /**
     * 保证收藏表的唯一索引按多态改造后的列集合建立（幂等）
     *
     * 必要性：唯一索引名固定（fav_unique），但既有站点上它可能仍是旧列集合
     * (member_id, article_id)，会让同一会员无法同时收藏不同 target_type 的同一目标 ID
     * （真实功能缺陷）。DDL 只增列不删列，无法靠补列修正，只能按列集合判断后重建。
     *
     * 判定不依赖索引名：扫描表上全部唯一索引的列集合，
     *   - 已存在任一列集合等于目标集合  → 视为就绪，不动（避免误删后重建造成重复索引）；
     *   - 存在列集合等于旧集合的索引     → 删除（破坏性最小：仅删掉过窄的旧唯一约束）；
     *   - 最后按目标集合创建 fav_unique（若同名索引尚存则 createIndex 内部幂等跳过）。
     *
     * 前置：目标类型列已补（无该列则直接跳过，由后续修订再补）。
     *
     * @param DDL $ddl
     * @return string|null 本次新建的索引名；无需变更时返回 null
     */
    private static function ensureFavoriteUniqueIndex(DDL $ddl)
    {
        $table = self::TABLE_ARTICLE_FAVORITES;
        if (!$ddl->hasTable($table) || !$ddl->hasColumn($table, self::INTERACTION_TARGET_COLUMN)) {
            return null;
        }
        $desired = self::favoriteUniqueColumns();
        $legacy  = self::supersededFavoriteUniqueColumns();

        $unique = $ddl->uniqueIndexes($table);

        // 已就绪：存在同列集合的唯一索引，不做任何改动
        foreach ($unique as $cols) {
            if ($cols === $desired) {
                return null;
            }
        }

        // 删除过窄的历史唯一索引（按列集合匹配，兼容索引名被改写的站点）
        foreach ($legacy as $oldCols) {
            foreach ($unique as $name => $cols) {
                if ($cols === $oldCols) {
                    $ddl->dropIndex($table, $name);
                }
            }
        }

        if ($ddl->createIndex($table, $desired, true, self::FAVORITE_UNIQUE_INDEX)) {
            return self::FAVORITE_UNIQUE_INDEX;
        }
        return null;
    }

    /**
     * 列出「自定义内容模型」对应的内容表（不含前缀）
     *
     * 数据来源：models 表 is_system = 0 的行（内置模型 article/page/topic 各有专属表，
     * 其中仅 article 参与栏目归属，故只处理自定义模型表）。
     * 过滤掉引擎自身表（models / model_fields），并仅保留当前库中真实存在的表。
     *
     * @param DDL $ddl
     * @return array 表名（不含前缀）
     */
    private static function customContentTables(DDL $ddl)
    {
        $out = [];
        try {
            $db = \qbcms\Core\Database::getInstance();
            $rows = $db->fetchAll(
                'SELECT table_name FROM ' . $db->table(self::TABLE_MODELS) . ' WHERE is_system = 0'
            );
            foreach ($rows as $row) {
                $t = isset($row['table_name']) ? trim((string)$row['table_name']) : '';
                if ($t === '' || $t === self::TABLE_MODELS || $t === self::TABLE_MODEL_FIELDS) {
                    continue;
                }
                if ($ddl->hasTable($t) && !in_array($t, $out, true)) {
                    $out[] = $t;
                }
            }
        } catch (\Throwable $e) {
            return [];
        }
        return $out;
    }

    /**
     * 生成双库安装脚本 SQL 文本（供离线产出 install.sql / install.mysql.sql 使用）
     *
     * 与 DDL::writeInstallFiles() 的差别：本方法使离线脚本与运行期结构完全一致，
     * 同时兼顾两套方言的可执行性：
     *   - SQLite：键不能内联（内联 UNIQUE 会生成 sqlite_autoindex_* 自动名，
     *     与显式索引名不一致），故在建表后追加 CREATE [UNIQUE] INDEX IF NOT EXISTS（幂等）；
     *   - MySQL：不支持 CREATE INDEX IF NOT EXISTS，故把键内联进
     *     CREATE TABLE IF NOT EXISTS，靠整表幂等保证重复执行安全。
     *
     * @param string      $dbType sqlite | mysql
     * @param string|null $prefix 表前缀占位符；默认 {PREFIX}
     * @return string
     */
    public static function installSql($dbType, $prefix = null)
    {
        $prefix = ($prefix === null) ? DDL::PREFIX_PLACEHOLDER : $prefix;
        $ddl = new DDL();
        $isMysql = (strtolower($dbType) === 'mysql');
        $q = $isMysql ? '`' : '"';

        $title = $isMysql ? 'MySQL' : 'SQLite';
        $sql = "-- QBCMS 动态内容模型 / 字段引擎 安装脚本（{$title} 版本）\n"
            . "-- 由 ModelSchema + DDL 生成；安装时 " . DDL::PREFIX_PLACEHOLDER . " 会替换为实际表前缀\n"
            . "-- 只增表、只增列：不删除也不改写既有表结构\n\n";

        foreach (self::tables() as $def) {
            $options = isset($def['options']) ? $def['options'] : [];
            $options['if_not_exists'] = true;
            // keys：MySQL 内联（createTableSql 仅对 mysql 生效）；SQLite 走下方显式索引
            $sql .= $ddl->createTableSql($def['table'], $def['columns'], $options, $dbType, $prefix) . ";\n\n";
        }

        if (!$isMysql) {
            foreach (self::indexes() as $idx) {
                list($table, $columns, $unique, $name) = $idx;
                $cols = implode(', ', array_map(function ($c) use ($q) {
                    return $q . $c . $q;
                }, $columns));
                $sql .= 'CREATE ' . ($unique ? 'UNIQUE ' : '') . 'INDEX IF NOT EXISTS ' . $q . $name . $q
                    . ' ON ' . $q . $prefix . $table . $q . ' (' . $cols . ");\n";
            }
        }

        return $sql;
    }

    /**
     * 写出 install.sql（SQLite）与 install.mysql.sql（MySQL）两个文件
     *
     * @param string $dir 目标目录
     * @return array ['sqlite'=>路径, 'mysql'=>路径]
     */
    public static function writeInstallFiles($dir)
    {
        $dir = rtrim(str_replace('\\', '/', $dir), '/');
        if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new \RuntimeException('无法创建目录: ' . $dir);
        }
        $p1 = $dir . '/install.sql';
        $p2 = $dir . '/install.mysql.sql';
        if (file_put_contents($p1, self::installSql('sqlite')) === false
            || file_put_contents($p2, self::installSql('mysql')) === false) {
            throw new \RuntimeException('写入安装脚本失败: ' . $dir);
        }
        return ['sqlite' => $p1, 'mysql' => $p2];
    }
}