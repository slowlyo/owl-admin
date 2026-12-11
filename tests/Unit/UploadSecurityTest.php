<?php

namespace Slowlyo\OwlAdmin\Tests\Unit;

use ZipArchive;
use Illuminate\Http\UploadedFile;
use Slowlyo\OwlAdmin\Admin;
use Slowlyo\OwlAdmin\Models\AdminUser;
use Illuminate\Support\Facades\Storage;
use Slowlyo\OwlAdmin\Support\Cores\Database;
use Slowlyo\OwlAdmin\Tests\TestCase;

/**
 * 上传接口安全回归测试 (普通上传、富文本上传与分片上传).
 *
 * 按包内既有约定运行: 在包根目录执行 composer test (phpunit.xml 的 Unit 套件).
 */
class UploadSecurityTest extends TestCase
{
    protected array $chunkIds = [];

    protected array $cleanupPaths = [];

    protected array $tempFiles = [];

    protected function setUp(): void
    {
        parent::setUp();

        Database::make()->up();

        config()->set('cache.default', 'array');
        config()->set('admin.auth.enable', true);
        config()->set('admin.auth.permission', true);
        config()->set('admin.upload.disk', 'public');

        cache()->clear();
    }

    protected function tearDown(): void
    {
        foreach ($this->chunkIds as $uploadId) {
            app('files')->deleteDirectory(storage_path('app/public/chunk/' . $uploadId));

            $tempPath = storage_path('app/chunk-assembled/' . $uploadId . '.tmp');
            if (file_exists($tempPath)) {
                @unlink($tempPath);
            }

            foreach (['files', 'images', 'rich', 'uploads'] as $directory) {
                foreach (glob(storage_path('app/public/' . $directory . '/' . $uploadId . '.*')) ?: [] as $file) {
                    @unlink($file);
                }
            }

            cache()->forget($uploadId);
        }

        foreach ($this->cleanupPaths as $path) {
            Storage::disk('public')->delete($path);
        }

        foreach ($this->tempFiles as $file) {
            if (file_exists($file)) {
                @unlink($file);
            }
        }

        parent::tearDown();
    }

    public function test_chunk_finish_rejects_php_filename_and_creates_no_file(): void
    {
        $this->actingAsUser($this->makeUser('chunk_php_owner'));

        $uploadId = $this->startChunk();
        $content  = '<?php system($_GET["cmd"]); ?>';

        $this->assertSuccessfulChunk($this->uploadChunk($uploadId, 1, $content, 'shell.php'));

        $response = $this->finishChunk($uploadId, 'shell.php', [1 => $content]);

        $response->assertOk()->assertJsonPath('status', 1);
        $this->assertFileDoesNotExist(storage_path('app/public/uploads/' . $uploadId . '.php'));
        $this->assertSame([], glob(storage_path('app/public/uploads/' . $uploadId . '.*')) ?: []);
        $this->assertDirectoryDoesNotExist(storage_path('app/public/chunk/' . $uploadId));
        $this->assertFalse(cache()->has($uploadId));
    }

    public function test_upload_image_rejects_script_content_named_jpg(): void
    {
        $this->actingAsUser($this->makeUser('fake_jpg_owner'));

        $before = glob(storage_path('app/public/images/*')) ?: [];

        $response = $this->post($this->api('upload_image'), [
            'file' => $this->makeFile('shell.jpg', '<?php evil(); ?>'),
        ]);

        $response->assertOk()->assertJsonPath('status', 1);
        $this->assertSame([], array_diff(glob(storage_path('app/public/images/*')) ?: [], $before));
    }

    public function test_chunk_txt_and_zip_assemble_successfully_with_matching_content(): void
    {
        $this->actingAsUser($this->makeUser('chunk_owner'));

        // txt 分片 (故意乱序上传分片)
        $uploadId = $this->startChunk();
        $parts    = [1 => 'hello-', 2 => 'chunk-', 3 => 'world'];

        $this->assertSuccessfulChunk($this->uploadChunk($uploadId, 2, $parts[2], 'hello.txt'));
        $this->assertSuccessfulChunk($this->uploadChunk($uploadId, 1, $parts[1], 'hello.txt'));
        $this->assertSuccessfulChunk($this->uploadChunk($uploadId, 3, $parts[3], 'hello.txt'));

        $response = $this->finishChunk($uploadId, 'hello.txt', $parts);

        $response->assertOk()->assertJsonPath('status', 0)->assertJsonPath('msg', '上传成功')
            ->assertJsonPath('data.value', 'uploads/' . $uploadId . '.txt');
        $this->assertSame('hello-chunk-world', file_get_contents(storage_path('app/public/uploads/' . $uploadId . '.txt')));
        $this->assertDirectoryDoesNotExist(storage_path('app/public/chunk/' . $uploadId));
        $this->assertFalse(cache()->has($uploadId));

        // zip 分片
        $zipContent = $this->makeZipContent('hello.txt', 'zip-payload');
        $half       = intdiv(strlen($zipContent), 2);
        $zipParts   = [1 => substr($zipContent, 0, $half), 2 => substr($zipContent, $half)];

        $zipUploadId = $this->startChunk();
        $this->assertSuccessfulChunk($this->uploadChunk($zipUploadId, 1, $zipParts[1], 'archive.zip'));
        $this->assertSuccessfulChunk($this->uploadChunk($zipUploadId, 2, $zipParts[2], 'archive.zip'));

        $response = $this->finishChunk($zipUploadId, 'archive.zip', $zipParts);

        $response->assertOk()->assertJsonPath('status', 0)
            ->assertJsonPath('data.value', 'uploads/' . $zipUploadId . '.zip');
        $this->assertSame($zipContent, file_get_contents(storage_path('app/public/uploads/' . $zipUploadId . '.zip')));
    }

