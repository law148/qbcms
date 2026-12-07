<?php
/**
 * Manifest - QBCMS 清单（manifest）规范常量与校验器
 *
 * 本类是三处清单规范的唯一定义源（single source of truth）：
 *   - 插件清单：app/plugins/{name}/plugin.json     （type = plugin）
 *   - 主题清单：template/{name}/theme.json         （type = theme）
 *   - 模型清单：model/manifests/{name}.json        （type = model，供动态模型/字段引擎使用）
 *
 * 规范全文（字段含义、示例、版本约束、迁移说明）见源码发布包中的 docs/manifest-spec.md
 * （该文档仅供二次开发参考，随源码包提供，不包含在安装包内）。
 * 本类负责在运行时按同一份规范校验清单，供插件安装、主题切换、模型建表等场景复用。
 *
 * 设计约束：
 *   1. 仅依赖标准库（json / preg / version_compare），不引入外部依赖；
 *   2. 校验为纯函数，无副作用、不落盘、不写日志，可重复调用；
 *   3. 字段类型白名单及其到数据库列类型的映射集中在此定义，
 *      双库 DDL 工具类（app/Core/Db/DDL.php）直接引用，避免类型集合两处定义后发散。
 *
 * @package qbcms\Core
 */
namespace qbcms\Core;

class Manifest
{
    // ================================================================
    // 一、清单类型
    // ================================================================

    const TYPE_PLUGIN = 'plugin';
    const TYPE_THEME  = 'theme';
    const TYPE_MODEL  = 'model';

    /** 全部清单类型 */
    const TYPES = [self::TYPE_PLUGIN, self::TYPE_THEME, self::TYPE_MODEL];

    /** 类型 → 清单文件名 */
    const FILE_NAMES = [
        self::TYPE_PLUGIN => 'plugin.json',
        self::TYPE_THEME  => 'theme.json',
        self::TYPE_MODEL  => 'model.json',
    ];

    /** 类型 → 清单存放目录约定（相对 web/ 根；仅为约定，校验器不强制） */
    const DIR_HINTS = [
        self::TYPE_PLUGIN => 'app/plugins/{name}',
        self::TYPE_THEME  => 'template/{name}',
        self::TYPE_MODEL  => 'model/manifests',
    ];

    // ================================================================
    // 二、命名与版本规则
    // ================================================================

    /** 标识符（清单 name、目录名）：小写字母开头，允许小写字母/数字/下划线/连字符，最长 32
     *  （连字符用于插件等 slug 式命名，如 editor-tinymce；表名/字段名仍走 IDENTIFIER_PATTERN，不含连字符） */
    const NAME_PATTERN = '/^[a-z][a-z0-9_-]{0,31}$/';

    /** 表名、字段名：小写字母开头，允许小写字母/数字/下划线，最长 64 */
    const IDENTIFIER_PATTERN = '/^[a-z][a-z0-9_]{0,63}$/';

    /** 版本号：语义化 MAJOR.MINOR.PATCH */
    const VERSION_PATTERN = '/^\d+\.\d+\.\d+$/';

    /** 版本约束：允许 >= <= > < = 前缀，省略时等价于 >= */
    const CONSTRAINT_PATTERN = '/^(>=|<=|>|<|=)?\s*\d+\.\d+\.\d+$/';

    /** 保留名（不得作为清单 name 或模型 table 使用） */
    const RESERVED_NAMES = [
        'admin', 'app', 'cache', 'core', 'data', 'install', 'model',
        'plugins', 'qbcms', 'static', 'system', 'template', 'uploads',
    ];

    /**
     * 前台保留路径段（URL 一级段不得与系统路由冲突）
     *
     * 与 RESERVED_NAMES 用途不同：RESERVED_NAMES 面向清单 name / 数据表名，
     * 本清单面向前台 URL 一级段，由 Router 与「新建模型 / 新建栏目」的命名守卫共同引用，
     * 保证同一段名不会同时被系统路由与业务内容（模型访问路径、栏目别名）占用。
     */
    const RESERVED_SEGMENTS = [
        'admin', 'install', 'uploads', 'template', 'assets', 'captcha.php',
        'favicon.ico', 'topic', 'page', 'list', 'article', 'search',
        'member', 'guestbook', 'sitemap', 'tag', 'content',
    ];

