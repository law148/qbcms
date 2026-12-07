/*******************************************************************************
 * KindEditor HTML5 多图上传插件（覆盖内嵌 Flash/SWFUpload 实现）
 *
 * 背景：qbcms 后台加载的 kindeditor-all-min.js 内嵌了基于 SWFUpload（Flash）
 * 的 multiimage 插件。现代浏览器已全面移除 Flash 插件，导致该功能失效。
 * 本文件实现等价的 HTML5 方案（参考百度编辑器 UEditor 所依赖的 WebUploader
 * 设计）：多文件选择 -> 本地缩略图预览 -> 上传队列并发发送
 * （FormData + XMLHttpRequest）-> 实时进度条 -> 全部插入编辑器。
 *
 * 使用方式：在 kindeditor-all-min.js 之后、KindEditor.create 之前引入本文件。
 * 通过重新注册同名插件覆盖原实现，无需改动压缩版 JS 及后端接口。
 * 后端复用 upload_json.php（逐张上传，dir=image），请求字段与单图上传一致。
 *
 * 适用浏览器：Chrome / Edge / Firefox / Safari 10+ 等支持 HTML5 的浏览器。
 *******************************************************************************/

(function (K) {

    // 浏览器不支持 HTML5 时给出友好提示（仅极旧浏览器可能命中）
    if (!(window.File && window.FileReader && window.FormData && window.XMLHttpRequest)) {
        K.plugin('multiimage', function (K) {
            var self = this, name = 'multiimage';
            self.plugin.multiImageDialog = function () {
                self.errorDialog('当前浏览器不支持 HTML5 文件上传，请升级浏览器后重试。');
            };
            self.clickToolbar(name, function () {
                self.plugin.multiImageDialog();
            });
        });
        return;
    }

    K.plugin('multiimage', function (K) {
        var self = this, name = 'multiimage',
            uploadJson = K.undef(self.uploadJson, self.basePath + 'php/upload_json.php'),
            imgPath = self.pluginsPath + 'multiimage/images/',
            // 默认上限与服务端「图片源文件上限」保持一致：大图先上传，由服务端自动压缩后再落盘
            imageSizeLimit = K.undef(self.imageSizeLimit, '25MB'),
            imageFileTypes = K.undef(self.imageFileTypes, '*.jpg;*.jpeg;*.gif;*.png;*.bmp'),
            imageUploadLimit = K.undef(self.imageUploadLimit, 20),
            filePostName = K.undef(self.filePostName, 'imgFile'),
            lang = self.lang(name + '.'),
            CONCURRENT = 3; // 并发上传数（与 UEditor WebUploader 默认线程数一致）

        /* ===================== 工具函数 ===================== */

        function parseSize(str) {
            var m = /^(\d+(?:\.\d+)?)\s*(B|KB|MB|GB)?$/i.exec(K.trim(String(str || '')));
            if (!m) {
                return 1024 * 1024;
            }
            var n = parseFloat(m[1]),
                unit = (m[2] || 'B').toUpperCase(),
                table = { B: 1, KB: 1024, MB: 1024 * 1024, GB: 1024 * 1024 * 1024 };
            return Math.round(n * (table[unit] || 1));
        }

        function inArray(v, arr) {
            for (var i = 0; i < arr.length; i++) {
                if (arr[i] === v) {
                    return true;
                }
            }
            return false;
        }

        function formatSize(bytes) {
            if (bytes >= 1024 * 1024) {
                return (bytes / (1024 * 1024)).toFixed(1) + 'MB';
            }
            if (bytes >= 1024) {
                return Math.round(bytes / 1024) + 'KB';
            }
            return bytes + 'B';
        }

        var allowedExts = [];
        K.each((imageFileTypes || '').split(';'), function (i, t) {
            t = K.trim(t).toLowerCase();
            if (t && t !== '*.*') {
                allowedExts.push(t.replace(/^\*\./, ''));
            }
        });

        function isValidExt(name) {
            if (!allowedExts.length) {
                return true; // 前端未限制时放行，后端仍会做扩展名与 magic bytes 双重校验
            }
            var dot = String(name).lastIndexOf('.');
            if (dot <= 0) {
                return false;
            }
            return inArray(String(name).substring(dot + 1).toLowerCase(), allowedExts);
        }

        /* ===================== 多图上传对话框 ===================== */

        self.plugin.multiImageDialog = function (options) {
            var clickFn = options.clickFn,
                uploadDesc = K.tmpl(lang.uploadDesc, {
                    uploadLimit: imageUploadLimit,
                    sizeLimit: imageSizeLimit
                }),
                maxSize = parseSize(imageSizeLimit);

            var html = '<div style="padding:20px;"><div class="swfupload"></div></div>';
            var dialog = self.createDialog({
                name: name,
                width: 650,
                height: 510,
                title: self.lang(name),
                body: html,
                previewBtn: {
                    name: lang.insertAll,
                    click: function () {
                        clickFn.call(self, getUrlList());
                    }
                },
                yesBtn: {
                    name: lang.clearAll,
                    click: function () {
                        removeFiles();
                    }
                },
                beforeRemove: function () {
                    cleanup();
                }
            });
            var div = dialog.div;

            /* ---------- 状态 ---------- */
            var queue = [];      // {id, file, name, size, status, url, div, objectUrl, xhr}
            var activeCount = 0; // 正在上传的数量
            var seq = 0;

            /* ---------- 渲染界面 ---------- */
            var container = K('.swfupload', div);
            var top = K('<div class="ke-swfupload-top"></div>').appendTo(container);
            var selectBox = K('<div class="ke-inline-block ke-swfupload-button"></div>').appendTo(top);
            var fileInput = K('<input type="file" multiple="multiple" accept="image/*" style="display:none;" />')
                .appendTo(selectBox);
            K('<span class="ke-button-common ke-button-outer"></span>')
                .append(K('<input type="button" class="ke-button-common ke-button" value="选择图片" />'))
                .appendTo(selectBox)
                .click(function () {
                    fileInput[0].click();
                });
            K('<div class="ke-inline-block ke-swfupload-desc">' + uploadDesc + '</div>').appendTo(top);
            var startSpan = K('<span class="ke-button-common ke-button-outer ke-swfupload-startupload"></span>')
                .append(K('<input type="button" class="ke-button-common ke-button" value="' + lang.startUpload + '" />'))
                .appendTo(top);
            var bodyDiv = K('<div class="ke-swfupload-body"></div>').appendTo(container);
            var emptyTip = K('<div style="text-align:center;color:#999;line-height:60px;">请点击"选择图片"按钮添加图片</div>')
                .appendTo(bodyDiv);

            /* ---------- 选择文件 ---------- */
            /* A 方案：选择时一次性预检数量上限，超出的部分忽略、只汇总提示一次。
               原实现逐张判断，选 N(>上限) 张时第 (上限+1)..N 张会各弹一次同一句 alert；
               原生 alert 阻塞 JS 线程与重绘，连续弹窗使底层列表看起来"点了没反应"。 */
            fileInput.change(function () {
                var files = this.files,
                    remaining = imageUploadLimit - queue.length,
                    accepted, ignored, i;
                if (remaining < 0) {
                    remaining = 0;
                }
                accepted = files.length > remaining ? remaining : files.length;
                ignored = files.length - accepted;
                for (i = 0; i < accepted; i++) {
                    addFile(files[i]);
                }
                if (ignored > 0) {
                    alert(
                        lang.queueLimitExceeded +
                        '最多允许 ' + imageUploadLimit + ' 张：本次已加入 ' + accepted +
                        ' 张，另有 ' + ignored + ' 张未加入。'
                    );
                }
                this.value = '';
            });

            function addFile(file) {
                // 数量上限：由选择时统一预检，这里只做静默兜底，不再逐张弹提示
                if (queue.length >= imageUploadLimit) {
                    return;
                }
                // 扩展名限制
                if (!isValidExt(file.name)) {
                    alert(lang.invalidFiletype + ' (' + file.name + ')');
                    return;
                }
                // 大小限制
                if (maxSize > 0 && file.size > maxSize) {
                    alert(lang.fileExceedsSizeLimit + ' (' + file.name + ', ' + formatSize(file.size) + ')');
                    return;
                }
                if (file.size === 0) {
                    alert(lang.zeroByteFile + ' (' + file.name + ')');
                    return;
                }

                emptyTip.hide();

                var item = {
                    id: ++seq,
                    file: file,
                    name: file.name,
                    size: file.size,
                    status: 'QUEUED',
                    url: '',
                    div: null,
                    objectUrl: '',
                    xhr: null
                };
                queue.push(item);

                var itemDiv = K('<div class="ke-inline-block ke-item" data-id="' + item.id + '"></div>')
                    .appendTo(bodyDiv);
                item.div = itemDiv;

                var photoDiv = K('<div class="ke-inline-block ke-photo"></div>')
                    .mouseover(function () {
                        K(this).addClass('ke-on');
                    })
                    .mouseout(function () {
                        K(this).removeClass('ke-on');
                    })
                    .appendTo(itemDiv);

                // 本地缩略图预览
                if (window.URL && URL.createObjectURL) {
                    item.objectUrl = URL.createObjectURL(file);
                }
                var img = K('<img class="ke-img" width="80" height="80" alt="' + K.escape(file.name) + '" />')
                    .appendTo(photoDiv);
                if (item.objectUrl) {
                    img.attr('src', item.objectUrl);
                }

                K('<span class="ke-delete"></span>')
                    .appendTo(photoDiv)
                    .click(function () {
                        removeFile(item);
                    });

                var statusDiv = K('<div class="ke-status"></div>').appendTo(photoDiv);
                var progressbar = K(
                    '<div class="ke-progressbar">' +
                    '<div class="ke-progressbar-bar"><div class="ke-progressbar-bar-inner"></div></div>' +
                    '<div class="ke-progressbar-percent">0%</div>' +
                    '</div>'
                ).appendTo(statusDiv).hide();
                var message = K('<div class="ke-message">' + lang.pending + '</div>').appendTo(statusDiv);

                item.el = {
                    img: img,
                    status: statusDiv,
                    progressbar: progressbar,
                    inner: K('.ke-progressbar-bar-inner', progressbar),
                    percent: K('.ke-progressbar-percent', progressbar),
                    message: message
                };

                K('<div class="ke-name">' + K.escape(file.name) + '</div>').appendTo(itemDiv);
            }

            /* ---------- 上传队列 ---------- */
            startSpan.click(function () {
                if (activeCount > 0) {
                    return; // 上传进行中，忽略重复点击
                }
                startQueue();
            });

            function startQueue() {
                // 从第一张尚未完成/未开始的文件补满并发窗口
                while (activeCount < CONCURRENT) {
                    var next = null;
                    K.each(queue, function (i, item) {
                        if (!next && item.status === 'QUEUED') {
                            next = item;
                        }
                    });
                    if (!next) {
                        break;
                    }
                    uploadItem(next);
                }
            }

            function uploadItem(item) {
                item.status = 'UPLOADING';
                activeCount++;

                var el = item.el;
                el.progressbar.show();
                el.message.hide();
                el.percent.html('0%');
                el.inner.css('width', '0px');

                var formData = new FormData();
                formData.append(filePostName, item.file, item.file.name);
                var url = K.addParam(uploadJson, 'dir=image');

                var xhr = new XMLHttpRequest();
                item.xhr = xhr;
                xhr.open('POST', url);
                xhr.upload.onprogress = function (e) {
                    if (e.lengthComputable) {
                        var percent = Math.round(e.loaded * 100 / e.total);
                        el.percent.html(percent + '%');
                        el.inner.css('width', Math.round(percent * 80 / 100) + 'px');
                    }
                };
                xhr.onload = function () {
                    item.xhr = null;
                    activeCount--;
                    var data = null;
                    try {
                        data = JSON.parse(xhr.responseText);
                    } catch (e) {
                        data = null;
                    }
                    if (xhr.status === 200 && data && data.error === 0) {
                        // 上传成功：显示服务器返回地址
                        item.status = 'COMPLETE';
                        item.url = data.url;
                        el.img.attr('src', data.url);
                        el.status.hide();
                        el.progressbar.hide();
                        el.message.hide();
                    } else {
                        item.status = 'ERROR1';
                        showMessage(item, (data && data.message) ? data.message : lang.uploadError, true);
                    }
                    pump();
                };
                xhr.onerror = function () {
                    item.xhr = null;
                    activeCount--;
                    item.status = 'ERROR';
                    showMessage(item, lang.uploadError, true);
                    pump();
                };
                xhr.onabort = function () {
                    item.xhr = null;
                    activeCount--;
                    if (item.status === 'UPLOADING') {
                        item.status = 'QUEUED';
                    }
                    pump();
                };
                xhr.send(formData);
            }

            function pump() {
                // 任一请求结束后，若仍有排队文件则继续补位
                while (activeCount < CONCURRENT) {
                    var next = null;
                    K.each(queue, function (i, item) {
                        if (!next && item.status === 'QUEUED') {
                            next = item;
                        }
                    });
                    if (!next) {
                        break;
                    }
                    uploadItem(next);
                }
            }

            function showMessage(item, msg, isError) {
                item.el.status.show();
                item.el.progressbar.hide();
                item.el.message
                    .removeClass('ke-error')
                    .html(K.escape(msg));
                if (isError) {
                    item.el.message.addClass('ke-error');
                }
                item.el.message.show();
            }

            /* ---------- 结果与清理 ---------- */
            function getUrlList() {
                var list = [];
                K.each(queue, function (i, item) {
                    if (item.status === 'COMPLETE' && item.url) {
                        list.push({
                            url: item.url,
                            title: '',
                            width: '',
                            height: '',
                            border: '',
                            align: ''
                        });
                    }
                });
                return list;
            }

            function removeFile(item) {
                if (item.xhr) {
                    item.xhr.abort();
                }
                if (item.objectUrl && window.URL) {
                    URL.revokeObjectURL(item.objectUrl);
                }
                if (item.div) {
                    item.div.remove();
                }
                var idx = -1;
                K.each(queue, function (i, q) {
                    if (q === item) {
                        idx = i;
                    }
                });
                if (idx !== -1) {
                    queue.splice(idx, 1);
                }
                if (!queue.length) {
                    emptyTip.show();
                }
            }

            function removeFiles() {
                // 拷贝后遍历，避免删除过程中修改队列
                var snapshot = queue.slice();
                K.each(snapshot, function (i, item) {
                    removeFile(item);
                });
            }

            function cleanup() {
                K.each(queue, function (i, item) {
                    if (item.xhr) {
                        try {
                            item.xhr.abort();
                        } catch (e) {
                        }
                    }
                    if (item.objectUrl && window.URL) {
                        URL.revokeObjectURL(item.objectUrl);
                    }
                });
                queue = [];
            }

            return dialog;
        };

        /* ---------- 工具栏入口（与原插件行为一致） ---------- */
        self.clickToolbar(name, function () {
            self.plugin.multiImageDialog({
                clickFn: function (urlList) {
                    /* C 方案：无已上传图片时给出明确提示，避免点「全部插入」毫无响应
                       （常见于图片只入队、未点「开始上传」的情形） */
                    if (!urlList || urlList.length === 0) {
                        alert('还没有已上传的图片。请先点击「选择图片」添加图片，再点击「开始上传」，上传完成后再点「全部插入」。');
                        return;
                    }
                    K.each(urlList, function (i, data) {
                        if (self.afterUpload) {
                            self.afterUpload.call(self, data.url, data, 'multiimage');
                        }
                        self.exec('insertimage', data.url, data.title, data.width, data.height, data.border, data.align);
                    });
                    // 上传成功插入后，延迟关闭对话框并聚焦编辑器
                    setTimeout(function () {
                        self.hideDialog().focus();
                    }, 0);
                }
            });
        });
    });

})(KindEditor);