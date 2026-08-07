<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\StoreImageRequest;
use App\Http\Resources\ImageResource;
use App\Jobs\CompressImage;
use App\Models\Image;
use App\Models\ImageFile;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ImageController extends Controller
{
    /**
     * POST /api/v1/images
     */
    public function store(StoreImageRequest $request): JsonResponse
    {
        abort_if(
            Image::where('created_at', '>=', now()->startOfDay())->count()
                >= config('images.daily_upload_limit'),
            Response::HTTP_TOO_MANY_REQUESTS,
            'Daily upload limit reached. Try again tomorrow.'
        );

        $upload = $request->file('image');
        $hash = hash_file('sha256', $upload->getRealPath());

        $imageFile = $this->resolveImageFile($upload, $hash);

        $wasNew = true;

        try {
            $image = DB::transaction(fn () => $request->user()->images()->create([
                'image_file_id' => $imageFile->id,
                'original_name' => $upload->getClientOriginalName(),
            ]));
        } catch (UniqueConstraintViolationException) {
            $wasNew = false;
            $image = $request->user()->images()
                ->where('image_file_id', $imageFile->id)
                ->firstOrFail();
        }

        return (new ImageResource($image->load('file')))
            ->response()
            ->setStatusCode($wasNew ? Response::HTTP_CREATED : Response::HTTP_OK);
    }

    /**
     * Find the stored file for this hash, or write it to disk for the first time.
     * @throws \Throwable
     */
    private function resolveImageFile(UploadedFile $upload, string $hash): ImageFile
    {
        if ($existing = ImageFile::where('hash', $hash)->first()) {
            return $existing;
        }

        try {
            return DB::transaction(function () use ($upload, $hash) {
                $extension = $upload->extension();
                $directory = sprintf('images/%s/%s', substr($hash, 0, 2), substr($hash, 2, 2));

                $imageFile = ImageFile::create([
                    'hash' => $hash,
                    'disk' => 'private',
                    'path' => "{$directory}/{$hash}.{$extension}",
                    'mime' => $upload->getMimeType(),
                    'size' => $upload->getSize(),
                    'original_size' => $upload->getSize(),
                    'status' => 'pending',
                ]);

                $upload->storeAs($directory, "{$hash}.{$extension}", ['disk' => 'private']);

                CompressImage::dispatch($imageFile)->afterCommit();

                return $imageFile;
            });
        } catch (UniqueConstraintViolationException) {
            return ImageFile::where('hash', $hash)->firstOrFail();
        }
    }

    public function index(Request $request): AnonymousResourceCollection
    {
        $images = $request->user()
            ->images()
            ->with('file')
            ->latest()
            ->paginate(min(max($request->integer('per_page', 20), 1), 100));

        return ImageResource::collection($images);
    }

    public function show(Request $request, Image $image): StreamedResponse
    {
        $this->authorize('view', $image);

        $file = $image->file;

        abort_unless(Storage::disk($file->disk)->exists($file->path), 404);

        $downloadName = pathinfo($image->original_name, PATHINFO_FILENAME)
            .'.'.pathinfo($file->path, PATHINFO_EXTENSION);

        return Storage::disk($file->disk)->response(
            $file->path,
            $downloadName,
            [
                'Content-Type' => $file->mime,
                'Cache-Control' => 'private, max-age=3600',
            ]
        );
    }

    /**
     * @throws \Throwable
     */
    public function destroy(Request $request, Image $image): Response
    {
        $this->authorize('delete', $image);

        DB::transaction(function () use ($image) {
            $file = ImageFile::whereKey($image->image_file_id)
                ->lockForUpdate()
                ->first();

            $image->delete();

            if ($file && $file->images()->count() === 0) {
                $file->deleteFromDisk();
                $file->delete();
            }
        });

        return response()->noContent();
    }
}