    /** 主题 supports 允许值 */
    const THEME_SUPPORTS = ['responsive', 'dark', 'member', 'static_html', 'mobile'];

    /** 字段索引类型允许值 */
    const FIELD_INDEX_TYPES = ['', 'index', 'unique'];

    // ================================================================
    // 三、字段类型白名单 & 数据库列类型映射
    // ================================================================

    /**
     * 字段类型白名单（键即逻辑类型），并给出到 SQLite / MySQL 列类型的映射。
     *
     * 每条结构：
     *   sqlite     => SQLite 列类型
     *   mysql      => MySQL 列类型
     *   label      => 中文名（后台表单展示）
     *   input      => 表单控件类型（供表单引擎使用）
     *   validate   => 后端校验规则键
     *   has_length => 是否接受 length 选项（VARCHAR 类可自定义长度）
     */
    const FIELD_TYPES = [
        'text'     => ['sqlite' => 'VARCHAR(255)',    'mysql' => 'VARCHAR(255)',    'label' => '单行文本', 'input' => 'text',     'validate' => 'string',   'has_length' => true],
        'textarea' => ['sqlite' => 'TEXT',            'mysql' => 'TEXT',            'label' => '多行文本', 'input' => 'textarea', 'validate' => 'string',   'has_length' => false],
        'editor'   => ['sqlite' => 'TEXT',            'mysql' => 'TEXT',            'label' => '富文本',   'input' => 'editor',   'validate' => 'html',     'has_length' => false],
        'int'      => ['sqlite' => 'INTEGER',         'mysql' => 'INT',             'label' => '整数',     'input' => 'number',   'validate' => 'integer',  'has_length' => false],
        'bigint'   => ['sqlite' => 'INTEGER',         'mysql' => 'BIGINT',          'label' => '大整数',   'input' => 'number',   'validate' => 'integer',  'has_length' => false],
        'decimal'  => ['sqlite' => 'DECIMAL(12,2)',   'mysql' => 'DECIMAL(12,2)',   'label' => '小数',     'input' => 'number',   'validate' => 'numeric',  'has_length' => false],
        'bool'     => ['sqlite' => 'INTEGER',         'mysql' => 'TINYINT(1)',      'label' => '布尔',     'input' => 'switch',   'validate' => 'boolean',  'has_length' => false],
        'date'     => ['sqlite' => 'DATE',            'mysql' => 'DATE',            'label' => '日期',     'input' => 'date',     'validate' => 'date',     'has_length' => false],
        'datetime' => ['sqlite' => 'DATETIME',        'mysql' => 'DATETIME',        'label' => '日期时间', 'input' => 'datetime', 'validate' => 'datetime', 'has_length' => false],
        'time'     => ['sqlite' => 'TIME',            'mysql' => 'TIME',            'label' => '时间',     'input' => 'time',     'validate' => 'time',     'has_length' => false],
        'select'   => ['sqlite' => 'VARCHAR(255)',    'mysql' => 'VARCHAR(255)',    'label' => '下拉单选', 'input' => 'select',   'validate' => 'string',   'has_length' => true],
        'radio'    => ['sqlite' => 'VARCHAR(255)',    'mysql' => 'VARCHAR(255)',    'label' => '单选',     'input' => 'radio',    'validate' => 'string',   'has_length' => true],
        'checkbox' => ['sqlite' => 'TEXT',            'mysql' => 'TEXT',            'label' => '多选',     'input' => 'checkbox', 'validate' => 'array',    'has_length' => false],
        'image'    => ['sqlite' => 'VARCHAR(255)',    'mysql' => 'VARCHAR(255)',    'label' => '图片',     'input' => 'image',    'validate' => 'url',      'has_length' => true],
        'images'   => ['sqlite' => 'TEXT',            'mysql' => 'TEXT',            'label' => '图集(多图)', 'input' => 'images',   'validate' => 'string',   'has_length' => false],
        'file'     => ['sqlite' => 'VARCHAR(255)',    'mysql' => 'VARCHAR(255)',    'label' => '文件',     'input' => 'file',     'validate' => 'url',      'has_length' => true],
        'url'      => ['sqlite' => 'VARCHAR(255)',    'mysql' => 'VARCHAR(255)',    'label' => '链接',     'input' => 'url',      'validate' => 'url',      'has_length' => true],
        'email'    => ['sqlite' => 'VARCHAR(255)',    'mysql' => 'VARCHAR(255)',    'label' => '邮箱',     'input' => 'email',    'validate' => 'email',    'has_length' => true],
        'json'     => ['sqlite' => 'TEXT',            'mysql' => 'TEXT',            'label' => 'JSON',     'input' => 'json',     'validate' => 'json',     'has_length' => false],
    ];

