<?php

namespace Slowlyo\OwlAdmin\Traits;

use Slowlyo\OwlAdmin\Admin;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Storage;

trait UploadTrait
{
    /**
     * 图片上传路径
     *
     * @return string
     */
    public function uploadImagePath()
    {
        return admin_url('upload_image');
    }

    public function uploadImage()
    {
        return $this->upload('image');
    }

    /**
     * 文件上传路径
     *
     * @return string
     */
    public function uploadFilePath()
    {
        return admin_url('upload_file');
    }

    public function uploadFile()
    {
        return $this->upload();
    }

    /**
     * 富文本编辑器上传路径
     *
     * @return string
     */
    public function uploadRichPath($needPrefix = false)
    {
        return admin_url('upload_rich', $needPrefix);
    }

    public function uploadRich()
    {
        $fromWangEditor = false;
        $type           = 'rich_image';
        $file           = request()->file('file');

        if (!$file) {
            $fromWangEditor = true;
            $file           = request()->file('wangeditor-uploaded-image');

            if (!$file) {
                $file = request()->file('wangeditor-uploaded-video');
                $type = 'rich_video';
            }
        } elseif ($this->isRichVideoExtension($file)) {
            // amis 富文本视频回填到同一接收地址时也走视频白名单校验
            $type = 'rich_video';
        }

        if (!$file) {
            return $this->response()->additional(['errno' => 1])->fail(admin_trans('admin.upload_file_error'));
        }

        if (!$this->validateUploadedFile($file, $type)) {
            return $this->response()->additional(['errno' => 1])->fail(admin_trans('admin.upload_file_error'));
        }

        $path = $file->store(Admin::config('admin.upload.directory.rich'), Admin::config('admin.upload.disk'));

        $link = Storage::disk(Admin::config('admin.upload.disk'))->url($path);

        if ($fromWangEditor) {
            return $this->response()->additional(['errno' => 0])->success(['url' => $link]);
        }

        return $this->response()->additional(compact('link'))->success(compact('link'));
    }

    protected function upload($type = 'file')
    {
        $file = request()->file('file');

        if (!$file) {
            return $this->response()->fail(admin_trans('admin.upload_file_error'));
        }

        if (!$this->validateUploadedFile($file, $type)) {
            return $this->response()->fail(admin_trans('admin.upload_file_error'));
        }

        $path = $file->store(Admin::config('admin.upload.directory.' . $type), Admin::config('admin.upload.disk'));

        return $this->response()->success(['value' => $path]);
    }

    public function chunkUploadStart()
    {
        $uploadId = (string) Str::uuid();

        // 记录与当前用户的绑定关系, 校验在 chunkUpload/chunkUploadFinish 时进行
        // auth 关闭或无当前用户时 user_id 为 null, 记录依然存在并参与后续归属校验
        cache()->put($uploadId, ['user_id' => $this->chunkUploadCurrentUserId()], 600);

        app('filesystem')->makeDirectory(storage_path('app/public/chunk/' . $uploadId));

        return $this->response()->success(compact('uploadId'));
    }

    public function chunkUpload()
    {
        $uploadId   = request('uploadId');
        $partNumber = $this->parseChunkPartNumber(request('partNumber'));
        $file       = request()->file('file');

        if (!is_string($uploadId) || !Str::isUuid($uploadId) || !$this->validateChunkUpload($uploadId)
            || $partNumber === null || !$file || !$file->isValid()) {
            return $this->response()->fail('分片上传失败');
        }

        $path = 'chunk/' . $uploadId;

        $file->storeAs($path, (string) $partNumber, 'public');

        $eTag = md5(Storage::disk('public')->get($path . '/' . $partNumber));

        return $this->response()->success(compact('eTag'));
    }

