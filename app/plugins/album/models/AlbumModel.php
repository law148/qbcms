<?php
namespace plugin\album\model;

use qbcms\Core\Model;

class AlbumModel extends Model
{
    protected $table = 'album';

    /**
     * 获取所有相册（含图片数量统计）
     */
    public function getAllWithPhotoCount($status = null)
    {
        $where = $status !== null ? 'status = ?' : '1=1';
        $params = $status !== null ? [$status] : [];
        $albums = $this->findAll('*', $where, $params, 'sort ASC, id DESC');
        foreach ($albums as &$album) {
            $album['photo_count'] = $this->db->fetch(
                "SELECT COUNT(*) as cnt FROM " . $this->db->table('album_photo') . " WHERE album_id = ? AND is_deleted = 0",
                [$album['id']]
            )['cnt'] ?? 0;
        }
        return $albums;
    }

    /**
     * 获取单个相册
     */
    public function getById($id)
    {
        return $this->findById($id);
    }

    /**
     * 保存相册
     */
    public function saveAlbum($data, $id = 0)
    {
        $albumData = [
            'title' => $data['title'] ?? '',
            'description' => $data['description'] ?? '',
            'cover_image' => $data['cover_image'] ?? '',
            'sort' => (int)($data['sort'] ?? 0),
            'is_private' => !empty($data['is_private']) ? 1 : 0,
            'status' => isset($data['status']) ? (int)$data['status'] : 1,
        ];

        if ($id > 0) {
            return $this->update($albumData, 'id = ?', [$id]);
        }
        return $this->insert($albumData);
    }

    /**
     * 删除相册（关联图片不物理删除，仅解除关联）
     */
    public function deleteAlbum($id)
    {
        // 先删除相册下的所有图片记录
        $this->db->exec(
            "DELETE FROM " . $this->db->table('album_photo') . " WHERE album_id = ?",
            [$id]
        );
        // 删除相册
        return $this->db->exec(
            "DELETE FROM " . $this->getTable() . " WHERE id = ?",
            [$id]
        );
    }

    /**
     * 更新相册排序
     */
    public function updateSort($id, $sort)
    {
        return $this->update(['sort' => (int)$sort], 'id = ?', [$id]);
    }

    /**
     * 获取前台可用的公开相册（含图片数量与封面，封面为空时前台用第一张图兜底）
     */
    public function getPublicAlbums($limit = 0)
    {
        $where = 'status = 1 AND is_private = 0';
        $albums = $this->findAll('*', $where, [], 'sort ASC, id DESC', $limit);
        foreach ($albums as &$album) {
            $album['photo_count'] = $this->db->fetch(
                "SELECT COUNT(*) as cnt FROM " . $this->db->table('album_photo') . " WHERE album_id = ? AND status = 1 AND is_deleted = 0",
                [$album['id']]
            )['cnt'] ?? 0;
        }
        return $albums;
    }

    /**
     * 获取会员可见的所有相册（公开+私密）
     */
    public function getAllVisibleAlbums($memberId, $limit = 0)
    {
        $where = 'status = 1';
        return $this->findAll('*', $where, [], 'sort ASC, id DESC', $limit);
    }
}