    // ================================================================
    // 四、各类清单字段定义
    // ================================================================

    /**
     * 三类清单的字段定义。
     *
     * required：必填字段（非空）
     * optional：可选字段 → [type, default, ...]
     *   type：string / bool / array / object
     */
    const SCHEMA = [
        self::TYPE_PLUGIN => [
            'required' => ['name', 'title', 'version'],
            'optional' => [
                'type'        => ['type' => 'string', 'default' => 'plugin'],
                'description' => ['type' => 'string', 'default' => '', 'max' => 500],
                'author'      => ['type' => 'string', 'default' => '', 'max' => 64],
                'homepage'    => ['type' => 'string', 'default' => '', 'max' => 255],
                'url'         => ['type' => 'string', 'default' => '', 'max' => 255],
                'icon'        => ['type' => 'string', 'default' => '', 'max' => 32],
                'requires'    => ['type' => 'object', 'default' => []],
                'hooks'       => ['type' => 'object', 'default' => []],
                'tables'      => ['type' => 'array',  'default' => []],
                'permissions' => ['type' => 'array',  'default' => []],
                'admin_menus' => ['type' => 'array',  'default' => []],
                'models'      => ['type' => 'array',  'default' => []],
                'editors'     => ['type' => 'array',  'default' => []],
                // 上传目录声明：供文件库（UploadLibrary）判定目录归属与公开性
                'upload_dirs' => ['type' => 'array',  'default' => []],
                'has_config'  => ['type' => 'bool',   'default' => false],
            ],
        ],
        self::TYPE_THEME => [
            'required' => ['name', 'title', 'version'],
            'optional' => [
                'type'        => ['type' => 'string', 'default' => 'theme'],
                'description' => ['type' => 'string', 'default' => '', 'max' => 500],
                'author'      => ['type' => 'string', 'default' => '', 'max' => 64],
                'homepage'    => ['type' => 'string', 'default' => '', 'max' => 255],
                'parent'      => ['type' => 'string', 'default' => ''],
                'screenshot'  => ['type' => 'string', 'default' => '', 'max' => 255],
                'templates'   => ['type' => 'array',  'default' => []],
                'supports'    => ['type' => 'array',  'default' => []],
                'settings'    => ['type' => 'array',  'default' => []],
                'requires'    => ['type' => 'object', 'default' => []],
            ],
        ],
        self::TYPE_MODEL => [
            'required' => ['name', 'title', 'table', 'fields'],
            'optional' => [
                'type'        => ['type' => 'string', 'default' => 'model'],
                'version'     => ['type' => 'string', 'default' => '1.0.0'],
                'description' => ['type' => 'string', 'default' => '', 'max' => 500],
                'author'      => ['type' => 'string', 'default' => '', 'max' => 64],
                'options'     => ['type' => 'object', 'default' => []],
                'relations'   => ['type' => 'array',  'default' => []],
                'admin_menu'  => ['type' => 'object', 'default' => []],
            ],
        ],
    ];

    // ================================================================
    // 五、字段类型相关查询
    // ================================================================

    /**
     * 返回字段类型白名单（逻辑类型 → 定义）
     * @return array
     */
    public static function fieldTypes()
    {
        return self::FIELD_TYPES;
    }

    /**
     * 返回字段类型白名单键列表
     * @return string[]
     */
    public static function fieldTypeNames()
    {
        return array_keys(self::FIELD_TYPES);
    }