    public function chunkUploadFinish()
    {
        $fileName = request('filename');
        $partList = request('partList');
        $uploadId = request('uploadId');
        $type     = request('t', 'uploads');

        // uploadId 只接受 UUID 格式, 同时校验缓存记录存在、归属当前用户并刷新 TTL
        // 归属校验不通过时不清理分片目录与缓存, 避免他人借此删除上传者的分片
        if (!is_string($uploadId) || !Str::isUuid($uploadId) || !$this->validateChunkUpload($uploadId)) {
            return $this->response()->fail('分片上传失败');
        }

        $cleanup = function ($message = '分片上传失败') use ($uploadId) {
            $this->cleanupChunkUpload($uploadId);

            return $this->response()->fail($message);
        };

        // 目录参数 t 只接受允许名单内的单个目录名 (默认 uploads 与历史行为一致):
        // amis 分片协议本身不发送 t (finishChunk 只发送 uploadId/key/filename/partList),
        // 目录穿越类取值直接拒绝
        if (!is_string($type) || !preg_match('/^[a-zA-Z0-9_-]+$/', $type)) {
            return $cleanup();
        }

        $allowedTypes = array_unique(array_filter(array_merge(
            ['uploads', 'images', 'files', 'rich', 'image', 'file', 'video', 'videos', 'audio', 'audios'],
            array_keys((array) Admin::config('admin.upload.directory', [])),
            array_values((array) Admin::config('admin.upload.directory', []))
        )));

        if (!in_array($type, $allowedTypes, true)) {
            return $cleanup();
        }

        if (!is_string($fileName) || trim($fileName) === '' || str_contains($fileName, "\0")) {
            return $cleanup();
        }

        $fileName = basename(str_replace('\\', '/', $fileName));

        if (str_starts_with(strtolower($fileName), '.ht') || str_starts_with(strtolower($fileName), '.env')) {
            return $cleanup();
        }

        // 只取 basename 后的扩展名并按普通文件白名单校验 (硬拒绝清单同样生效)
        $ext = strtolower(pathinfo($fileName, PATHINFO_EXTENSION));

        if ($ext === '' || $this->isBlockedUploadExtension($ext) || !in_array($ext, $this->getUploadAllowedExtensions('file'), true)) {
            return $cleanup();
        }

        if (!is_array($partList) || $partList === []) {
            return $cleanup();
        }

        $parts = [];
        $seen  = [];

        foreach ($partList as $part) {
            if (!is_array($part) || !array_key_exists('partNumber', $part) || !array_key_exists('eTag', $part)) {
                return $cleanup();
            }

            $partNumber = $this->parseChunkPartNumber($part['partNumber']);

            if ($partNumber === null || isset($seen[$partNumber]) || !is_scalar($part['eTag']) || (string) $part['eTag'] === '') {
                return $cleanup();
            }

            $seen[$partNumber] = true;
            $parts[]           = ['partNumber' => $partNumber, 'eTag' => (string) $part['eTag']];
        }

        usort($parts, fn($a, $b) => $a['partNumber'] <=> $b['partNumber']);

        // 先拼到 public 目录之外的暂存路径, 通过真实 MIME 校验后再落到最终路径,
        // 避免校验失败时在最终路径留下半成品文件
        $tempPath = storage_path('app/chunk-assembled/' . $uploadId . '.tmp');

        make_dir(dirname($tempPath));

        if (file_exists($tempPath)) {
            @unlink($tempPath);
        }

        foreach ($parts as $part) {
            $partNumber = $part['partNumber'];
            $partPath   = 'chunk/' . $uploadId . '/' . $partNumber;

            if (!Storage::disk('public')->exists($partPath)) {
                return $cleanup();
            }

            $content = Storage::disk('public')->get($partPath);

            if ($content === null || !hash_equals(strtolower($part['eTag']), strtolower(md5($content)))) {
                return $cleanup('分片上传失败');
            }

            if (file_put_contents($tempPath, $content, FILE_APPEND) === false) {
                return $cleanup();
            }
        }

        clearstatcache(true, $tempPath);

        $mime = $this->normalizeUploadMimeType(mime_content_type($tempPath) ?: '');

        if ($this->isBlockedUploadMimeType($mime)) {
            return $cleanup();
        }

        $path     = $type . '/' . $uploadId . '.' . $ext;
        $fullPath = storage_path('app/public/' . $path);

        make_dir(dirname($fullPath));

        $targetDir = realpath(dirname($fullPath));
        if (!$targetDir || !str_starts_with($targetDir, realpath(storage_path('app/public')) ?: storage_path('app/public'))) {
            return $cleanup();
        }

        if (!@rename($tempPath, $fullPath)) {
            if (!@copy($tempPath, $fullPath)) {
                return $cleanup();
            }

            @unlink($tempPath);
        }

        $this->cleanupChunkUpload($uploadId);

        return $this->response()->success(['value' => $path], '上传成功');
    }

