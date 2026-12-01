<?php

namespace App\Services;

use App\Core\Env;
use App\Core\ErrorLogger;
use Cloudinary\Api\Exception\ApiError as CloudinaryApiError;
use Cloudinary\Cloudinary;
use RuntimeException;

/**
 * CloudinaryService — thin wrapper around the official cloudinary_php SDK.
 *
 * Reads CLOUDINARY_CLOUD_NAME / CLOUDINARY_API_KEY / CLOUDINARY_API_SECRET
 * from .env (never hardcoded) and exposes exactly what the API needs:
 * upload a local file → secure URL, and best-effort delete by public id.
 *
 * We deliberately use the vendor SDK for the signed upload request instead
 * of hand-rolling it — signing is crypto-adjacent and a vetted library is
 * the safer choice (spec 3.1).
 */
final class CloudinaryService
{
    private Cloudinary $cloudinary;

    public function __construct(?Cloudinary $client = null)
    {
        if ($client !== null) {
            $this->cloudinary = $client;
            return;
        }
        $cloudName = (string) Env::get('CLOUDINARY_CLOUD_NAME', '');
        $apiKey    = (string) Env::get('CLOUDINARY_API_KEY', '');
        $apiSecret = (string) Env::get('CLOUDINARY_API_SECRET', '');

        if ($cloudName === '' || $apiKey === '' || $apiSecret === '') {
            throw new RuntimeException(
                'Cloudinary credentials are missing from .env (CLOUDINARY_CLOUD_NAME/API_KEY/API_SECRET).'
            );
        }

        $this->cloudinary = new Cloudinary([
            'cloud' => [
                'cloud_name' => $cloudName,
                'api_key'    => $apiKey,
                'api_secret' => $apiSecret,
            ],
            'url'   => ['secure' => true],
            'api'   => ['timeout' => 15, 'connection_timeout' => 5],
        ]);
    }

    /** Only public raster images returned by the configured account are reusable. */
    private static function libraryImage(array $asset): ?array
    {
        $url = $asset['secure_url'] ?? null;
        $id = $asset['public_id'] ?? null;
        if (($asset['resource_type'] ?? '') !== 'image' || ($asset['type'] ?? '') !== 'upload'
            || !in_array($asset['format'] ?? '', ['jpg', 'jpeg', 'png', 'webp', 'gif'], true)
            || !empty($asset['access_control']) || ($asset['access_mode'] ?? 'public') !== 'public'
            || !is_string($id) || $id === '' || strlen($id) > 255
            || !is_string($url) || strlen($url) > 500
            || parse_url($url, PHP_URL_SCHEME) !== 'https'
            || parse_url($url, PHP_URL_HOST) !== 'res.cloudinary.com') return null;
        return ['public_id' => $id, 'image_url' => $url];
    }

    public function listImages(?string $cursor = null): array
    {
        $options = ['resource_type' => 'image', 'type' => 'upload', 'max_results' => 30];
        if ($cursor !== null && $cursor !== '') $options['next_cursor'] = $cursor;
        $response = $this->cloudinary->adminApi()->assets($options);
        $images = [];
        foreach ($response['resources'] ?? [] as $asset) {
            $image = is_array($asset) ? self::libraryImage($asset) : null;
            if ($image !== null) $images[] = $image;
        }
        return ['images' => $images, 'next_cursor' => $response['next_cursor'] ?? null];
    }

    /** Resolve identifiers through the account API; never accept a caller's URL. */
    public function resolveImages(array $publicIds): array
    {
        if (!array_is_list($publicIds) || count($publicIds) < 1 || count($publicIds) > 20) {
            throw new \App\Core\ValidationException(['public_ids' => 'Choose between 1 and 20 images.']);
        }
        foreach ($publicIds as $id) {
            if (!is_string($id) || trim($id) === '' || strlen($id) > 255 || preg_match('/[\x00-\x1f\x7f]/', $id)) {
                throw new \App\Core\ValidationException(['public_ids' => 'Invalid image identifier.']);
            }
        }
        $publicIds = array_values(array_unique($publicIds));
        $response = $this->cloudinary->adminApi()->assetsByIds($publicIds, ['resource_type' => 'image', 'type' => 'upload']);
        $found = [];
        foreach ($response['resources'] ?? [] as $asset) {
            $image = is_array($asset) ? self::libraryImage($asset) : null;
            if ($image !== null) $found[$image['public_id']] = $image;
        }
        $images = [];
        foreach ($publicIds as $id) {
            if (!isset($found[$id])) {
                throw new \App\Core\ValidationException(['public_ids' => 'An image is unavailable or unsupported. Reload the library and choose again.']);
            }
            $images[] = $found[$id];
        }
        return $images;
    }

    /**
     * Uploads a local file to Cloudinary and returns its secure URL.
     *
     * @param string $filePath Absolute path of the file to upload.
     * @param string $folder   Cloudinary folder to store it under.
     *
     * @return string The secure (https) URL, ready to store in product_images.
     *
     * @throws RuntimeException When Cloudinary rejects the upload.
     */
    public function upload(string $filePath, string $folder = 'lucebianca/products'): string
    {
        return $this->uploadAsset($filePath, $folder)['url'];
    }

    /**
     * Upload an asset and retain its public identifier for compensation if a
     * later persistence step fails.
     *
     * @return array{url: string, public_id: string}
     */
    public function uploadAsset(string $filePath, string $folder = 'lucebianca/products'): array
    {
        try {
            $response = $this->cloudinary->uploadApi()->upload($filePath, ['folder' => $folder]);
            $url      = $response['secure_url'] ?? null;
            $publicId = $response['public_id'] ?? null;
        } catch (CloudinaryApiError $e) {
            throw new RuntimeException('Cloudinary upload failed: ' . $e->getMessage(), 0, $e);
        }

        if (!is_string($url) || $url === '' || !is_string($publicId) || $publicId === '') {
            throw new RuntimeException('Cloudinary returned incomplete image metadata.');
        }

        return ['url' => $url, 'public_id' => $publicId];
    }

    /**
     * Duration-deletes an image by its public id (best effort; used for
     * cleanup of test/uploaded images). Missing assets are ignored.
     */
    public function delete(string $publicId): bool
    {
        try {
            $this->cloudinary->uploadApi()->destroy($publicId);
            return true;
        } catch (\Throwable) {
            ErrorLogger::logEvent('warning', 'Cloudinary compensation failed.', null, [
                'provider' => 'cloudinary',
                'asset_identifier_present' => $publicId !== '',
            ]);
            return false;
        }
    }
}
