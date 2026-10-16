<?php
namespace plugin\album\model;

use qbcms\Core\Model;

class PhotoModel extends Model
{
    protected $table = 'album_photo';

    /**
     * 获取相册下的所有图片（不含回收站）
     */
    public function getByAlbumId($albumId, $status = null)
    {
        $where = 'album_id = ? AND is_deleted = 0';
        $params = [$albumId];
        if ($status !== null) {
            $where .= ' AND status = ?';
            $params[] = $status;
        }
        return $this->findAll('*', $where, $params, 'sort ASC, id ASC');
    }

    /**
     * 获取某个相册回收站中的图片（已软删除）
     */
    public function getTrashByAlbumId($albumId)
    {
        return $this->findAll(
            '*',
            'album_id = ? AND is_deleted = 1',
            [$albumId],
            'deleted_at DESC, id DESC'
        );
    }

    /**
     * 获取单张图片
     */
    public function getById($id)
    {
        return $this->findById($id);
    }

    /**
     * 保存图片
     */
    public function savePhoto($data, $id = 0)
    {
        $photoData = [
            'album_id' => (int)($data['album_id'] ?? 0),
            'title' => $data['title'] ?? '',
            'description' => $data['description'] ?? '',
            'image_path' => $data['image_path'] ?? '',
            'thumb_path' => $data['thumb_path'] ?? '',
            'sort' => (int)($data['sort'] ?? 0),
            'status' => isset($data['status']) ? (int)$data['status'] : 1,
        ];

        if ($id > 0) {
            return $this->update($photoData, 'id = ?', [$id]);
        }
        return $this->insert($photoData);
    }

    /**
     * 批量保存图片
     */
    public function batchSave($albumId, $images)
    {
        $sort = 0;
        foreach ($images as $img) {
            $this->savePhoto([
                'album_id' => $albumId,
                'image_path' => $img['image_path'] ?? '',
                'thumb_path' => $img['thumb_path'] ?? '',
                'title' => $img['title'] ?? '',
                'sort' => ++$sort,
            ]);
        }
        return true;
    }

    /**
     * 软删除图片（移入回收站，记录删除时间）
     */
    public function deletePhoto($id)
    {
        return $this->update(
            ['is_deleted' => 1, 'deleted_at' => date('Y-m-d H:i:s')],
            'id = ?',
            [$id]
        );
    }

    /**
     * 从回收站恢复图片
     */
    public function restorePhoto($id)
    {
        return $this->update(
            ['is_deleted' => 0, 'deleted_at' => null],
            'id = ?',
            [$id]
        );
    }

    /**
     * 彻底删除图片（物理删除记录）
     */
    public function purgePhoto($id)
    {
        return $this->delete('id = ?', [$id]);
    }

    /**
     * 更新排序
     */
    public function updateSort($id, $sort)
    {
        return $this->update(['sort' => (int)$sort], 'id = ?', [$id]);
    }

    /**
     * 更新图片相册归属
     */
    public function updateAlbumId($id, $albumId)
    {
        return $this->update(['album_id' => (int)$albumId], 'id = ?', [$id]);
    }

    /**
     * 获取相册封面图（第一张可用图片，不含回收站）
     */
    public function getCoverPhoto($albumId)
    {
        $photos = $this->findAll(
            '*',
            'album_id = ? AND status = 1 AND is_deleted = 0',
            [$albumId],
            'sort ASC, id ASC',
            1
        );
        return $photos[0] ?? null;
    }

    /**
     * 获取指定相册的图片数量（不含回收站）
     */
    public function getCountByAlbumId($albumId)
    {
        $row = $this->db->fetch(
            "SELECT COUNT(*) as cnt FROM " . $this->getTable() . " WHERE album_id = ? AND is_deleted = 0",
            [$albumId]
        );
        return (int)($row['cnt'] ?? 0);
    }
}