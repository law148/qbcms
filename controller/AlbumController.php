<?php
/**
 * 相册前台控制器（站点级页面控制器，由 qbcms 核心 Router 加载）
 * URL：
 *   /album.html        → 相册封面墙（Album@index）
 *   /album-1.html      → 相册详情（Album@index&id=1）
 *   /photo-1.html      → 单图浏览（Photo@index&id=1）
 *   或 index.php?c=Album&a=index&id=1
 *
 * 说明：qbcms Router 对 /album-1.html 类通用格式统一映射到 控制器@index 并注入 id，
 * 因此本控制器通过在 index() 内按 id 与类型分派，保证伪静态与查询串两种入口都可命中。
 */
namespace controller;

use qbcms\Core\Controller;

class AlbumController extends Controller
{
    /**
     * 前台入口分派：封面墙 / 相册详情 / 单图浏览（由 Router 决定 id）
     */
    public function index() {
        $id = (int)input('id', 0, 'get');

        if ($id <= 0) {
            $this->albumWall();
        } else {
            $this->albumDetail($id);
        }
    }

    /**
     * 相册封面墙：/album.html
     */
    protected function albumWall() {
        $albumModel = $this->loadAlbumModel();

        $logged = member_is_logged_in();
        if ($logged) {
            $albums = $albumModel->getAllWithPhotoCount(1);
        } else {
            $albums = $albumModel->getPublicAlbums();
        }

        // 封面兜底 + 私密角标 + 描述（模板引擎循环内只支持 [field:]，因此预渲染助记字段）
        foreach ($albums as &$a) {
            if (empty($a['cover_image'])) {
                $cover = $this->coverFromPhotos($a['id']);
                if ($cover !== '') {
                    $a['cover_image'] = $cover;
                }
            }
            $a['card_badges_badge'] = !empty($a['is_private'])
                ? '私密'
                : '';
            $a['card_desc'] = !empty($a['description'])
                ? e($a['description'])
                : '';
        }
        unset($a);

        $this->display('album/album_index', [
            'albums' => $albums,
            'is_logged_in' => $logged,
            'breadcrumb' => '<a href="/">首页</a> &raquo; <span>相册</span>',
            'breadcrumb_schema' => breadcrumb_schema([
                ['name' => '首页', 'url' => '/'],
                ['name' => '相册', 'url' => '/album.html'],
            ]),
        ]);
    }

    /**
     * 相册详情：/album-{id}.html
     */
    protected function albumDetail($id) {
        $albumModel = $this->loadAlbumModel();
        $photoModel = $this->loadPhotoModel();

        $album = $albumModel->getById($id);
        if (!$album || (int)$album['status'] !== 1) {
            $this->show404();
        }

        // 私密相册鉴权：未登录会员跳转提示页
        if (!empty($album['is_private']) && !member_is_logged_in()) {
            $this->display('album/album_private', [
                'album' => $album,
                'login_url' => member_url('login') . '?redirect=' . urlencode('/album-' . $id . '.html'),
                'breadcrumb' => '<a href="/">首页</a> &raquo; <a href="/album.html">相册</a> &raquo; <span>私密相册</span>',
                'breadcrumb_schema' => breadcrumb_schema([
                    ['name' => '首页', 'url' => '/'],
                    ['name' => '相册', 'url' => '/album.html'],
                    ['name' => $album['title']],
                ]),
            ]);
            return;
        }

        $photos = $photoModel->getByAlbumId($id, 1);

        $this->display('album/album_detail', [
            'album' => $album,
            'photos' => $photos,
            'album_desc' => !empty($album['description']) ? $album['description'] : '',
            'album_description' => e($album['description'] ?? ''),
            'breadcrumb' => '<a href="/">首页</a> &raquo; <a href="/album.html">相册</a> &raquo; <span>' . e($album['title']) . '</span>',
            'breadcrumb_schema' => breadcrumb_schema([
                ['name' => '首页', 'url' => '/'],
                ['name' => '相册', 'url' => '/album.html'],
                ['name' => $album['title']],
            ]),
        ]);
    }

