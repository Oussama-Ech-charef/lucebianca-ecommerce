<?php

namespace App\Controllers\Admin;

use App\Controllers\Controller;
use App\Core\Request;
use App\Services\CloudinaryService;

final class MediaController extends Controller
{
    public function index(Request $request): never
    {
        $cursor = $request->query('cursor');
        if ($cursor !== null && (!is_string($cursor) || strlen($cursor) > 2048)) {
            $this->error('Invalid library cursor.', 422);
        }
        try {
            $data = (new CloudinaryService())->listImages($cursor);
        } catch (\Throwable) {
            $this->error('The image library is unavailable. Please try again.', 502);
        }
        $this->json(['data' => $data]);
    }
}
