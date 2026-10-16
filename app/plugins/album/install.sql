-- QBCMS 相册插件安装脚本（SQLite 版本）
-- 使用 {PREFIX} 占位符，安装时替换为实际表前缀
CREATE TABLE IF NOT EXISTS {PREFIX}album (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title VARCHAR(100) NOT NULL,
    description TEXT,
    cover_image VARCHAR(255),
    sort INTEGER NOT NULL DEFAULT 0,
    is_private INTEGER NOT NULL DEFAULT 0,
    status INTEGER NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE TABLE IF NOT EXISTS {PREFIX}album_photo (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    album_id INTEGER NOT NULL,
    title VARCHAR(100),
    description TEXT,
    image_path VARCHAR(255) NOT NULL,
    thumb_path VARCHAR(255),
    sort INTEGER NOT NULL DEFAULT 0,
    status INTEGER NOT NULL DEFAULT 1,
    is_deleted INTEGER NOT NULL DEFAULT 0,
    deleted_at DATETIME,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
);

CREATE INDEX IF NOT EXISTS idx_album_status ON {PREFIX}album(status);
CREATE INDEX IF NOT EXISTS idx_album_sort ON {PREFIX}album(sort);
CREATE INDEX IF NOT EXISTS idx_photo_album_id ON {PREFIX}album_photo(album_id);
CREATE INDEX IF NOT EXISTS idx_photo_sort ON {PREFIX}album_photo(sort);