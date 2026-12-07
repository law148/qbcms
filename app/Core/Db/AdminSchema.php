<?php
namespace qbcms\Core\Db;

/**
 * 管理员表结构自愈
 *
 * 定位：管理员表历史上只有 username（英文登录名），后台显示也需要中文称呼，
 * 这里幂等地补 `nickname` 列，老库升级后首次进入后台即自动生效。
 *
 * 边界：只加列，不改既有列、不动数据；显示口径由 admin_display_name() 统一
 *       （昵称为空回退用户名），调用方不应自行判断。
 */
class AdminSchema
{
    /** 管理员表（不含前缀） */
    const TABLE_ADMINS = 'admins';

    /**
     * 幂等补齐管理员表结构
     *
     * @param DDL|null $ddl
     * @return array ['added'=>string[]]
     */
    public static function ensure(?DDL $ddl = null)
    {
        $ddl = $ddl ?: new DDL();
        $added = [];
        try {
            if ($ddl->hasTable(self::TABLE_ADMINS) && !$ddl->hasColumn(self::TABLE_ADMINS, 'nickname')) {
                // DDL 列类型只接受 Manifest::FIELD_TYPES 白名单，没有 varchar；
                // text 映射为 VARCHAR(255)，配合 length 生成 VARCHAR(60)，SQLite / MySQL 一致。
                $ddl->addColumn(self::TABLE_ADMINS, 'nickname', [
                    'type'    => 'text',
                    'length'  => 60,
                    'default' => '',
                ]);
                $added[] = 'admins.nickname';
            }
        } catch (\Throwable $e) {
            // 建列失败不阻断后台：显示层会自动回退到用户名
        }
        return ['added' => $added];
    }
}