    /**
     * 校验普通/图片/富文本上传文件: 客户端扩展名白名单 + 硬拒绝清单 + 真实 MIME.
     *
     * @param UploadedFile|null $file
     * @param string            $type image|file|rich_image|rich_video
     */
    protected function validateUploadedFile($file, string $type): bool
    {
        if (!$file) {
            return false;
        }

        if (method_exists($file, 'isValid') && !$file->isValid()) {
            return false;
        }

        $ext = strtolower(pathinfo((string) $file->getClientOriginalName(), PATHINFO_EXTENSION));

        if ($ext === '' || $this->isBlockedUploadExtension($ext) || !in_array($ext, $this->getUploadAllowedExtensions($type), true)) {
            return false;
        }

        $mime = $this->normalizeUploadMimeType($file->getMimeType());

        if ($mime === '' || $this->isBlockedUploadMimeType($mime)) {
            return false;
        }

        if ($type === 'image' || $type === 'rich_image') {
            $expected = [
                'jpg'  => ['image/jpeg'],
                'jpeg' => ['image/jpeg'],
                'png'  => ['image/png'],
                'gif'  => ['image/gif'],
                'webp' => ['image/webp'],
                'bmp'  => ['image/bmp', 'image/x-bmp', 'image/x-ms-bmp', 'image/x-bitmap'],
            ];

            // 白名单中已知的图片扩展名要求真实 MIME 与之匹配; 自定义扩展名要求真实 MIME 为图片类型
            return isset($expected[$ext]) ? in_array($mime, $expected[$ext], true) : str_starts_with($mime, 'image/');
        }

        if ($type === 'rich_video') {
            $expected = [
                'mp4'  => ['video/mp4', 'application/mp4'],
                'm4v'  => ['video/mp4', 'video/x-m4v', 'application/mp4'],
                'webm' => ['video/webm'],
                'mov'  => ['video/quicktime'],
                'avi'  => ['video/x-msvideo', 'video/avi'],
            ];

            return isset($expected[$ext]) ? in_array($mime, $expected[$ext], true) : str_starts_with($mime, 'video/');
        }

        return true;
    }

    protected function isRichVideoExtension($file): bool
    {
        $ext = strtolower(pathinfo((string) $file->getClientOriginalName(), PATHINFO_EXTENSION));

        if ($ext === '') {
            return false;
        }

        return in_array($ext, $this->getUploadAllowedExtensions('rich_video'), true)
            && !in_array($ext, $this->getUploadAllowedExtensions('rich_image'), true);
    }

    /**
     * 获取允许的扩展名清单: 优先取 config/admin.php 中 upload.extensions 的配置,
     * 未配置时 (如已发布的旧 config) 使用与新 config 一致的内建默认值.
     * 无论配置如何, 硬拒绝清单中的后缀始终会被剔除.
     */
    protected function getUploadAllowedExtensions(string $type): array
    {
        $defaults = [
            'image'      => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'],
            'file'       => [
                'txt', 'csv', 'json', 'log', 'md', 'pdf',
                'doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx', 'rtf', 'odt', 'ods', 'odp', 'epub',
                'zip', 'rar', '7z', 'tar', 'gz', 'bz2', 'xz',
                'jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp',
                'mp3', 'wav', 'ogg', 'flac', 'm4a',
                'mp4', 'webm', 'mov', 'm4v', 'avi', 'mkv',
            ],
            'rich_image' => ['jpg', 'jpeg', 'png', 'gif', 'webp', 'bmp'],
            'rich_video' => ['mp4', 'webm', 'mov', 'm4v'],
        ];

        $configured = Admin::config('admin.upload.extensions.' . $type, null);

        if ($configured === null && $type === 'rich_image') {
            $configured = Admin::config('admin.upload.extensions.image', null);
        }

        if ($configured === null) {
            $configured = $defaults[$type] ?? $defaults['file'];
        }

        if (is_string($configured)) {
            $configured = explode(',', $configured);
        }

        if (!is_array($configured)) {
            $configured = [];
        }

        $extensions = [];

        foreach ($configured as $extension) {
            $extension = strtolower(ltrim(trim((string) $extension), '.'));

            if (preg_match('/^[a-z0-9]{1,10}$/', $extension)) {
                $extensions[] = $extension;
            }
        }

        return array_values(array_unique(array_diff($extensions, $this->blockedUploadExtensions())));
    }