    /**
     * 是否为合法字段类型
     * @param string $type
     * @return bool
     */
    public static function isFieldType($type)
    {
        return is_string($type) && isset(self::FIELD_TYPES[$type]);
    }

    /**
     * 逻辑字段类型 + 数据库驱动 → 列类型
     * @param string $fieldType 逻辑类型（FIELD_TYPES 键）
     * @param string $dbType    sqlite | mysql
     * @return string|null 未收录时返回 null
     */
    public static function columnType($fieldType, $dbType)
    {
        if (!self::isFieldType($fieldType)) {
            return null;
        }
        $dbType = strtolower((string)$dbType);
        $map = self::FIELD_TYPES[$fieldType];
        return isset($map[$dbType]) ? $map[$dbType] : null;
    }

    /**
     * 返回完整映射表：字段类型 → [sqlite => 列类型, mysql => 列类型]
     * 供 DDL 工具类与文档生成使用
     * @return array
     */
    public static function typeMap()
    {
        $out = [];
        foreach (self::FIELD_TYPES as $type => $def) {
            $out[$type] = ['sqlite' => $def['sqlite'], 'mysql' => $def['mysql']];
        }
        return $out;
    }

    // ================================================================
    // 六、基本规则校验（供 validate* 复用）
    // ================================================================

    /**
     * 校验标识符（清单 name / 目录名）
     */
    public static function isValidName($value)
    {
        return is_string($value) && preg_match(self::NAME_PATTERN, $value) === 1;
    }

    /**
     * 校验表名 / 字段名
     */
    public static function isValidIdentifier($value)
    {
        return is_string($value) && preg_match(self::IDENTIFIER_PATTERN, $value) === 1
            && !in_array($value, self::RESERVED_NAMES, true);
    }

    /**
     * 校验版本号
     */
    public static function isValidVersion($value)
    {
        return is_string($value) && preg_match(self::VERSION_PATTERN, $value) === 1;
    }

    /**
     * 校验版本约束
     */
    public static function isValidConstraint($value)
    {
        return is_string($value) && preg_match(self::CONSTRAINT_PATTERN, $value) === 1;
    }

    /**
     * 判断版本是否满足约束（省略操作符时按 >= 处理）
     * @param string $version    实际版本，如 1.3.0
     * @param string $constraint 约束，如 ">=1.3.0"、"1.3.0"
     * @return bool
     */
    public static function satisfies($version, $constraint)
    {
        if (!self::isValidVersion($version) || !self::isValidConstraint($constraint)) {
            return false;
        }
        $constraint = trim($constraint);
        if (preg_match('/^(>=|<=|>|<|=)\s*(\d+\.\d+\.\d+)$/', $constraint, $m)) {
            return version_compare($version, $m[2], $m[1]);
        }
        return version_compare($version, $constraint, '>=');
    }

    /**
     * 根据清单文件名推断类型
     * @param string $fileName plugin.json / theme.json / model.json
     * @return string|null
     */
    public static function detectType($fileName)
    {
        $base = strtolower(basename((string)$fileName));
        foreach (self::FILE_NAMES as $type => $name) {
            if ($base === $name) {
                return $type;
            }
        }
        return null;
    }

    /**
     * 读取并校验清单文件
     * @param string      $file 清单文件绝对路径
     * @param string|null $type 期望类型；为 null 时按文件名推断
     * @return array ['valid'=>bool,'type'=>string|null,'errors'=>array,'normalized'=>array|null]
     */
    public static function load($file, $type = null)
    {
        if (!is_file($file)) {
            return self::result($type, ['清单文件不存在: ' . $file]);
        }
        $raw = @file_get_contents($file);
        if ($raw === false) {
            return self::result($type, ['无法读取清单文件']);
        }
        $data = json_decode($raw, true);
        if (!is_array($data)) {
            return self::result($type, ['JSON 解析失败: ' . json_last_error_msg()]);
        }
        if ($type === null) {
            $type = self::detectType($file);
            if ($type === null && isset($data['type']) && in_array($data['type'], self::TYPES, true)) {
                $type = $data['type'];
            }
        }
        if ($type === null || !isset(self::SCHEMA[$type])) {
            return self::result($type, ['无法确定清单类型（请使用 plugin.json / theme.json / model.json 命名）']);
        }
        return self::validate($data, $type);
    }