    /**
     * 单图浏览：/photo-{id}.html
     */
    public function photo() {
        $id = (int)input('id', 0, 'get');
        if ($id <= 0) {
            $this->show404();
        }

        $photoModel = $this->loadPhotoModel();
        $albumModel = $this->loadAlbumModel();

        $photo = $photoModel->getById($id);
        if (!$photo || (int)$photo['status'] !== 1 || (int)($photo['is_deleted'] ?? 0) !== 0) {
            $this->show404();
        }

        $album = $albumModel->getById($photo['album_id']);
        if (!$album || (int)$album['status'] !== 1) {
            $this->show404();
        }

        // 私密相册鉴权：未登录跳登录页
        if (!empty($album['is_private']) && !member_is_logged_in()) {
            redirect(member_url('login') . '?redirect=' . urlencode('/photo-' . $id . '.html'));
        }

        // 同相册图片序列，计算上一张/下一张
        $all = $photoModel->getByAlbumId($photo['album_id'], 1);
        $prev = null;
        $next = null;
        $current = 0;
        foreach ($all as $i => $p) {
            if ((int)$p['id'] === $id) {
                $current = $i + 1;
                $prev = $all[$i - 1] ?? null;
                $next = $all[$i + 1] ?? null;
                break;
            }
        }
        $total = count($all);

        // 预渲染导航与返回链接（模板循环外无法点号访问数组字段）
        $prevLink = $prev
            ? '<a class="album-photo-nav prev" href="/photo-' . (int)$prev['id'] . '.html" title="上一张">&lsaquo;</a>'
            : '';
        $nextLink = $next
            ? '<a class="album-photo-nav next" href="/photo-' . (int)$next['id'] . '.html" title="下一张">&rsaquo;</a>'
            : '';
        $backLink = '<a class="album-back" href="/album-' . (int)$album['id'] . '.html">&laquo; 返回「' . e($album['title']) . '」</a>';
        $backLinkAlt = '<a class="album-detail-entry" href="/album-' . (int)$album['id'] . '.html">&raquo; 返回相册</a>';

        $this->display('album/album_photo', [
            'album' => $album,
            'photo' => $photo,
            'prev_link' => $prevLink,
            'next_link' => $nextLink,
            'back_link' => $backLink,
            'back_link_alt' => $backLinkAlt,
            'current' => $current,
            'total' => $total,
            'photo_desc' => !empty($photo['description']) ? $photo['description'] : '',
            'photo_description' => e($photo['description'] ?? ''),
            'breadcrumb' => '<a href="/">首页</a> &raquo; <a href="/album.html">相册</a> &raquo; <a href="/album-' . (int)$album['id'] . '.html">' . e($album['title']) . '</a> &raquo; <span>图片' . $current . '</span>',
            'breadcrumb_schema' => breadcrumb_schema([
                ['name' => '首页', 'url' => '/'],
                ['name' => '相册', 'url' => '/album.html'],
                ['name' => $album['title'], 'url' => '/album-' . (int)$album['id'] . '.html'],
                ['name' => '图片' . $current],
            ]),
        ]);
    }

    /**
     * 得相册第一张可用图片作为封面兜底
     */
    protected function coverFromPhotos($albumId) {
        $photoModel = $this->loadPhotoModel();
        $cover = $photoModel->getCoverPhoto($albumId);
        return $cover ? (string)($cover['image_path'] ?? '') : '';
    }

    /**
     * 加载插件相册模型
     */
    protected function loadAlbumModel() {
        require_once APP_PATH . '/plugins/album/models/AlbumModel.php';
        return new \plugin\album\model\AlbumModel();
    }

    /**
     * 加载插件图片模型
     */
    protected function loadPhotoModel() {
        require_once APP_PATH . '/plugins/album/models/PhotoModel.php';
        return new \plugin\album\model\PhotoModel();
    }
}