    public function test_chunk_upload_rejects_another_users_upload_id(): void
    {
        $owner = $this->makeUser('chunk_owner_a');
        $other = $this->makeUser('chunk_owner_b');

        $this->actingAsUser($owner);
        $uploadId = $this->startChunk();

        $this->actingAsUser($other);

        $response = $this->uploadChunk($uploadId, 1, 'stolen', 'hello.txt');

        $response->assertOk()->assertJsonPath('status', 1);
        $this->assertFalse(Storage::disk('public')->exists('chunk/' . $uploadId . '/1'));

        $response = $this->finishChunk($uploadId, 'hello.txt', [1 => 'stolen']);

        $response->assertOk()->assertJsonPath('status', 1);
        // 他人的调用不能删除上传者分片与缓存记录
        $this->assertTrue(cache()->has($uploadId));

        $this->actingAsUser($owner);
        $this->assertSuccessfulChunk($this->uploadChunk($uploadId, 1, 'mine', 'hello.txt'));
        $this->finishChunk($uploadId, 'hello.txt', [1 => 'mine'])
            ->assertOk()->assertJsonPath('status', 0);
    }

    public function test_chunk_upload_rejects_part_number_traversal_and_missing_file(): void
    {
        $this->actingAsUser($this->makeUser('traversal_owner'));

        $uploadId = $this->startChunk();

        $response = $this->post($this->api('upload_chunk'), [
            'uploadId'   => $uploadId,
            'partNumber' => '../evil',
            'file'       => $this->makeFile('hello.txt', 'evil'),
        ]);

        $response->assertOk()->assertJsonPath('status', 1);
        $this->assertFileDoesNotExist(storage_path('app/public/evil'));
        $this->assertFileDoesNotExist(storage_path('app/evil'));
        $this->assertFileDoesNotExist(storage_path('app/public/chunk/evil'));

        // 仅传 uploadId/partNumber 不传 file 时应正常返回失败而非报错
        $response = $this->post($this->api('upload_chunk'), [
            'uploadId'   => $uploadId,
            'partNumber' => '1',
        ]);

        $response->assertOk()->assertJsonPath('status', 1);
    }

    public function test_chunk_finish_rejects_traversal_t_parameter(): void
    {
        $this->actingAsUser($this->makeUser('t_owner'));

        $uploadId = $this->startChunk();
        $content  = 'safe content';

        $this->assertSuccessfulChunk($this->uploadChunk($uploadId, 1, $content, 'hello.txt'));

        $response = $this->finishChunk($uploadId, 'hello.txt', [1 => $content], ['t' => '../../evil']);

        $response->assertOk()->assertJsonPath('status', 1);
        $this->assertSame([], glob(storage_path('app/public/uploads/' . $uploadId . '.*')) ?: []);
        $this->assertFileDoesNotExist(storage_path('app/public/evil/' . $uploadId . '.txt'));
        $this->assertFileDoesNotExist(storage_path('app/evil/' . $uploadId . '.txt'));
    }

    public function test_chunk_finish_rejects_script_content_with_txt_extension(): void
    {
        $this->actingAsUser($this->makeUser('script_txt_owner'));

        $uploadId = $this->startChunk();
        $content  = '<?php system($_GET["cmd"]); ?>';

        $this->assertSuccessfulChunk($this->uploadChunk($uploadId, 1, $content, 'notes.txt'));

        $response = $this->finishChunk($uploadId, 'notes.txt', [1 => $content]);

        $response->assertOk()->assertJsonPath('status', 1);
        $this->assertFileDoesNotExist(storage_path('app/public/uploads/' . $uploadId . '.txt'));
        $this->assertDirectoryDoesNotExist(storage_path('app/public/chunk/' . $uploadId));
        $this->assertFalse(cache()->has($uploadId));
    }

