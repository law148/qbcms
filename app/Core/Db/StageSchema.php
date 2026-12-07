<?php
namespace qbcms\Core\Db;

use qbcms\Core\Database;

/**
 * 阶段定义表结构自愈（stage_def）
 *
 * 定位：业务办理环节是可配置的数据（按业务类型一套），但历史上建表由脚本创建，
 * 安装包与升级包未带建表与种子，新站点/新业务类型会出现「无环节、无进度」。
 *
 * 边界：幂等建表；只在某业务类型完全没有环节时写入该类型的初始种子，
 *       不覆盖运营已调整过的配置（改名、调序、启停都保留）。
 */
class StageSchema
{
    /** 表名（不含前缀） */
    const TABLE = 'stage_def';

    /**
     * 幂等补齐表与初始环节
     *
     * @param DDL|null $ddl
     * @return array ['created'=>bool,'seeded'=>int]
     */
    public static function ensure(?DDL $ddl = null)
    {
        $ddl = $ddl ?: new DDL();
        $out = ['created' => false, 'seeded' => 0];

        if (!$ddl->hasTable(self::TABLE)) {
            $ddl->createTable(self::TABLE, [
                'id'               => ['type' => 'int', 'auto_increment' => true],
                'biz_type'         => ['type' => 'text', 'length' => 32, 'nullable' => false, 'default' => ''],
                'stage_key'        => ['type' => 'text', 'length' => 32, 'nullable' => false, 'default' => ''],
                'name'             => ['type' => 'text', 'length' => 64, 'nullable' => false, 'default' => ''],
                'seq'              => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'need_material'    => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'allow_rollback'   => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'allow_skip'       => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'notify_on_enter'  => ['type' => 'int', 'nullable' => false, 'default' => 1],
                'notify_on_finish' => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'status'           => ['type' => 'int', 'nullable' => false, 'default' => 1],
                'create_time'      => ['type' => 'int', 'nullable' => false, 'default' => 0],
                'update_time'      => ['type' => 'int', 'nullable' => false, 'default' => 0],
            ], [
                'primary_key' => 'id',
                'keys' => [
                    ['columns' => ['biz_type', 'stage_key'], 'unique' => true, 'name' => 'stage_def_type_key_uniq'],
                    ['columns' => ['biz_type', 'seq'], 'unique' => false, 'name' => 'stage_def_type_seq_idx'],
                ],
            ]);
            $out['created'] = true;
        }

        try {
            $db = Database::getInstance();
            $table = $db->table(self::TABLE);
            foreach (self::seeds() as $bizType => $defs) {
                $exists = $db->fetch(
                    'SELECT COUNT(*) AS c FROM ' . $table . ' WHERE biz_type = ?',
                    [(string)$bizType]
                );
                if ($exists && (int)$exists['c'] > 0) {
                    continue; // 该类型已有配置，不覆盖
                }
                $now = time();
                $seq = 0;
                foreach ($defs as $def) {
                    $seq++;
                    $db->insert(self::TABLE, [
                        'biz_type'          => (string)$bizType,
                        'stage_key'         => (string)$def[0],
                        'name'              => (string)$def[1],
                        'seq'               => $seq,
                        'need_material'     => (int)$def[2],
                        'allow_rollback'    => (int)$def[3],
                        'allow_skip'        => (int)$def[4],
                        'notify_on_enter'   => (int)$def[5],
                        'notify_on_finish'  => (int)$def[6],
                        'status'            => 1,
                        'create_time'       => $now,
                        'update_time'       => $now,
                    ]);
                    $out['seeded']++;
                }
            }
        } catch (\Throwable $e) {
            // 建表/写入失败不阻断入口：配置页会提示，业务侧保持无阶段
        }
        return $out;
    }

    /**
     * 初始环节种子（业务办理标准 11 环节）
     *
     * 每项：[stage_key, name, need_material, allow_rollback, allow_skip, notify_on_enter, notify_on_finish]
     *
     * @return array<string,array<int,array>>
     */
    public static function seeds()
    {
        return [
            'guarantee' => [
                ['apply',     '客户申请',              0, 0, 0, 1, 0],
                ['accept',    '项目受理及初审',        1, 1, 0, 1, 0],
                ['survey',    '尽职调查',              1, 1, 0, 1, 0],
                ['report',    '撰写尽职调查报告',      1, 1, 0, 1, 0],
                ['risk',      '风险审查',              1, 1, 0, 1, 0],
                ['approve',   '业务审批',              1, 1, 0, 1, 0],
                ['result',    '出具审批结果',          1, 0, 0, 1, 0],
                ['contract',  '合同签约',              1, 0, 0, 1, 0],
                ['fee',       '收取费用',              1, 0, 0, 1, 0],
                ['letter',    '出具函件及放款通知',    1, 0, 0, 1, 0],
                ['disbursed', '银行放款',              1, 0, 0, 1, 0],
            ],
        ];
    }
}