<?php

namespace App\Jobs;

use App\Models\ImageFile;
use GdImage;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Storage;

class CompressImage implements ShouldQueue
{
    use Queueable, SerializesModels;

    public int $tries = 3;

    /**
     * The image may be deleted before the queue gets to this job.
     */
    public bool $deleteWhenMissingModels = true;

    public function __construct(public ImageFile $file)
    {
    }

    public function handle(): void
    {
        $disk = Storage::disk($this->file->disk);

        if (! $disk->exists($this->file->path)) {
            return;
        }

        $contents = $disk->get($this->file->path);
        $source = @imagecreatefromstring($contents);

        if ($source === false) {
            $this->file->update(['status' => 'failed']);

            return;
        }

        $width = imagesx($source);
        $height = imagesy($source);

        $compressed = $this->encode($source);
        unset($source);

        $originalPath = $this->file->path;
        $path = $originalPath;
        $mime = $this->file->mime;

        if ($compressed !== null && strlen($compressed) < strlen($contents)) {
            $path = preg_replace('/\.[^.]+$/', '.webp', $originalPath);
            $mime = 'image/webp';

            $disk->put($path, $compressed);
        }

        $this->file->update([
            'width' => $width,
            'height' => $height,
            'path' => $path,
            'mime' => $mime,
            'size' => $disk->size($path),
            'status' => 'processed',
        ]);

        if ($path !== $originalPath) {
            $disk->delete($originalPath);
        }
    }

    private function encode(GdImage $image): ?string
    {
        if (! function_exists('imagewebp')) {
            return null;
        }

        imagepalettetotruecolor($image);
        imagealphablending($image, false);
        imagesavealpha($image, true);

        ob_start();
        $ok = imagewebp($image, null, 82);
        $output = ob_get_clean();

        return $ok ? $output : null;
    }

    public function failed(\Throwable $e): void
    {
        $this->file->update(['status' => 'failed']);
    }
}