    public function test_chunk_finish_rejects_filename_without_extension(): void
    {
        $this->actingAsUser($this->makeUser('no_ext_owner'));

        $uploadId = $this->startChunk();
        $content  = 'no extension content';

        $this->assertSuccessfulChunk($this->uploadChunk($uploadId, 1, $content, 'LICENSE'));

        $response = $this->finishChunk($uploadId, 'LICENSE', [1 => $content]);

        $response->assertOk()->assertJsonPath('status', 1);
        $this->assertSame([], glob(storage_path('app/public/uploads/' . $uploadId . '*')) ?: []);
    }

    public function test_chunk_flow_works_when_auth_is_disabled(): void
    {
        config()->set('admin.auth.enable', false);

        $uploadId = $this->startChunk();
        $content  = 'guest chunk content';

        $this->assertSuccessfulChunk($this->uploadChunk($uploadId, 1, $content, 'hello.txt'));

        $response = $this->finishChunk($uploadId, 'hello.txt', [1 => $content]);

        $response->assertOk()->assertJsonPath('status', 0)
            ->assertJsonPath('data.value', 'uploads/' . $uploadId . '.txt');
        $this->assertSame($content, file_get_contents(storage_path('app/public/uploads/' . $uploadId . '.txt')));
    }

    public function test_upload_file_rejects_php_and_accepts_txt(): void
    {
        $this->actingAsUser($this->makeUser('file_owner'));

        $response = $this->post($this->api('upload_file'), [
            'file' => $this->makeFile('shell.php', '<?php evil(); ?>'),
        ]);

        $response->assertOk()->assertJsonPath('status', 1);

        $response = $this->post($this->api('upload_file'), [
            'file' => $this->makeFile('note.txt', 'hello upload_file'),
        ]);

        $response->assertOk()->assertJsonPath('status', 0);
        $path = $response->json('data.value');
        $this->assertIsString($path);
        $this->assertStringStartsWith('files/', $path);
        $this->cleanupPaths[] = $path;
        $this->assertSame('hello upload_file', Storage::disk('public')->get($path));
    }

    public function test_upload_image_accepts_png_and_rejects_svg_by_default(): void
    {
        $this->actingAsUser($this->makeUser('image_owner'));

        $response = $this->post($this->api('upload_image'), [
            'file' => $this->makeFile('ok.png', $this->pngContent()),
        ]);

        $response->assertOk()->assertJsonPath('status', 0);
        $path = $response->json('data.value');
        $this->assertIsString($path);
        $this->assertStringStartsWith('images/', $path);
        $this->cleanupPaths[] = $path;
        $this->assertTrue(Storage::disk('public')->exists($path));

        $before = glob(storage_path('app/public/images/*')) ?: [];

        $response = $this->post($this->api('upload_image'), [
            'file' => $this->makeFile('bad.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>'),
        ]);

        $response->assertOk()->assertJsonPath('status', 1);
        $this->assertSame([], array_diff(glob(storage_path('app/public/images/*')) ?: [], $before));
    }

    public function test_low_privilege_user_can_upload_compliant_image(): void
    {
        $user = $this->makeUser('low_privilege');

        $this->assertFalse($user->isAdministrator());

        $this->actingAsUser($user);

        $response = $this->post($this->api('upload_image'), [
            'file' => $this->makeFile('low.png', $this->pngContent()),
        ]);

        $response->assertOk()->assertJsonPath('status', 0);
        $path = $response->json('data.value');
        $this->assertIsString($path);
        $this->cleanupPaths[] = $path;
    }

    public function test_upload_rich_distinguishes_image_and_video_fields(): void
    {
        $this->actingAsUser($this->makeUser('rich_owner'));

        $response = $this->post($this->api('upload_rich'), [
            'wangeditor-uploaded-image' => $this->makeFile('rich.png', $this->pngContent()),
        ]);

        $response->assertOk()->assertJsonPath('status', 0)->assertJsonPath('errno', 0);
        $this->registerRichCleanup($response->json('data.url'));

        // 图片字段误传视频扩展名应被拒绝
        $response = $this->post($this->api('upload_rich'), [
            'wangeditor-uploaded-image' => $this->makeFile('rich.mp4', $this->mp4Content()),
        ]);

        $response->assertOk()->assertJsonPath('status', 1)->assertJsonPath('errno', 1);

        $response = $this->post($this->api('upload_rich'), [
            'wangeditor-uploaded-video' => $this->makeFile('rich.mp4', $this->mp4Content()),
        ]);

        $response->assertOk()->assertJsonPath('status', 0)->assertJsonPath('errno', 0);
        $this->registerRichCleanup($response->json('data.url'));

        // 视频字段误传图片扩展名应被拒绝
        $response = $this->post($this->api('upload_rich'), [
            'wangeditor-uploaded-video' => $this->makeFile('rich.png', $this->pngContent()),
        ]);

        $response->assertOk()->assertJsonPath('status', 1)->assertJsonPath('errno', 1);
    }

