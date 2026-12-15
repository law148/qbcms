<?php
/**
 * SettingsMigration —— 设置项的一次性幂等迁移
 *
 * 背景（v1.11.0）：安装默认「上传文件类型」新增 mp3 / zip / rar。
 * 该迁移只作用于仍保持旧版默认值、从未自定义过上传类型的站点；
 * 管理员改过的值一律不动，避免覆盖既有配置。
 *
 * 关键约定：旧/新默认字符串必须与 install/index.php 中 json_encode 的结果逐字节一致
 * （键顺序 image → doc → video → audio → archive，无空格）。
 *
 * @package qbcms\Core\Db
 */

namespace qbcms\Core\Db;

use qbcms\Core\Database;

class SettingsMigration
{
    /** 旧版默认（v1.11.0 之前的 install 写入值） */
    const UPLOAD_TYPES_OLD = '{"image":["jpg","jpeg","png","gif","webp","bmp"],"doc":["doc","docx","xls","xlsx","ppt","pptx","pdf","txt"],"video":["mp4","webm"]}';

    /** v1.11.0 默认（新增 audio mp3 / archive zip,rar） */
    const UPLOAD_TYPES_NEW = '{"image":["jpg","jpeg","png","gif","webp","bmp"],"doc":["doc","docx","xls","xlsx","ppt","pptx","pdf","txt"],"video":["mp4","webm"],"audio":["mp3"],"archive":["zip","rar"]}';

    /**
     * 把仍为旧默认的上传类型迁移到新默认（幂等）
     *
     * @return bool 是否发生更新
     */
    public static function ensureUploadTypes()
    {
        try {
            $db = Database::getInstance();
            $prefix = defined('DB_PREFIX') ? DB_PREFIX : '';
            $table = $prefix . 'settings';
            $row = $db->fetch('SELECT value FROM ' . $table . ' WHERE name = ?', ['upload_allowed_types']);
            if (!$row || (string)$row['value'] !== self::UPLOAD_TYPES_OLD) {
                return false;
            }
            $db->exec(
                'UPDATE ' . $table . ' SET value = ? WHERE name = ? AND value = ?',
                [self::UPLOAD_TYPES_NEW, 'upload_allowed_types', self::UPLOAD_TYPES_OLD]
            );
            return true;
        } catch (\Throwable $e) {
            // 迁移失败不影响站点运行；管理员仍可在「网站设置」手动勾选
            return false;
        }
    }
}