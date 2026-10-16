-- QBCMS 相册插件安装脚本（MySQL 版本）
-- 使用 {PREFIX} 占位符，安装时替换为实际表前缀
CREATE TABLE IF NOT EXISTS {PREFIX}album (
    id INT AUTO_INCREMENT PRIMARY KEY,
    title VARCHAR(100) NOT NULL,
    description TEXT,
    cover_image VARCHAR(255),
    sort INT NOT NULL DEFAULT 0,
    is_private INT NOT NULL DEFAULT 0,
    status INT NOT NULL DEFAULT 1,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_album_status (status),
    INDEX idx_album_sort (sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;

CREATE TABLE IF NOT EXISTS {PREFIX}album_photo (
    id INT AUTO_INCREMENT PRIMARY KEY,
    album_id INT NOT NULL,
    title VARCHAR(100),
    description TEXT,
    image_path VARCHAR(255) NOT NULL,
    thumb_path VARCHAR(255),
    sort INT NOT NULL DEFAULT 0,
    status INT NOT NULL DEFAULT 1,
    is_deleted INT NOT NULL DEFAULT 0,
    deleted_at DATETIME,
    created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
    INDEX idx_photo_album_id (album_id),
    INDEX idx_photo_sort (sort)
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4;