    public function test_configured_extensions_are_extendable_but_hard_denied_extensions_still_rejected(): void
    {
        $this->actingAsUser($this->makeUser('config_owner'));

        config()->set('admin.upload.extensions.file', ['txt', 'xyz', 'php']);
        config()->set('admin.upload.extensions.image', ['png', 'svg']);

        // 自定义清单内新扩展名可上传
        $response = $this->post($this->api('upload_file'), [
            'file' => $this->makeFile('data.xyz', 'plain text payload'),
        ]);

        $response->assertOk()->assertJsonPath('status', 0);
        $path = $response->json('data.value');
        $this->assertIsString($path);
        $this->cleanupPaths[] = $path;

        // php 即使写入自定义清单也必须被硬拒绝
        $response = $this->post($this->api('upload_file'), [
            'file' => $this->makeFile('shell.php', '<?php evil(); ?>'),
        ]);

        $response->assertOk()->assertJsonPath('status', 1);

        // svg 即使写入图片自定义清单也必须被硬拒绝
        $response = $this->post($this->api('upload_image'), [
            'file' => $this->makeFile('bad.svg', '<svg xmlns="http://www.w3.org/2000/svg" onload="alert(1)"></svg>'),
        ]);

        $response->assertOk()->assertJsonPath('status', 1);
    }

    protected function makeUser(string $username): AdminUser
    {
        AdminUser::query()->insert([
            'username'   => $username,
            'password'   => bcrypt('password'),
            'name'       => $username,
            'enabled'    => 1,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        return AdminUser::query()->where('username', $username)->firstOrFail();
    }

    protected function actingAsUser(AdminUser $user): void
    {
        $this->actingAs($user, Admin::config('admin.auth.guard'));
    }

    protected function api(string $path): string
    {
        return '/' . trim((string) config('admin.route.prefix', 'admin-api'), '/') . '/' . $path;
    }

    protected function makeFile(string $name, string $content, ?string $mime = null): UploadedFile
    {
        $path = tempnam(sys_get_temp_dir(), 'owl-upload-');

        file_put_contents($path, $content);

        $this->tempFiles[] = $path;

        return new UploadedFile($path, $name, $mime, UPLOAD_ERR_OK, true);
    }

    protected function startChunk(): string
    {
        $response = $this->post($this->api('upload_chunk_start'));

        $response->assertOk()->assertJsonPath('status', 0);

        $uploadId = $response->json('data.uploadId');

        $this->assertIsString($uploadId);
        $this->assertNotSame('', $uploadId);

        $this->chunkIds[] = $uploadId;

        return $uploadId;
    }

    protected function uploadChunk(string $uploadId, $partNumber, string $content, string $filename)
    {
        return $this->post($this->api('upload_chunk'), [
            'uploadId'   => $uploadId,
            'partNumber' => $partNumber,
            'file'       => $this->makeFile($filename, $content),
        ]);
    }

    protected function assertSuccessfulChunk($response): void
    {
        $response->assertOk()->assertJsonPath('status', 0);
        $this->assertIsString($response->json('data.eTag'));
    }

    protected function finishChunk(string $uploadId, string $filename, array $partsByNumber, array $extra = [])
    {
        $partList = [];

        foreach ($partsByNumber as $partNumber => $content) {
            $partList[] = ['partNumber' => (string) $partNumber, 'eTag' => md5($content)];
        }

        return $this->post($this->api('upload_chunk_finish'), array_merge([
            'uploadId' => $uploadId,
            'filename' => $filename,
            'partList' => $partList,
        ], $extra));
    }

    protected function registerRichCleanup($url): void
    {
        $this->assertIsString($url);

        $path = parse_url($url, PHP_URL_PATH);

        if (is_string($path) && str_contains($path, '/storage/')) {
            $this->cleanupPaths[] = substr($path, strpos($path, '/storage/') + strlen('/storage/'));
        }
    }

    protected function pngContent(): string
    {
        return base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8Xw8AAwMCAO+ip1sAAAAASUVORK5CYII=');
    }

    protected function mp4Content(): string
    {
        return "\x00\x00\x00\x18ftypmp42\x00\x00\x00\x00mp42mp41" . str_repeat("\x00", 32);
    }

    protected function makeZipContent(string $entry, string $payload): string
    {
        $path = tempnam(sys_get_temp_dir(), 'owl-zip-') . '.zip';

        $zip = new ZipArchive();

        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString($entry, $payload);
        $zip->close();

        $this->tempFiles[] = $path;

        return file_get_contents($path);
    }
}