    // ================================================================
    // 七、校验入口
    // ================================================================

    /**
     * 按类型校验清单数据
     * @param array  $data
     * @param string $type plugin | theme | model
     * @return array ['valid'=>bool,'type'=>string,'errors'=>array,'normalized'=>array]
     */
    public static function validate(array $data, $type)
    {
        if (!isset(self::SCHEMA[$type])) {
            return self::result($type, ['未知清单类型: ' . $type]);
        }

        $errors = [];
        $schema = self::SCHEMA[$type];

        // 1. 必填字段
        foreach ($schema['required'] as $field) {
            if (!isset($data[$field]) || $data[$field] === '' || $data[$field] === null) {
                $errors[] = "{$field}: 必填字段缺失或为空";
            }
        }

        // 2. 通用字段规则
        if (isset($data['name'])) {
            if (!self::isValidName($data['name'])) {
                $errors[] = 'name: 必须为小写字母开头的标识符（仅限小写字母/数字/下划线/连字符，最长 32）';
            } elseif (in_array($data['name'], self::RESERVED_NAMES, true)) {
                $errors[] = 'name: ' . $data['name'] . ' 为系统保留名';
            }
        }
        if (isset($data['title']) && (!is_string($data['title']) || mb_strlen(trim($data['title'])) === 0 || mb_strlen($data['title']) > 64)) {
            $errors[] = 'title: 必须为 1-64 字符的非空文本';
        }
        if ($type !== self::TYPE_MODEL && isset($data['version']) && !self::isValidVersion($data['version'])) {
            $errors[] = 'version: 必须为语义化版本号（如 1.0.0）';
        }
        if (isset($data['type']) && $data['type'] !== $type) {
            $errors[] = "type: 应为 {$type}，实际为 " . (is_scalar($data['type']) ? $data['type'] : gettype($data['type']));
        }
        if (isset($data['description']) && is_string($data['description']) && mb_strlen($data['description']) > 500) {
            $errors[] = 'description: 描述不得超过 500 字符';
        }
        if (isset($data['requires']) && !is_array($data['requires'])) {
            $errors[] = 'requires: 必须为对象（如 {"qbcms": ">=1.3.0"}）';
        } elseif (isset($data['requires']) && is_array($data['requires'])) {
            foreach ($data['requires'] as $dep => $constraint) {
                if (!self::isValidName($dep)) {
                    $errors[] = "requires.{$dep}: 依赖名不合法";
                }
                if (!self::isValidConstraint($constraint)) {
                    $errors[] = "requires.{$dep}: 版本约束不合法（如 >=1.3.0）";
                }
            }
        }
        if (isset($data['tables']) && is_array($data['tables'])) {
            foreach ($data['tables'] as $table) {
                if (!self::isValidIdentifier($table)) {
                    $errors[] = "tables: 表名 '{$table}' 不合法（小写字母开头，仅限小写字母/数字/下划线）";
                }
            }
        }

        // 3. 类型专属规则
        switch ($type) {
            case self::TYPE_PLUGIN:
                self::validatePlugin($data, $errors);
                break;
            case self::TYPE_THEME:
                self::validateTheme($data, $errors);
                break;
            case self::TYPE_MODEL:
                self::validateModel($data, $errors);
                break;
        }

        return self::result($type, $errors, self::normalize($data, $type));
    }

