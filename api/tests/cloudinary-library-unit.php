<?php
declare(strict_types=1);
require __DIR__ . '/../src/autoload.php';

use App\Core\ValidationException;
use App\Services\CloudinaryService;
use Cloudinary\Api\Admin\AdminApi;
use Cloudinary\Api\ApiResponse;
use Cloudinary\Api\Exception\ApiError;
use Cloudinary\Api\Upload\UploadApi;
use Cloudinary\Cloudinary;

final class FakeLibraryApi extends AdminApi
{
    public array $rows = [];
    public array $lastOptions = [];
    public function __construct() {}
    public function assets(array $options = []): ApiResponse {
        $this->lastOptions = $options;
        return new ApiResponse(['resources' => $this->rows, 'next_cursor' => 'next-page'], []);
    }
    public function assetsByIds(array|string $publicIds, array $options = []): ApiResponse {
        $this->lastOptions = $options;
        return new ApiResponse(['resources' => $this->rows], []);
    }
}
final class FakeLibraryCloud extends Cloudinary
{
    public function __construct(public FakeLibraryApi $fake) {}
    public function adminApi(): AdminApi { return $this->fake; }
}
$api = new FakeLibraryApi();
$good = ['resource_type' => 'image', 'type' => 'upload', 'format' => 'jpg',
    'public_id' => 'lucebianca/products/a', 'secure_url' => 'https://res.cloudinary.com/example/image/upload/a.jpg'];
$private = array_replace($good, ['public_id' => 'private', 'access_mode' => 'authenticated']);
$foreign = array_replace($good, ['public_id' => 'foreign', 'secure_url' => 'https://example.test/image.jpg']);
$api->rows = [$good, $private, $foreign];
$service = new CloudinaryService(new FakeLibraryCloud($api));
$page = $service->listImages('page-token');
if (count($page['images']) !== 1 || $page['next_cursor'] !== 'next-page' || $api->lastOptions['next_cursor'] !== 'page-token') throw new RuntimeException('Library filtering or pagination failed.');
$images = $service->resolveImages([$good['public_id'], $good['public_id']]);
if (count($images) !== 1 || $images[0]['image_url'] !== $good['secure_url']) throw new RuntimeException('Resolved image mismatch.');
foreach ([[], ['private'], ['foreign'], ['missing'], array_fill(0, 21, 'a'), ["a\n"]] as $bad) {
    try { $service->resolveImages($bad); } catch (ValidationException) { continue; }
    throw new RuntimeException('Invalid or unavailable image was accepted.');
}
echo "Cloudinary library filters unsupported assets and resolves selected IDs against the account.\n";

final class FakeUploadApi extends UploadApi
{
    public array $response = ['secure_url' => 'https://res.cloudinary.com/example/image/upload/a.jpg', 'public_id' => 'folder/a'];
    public array $calls = [];
    public bool $failUpload = false;
    public bool $failDelete = false;
    public function __construct() {}
    public function upload(mixed $file, array $options = []): ApiResponse {
        $this->calls[] = ['upload', $file, $options];
        if ($this->failUpload) throw new ApiError('synthetic provider failure');
        return new ApiResponse($this->response, []);
    }
    public function destroy(string $publicId, array $options = []): ApiResponse {
        $this->calls[] = ['destroy', $publicId];
        if ($this->failDelete) throw new RuntimeException('synthetic provider failure');
        return new ApiResponse(['result' => 'ok'], []);
    }
}
final class FakeUploadCloud extends Cloudinary
{
    public function __construct(public FakeUploadApi $fake) {}
    public function uploadApi(): UploadApi { return $this->fake; }
}
$uploadApi = new FakeUploadApi();
$uploadService = new CloudinaryService(new FakeUploadCloud($uploadApi));
$asset = $uploadService->uploadAsset('synthetic-file', 'custom-folder');
if ($asset !== ['url' => $uploadApi->response['secure_url'], 'public_id' => 'folder/a']
    || $uploadApi->calls[0] !== ['upload', 'synthetic-file', ['folder' => 'custom-folder']]) {
    throw new RuntimeException('Upload response or SDK arguments mismatch.');
}
if (!$uploadService->delete('folder/a') || $uploadApi->calls[1] !== ['destroy', 'folder/a']) {
    throw new RuntimeException('Delete SDK call mismatch.');
}
$uploadApi->response = ['secure_url' => 'https://res.cloudinary.com/example/image/upload/a.jpg'];
try { $uploadService->uploadAsset('synthetic-file'); throw new LogicException('Incomplete upload was accepted.'); }
catch (RuntimeException $e) { if ($e->getMessage() !== 'Cloudinary returned incomplete image metadata.') throw $e; }
$uploadApi->failUpload = true;
try { $uploadService->uploadAsset('synthetic-file'); throw new LogicException('Provider error was accepted.'); }
catch (RuntimeException $e) { if (!$e->getPrevious() instanceof ApiError) throw $e; }
$uploadApi->failDelete = true;
if ($uploadService->delete('folder/a')) throw new RuntimeException('Delete failure should report false.');
echo "Cloudinary SDK upload and delete success, invalid metadata and failure handling passed.\n";
