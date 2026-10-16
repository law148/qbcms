<?php
/**
 * 相册管理 - 核心后台控制器
 * 接入 qbcms 后台菜单体系（adminc\ 命名空间）
 * URL: admin/index.php?c=Album&a=index|edit|delete|photos
 */
namespace adminc;

use qbcms\Core\Controller;
use qbcms\Core\Log;

// 兜底加载：兼容未同步 plugin/ autoload 映射的核心环境
require_once APP_PATH . '/plugins/album/models/AlbumModel.php';
require_once APP_PATH . '/plugins/album/models/PhotoModel.php';

use plugin\album\model\AlbumModel;
use plugin\album\model\PhotoModel;

class AlbumController extends Controller
{
    public function __construct() {
        parent::__construct();
        $this->checkAdminLogin();
    }

    /**
     * 相册列表
     */
    public function index() {
        $albumModel = new AlbumModel();
        $albums = $albumModel->getAllWithPhotoCount();
        $this->adminDisplay('album_index', [
            'albums'   => $albums,
            'messages' => $this->collectMessages(),
        ]);
    }

    /**
     * 新建/编辑相册表单
     */
    public function edit() {
        $albumModel = new AlbumModel();
        $id = (int)input('id', 0, 'get');
        $album = $id > 0 ? ($albumModel->getById($id) ?: []) : [];

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $title = trim((string)input('title', '', 'post'));
            if ($title === '') {
                $this->adminDisplay('album_form', [
                    'album' => $album,
                    'messages' => ['error' => '相册标题不能为空'],
                ]);
                return;
            }
            $data = [
                'title'       => $title,
                'description' => trim((string)input('description', '', 'post')),
                'cover_image' => trim((string)input('cover_image', '', 'post')),
                'sort'        => (int)input('sort', 0, 'post'),
                'is_private'  => (int)input('is_private', 0, 'post'),
                'status'      => (int)input('status', 1, 'post'),
            ];
            $newId = $albumModel->saveAlbum($data, $id);
            if ($newId !== false && $newId !== null) {
                $newId = $id > 0 ? $id : (int)$newId;
                Log::record('album', $id > 0 ? 'update' : 'create', $newId, $title);
                redirect(admin_url('Album', 'photos', ['album_id' => $newId]));
            }
            $this->adminDisplay('album_form', [
                'album' => $album,
                'messages' => ['error' => '保存失败，请重试'],
            ]);
            return;
        }

        $this->adminDisplay('album_form', [
            'album'    => $album,
            'messages' => $this->collectMessages(),
        ]);
    }

    /**
     * 删除相册
     */
    public function delete() {
        if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
            redirect(admin_url('Album', 'index'));
        }
        $albumModel = new AlbumModel();
        $id = (int)input('id', 0, 'post');
        $album = $id > 0 ? $albumModel->getById($id) : null;
        if ($album) {
            $albumModel->deleteAlbum($id);
            Log::record('album', 'delete', $id, $album['title']);
        }
        redirect(admin_url('Album', 'index', ['success' => '相册已删除']));
    }

    /**
     * 相册图片管理（上传/排序/删除）
     */
    public function photos() {
        $albumModel = new AlbumModel();
        $photoModel = new PhotoModel();
        $albumId = (int)input('album_id', 0, 'get');
        $album = $albumId > 0 ? $albumModel->getById($albumId) : null;
        if (!$album) {
            redirect(admin_url('Album', 'index', ['error' => '相册不存在']));
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $action = input('action', '', 'post');
            if ($action === 'delete' && isset($_POST['photo_ids'])) {
                $ids = array_map('intval', (array)$_POST['photo_ids']);
                foreach ($ids as $pid) { $photoModel->deletePhoto($pid); }
                Log::record('album_photo', 'batch_delete', $albumId, '移入回收站 ' . count($ids) . ' 张图片');
                redirect(admin_url('Album', 'photos', ['album_id' => $albumId, 'success' => '已移入回收站 ' . count($ids) . ' 张图片']));
            }
            if ($action === 'add') {
                // 兼容单图（photo_url）与多图批量（photo_urls[]）
                $photoUrls = (array)($_POST['photo_urls'] ?? []);
                $singleUrl = trim((string)input('photo_url', '', 'post'));
                if ($singleUrl !== '' && strpos($singleUrl, '/') === 0) {
                    $photoUrls[] = $singleUrl;
                }
                $baseSort = count($photoModel->getByAlbumId($albumId));
                $added = 0;
                foreach ($photoUrls as $url) {
                    $url = trim($url);
                    if ($url === '' || strpos($url, '/') !== 0) continue;
                    $photoModel->savePhoto([
                        'album_id'   => $albumId,
                        'title'      => '',
                        'image_path' => $url,
                        'thumb_path' => $url,
                        'sort'       => ++$baseSort,
                        'status'     => 1,
                    ]);
                    $added++;
                }
                if ($added > 0) {
                    Log::record('album_photo', 'create', $albumId, '批量上传 ' . $added . ' 张图片到相册：' . $album['title']);
                }
                $msg = $added > 0 ? '已添加 ' . $added . ' 张图片' : '未添加有效图片';
                redirect(admin_url('Album', 'photos', ['album_id' => $albumId, 'success' => $msg]));
            }
            if ($action === 'sort' && isset($_POST['photo_sorts'])) {
                foreach ((array)$_POST['photo_sorts'] as $pid => $s) {
                    $photoModel->updateSort((int)$pid, (int)$s);
                }
                redirect(admin_url('Album', 'photos', ['album_id' => $albumId, 'success' => '排序已保存']));
            }
        }

        $photos = $photoModel->getByAlbumId($albumId);
        $this->adminDisplay('album_photos', [
            'album'    => $album,
            'photos'   => $photos,
            'messages' => $this->collectMessages(),
        ]);
    }

    /**
     * 图片回收站（恢复 / 彻底删除）
     */
    public function trash() {
        $albumModel = new AlbumModel();
        $photoModel = new PhotoModel();
        $albumId = (int)input('album_id', 0, 'get');
        $album = $albumId > 0 ? $albumModel->getById($albumId) : null;
        if (!$album) {
            redirect(admin_url('Album', 'index', ['error' => '相册不存在']));
        }

        if ($_SERVER['REQUEST_METHOD'] === 'POST') {
            $action = input('action', '', 'post');
            if (($action === 'restore' || $action === 'purge') && isset($_POST['photo_ids'])) {
                $ids = array_map('intval', (array)$_POST['photo_ids']);
                foreach ($ids as $pid) {
                    if ($action === 'restore') {
                        $photoModel->restorePhoto($pid);
                    } else {
                        $photoModel->purgePhoto($pid);
                    }
                }
                $verb = $action === 'restore' ? '恢复' : '彻底删除';
                Log::record('album_photo', $action, $albumId, $verb . ' ' . count($ids) . ' 张图片');
                redirect(admin_url('Album', 'trash', ['album_id' => $albumId, 'success' => '已' . $verb . ' ' . count($ids) . ' 张图片']));
            }
        }

        $trashPhotos = $photoModel->getTrashByAlbumId($albumId);
        $this->adminDisplay('album_trash', [
            'album'    => $album,
            'photos'   => $trashPhotos,
            'messages' => $this->collectMessages(),
        ]);
    }

    /**
     * 收集 URL 上的 success / error 一次性消息
     */
    protected function collectMessages() {
        $messages = [];
        $success = input('success', '', 'get');
        $error   = input('error',   '', 'get');
        if ($success !== '') $messages['success'] = $success;
        if ($error   !== '') $messages['error']   = $error;
        return $messages;
    }
}