    protected function isBlockedUploadExtension(string $ext): bool
    {
        return in_array($ext, $this->blockedUploadExtensions(), true);
    }

    /**
     * 可执行/脚本类后缀硬拒绝清单: 不受 upload.extensions 配置影响.
     */
    protected function blockedUploadExtensions(): array
    {
        return [
            'php', 'php3', 'php4', 'php5', 'php7', 'php8', 'pht', 'phps', 'phtml', 'phar', 'env', 'cer', 'htpasswd',
            'exe', 'com', 'bat', 'cmd', 'sh', 'bash', 'zsh', 'ps1', 'vbs', 'scr', 'hta', 'msi', 'dll', 'so',
            'asp', 'aspx', 'asa', 'asax', 'ascx', 'ashx', 'asmx', 'axd',
            'jsp', 'jspx', 'jsw', 'jspf', 'jhtml',
            'shtml', 'shtm', 'stm', 'html', 'htm', 'xhtml', 'xhtm',
            'svg', 'svgz', 'js', 'mjs', 'cjs',
            'pl', 'perl', 'py', 'rb', 'cgi', 'fcgi', 'swf', 'jar', 'war', 'htaccess',
        ];
    }

    protected function isBlockedUploadMimeType(string $mime): bool
    {
        return $mime !== '' && in_array($mime, $this->blockedUploadMimeTypes(), true);
    }

    protected function normalizeUploadMimeType($mime): string
    {
        $mime = strtolower(trim((string) $mime));

        if (($pos = strpos($mime, ';')) !== false) {
            $mime = trim(substr($mime, 0, $pos));
        }

        return $mime;
    }

    /**
     * 脚本类真实 MIME 硬拒绝清单: 不受扩展名配置影响.
     */
    protected function blockedUploadMimeTypes(): array
    {
        return [
            'text/x-php', 'application/x-httpd-php', 'application/x-php', 'application/php',
            'text/html', 'application/xhtml+xml',
            'text/javascript', 'application/javascript', 'application/x-javascript',
            'image/svg+xml',
            'text/x-shellscript', 'application/x-sh',
            'text/x-python', 'text/x-perl', 'text/x-ruby',
            'application/x-executable', 'application/x-dosexec', 'application/x-msdownload', 'application/x-msdos-program', 'application/x-msi',
            'application/x-cgi',
        ];
    }

    protected function chunkUploadCurrentUserId(): ?string
    {
        $user = null;

        try {
            $user = Admin::user();
        } catch (\Throwable) {
            $user = null;
        }

        if (!$user) {
            try {
                $id = auth()->id();
            } catch (\Throwable) {
                $id = null;
            }

            return $id === null ? null : (string) $id;
        }

        $id = method_exists($user, 'getAuthIdentifier') ? $user->getAuthIdentifier() : ($user->id ?? null);

        return $id === null ? null : (string) $id;
    }

    /**
     * 校验分片缓存记录存在且归属当前用户, 通过后刷新 TTL.
     */
    protected function validateChunkUpload(string $uploadId): bool
    {
        $record = cache()->get($uploadId);

        if (!is_array($record) || !array_key_exists('user_id', $record)) {
            return false;
        }

        if ((string) ($record['user_id'] ?? '') !== (string) ($this->chunkUploadCurrentUserId() ?? '')) {
            return false;
        }

        cache()->put($uploadId, $record, 600);

        return true;
    }

    protected function parseChunkPartNumber($partNumber): ?int
    {
        if (!is_int($partNumber) && !is_string($partNumber)) {
            return null;
        }

        $partNumber = filter_var($partNumber, FILTER_VALIDATE_INT);

        return $partNumber !== false && $partNumber > 0 ? $partNumber : null;
    }

    protected function cleanupChunkUpload(string $uploadId): void
    {
        app('files')->deleteDirectory(storage_path('app/public/chunk/' . $uploadId));

        $tempPath = storage_path('app/chunk-assembled/' . $uploadId . '.tmp');

        if (file_exists($tempPath)) {
            @unlink($tempPath);
        }

        cache()->forget($uploadId);
    }
}