    /**
     * 插件清单专属校验
     */
    private static function validatePlugin(array $data, array &$errors)
    {
        if (isset($data['permissions'])) {
            if (!is_array($data['permissions'])) {
                $errors[] = 'permissions: 必须为数组';
            } else {
                foreach ($data['permissions'] as $i => $perm) {
                    if (!is_array($perm) || empty($perm['key']) || empty($perm['label'])) {
                        $errors[] = "permissions[{$i}]: 每项须包含非空的 key 与 label";
                        continue;
                    }
                    if (!preg_match('/^[a-z][a-z0-9_]*(\.[a-z0-9_]+)+$/', (string)$perm['key'])) {
                        $errors[] = "permissions[{$i}].key: 权限键格式应为 a.b 或 a.b.c";
                    }
                }
            }
        }
        if (isset($data['admin_menus'])) {
            if (!is_array($data['admin_menus'])) {
                $errors[] = 'admin_menus: 必须为数组';
            } else {
                foreach ($data['admin_menus'] as $i => $menu) {
                    if (!is_array($menu) || empty($menu['title']) || empty($menu['controller']) || empty($menu['action'])) {
                        $errors[] = "admin_menus[{$i}]: 每项须包含 title / controller / action";
                    }
                }
            }
        }
        if (isset($data['has_config']) && !is_bool($data['has_config'])) {
            $errors[] = 'has_config: 必须为布尔值';
        }
        if (isset($data['models']) && is_array($data['models'])) {
            foreach ($data['models'] as $model) {
                if (!self::isValidName($model)) {
                    $errors[] = "models: 模型引用 '{$model}' 不合法";
                }
            }
        }
        if (isset($data['editors']) && !is_array($data['editors'])) {
            $errors[] = 'editors: 必须为数组';
        } elseif (isset($data['editors']) && is_array($data['editors'])) {
            foreach ($data['editors'] as $i => $ed) {
                if (!is_array($ed) || empty($ed['id'])) {
                    $errors[] = "editors[{$i}]: 每项须包含非空的 id";
                    continue;
                }
                if (!self::isValidName($ed['id'])) {
                    $errors[] = "editors[{$i}].id: 编辑器标识不合法（小写字母开头，仅限小写字母/数字/下划线，最长 32）";
                }
            }
        }
    }

    /**
     * 主题清单专属校验
     */
    private static function validateTheme(array $data, array &$errors)
    {
        if (isset($data['parent']) && $data['parent'] !== '' && !self::isValidName($data['parent'])) {
            $errors[] = 'parent: 父主题名不合法';
        }
        if (isset($data['screenshot']) && $data['screenshot'] !== ''
            && !preg_match('/\.(png|jpe?g|webp|gif)$/i', (string)$data['screenshot'])) {
            $errors[] = 'screenshot: 必须为图片文件（png/jpg/webp/gif）';
        }
        if (isset($data['templates']) && !is_array($data['templates'])) {
            $errors[] = 'templates: 必须为数组';
        }
        if (isset($data['supports'])) {
            if (!is_array($data['supports'])) {
                $errors[] = 'supports: 必须为数组';
            } else {
                foreach ($data['supports'] as $s) {
                    if (!in_array($s, self::THEME_SUPPORTS, true)) {
                        $errors[] = "supports: 不支持的能力 '{$s}'（允许值：" . implode(', ', self::THEME_SUPPORTS) . '）';
                    }
                }
            }
        }
        if (isset($data['settings']) && !is_array($data['settings'])) {
            $errors[] = 'settings: 必须为数组（主题配置项 schema）';
        }
    }

