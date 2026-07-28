<?php
namespace App\Services;

use App\Models\VideoPart;
use App\Services\BilibiliService;
use App\Services\BilibiliSuspendService;
use Illuminate\Support\Facades\Log;
use App\Services\DownloadFilterService;
use App\Services\SettingsService;

class DownloadVideoService
{
    public string $downloadFolder = 'videos';

    public function __construct(
        public DownloadFilterService $downloadFilterService,
        public SettingsService $settingsService,
        public BilibiliService $bilibiliService,
        public BilibiliSuspendService $bilibiliSuspendService
    ) {
        $this->createDownloadDirectory();
    }

    public function createDownloadDirectory(): void
    {
        $path = storage_path('app/public/' . $this->downloadFolder);
        if (! is_dir($path)) {
            mkdir($path, 0644);
            if (! is_dir($path)) {
                throw new \Exception("下载路径不存在, 创建失败");
            }
        }
    }

    protected function getDownloadPath(string $id, int $part = 1): string
    {

        $path = storage_path('app/public/' . $this->downloadFolder);
        if ($part === 1) {
            return sprintf('%s/%s.mp4', $path, $id);
        }
        return sprintf('%s/%s.part%d.mp4', $path, $id, $part);
    }

    public function getDownloadHashPath(string $id, int $part = 1): string
    {
        $path = storage_path('app/public/' . $this->downloadFolder);
        if ($part === 1) {
            return sprintf('%s/%s.mp4.hash', $path, $id);
        }
        return sprintf('%s/%s.part%d.mp4.hash', $path, $id, $part);
    }

    public function getDownloadHash(string $savePath): ?string
    {
        $hashPath = sprintf('%s.hash', $savePath);
        if (is_file($hashPath)) {
            return trim(file_get_contents($hashPath));
        }
        return null;
    }

    public function saveDownloadHash(string $savePath, string $hash): void
    {
        $hashPath = sprintf('%s.hash', $savePath);
        file_put_contents($hashPath, $hash);
    }

    public function getVideoPartValidFilePath(VideoPart $videoPart): ?string
    {

        $savePath = $this->getDownloadPath($videoPart->video_id, $videoPart->page);
        $hashPath = $this->getDownloadHashPath($videoPart->video_id, $videoPart->page);
        if (is_file($savePath) && is_file($hashPath)) {
            return $savePath;
        }

        $savePath = $this->getDownloadPath($videoPart->video_id, $videoPart->cid);
        $hashPath = $this->getDownloadHashPath($videoPart->video_id, $videoPart->cid);
        if (is_file($savePath) && is_file($hashPath)) {
            return $savePath;
        }

        return null;
    }

    public function getOldDownloadPath(string $id, int $part = 1): string
    {

        $path = storage_path('app/public/' . $this->downloadFolder);
        if ($part === 1) {
            return sprintf('%s/%s.mp4', $path, $id);
        }
        return sprintf('%s/%s.part%d.mp4', $path, $id, $part);
    }

    public function buildVideoPartFilePath(VideoPart $videoPart): string
    {
        return $this->getDownloadPath($videoPart->video_id, $videoPart->cid);
    }

    /**
     * Clean stale yt-dlp format fragments left by previously interrupted runs.
     * yt-dlp writes per-format temporary files like "<base>.f<fmt>.mp4" / ".m4a"
     * before merging them. If a previous attempt crashed (old 60s timeout kills
     * left many such partials), yt-dlp's resume logic on the next attempt sees
     * the stale fragment files, prints "has already been downloaded" and skips
     * re-fetching them, then ffmpeg merge fails because the partials don't form
     * a valid input. Delete any "<base>.f*.*" leftovers before spawning yt-dlp
     * so each download starts from a clean state.
     *
     * Safe: only matches "<base>.fXXX.<ext>" patterns and never the '<base>.mp4'
     * merged output or the '<base>.mp4.hash' PHP-managed hash file.
     */
    public function cleanStaleFragments(string $savePath): int
    {
        $dir  = dirname($savePath);
        $base = pathinfo($savePath, PATHINFO_FILENAME);
        if ($base === '' || !is_dir($dir)) {
            return 0;
        }
        $pattern = $dir . '/' . $base . '.f*.*';
        $files   = glob($pattern) ?: [];
        $removed = 0;
        foreach ($files as $file) {
            if (is_file($file)) {
                @unlink($file);
                $removed++;
            }
        }
        if ($removed > 0) {
            Log::info('Cleaned stale yt-dlp fragment files', ['savePath' => $savePath, 'removed' => $removed]);
        }
        return $removed;
    }
    /**
     * 视频文件和hash同时存在才认为有效
     */
    public function hasVideoFile(VideoPart $videoPart): bool
    {
        $result = $this->getVideoPartValidFilePath($videoPart);
        if ($result) {
            return true;
        }
        return false;
    }

    public function deleteVideoPartFile(VideoPart $videoPart): void
    {
        $savePath = $this->getDownloadPath($videoPart->video_id, $videoPart->page);
        $hashPath = $this->getDownloadHashPath($videoPart->video_id, $videoPart->page);
        if (is_file($savePath)) {
            unlink($savePath);
        }
        if (is_file($hashPath)) {
            unlink($hashPath);
        }

        $savePath = $this->getDownloadPath($videoPart->video_id, $videoPart->cid);
        $hashPath = $this->getDownloadHashPath($videoPart->video_id, $videoPart->cid);
        if (is_file($savePath)) {
            unlink($savePath);
        }
        if (is_file($hashPath)) {
            unlink($hashPath);
        }
    }
}