    /**
     * 模型清单专属校验
     */
    private static function validateModel(array $data, array &$errors)
    {
        if (isset($data['table']) && !self::isValidIdentifier($data['table'])) {
            $errors[] = 'table: 表名不合法（小写字母开头，仅限小写字母/数字/下划线，不得使用保留名）';
        }

        if (isset($data['options']) && !is_array($data['options'])) {
            $errors[] = 'options: 必须为对象';
        } elseif (isset($data['options']) && is_array($data['options'])) {
            foreach (['timestamps', 'soft_delete'] as $opt) {
                if (isset($data['options'][$opt]) && !is_bool($data['options'][$opt])) {
                    $errors[] = "options.{$opt}: 必须为布尔值";
                }
            }
        }

        if (!isset($data['fields'])) {
            return; // 必填校验已报错
        }
        if (!is_array($data['fields']) || empty($data['fields'])) {
            $errors[] = 'fields: 至少定义一个字段';
            return;
        }

        foreach ($data['fields'] as $fname => $def) {
            if (!self::isValidIdentifier($fname)) {
                $errors[] = "fields.{$fname}: 字段名不合法或使用了保留名";
                continue;
            }
            if (!is_array($def)) {
                $errors[] = "fields.{$fname}: 字段定义必须为对象";
                continue;
            }
            if (!isset($def['type']) || !self::isFieldType($def['type'])) {
                $errors[] = "fields.{$fname}.type: 字段类型不合法（允许："
                    . implode(', ', self::fieldTypeNames()) . '）';
                continue;
            }
            $meta = self::FIELD_TYPES[$def['type']];

            if (isset($def['length'])) {
                if (!is_int($def['length']) || $def['length'] < 1 || $def['length'] > 65535) {
                    $errors[] = "fields.{$fname}.length: 长度须为 1-65535 的整数";
                } elseif (!$meta['has_length']) {
                    $errors[] = "fields.{$fname}.length: 类型 {$def['type']} 不支持自定义长度";
                }
            }
            if (isset($def['required']) && !is_bool($def['required'])) {
                $errors[] = "fields.{$fname}.required: 必须为布尔值";
            }
            if (isset($def['index'])) {
                if (!in_array($def['index'], self::FIELD_INDEX_TYPES, true)) {
                    $errors[] = "fields.{$fname}.index: 只允许 ''/index/unique";
                }
            }
            $needsOptions = in_array($def['type'], ['select', 'radio', 'checkbox'], true);
            if ($needsOptions && (empty($def['options']) || !is_array($def['options']))) {
                $errors[] = "fields.{$fname}.options: 类型 {$def['type']} 必须提供选项（非空数组或 {值:标签} 对象）";
            }
            if (isset($def['options']) && !is_array($def['options'])) {
                $errors[] = "fields.{$fname}.options: 必须为数组或对象";
            }
            if (isset($def['default']) && isset($def['type'])
                && in_array($def['type'], ['int', 'bigint'], true) && !is_int($def['default'])) {
                $errors[] = "fields.{$fname}.default: 整数类型默认值须为整数";
            }
            if (isset($def['label']) && is_string($def['label']) && mb_strlen($def['label']) > 32) {
                $errors[] = "fields.{$fname}.label: 字段标签不得超过 32 字符";
            }
        }
    }

    // ================================================================
    // 八、结果组装与归一化
    // ================================================================

    /**
     * 归一化：补全可选字段默认值
     * @param array  $data
     * @param string $type
     * @return array
     */
    public static function normalize(array $data, $type)
    {
        if (!isset(self::SCHEMA[$type])) {
            return $data;
        }
        foreach (self::SCHEMA[$type]['optional'] as $field => $spec) {
            if (!array_key_exists($field, $data)) {
                $data[$field] = $spec['default'];
            }
        }
        // 模型字段定义归一化
        if ($type === self::TYPE_MODEL && isset($data['fields']) && is_array($data['fields'])) {
            foreach ($data['fields'] as $fname => $def) {
                if (!is_array($def)) {
                    continue;
                }
                $data['fields'][$fname] += [
                    'label'    => $fname,
                    'required' => false,
                    'default'  => null,
                    'index'    => '',
                ];
            }
        }
        return $data;
    }

    /**
     * 统一返回结构
     */
    private static function result($type, array $errors, $normalized = null)
    {
        return [
            'valid'      => empty($errors),
            'type'       => $type,
            'errors'     => $errors,
            'normalized' => $normalized,
        ];
    }

    /**
     * 返回规范摘要（供后台展示 / 文档生成使用）
     * @return array
     */
    public static function describe()
    {
        return [
            'types'       => self::TYPES,
            'file_names'  => self::FILE_NAMES,
            'dir_hints'   => self::DIR_HINTS,
            'rules'       => [
                'name'       => self::NAME_PATTERN,
                'identifier' => self::IDENTIFIER_PATTERN,
                'version'    => self::VERSION_PATTERN,
                'constraint' => self::CONSTRAINT_PATTERN,
                'reserved'   => self::RESERVED_NAMES,
            ],
            'field_types' => self::FIELD_TYPES,
            'type_map'    => self::typeMap(),
            'schema'      => self::SCHEMA,
        ];
    }
}